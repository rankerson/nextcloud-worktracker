<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Tests\Unit\Service;

use OCA\WorkTracker\Service\AccountRetention;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

class AccountRetentionTest extends TestCase {
    public function testDeletionMarksOnlyTheAccountWithoutDeletingRecords(): void {
        $config = $this->createMock(IConfig::class);
        $key = 'deleted_' . substr(hash('sha256', 'fixture_user'), 0, 48);
        $config->expects(self::once())->method('setAppValue')->with('worktracker', $key, '1');
        $config->expects(self::once())->method('getAppValue')->with('worktracker', $key, '0')->willReturn('1');
        $service = new AccountRetention($config);
        $service->markDeleted('fixture_user');
        self::assertTrue($service->isBlocked('fixture_user'));
    }
}
