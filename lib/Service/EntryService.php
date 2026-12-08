<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Service;

use OCP\IDBConnection;
use OCP\IConfig;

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
    ) {
    }

    public function list(string $uid, int $from, int $to): array {
        if ($to <= $from) throw new \InvalidArgumentException('Ungültiger Zeitraum.');
        $entries = [];
        foreach (self::TABLES as $type => $table) {
            $columns = ['id', 'start_ts', 'end_ts'];
            if ($type === 'project') $columns[] = 'project_id';
            if ($type === 'pause') $columns[] = 'rounded_seconds';
            $qb = $this->db->getQueryBuilder();
            $qb->select(...$columns)->from($table)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($to)))
                ->andWhere($qb->expr()->orX($qb->expr()->isNull('end_ts'), $qb->expr()->gt('end_ts', $qb->createNamedParameter($from))))
                ->orderBy('start_ts', 'ASC');
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $item = [
                    'id' => (int)$row['id'],
                    'type' => $type,
                    'start_ts' => (int)$row['start_ts'],
                    'end_ts' => $row['end_ts'] === null ? null : (int)$row['end_ts'],
                ];
                if ($type === 'project') {
                    $item['project_id'] = (int)$row['project_id'];
                    $item['project_name'] = $this->projectName((int)$row['project_id']);
                }
                if ($type === 'pause') $item['rounded_seconds'] = (int)$row['rounded_seconds'];
                $entries[] = $item;
            }
            $result->closeCursor();
        }
        usort($entries, static fn(array $a, array $b): int => $a['start_ts'] <=> $b['start_ts']);
        return $entries;
    }

    public function create(string $uid, array $data): int {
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
        $id = (int)$this->db->lastInsertId('*PREFIX*' . $table);
        $this->rebuildAffectedDays($uid, $start, $end);
        return $id;
    }

    public function update(string $uid, string $type, int $id, array $data): void {
        $table = self::TABLES[$type] ?? null;
        if ($table === null) throw new \InvalidArgumentException('Unbekannter Buchungstyp.');
        $old = $this->findOwned($table, $uid, $id);
        if (!$old) throw new \DomainException('Zeitbuchung nicht gefunden.');
        [$start, $end] = $this->validateRange($data, $old['end_ts'] === null);
        $validationEnd = $end ?? time();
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
            $qbProjectId = $this->validateProject($uid, (int)($data['project_id'] ?? $old['project_id']));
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

    public function delete(string $uid, string $type, int $id): void {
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
        $this->rebuildAffectedDays($uid, (int)$old['start_ts'], (int)($old['end_ts'] ?? $old['start_ts']));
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
            return [intdiv((int)$start, 60) * 60, null];
        }
        $end = filter_var($endValue, FILTER_VALIDATE_INT);
        if ($end === false || $end <= $start) {
            throw new \InvalidArgumentException('Beginn und Ende müssen gültige Zeitstempel sein; das Ende muss nach dem Beginn liegen.');
        }
        return [intdiv((int)$start, 60) * 60, intdiv((int)$end, 60) * 60];
    }

    private function validateNoOverlap(string $uid, string $type, int $start, int $end, ?int $excludeId = null): void {
        if ($type === 'pause' || $type === 'project') {
            if (!$this->isWithinWork($uid, $start, $end)) {
                throw new \DomainException('Pausen und Projektzeiten müssen vollständig innerhalb einer Arbeitszeit liegen.');
            }
        }
        $table = self::TABLES[$type];
        $timezone = $this->config->getUserValue($uid, 'core', 'timezone', 'UTC') ?: 'UTC';
        $tz = new \DateTimeZone($timezone);

        // Restrict overlap checks to the local calendar day(s) touched by this
        // booking. Use the user's timezone, including DST-aware day boundaries.
        $firstDay = (new \DateTimeImmutable('@' . $start))->setTimezone($tz)->setTime(0, 0);
        $lastDay = (new \DateTimeImmutable('@' . max($start, $end - 1)))->setTimezone($tz)->setTime(0, 0);

        $qb = $this->db->getQueryBuilder();
        $dayConditions = [];
        for ($day = $firstDay; $day <= $lastDay; $day = $day->modify('+1 day')) {
            $dayStart = $day->getTimestamp();
            $dayEnd = $day->modify('+1 day')->getTimestamp();
            // A booking belongs to the local calendar day on which it starts.
            // Do not let entries assigned to another day block this day's edit.
            $dayConditions[] = $qb->expr()->andX(
                $qb->expr()->gte('start_ts', $qb->createNamedParameter($dayStart)),
                $qb->expr()->lt('start_ts', $qb->createNamedParameter($dayEnd))
            );
        }

        $columns = ['id', 'start_ts', 'end_ts'];
        if ($type === 'project') {
            $columns[] = 'project_id';
        }
        $qb->select(...$columns)->from($table)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($end)))
            ->andWhere($qb->expr()->orX($qb->expr()->isNull('end_ts'), $qb->expr()->gt('end_ts', $qb->createNamedParameter($start))))
            ->andWhere($qb->expr()->orX(...$dayConditions));
        if ($excludeId !== null) {
            $qb->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($excludeId)));
        }

        // Return the first actual conflicting row so the user can identify it.
        $qb->orderBy('start_ts', 'ASC')->setMaxResults(1);
        $conflict = $qb->executeQuery()->fetch();
        if ($conflict) {
            $timezone = $this->config->getUserValue($uid, 'core', 'timezone', 'UTC') ?: 'UTC';
            $tz = new \DateTimeZone($timezone);
            $conflictStart = (new \DateTimeImmutable('@' . (int)$conflict['start_ts']))->setTimezone($tz);
            $conflictEnd = $conflict['end_ts'] === null
                ? 'laufend'
                : (new \DateTimeImmutable('@' . (int)$conflict['end_ts']))->setTimezone($tz)->format('H:i:s');

            $subject = match ($type) {
                'project' => 'Projekt „' . $this->projectName((int)$conflict['project_id']) . '“',
                'pause' => 'Pause',
                'work' => 'Arbeitszeit',
                default => 'Zeitbuchung',
            };

            throw new \DomainException(sprintf(
                'Überschneidung mit %s am %s von %s bis %s.',
                $subject,
                $conflictStart->format('d.m.Y'),
                $conflictStart->format('H:i'),
                $conflictEnd
            ));
        }
    }

    private function isWithinWork(string $uid, int $start, int $end): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('worktracker_work')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->lte('start_ts', $qb->createNamedParameter($start)))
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
        $days = 0;
        for ($day = $first; $day <= $last && $days < 370; $day = $day->modify('+1 day'), $days++) {
            $this->summaryService->rebuildDay($uid, $day->format('Y-m-d'), $timezone);
        }
    }
}
