<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Tests\Unit\Service;

use OCA\WorkTracker\Service\TimeMath;
use PHPUnit\Framework\TestCase;

class TimeMathTest extends TestCase {
    public function testMinuteTimestamp(): void {
        self::assertSame(120, TimeMath::minuteTimestamp(179));
        self::assertSame(180, TimeMath::minuteTimestamp(180));
        self::assertSame(0, TimeMath::minuteTimestamp(59));
    }

    public function testQuarterHourRounding(): void {
        $this->assertSame(0, TimeMath::roundToQuarterHour(449));
        $this->assertSame(900, TimeMath::roundToQuarterHour(450));
        $this->assertSame(900, TimeMath::roundToQuarterHour(899));
        $this->assertSame(900, TimeMath::roundToQuarterHour(900));
        $this->assertSame(1800, TimeMath::roundToQuarterHour(1350));
    }

    public function testOpenIntervalDurationUsesCurrentTime(): void {
        $this->assertSame(600, TimeMath::duration(1000, null, 1600));
        $this->assertSame(0, TimeMath::duration(null, null, 1600));
    }

    public function testIntervalIsSplitAcrossSpringDstTransition(): void {
        $start = (new \DateTimeImmutable('2026-03-29 01:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
        $end = (new \DateTimeImmutable('2026-03-29 03:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
        $parts = TimeMath::splitByLocalDay($start, $end, 'Europe/Berlin');
        $this->assertSame(3600, $parts['2026-03-29']);
    }

    public function testIntervalIsSplitByLocalMidnight(): void {
        $start = (new \DateTimeImmutable('2026-11-09 23:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
        $end = (new \DateTimeImmutable('2026-11-10 01:00:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
        $parts = TimeMath::splitByLocalDay($start, $end, 'Europe/Berlin');
        $this->assertSame(1800, $parts['2026-11-09']);
        $this->assertSame(3600, $parts['2026-11-10']);
    }
}
