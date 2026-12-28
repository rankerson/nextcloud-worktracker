<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Service;

use OCP\IDBConnection;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

class TimeTrackingService {
    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private SummaryService $summaryService,
        private ILockingProvider $lockingProvider,
    ) {
    }

    public function startWork(string $uid): void {
        $this->withUserLock($uid, function () use ($uid): void {
            $this->startWorkUnlocked($uid);
        });
    }

    public function stopWork(string $uid): void {
        $this->withUserLock($uid, function () use ($uid): void {
            $this->stopWorkUnlocked($uid);
        });
    }

    public function startPause(string $uid): void {
        $this->withUserLock($uid, function () use ($uid): void {
            $this->startPauseUnlocked($uid);
        });
    }

    public function stopPause(string $uid): void {
        $this->withUserLock($uid, function () use ($uid): void {
            $this->stopPauseUnlocked($uid);
        });
    }

    public function startProject(string $uid, int $projectId): void {
        $this->withUserLock($uid, function () use ($uid, $projectId): void {
            $this->startProjectUnlocked($uid, $projectId);
        });
    }

    public function stopProject(string $uid): void {
        $this->withUserLock($uid, function () use ($uid): void {
            $this->stopProjectUnlocked($uid);
        });
    }

    private function startWorkUnlocked(string $uid): void {
        if ($this->getOpen('worktracker_work', $uid)) {
            throw new \DomainException('Arbeitszeit läuft bereits.');
        }
        $this->insertInterval('worktracker_work', $uid);
    }

    private function stopWorkUnlocked(string $uid): void {
        $this->closeOpen('worktracker_project_times', $uid);
        $this->closeOpen('worktracker_pauses', $uid);
        $this->closeOpen('worktracker_work', $uid);
        $this->rebuildToday($uid);
    }

    private function startPauseUnlocked(string $uid): void {
        if (!$this->getOpen('worktracker_work', $uid)) {
            throw new \DomainException('Eine Pause kann nur während der Arbeitszeit gestartet werden.');
        }
        if ($this->getOpen('worktracker_pauses', $uid)) {
            throw new \DomainException('Eine Pause läuft bereits.');
        }
        $this->closeOpen('worktracker_project_times', $uid);
        $this->insertInterval('worktracker_pauses', $uid);
        $this->rebuildToday($uid);
    }

    private function stopPauseUnlocked(string $uid): void {
        if (!$this->getOpen('worktracker_pauses', $uid)) {
            throw new \DomainException('Es läuft derzeit keine Pause.');
        }
        $this->closeOpen('worktracker_pauses', $uid);
        $this->rebuildToday($uid);
    }

    private function startProjectUnlocked(string $uid, int $projectId): void {
        // A project can be the first action of a workday. In that case,
        // starting it also opens the corresponding work interval.
        $work = $this->getOpen('worktracker_work', $uid);
        $project = $this->getAccessibleProject($uid, $projectId);
        if (!$project) {
            throw new \DomainException('Projekt nicht gefunden oder nicht freigegeben.');
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->timezone($uid))))->format('Y-m-d');
        if ((bool)$project['archived'] || ($project['valid_from'] !== null && $project['valid_from'] > $today)
            || ($project['valid_until'] !== null && $project['valid_until'] < $today)) {
            throw new \DomainException('Das Projekt ist heute nicht gültig.');
        }

        // Starting a project resumes work from a pause and switches any previous project.
        if ($work === null) {
            $this->insertInterval('worktracker_work', $uid);
        }
        $this->closeOpen('worktracker_pauses', $uid);
        $this->closeOpen('worktracker_project_times', $uid);
        $qb = $this->db->getQueryBuilder();
        $qb->insert('worktracker_project_times')
            ->values([
                'user_id' => $qb->createNamedParameter($uid),
                'project_id' => $qb->createNamedParameter($projectId),
                'start_ts' => $qb->createNamedParameter($this->minuteTimestamp()),
                'end_ts' => $qb->createNamedParameter(null),
                'created_at' => $qb->createNamedParameter(time()),
                'updated_at' => $qb->createNamedParameter(time()),
            ])->executeStatement();
        $this->rebuildToday($uid);
    }

    private function stopProjectUnlocked(string $uid): void {
        if (!$this->getOpen('worktracker_project_times', $uid)) {
            throw new \DomainException('Es läuft derzeit kein Projekt.');
        }
        $this->closeOpen('worktracker_project_times', $uid);
        $this->rebuildToday($uid);
    }

    public function getStatus(string $uid): array {
        $now = $this->minuteTimestamp();
        $work = $this->getOpen('worktracker_work', $uid);
        $pause = $this->getOpen('worktracker_pauses', $uid);
        $project = $this->getOpen('worktracker_project_times', $uid);
        $todayStart = (new \DateTimeImmutable('today', new \DateTimeZone($this->timezone($uid))))->getTimestamp();
        $gross = $this->sumToday('worktracker_work', $uid, $todayStart, $now);
        $pauseSeconds = $this->sumToday('worktracker_pauses', $uid, $todayStart, $now);
        $pauseRounded = $this->sumRoundedPausesToday($uid, $todayStart, $now);
        [$projectSeconds, $projectRounded] = $this->projectTotalsToday($uid, $todayStart, $now);
        return [
            'work_running' => $work !== null,
            'pause_running' => $pause !== null,
            'active_project_id' => $project ? (int)$project['project_id'] : null,
            'work_elapsed_seconds' => $gross,
            'work_rounded_seconds' => TimeMath::roundToQuarterHour($gross),
            'pause_elapsed_seconds' => $pauseSeconds,
            'pause_rounded_seconds' => $pauseRounded,
            'active_project_elapsed_seconds' => $project ? max(0, $now - TimeMath::minuteTimestamp((int)$project['start_ts'])) : 0,
            'project_seconds' => $projectSeconds,
            'project_rounded_seconds' => $projectRounded,
            'server_time' => $now,
            'timezone' => $this->timezone($uid),
        ];
    }

    private function sumRoundedPausesToday(string $uid, int $start, int $end): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('start_ts', 'end_ts')->from('worktracker_pauses')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($end)))
            ->andWhere($qb->expr()->orX($qb->expr()->isNull('end_ts'), $qb->expr()->gt('end_ts', $qb->createNamedParameter($start))));
        $result = $qb->executeQuery();
        $total = 0;
        while ($row = $result->fetch()) {
            $pauseStart = TimeMath::minuteTimestamp((int)$row['start_ts']);
            $pauseEnd = TimeMath::minuteTimestamp((int)($row['end_ts'] ?? $end));
            if ($pauseStart >= $start && $pauseStart < $end) {
                $total += TimeMath::roundToQuarterHour(max(0, $pauseEnd - $pauseStart));
            }
        }
        $result->closeCursor();
        return $total;
    }

    private function projectTotalsToday(string $uid, int $start, int $end): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('project_id', 'start_ts', 'end_ts')->from('worktracker_project_times')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($end)))
            ->andWhere($qb->expr()->orX($qb->expr()->isNull('end_ts'), $qb->expr()->gt('end_ts', $qb->createNamedParameter($start))));
        $result = $qb->executeQuery();
        $totals = [];
        while ($row = $result->fetch()) {
            $s = max($start, TimeMath::minuteTimestamp((int)$row['start_ts']));
            $e = min($end, TimeMath::minuteTimestamp((int)($row['end_ts'] ?? $end)));
            if ($e > $s) {
                $id = (string)$row['project_id'];
                $totals[$id] = ($totals[$id] ?? 0) + ($e - $s);
            }
        }
        $result->closeCursor();
        $rounded = [];
        foreach ($totals as $id => $seconds) $rounded[$id] = TimeMath::roundToQuarterHour($seconds);
        return [$totals, $rounded];
    }

    public function listProjects(string $uid, bool $includeExpired = false): array {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->timezone($uid))))->format('Y-m-d');
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct(['p.id', 'p.owner_uid', 'p.name', 'p.code', 'p.wbs', 'p.description',
            'p.valid_from', 'p.valid_until', 'p.color', 'p.sort_order', 'p.is_shared', 'p.is_global', 'p.archived'])
            ->from('worktracker_projects', 'p')
            ->leftJoin('p', 'worktracker_project_shares', 's', $qb->expr()->eq('p.id', 's.project_id'))
            ->where($qb->expr()->orX(
                $qb->expr()->eq('p.owner_uid', $qb->createNamedParameter($uid)),
                $qb->expr()->eq('p.is_global', $qb->createNamedParameter(1)),
                $qb->expr()->eq('s.user_id', $qb->createNamedParameter($uid))
            ));
        if (!$includeExpired) {
            $qb->andWhere($qb->expr()->eq('p.archived', $qb->createNamedParameter(0)));
            $qb->andWhere($qb->expr()->orX($qb->expr()->isNull('p.valid_from'), $qb->expr()->lte('p.valid_from', $qb->createNamedParameter($today))))
                ->andWhere($qb->expr()->orX($qb->expr()->isNull('p.valid_until'), $qb->expr()->gte('p.valid_until', $qb->createNamedParameter($today))));
        }
        $qb->orderBy('p.sort_order', 'ASC')->addOrderBy('p.name', 'ASC');
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        foreach ($rows as &$row) {
            // Share recipient IDs are visible only to the project owner.
            if ($row['owner_uid'] !== $uid || (bool)$row['is_global']) continue;
            $shares = $this->db->getQueryBuilder();
            $shares->select('user_id')->from('worktracker_project_shares')
                ->where($shares->expr()->eq('project_id', $shares->createNamedParameter((int)$row['id'])));
            $shareResult = $shares->executeQuery();
            $row['shared_with'] = array_column($shareResult->fetchAll(), 'user_id');
            $shareResult->closeCursor();
        }
        unset($row);
        return $rows;
    }

    private function getAccessibleProject(string $uid, int $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('p.*')->from('worktracker_projects', 'p')
            ->leftJoin('p', 'worktracker_project_shares', 's', $qb->expr()->eq('p.id', 's.project_id'))
            ->where($qb->expr()->eq('p.id', $qb->createNamedParameter($id)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->eq('p.owner_uid', $qb->createNamedParameter($uid)),
                $qb->expr()->eq('p.is_global', $qb->createNamedParameter(1)),
                $qb->expr()->eq('s.user_id', $qb->createNamedParameter($uid))
            ))->setMaxResults(1);
        $row = $qb->executeQuery()->fetch();
        return $row ?: null;
    }

    private function getOpen(string $table, string $uid): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($table)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->isNull('end_ts'))
            ->orderBy('start_ts', 'DESC')->setMaxResults(1);
        $row = $qb->executeQuery()->fetch();
        return $row ?: null;
    }

    private function insertInterval(string $table, string $uid): void {
        $now = $this->minuteTimestamp();
        $qb = $this->db->getQueryBuilder();
        $qb->insert($table)->values([
            'user_id' => $qb->createNamedParameter($uid),
            'start_ts' => $qb->createNamedParameter($now),
            'end_ts' => $qb->createNamedParameter(null),
            'created_at' => $qb->createNamedParameter($now),
            'updated_at' => $qb->createNamedParameter($now),
        ])->executeStatement();
    }

    private function closeOpen(string $table, string $uid): void {
        $now = $this->minuteTimestamp();
        $qb = $this->db->getQueryBuilder();
        $qb->update($table)
            ->set('end_ts', $qb->createNamedParameter($now))
            ->set('updated_at', $qb->createNamedParameter($now))
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->isNull('end_ts'))
            ->executeStatement();
    }

    private function sumToday(string $table, string $uid, int $start, int $end): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('start_ts', 'end_ts')->from($table)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($end)))
            ->andWhere($qb->expr()->orX($qb->expr()->isNull('end_ts'), $qb->expr()->gt('end_ts', $qb->createNamedParameter($start))));
        $result = $qb->executeQuery();
        $total = 0;
        while ($row = $result->fetch()) {
            $s = max($start, TimeMath::minuteTimestamp((int)$row['start_ts']));
            $e = min($end, TimeMath::minuteTimestamp((int)($row['end_ts'] ?? $end)));
            if ($e > $s) $total += $e - $s;
        }
        $result->closeCursor();
        return $total;
    }

    private function minuteTimestamp(): int {
        return TimeMath::minuteTimestamp(time());
    }

    private function rebuildToday(string $uid): void {
        $date = (new \DateTimeImmutable('now', new \DateTimeZone($this->timezone($uid))))->format('Y-m-d');
        $this->summaryService->rebuildDay($uid, $date, $this->timezone($uid));
    }

    private function timezone(string $uid): string {
        return $this->config->getUserValue($uid, 'core', 'timezone', 'UTC') ?: 'UTC';
    }
    private function withUserLock(string $uid, callable $operation): void {
        $key = 'worktracker/user/' . hash('sha256', $uid);
        try {
            $this->lockingProvider->acquireLock($key, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE, 'Work Tracker user ' . $uid);
        } catch (\OCP\Lock\LockedException $e) {
            throw new \DomainException('Die Zeiterfassung wird gerade bearbeitet. Bitte versuche es erneut.');
        }
        try {
            $this->db->beginTransaction();
            try {
                $operation();
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } finally {
            $this->lockingProvider->releaseLock($key, \OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE);
        }
    }


}
