<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Service;

use OCP\IDBConnection;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

class EntryService {
    private const TABLES = [
        'work' => 'worktracker_work',
        'pause' => 'worktracker_pauses',
        'project' => 'worktracker_project_times',
    ];

    public function __construct(
        private IDBConnection $db,
        private TimeTrackingService $timeService,
        private SummaryService $summaryService,
        private IConfig $config,
        private ILockingProvider $lockingProvider,
    ) {
    }

    public function timezone(string $uid): string {
        return $this->config->getUserValue($uid, 'core', 'timezone', 'UTC') ?: 'UTC';
    }

    public function list(string $uid, int $from, int $to): array {
        if ($to <= $from) throw new \InvalidArgumentException('Ungültiger Zeitraum.');
        $entries = [];
        $projectNames = [];
        foreach (self::TABLES as $type => $table) {
            $columns = ['id', 'start_ts', 'end_ts'];
            if ($type === 'project') $columns[] = 'project_id';
            if ($type === 'pause') $columns[] = 'rounded_seconds';
            $qb = $this->db->getQueryBuilder();
            $qb->select(...$columns)->from($table)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($to)))
                ->andWhere($qb->expr()->orX($qb->expr()->isNull('end_ts'), $qb->expr()->gt('end_ts', $qb->createNamedParameter($from))))
                ->orderBy('start_ts', 'ASC')->setMaxResults(50001);
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $item = [
                    'id' => (int)$row['id'],
                    'type' => $type,
                    'start_ts' => TimeMath::minuteTimestamp((int)$row['start_ts']),
                    'end_ts' => $row['end_ts'] === null ? null : TimeMath::minuteTimestamp((int)$row['end_ts']),
                ];
                if ($type === 'project') {
                    $projectId = (int)$row['project_id'];
                    $item['project_id'] = $projectId;
                    $projectNames[$projectId] ??= $this->projectName($projectId);
                    $item['project_name'] = $projectNames[$projectId];
                }
                if ($type === 'pause') $item['rounded_seconds'] = (int)$row['rounded_seconds'];
                $entries[] = $item;
                if (count($entries) > 50000) {
                    $result->closeCursor();
                    throw new \InvalidArgumentException('Zu viele Einträge. Bitte einen kürzeren Zeitraum auswählen.');
                }
            }
            $result->closeCursor();
        }
        usort($entries, static fn(array $a, array $b): int => $a['start_ts'] <=> $b['start_ts']);
        return $entries;
    }

    public function create(string $uid, array $data): int {
        return $this->withUserLock($uid, function () use ($uid, $data): int {
            return $this->createUnlocked($uid, $data);
        });
    }

    public function update(string $uid, string $type, int $id, array $data): void {
        $this->withUserLock($uid, function () use ($uid, $type, $id, $data): void {
            $this->updateUnlocked($uid, $type, $id, $data);
        });
    }

    public function delete(string $uid, string $type, int $id): void {
        $this->withUserLock($uid, function () use ($uid, $type, $id): void {
            $this->deleteUnlocked($uid, $type, $id);
        });
    }

    private function createUnlocked(string $uid, array $data): int {
        $type = (string)($data['type'] ?? '');
        $table = self::TABLES[$type] ?? null;
        if ($table === null) throw new \InvalidArgumentException('Unbekannter Buchungstyp.');
        [$start, $end] = $this->validateRange($data);
        $this->validateNoOverlap($uid, $type, $start, $end);

        $values = [
            'user_id' => $uid,
            'start_ts' => $start,
            'end_ts' => $end,
            'created_at' => time(),
            'updated_at' => time(),
        ];
        if ($type === 'pause') $values['rounded_seconds'] = TimeMath::roundToQuarterHour($end - $start);
        if ($type === 'project') $values['project_id'] = $this->validateProject($uid, (int)($data['project_id'] ?? 0));

        $qb = $this->db->getQueryBuilder();
        $qb->insert($table);
        foreach ($values as $key => $value) $qb->setValue($key, $qb->createNamedParameter($value));
        $qb->executeStatement();
        $id = $qb->getLastInsertId();
        $this->rebuildAffectedDays($uid, $start, $end);
        return $id;
    }

    private function updateUnlocked(string $uid, string $type, int $id, array $data): void {
        $table = self::TABLES[$type] ?? null;
        if ($table === null) throw new \InvalidArgumentException('Unbekannter Buchungstyp.');
        $old = $this->findOwned($table, $uid, $id);
        if (!$old) throw new \DomainException('Zeitbuchung nicht gefunden.');
        [$start, $end] = $this->validateRange($data, $old['end_ts'] === null);
        $validationEnd = $end ?? TimeMath::minuteTimestamp(time());
        if ($validationEnd <= $start) {
            throw new \InvalidArgumentException('Beginn muss vor dem aktuellen Zeitpunkt bzw. dem Ende liegen.');
        }
        $this->validateNoOverlap($uid, $type, $start, $validationEnd, $id);
        if ($type === 'work') {
            $oldStart = (int)$old['start_ts'];
            $oldEnd = (int)($old['end_ts'] ?? time());
            $this->validateWorkContainsEntries($uid, $start, $validationEnd, $oldStart, $oldEnd);
        }
        $qb = $this->db->getQueryBuilder();
        $qb->update($table)
            ->set('start_ts', $qb->createNamedParameter($start))
            ->set('end_ts', $qb->createNamedParameter($end))
            ->set('updated_at', $qb->createNamedParameter(time()));
        if ($type === 'pause' && $end !== null) {
            $qb->set('rounded_seconds', $qb->createNamedParameter(TimeMath::roundToQuarterHour($end - $start)));
        }
        $qbProjectId = null;
        if ($type === 'project') {
            $requestedProjectId = (int)($data['project_id'] ?? $old['project_id']);
            $qbProjectId = $requestedProjectId === (int)$old['project_id'] ? $requestedProjectId : $this->validateProject($uid, $requestedProjectId);
            $qb->set('project_id', $qb->createNamedParameter($qbProjectId));
        }
        $qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->executeStatement();

        // Read the row back before reporting success. This catches silent persistence
        // failures while still allowing an unchanged entry to be saved successfully.
        $updated = $this->findOwned($table, $uid, $id);
        if (!$updated
            || (int)$updated['start_ts'] !== $start
            || ($end === null ? $updated['end_ts'] !== null : (int)$updated['end_ts'] !== $end)
            || ($type === 'project' && (int)$updated['project_id'] !== (int)$qbProjectId)
        ) {
            throw new \RuntimeException('Die Zeitbuchung konnte nicht zuverlässig gespeichert werden.');
        }
        if ($type === 'pause' && $end !== null && (int)$updated['rounded_seconds'] !== TimeMath::roundToQuarterHour($end - $start)) {
            throw new \RuntimeException('Die gerundete Pausenzeit konnte nicht zuverlässig gespeichert werden.');
        }

        $this->rebuildAffectedDays($uid, (int)$old['start_ts'], (int)($old['end_ts'] ?? time()));
        $this->rebuildAffectedDays($uid, $start, $end ?? time());
    }

    private function deleteUnlocked(string $uid, string $type, int $id): void {
        $table = self::TABLES[$type] ?? null;
        if ($table === null) throw new \InvalidArgumentException('Unbekannter Buchungstyp.');
        $old = $this->findOwned($table, $uid, $id);
        if (!$old) throw new \DomainException('Zeitbuchung nicht gefunden.');
        if ($type === 'work' && $this->hasDependentEntries(
            $uid,
            (int)$old['start_ts'],
            (int)($old['end_ts'] ?? time())
        )) {
            throw new \DomainException('Arbeitszeit kann nicht gelöscht werden, solange Pausen- oder Projektzeiten dazu erfasst sind.');
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete($table)
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->executeStatement();
        // Rebuild every day touched by a previously open interval as well.
        $this->rebuildAffectedDays($uid, (int)$old['start_ts'], (int)($old['end_ts'] ?? time()));
    }

    private function validateWorkContainsEntries(
        string $uid,
        int $start,
        int $end,
        int $oldStart,
        int $oldEnd,
    ): void {
        foreach (['worktracker_pauses', 'worktracker_project_times'] as $table) {
            $qb = $this->db->getQueryBuilder();

            // Only validate entries overlapping the work interval being edited.
            // Otherwise, unrelated historical entries can block this update.
            $overlapsOldWork = $qb->expr()->andX(
                $qb->expr()->lt('start_ts', $qb->createNamedParameter($oldEnd)),
                $qb->expr()->orX(
                    $qb->expr()->isNull('end_ts'),
                    $qb->expr()->gt('end_ts', $qb->createNamedParameter($oldStart))
                )
            );

            $outsideNewWork = [
                $qb->expr()->lt('start_ts', $qb->createNamedParameter($start)),
                $qb->expr()->gt('end_ts', $qb->createNamedParameter($end)),
            ];
            if ($end < time()) {
                $outsideNewWork[] = $qb->expr()->isNull('end_ts');
            }

            $qb->select('id')->from($table)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($overlapsOldWork)
                ->andWhere($qb->expr()->orX(...$outsideNewWork))
                ->setMaxResults(1);

            if ($qb->executeQuery()->fetch()) {
                throw new \DomainException('Arbeitszeit kann nicht so geändert werden, weil Pausen- oder Projektzeiten außerhalb des neuen Intervalls liegen würden.');
            }
        }
    }

    private function hasDependentEntries(string $uid, int $start, int $end): bool {
        foreach (['worktracker_pauses', 'worktracker_project_times'] as $table) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id')->from($table)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($end)))
                ->andWhere($qb->expr()->orX(
                    $qb->expr()->isNull('end_ts'),
                    $qb->expr()->gt('end_ts', $qb->createNamedParameter($start))
                ))
                ->setMaxResults(1);
            if ($qb->executeQuery()->fetch()) {
                return true;
            }
        }
        return false;
    }

    private function validateRange(array $data, bool $allowOpen = false): array {
        $start = filter_var($data['start_ts'] ?? null, FILTER_VALIDATE_INT);
        $endValue = $data['end_ts'] ?? null;
        if ($start === false) {
            throw new \InvalidArgumentException('Der Beginn muss ein gültiger Zeitstempel sein.');
        }
        if ($allowOpen && ($endValue === null || $endValue === '')) {
            $normalizedStart = TimeMath::minuteTimestamp((int)$start);
            if ($normalizedStart <= 0 || $normalizedStart > time() + 86400) throw new \InvalidArgumentException('Der Beginn liegt außerhalb des zulässigen Zeitbereichs.');
            return [$normalizedStart, null];
        }
        $normalizedStart = TimeMath::minuteTimestamp((int)$start);
        $end = filter_var($endValue, FILTER_VALIDATE_INT);
        if ($end === false) throw new \InvalidArgumentException('Beginn und Ende müssen gültige Zeitstempel sein; das Ende muss nach dem Beginn liegen.');
        $normalizedEnd = TimeMath::minuteTimestamp((int)$end);
        if ($normalizedStart <= 0 || $normalizedEnd > TimeMath::minuteTimestamp(time())) throw new \InvalidArgumentException('Zeitbuchungen müssen in der Vergangenheit oder aktuellen Minute liegen.');
        if ($normalizedEnd <= $normalizedStart) throw new \InvalidArgumentException('Beginn und Ende müssen nach der Minutenrundung einen positiven Zeitraum ergeben.');
        if ($normalizedEnd - $normalizedStart > 366 * 86400) throw new \InvalidArgumentException('Ein einzelner Zeiteintrag darf höchstens 366 Tage umfassen.');
        return [$normalizedStart, $normalizedEnd];
    }

    private function validateNoOverlap(string $uid, string $type, int $start, int $end, ?int $excludeId = null): void {
        if (($type === 'pause' || $type === 'project') && !$this->isWithinWork($uid, $start, $end)) {
            throw new \DomainException('Pausen und Projektzeiten müssen vollständig innerhalb einer Arbeitszeit liegen.');
        }
        // Complete interval predicate: catches cross-midnight overlaps without
        // constructing an unbounded per-day OR expression.
        $table = self::TABLES[$type];
        $qb = $this->db->getQueryBuilder();
        $columns = ['id', 'start_ts', 'end_ts'];
        if ($type === 'project') $columns[] = 'project_id';
        $qb->select(...$columns)->from($table)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($end)))
            ->andWhere($qb->expr()->orX($qb->expr()->isNull('end_ts'), $qb->expr()->gte('end_ts', $qb->createNamedParameter($start + 60))));
        if ($excludeId !== null) $qb->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($excludeId)));

        // Pauses and project work are mutually exclusive even though they are
        // stored in separate tables. Manual edits must preserve that invariant too.
        if ($type === 'pause' || $type === 'project') {
            $otherTable = $type === 'pause' ? 'worktracker_project_times' : 'worktracker_pauses';
            $other = $this->db->getQueryBuilder();
            $otherColumns = ['id', 'start_ts', 'end_ts'];
            if ($type === 'pause') $otherColumns[] = 'project_id';
            $other->select(...$otherColumns)->from($otherTable)
                ->where($other->expr()->eq('user_id', $other->createNamedParameter($uid)))
                ->andWhere($other->expr()->lt('start_ts', $other->createNamedParameter($end)))
                ->andWhere($other->expr()->orX($other->expr()->isNull('end_ts'), $other->expr()->gte('end_ts', $other->createNamedParameter($start + 60))))
                ->setMaxResults(1);
            $otherConflict = $other->executeQuery()->fetch();
            if ($otherConflict) {
                $conflictType = $type === 'pause'
                    ? 'Projekt „' . $this->projectName((int)$otherConflict['project_id']) . '“'
                    : 'Pause';
                throw new \DomainException($this->conflictMessage($uid, $conflictType, $otherConflict));
            }
        }

        $qb->orderBy('start_ts', 'ASC')->setMaxResults(1);
        $conflict = $qb->executeQuery()->fetch();
        if ($conflict) {
            $subject = match ($type) {
                'project' => 'Projekt „' . $this->projectName((int)$conflict['project_id']) . '“',
                'pause' => 'Pause',
                'work' => 'Arbeitszeit',
                default => 'Zeitbuchung',
            };
            throw new \DomainException($this->conflictMessage($uid, $subject, $conflict));
        }
    }

    private function conflictMessage(string $uid, string $subject, array $row): string {
        $tz = new \DateTimeZone($this->timezone($uid));
        $start = (new \DateTimeImmutable('@' . (int)$row['start_ts']))->setTimezone($tz);
        $end = $row['end_ts'] === null ? 'laufend' : (new \DateTimeImmutable('@' . (int)$row['end_ts']))->setTimezone($tz)->format('d.m.Y H:i');
        return sprintf('Überschneidung mit %s von %s bis %s.', $subject, $start->format('d.m.Y H:i'), $end);
    }

    private function isWithinWork(string $uid, int $start, int $end): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('worktracker_work')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($start + 60)))
            ->andWhere($qb->expr()->orX($qb->expr()->isNull('end_ts'), $qb->expr()->gte('end_ts', $qb->createNamedParameter($end))))
            ->setMaxResults(1);
        return (bool)$qb->executeQuery()->fetch();
    }

    private function validateProject(string $uid, int $projectId): int {
        $allowed = array_map('intval', array_column($this->timeService->listProjects($uid, true), 'id'));
        if ($projectId <= 0 || !in_array($projectId, $allowed, true)) {
            throw new \DomainException('Projekt nicht gefunden oder nicht freigegeben.');
        }
        return $projectId;
    }

    private function findOwned(string $table, string $uid, int $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($table)
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->setMaxResults(1);
        $row = $qb->executeQuery()->fetch();
        return $row ?: null;
    }

    private function projectName(int $id): string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('name')->from('worktracker_projects')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->setMaxResults(1);
        $row = $qb->executeQuery()->fetch();
        return $row ? (string)$row['name'] : '(gelöschtes Projekt)';
    }

    private function rebuildAffectedDays(string $uid, int $start, int $end): void {
        $timezone = $this->config->getUserValue($uid, 'core', 'timezone', 'UTC') ?: 'UTC';
        $tz = new \DateTimeZone($timezone);
        $first = (new \DateTimeImmutable('@' . $start))->setTimezone($tz)->setTime(0, 0);
        $last = (new \DateTimeImmutable('@' . max($start, $end - 1)))->setTimezone($tz)->setTime(0, 0);
        if ($first->diff($last)->days > 3660) {
            throw new \InvalidArgumentException('Der zu aktualisierende Zeitraum darf höchstens zehn Jahre umfassen.');
        }
        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            $this->summaryService->rebuildDay($uid, $day->format('Y-m-d'), $timezone);
        }
    }
    private function withUserLock(string $uid, callable $operation): mixed {
        $key = 'worktracker/user/' . hash('sha256', $uid);
        try {
            $this->lockingProvider->acquireLock($key, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Work Tracker user ' . $uid);
        } catch (\OCP\Lock\LockedException $e) {
            throw new \DomainException('Die Zeiterfassung wird gerade bearbeitet. Bitte versuche es erneut.');
        }
        try {
            $this->db->beginTransaction();
            try {
                $result = $operation();
                $this->db->commit();
                return $result;
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } finally {
            $this->lockingProvider->releaseLock($key, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
        }
    }


}
