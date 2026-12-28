<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Service;


class ExportService {
    public function __construct(private EntryService $entries) {
    }

    public function rows(string $uid, int $from, int $to): array {
        if ($from <= 0 || $to <= $from || $to - $from > 3660 * 86400) {
            throw new \InvalidArgumentException('Der Exportzeitraum muss positiv sein und darf höchstens zehn Jahre umfassen.');
        }
        $rows = [[
            'Datum', 'Typ', 'Projekt', 'Beginn', 'Ende', 'Dauer exakt (Sek.)', 'Dauer gerundet (Sek.)'
        ]];
        $timezone = $this->entries->timezone($uid);
        $tz = new \DateTimeZone($timezone);
        foreach ($this->entries->list($uid, $from, $to) as $entry) {
            $start = (new \DateTimeImmutable('@' . (int)$entry['start_ts']))->setTimezone($tz);
            $endTimestamp = TimeMath::minuteTimestamp((int)($entry['end_ts'] ?? time()));
            $end = (new \DateTimeImmutable('@' . $endTimestamp))->setTimezone($tz);
            $duration = max(0, $endTimestamp - (int)$entry['start_ts']);
            $rounded = TimeMath::roundToQuarterHour($duration);
            $rows[] = [
                $start->format('Y-m-d'),
                $entry['type'] === 'work' ? 'Arbeitszeit' : ($entry['type'] === 'pause' ? 'Pause' : 'Projekt'),
                $entry['project_name'] ?? '',
                $start->format('Y-m-d H:i'),
                $entry['end_ts'] === null ? '' : $end->format('Y-m-d H:i'),
                $duration,
                $rounded,
            ];
        }
        return $rows;
    }

    public function csv(array $rows): string {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) throw new \RuntimeException('CSV-Export konnte nicht vorbereitet werden.');
        try {
            fwrite($stream, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                $safeRow = [];
                foreach ($row as $value) {
                    if (is_string($value) && preg_match('/^[\\x00-\\x20]*[=+@\\-]/u', $value) === 1) $value = "'" . $value;
                    $safeRow[] = $value;
                }
                fputcsv($stream, $safeRow, ';', '"', '');
            }
            rewind($stream);
            $content = stream_get_contents($stream);
            if ($content === false) throw new \RuntimeException('CSV-Export konnte nicht gelesen werden.');
            return $content;
        } finally {
            fclose($stream);
        }
    }

    public function xlsx(array $rows): string {
        if (!class_exists(\ZipArchive::class)) throw new \RuntimeException('Die PHP-Erweiterung zip ist für den XLSX-Export nicht verfügbar.');
        $path = tempnam(sys_get_temp_dir(), 'worktracker-');
        if ($path === false) throw new \RuntimeException('Temporäre XLSX-Datei konnte nicht angelegt werden.');
        $zip = new \ZipArchive();
        try {
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('XLSX-Datei konnte nicht erstellt werden.');
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '</Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Zeiterfassung" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '</Relationships>');
            $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            foreach ($rows as $r => $row) {
                $sheet .= '<row r="' . ($r + 1) . '">';
                foreach ($row as $c => $value) {
                    $ref = $this->columnName($c + 1) . ($r + 1);
                    if (is_int($value) || is_float($value)) $sheet .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
                    else $sheet .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES | ENT_DISALLOWED | ENT_SUBSTITUTE, 'UTF-8') . '</t></is></c>';
                }
                $sheet .= '</row>';
            }
            $sheet .= '</sheetData></worksheet>';
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
            if (!$zip->close()) throw new \RuntimeException('XLSX-Datei konnte nicht abgeschlossen werden.');
            $bytes = file_get_contents($path);
            if ($bytes === false) throw new \RuntimeException('XLSX-Datei konnte nicht gelesen werden.');
            return $bytes;
        } finally {
            if ($zip->status === \ZipArchive::ER_OPEN) $zip->close();
            @unlink($path);
        }
    }

    private function columnName(int $number): string {
        $name = '';
        while ($number > 0) {
            $number--;
            $name = chr(65 + ($number % 26)) . $name;
            $number = intdiv($number, 26);
        }
        return $name;
    }
}
