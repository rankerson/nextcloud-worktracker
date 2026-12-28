<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Tests\Unit\Service;

use OCA\WorkTracker\Service\EntryService;
use OCA\WorkTracker\Service\ExportService;
use PHPUnit\Framework\TestCase;

class ExportServiceTest extends TestCase {
    public function testExportRejectsPeriodsLongerThanTenYears(): void {
        $entries = $this->createMock(EntryService::class);
        $entries->expects(self::never())->method('list');
        $service = new ExportService($entries);

        $this->expectException(\InvalidArgumentException::class);
        $service->rows('alice', 1, 1 + 3661 * 86400);
    }

    public function testRowsUseUserTimezoneAndMinutePrecision(): void {
        $entries = $this->createMock(EntryService::class);
        $entries->expects(self::once())->method('list')->with('alice', 1, 2)->willReturn([[
            'id' => 1,
            'type' => 'work',
            'start_ts' => (new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')))->getTimestamp(),
            'end_ts' => (new \DateTimeImmutable('2026-01-01 01:00:00', new \DateTimeZone('UTC')))->getTimestamp(),
        ]]);
        $entries->method('timezone')->with('alice')->willReturn('Europe/Berlin');
        $service = new ExportService($entries);

        $rows = $service->rows('alice', 1, 2);
        self::assertSame('2026-01-01', $rows[1][0]);
        self::assertSame('2026-01-01 01:00', $rows[1][3]);
        self::assertSame('2026-01-01 02:00', $rows[1][4]);
    }

    public function testXlsxStoresUntrustedTextAsInlineStrings(): void {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('ZipArchive is not available.');
        }
        $service = new ExportService($this->createMock(EntryService::class));
        $bytes = $service->xlsx([['Projekt'], ['=SUM(A1:A2)']]);
        $path = tempnam(sys_get_temp_dir(), 'worktracker-test-');
        self::assertNotFalse($path);
        try {
            self::assertNotFalse(file_put_contents($path, $bytes));
            $zip = new \ZipArchive();
            self::assertSame(true, $zip->open($path));
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            self::assertIsString($sheet);
            self::assertStringContainsString('t="inlineStr"', $sheet);
            self::assertStringContainsString('=SUM(A1:A2)', $sheet);
            self::assertStringNotContainsString('<f>', $sheet);
        } finally {
            @unlink($path);
        }
    }

    public function testCsvNeutralizesFormulaLikeText(): void {
        $service = new ExportService($this->createMock(EntryService::class));
        $csv = $service->csv([['Projekt'], ['=HYPERLINK("https://example.invalid","click")'], ["\t+1+1"], ['@SUM(A1:A2)'], ['Normaler Projektname']]);
        self::assertStringContainsString("'=HYPERLINK", $csv);
        self::assertStringContainsString("'\t+1+1", $csv);
        self::assertStringContainsString("'@SUM", $csv);
        self::assertStringContainsString('Normaler Projektname', $csv);
    }
}
