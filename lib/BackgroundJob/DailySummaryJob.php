<?php
declare(strict_types=1);

namespace OCA\WorkTracker\BackgroundJob;

use OCA\WorkTracker\Service\SummaryService;
use OCP\BackgroundJob\TimedJob;
use OCP\AppFramework\Utility\ITimeFactory;

class DailySummaryJob extends TimedJob {
    public function __construct(ITimeFactory $time, private SummaryService $summaryService) {
        parent::__construct($time);
        $this->setAllowParallelRuns(false);
        $this->setInterval(900);
    }

    protected function run($argument): void {
        $this->summaryService->rebuildPreviousDayForAllUsers();
    }
}
