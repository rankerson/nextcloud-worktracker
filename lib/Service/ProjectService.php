<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Service;

use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IGroupManager;

class ProjectService {
    public function __construct(
        private IDBConnection $db,
        private IUserManager $userManager,
        private IGroupManager $groups,
    ) {
    }

    public function create(string $uid, array $data): int {
        $name = $this->nullableString($data['name'] ?? null, 255) ?? '';
        if ($name === '' || mb_strlen($name) > 255) throw new \InvalidArgumentException('Bitte einen Projektnamen mit maximal 255 Zeichen angeben.');
        $validFrom = $this->dateOrNull($data['valid_from'] ?? null);
        $validUntil = $this->dateOrNull($data['valid_until'] ?? null);
        if ($validFrom !== null && $validUntil !== null && $validUntil < $validFrom) throw new \InvalidArgumentException('Das Gültig-bis-Datum liegt vor dem Gültig-ab-Datum.');
        $global = $data['is_global'] ?? false;
        if (!is_bool($global)) throw new \InvalidArgumentException('Ungültiger Projektbereich.');
        if ($global && !$this->groups->isAdmin($uid)) throw new \DomainException('Nur Administratoren können globale Projekte anlegen.');
        $shares = $this->normalizeShares($uid, $data['shared_with'] ?? []);
        if ($global && $shares !== []) throw new \InvalidArgumentException('Globale Projekte sind bereits für alle Benutzer verfügbar.');
        $now = time();
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->insert('worktracker_projects')->values([
                'owner_uid' => $qb->createNamedParameter($uid),
                'name' => $qb->createNamedParameter($name),
                'code' => $qb->createNamedParameter($this->nullableString($data['code'] ?? null, 64)),
                'wbs' => $qb->createNamedParameter($this->nullableString($data['wbs'] ?? null, 128)),
                'description' => $qb->createNamedParameter($this->nullableString($data['description'] ?? null, 4000)),
                'valid_from' => $qb->createNamedParameter($validFrom),
                'valid_until' => $qb->createNamedParameter($validUntil),
                'color' => $qb->createNamedParameter($this->nullableString($data['color'] ?? null, 16)),
                'sort_order' => $qb->createNamedParameter((int)($data['sort_order'] ?? 0)),
                'is_shared' => $qb->createNamedParameter(0),
                'is_global' => $qb->createNamedParameter($global ? 1 : 0),
                'created_at' => $qb->createNamedParameter($now),
                'updated_at' => $qb->createNamedParameter($now),
            ])->executeStatement();
            $id = $qb->getLastInsertId();
            $this->replaceShares($id, $shares);
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function update(string $uid, int $id, array $data): void {
        $project = $this->assertManager($uid, $id);
        $global = (bool)$project['is_global'];
        if (array_key_exists('is_global', $data) && $data['is_global'] !== $global) throw new \InvalidArgumentException('Der Projektbereich kann nicht geändert werden.');
        $fields = [
            'name' => $this->nullableString($data['name'] ?? null, 255) ?? '',
            'code' => $this->nullableString($data['code'] ?? null, 64),
            'wbs' => $this->nullableString($data['wbs'] ?? null, 128),
            'description' => $this->nullableString($data['description'] ?? null, 4000),
            'valid_from' => $this->dateOrNull($data['valid_from'] ?? null),
            'valid_until' => $this->dateOrNull($data['valid_until'] ?? null),
            'color' => $this->nullableString($data['color'] ?? null, 16),
            'sort_order' => (int)($data['sort_order'] ?? 0),
        ];
        if ($fields['name'] === '' || mb_strlen($fields['name']) > 255) throw new \InvalidArgumentException('Ungültiger Projektname.');
        if ($fields['valid_from'] !== null && $fields['valid_until'] !== null && $fields['valid_until'] < $fields['valid_from']) throw new \InvalidArgumentException('Das Gültig-bis-Datum liegt vor dem Gültig-ab-Datum.');
        $shares = array_key_exists('shared_with', $data) ? $this->normalizeShares($uid, $data['shared_with']) : null;
        if ($global && $shares !== null && $shares !== []) throw new \InvalidArgumentException('Globale Projekte benötigen keine einzelnen Freigaben.');
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->update('worktracker_projects');
            foreach ($fields as $key => $value) $qb->set($key, $qb->createNamedParameter($value));
            $qb->set('updated_at', $qb->createNamedParameter(time()))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
                ->andWhere($qb->expr()->eq('is_global', $qb->createNamedParameter($global ? 1 : 0)))
                ->executeStatement();
            if ($shares !== null) $this->replaceShares($id, $shares);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function archive(string $uid, int $id): void {
        $project = $this->assertManager($uid, $id);
        // Keep dates and project references intact, but prevent new live bookings.
        $qb = $this->db->getQueryBuilder();
        $qb->update('worktracker_projects')
            ->set('archived', $qb->createNamedParameter(1))
            ->set('updated_at', $qb->createNamedParameter(time()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->eq('is_global', $qb->createNamedParameter((int)$project['is_global'])))
            ->executeStatement();
    }

    private function assertManager(string $uid, int $id): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('owner_uid', 'is_global')->from('worktracker_projects')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if (!$row || ((bool)$row['is_global'] ? !$this->groups->isAdmin($uid) : $row['owner_uid'] !== $uid)) {
            throw new \DomainException('Projekt nicht gefunden oder keine Änderungsberechtigung.');
        }
        return $row;
    }

    /** @return list<string> */
    private function normalizeShares(string $ownerUid, mixed $users): array {
        if (!is_array($users) || count($users) > 100) throw new \InvalidArgumentException('shared_with muss eine Liste von Benutzer-IDs sein.');
        $normalized = [];
        foreach ($users as $userId) {
            if (!is_string($userId) && !is_int($userId)) throw new \InvalidArgumentException('Ungültige Benutzer-ID in der Projektfreigabe.');
            $userId = trim((string)$userId);
            if ($userId === '' || $userId === $ownerUid) continue;
            if (!$this->userManager->userExists($userId)) throw new \InvalidArgumentException('Eine angegebene Projektfreigabe ist ungültig.');
            $normalized[$userId] = $userId;
        }
        return array_values($normalized);
    }

    /** @param list<string> $users */
    private function replaceShares(int $projectId, array $users): void {
        $delete = $this->db->getQueryBuilder();
        $delete->delete('worktracker_project_shares')
            ->where($delete->expr()->eq('project_id', $delete->createNamedParameter($projectId)))
            ->executeStatement();
        foreach ($users as $userId) {
            $qb = $this->db->getQueryBuilder();
            $qb->insert('worktracker_project_shares')->values([
                'project_id' => $qb->createNamedParameter($projectId),
                'user_id' => $qb->createNamedParameter($userId),
                'created_at' => $qb->createNamedParameter(time()),
            ])->executeStatement();
        }

        $update = $this->db->getQueryBuilder();
        $update->update('worktracker_projects')
            ->set('is_shared', $update->createNamedParameter(count($users) > 0 ? 1 : 0))
            ->set('updated_at', $update->createNamedParameter(time()))
            ->where($update->expr()->eq('id', $update->createNamedParameter($projectId)))
            ->executeStatement();
    }

    private function dateOrNull(mixed $value): ?string {
        if ($value === null || $value === '') return null;
        if (!is_string($value)) throw new \InvalidArgumentException('Ungültiger Datumswert.');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException('Datumswerte müssen im Format JJJJ-MM-TT angegeben werden.');
        }
        return $value;
    }

    private function nullableString(mixed $value, int $maxLength): ?string {
        if ($value !== null && !is_string($value)) throw new \InvalidArgumentException('Ungültiges Projektfeld.');
        $value = trim($value ?? '');
        if ($value === '') return null;
        if (mb_strlen($value) > $maxLength || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
            throw new \InvalidArgumentException('Ein Projektfeld überschreitet die zulässige Länge.');
        }
        return $value;
    }
}
