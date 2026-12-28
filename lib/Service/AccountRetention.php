<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Service;

use OCP\IConfig;

/**
 * Preserve records when a Nextcloud account is deleted, but deny reuse of its UID.
 * No time records, projects or shares are deleted or rewritten by this service.
 */
class AccountRetention {
    public function __construct(private IConfig $config) {
    }

    private function key(string $uid): string {
        return 'deleted_' . substr(hash('sha256', $uid), 0, 48);
    }

    public function markDeleted(string $uid): void {
        $this->config->setAppValue('worktracker', $this->key($uid), '1');
    }

    public function isBlocked(string $uid): bool {
        return $this->config->getAppValue('worktracker', $this->key($uid), '0') === '1';
    }
}
