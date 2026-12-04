<?php

namespace App\Services\Dropbox;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

final class VacationPlannerReader
{
    private const MONTHS = ['januar', 'februar', 'märz', 'april', 'mai', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'dezember'];

    // Meanings must also occur in the workbook's own legend. A letter alone has no stable meaning across editions.
    private const KINDS = [
        'urlaub' => 'vacation', 'resturlaub' => 'remaining_vacation', 'sonderurlaub' => 'special_leave',
        'vaterschaftsurlaub' => 'paternity_leave', 'krank' => 'sick', 'frei' => 'day_off',
        'freiwoche' => 'week_off', 'werkstatt termin' => 'workshop_appointment', 'bahnarzt termin' => 'rail_medical_appointment',
        'arzt termin' => 'medical_appointment', 'termin' => 'appointment', 'kinder wochenende' => 'family_weekend',
        'kündigung' => 'employment_notice', 'elternzeit' => 'parental_leave', 'führerschein abgabe' => 'licence_note',
        'arbeit' => 'work', 'süden' => 'region_south', 'norden' => 'region_north', 'halber tag' => 'half_day',
    ];

    public function read(string $bytes, string $filename): array
    {
        $year = preg_match('/^Urlaubsplaner[_ -]+(20\d{2})\.xlsx$/iuD', $filename, $match) ? (int) $match[1] : null;
        $result = ['rows' => [], 'issues' => [], 'coverage' => [
            'year' => $year, 'publishable' => true, 'calendar_sheets' => 0, 'calendar_days' => 0, 'reported' => 0,
            'ambiguous' => 0, 'unclassified' => 0, 'unidentified_subject' => 0, 'year_mismatch' => 0,
        ]];
        if (! $year) {
            $result['coverage']['publishable'] = false;
            $result['issues'][] = ['reason' => 'vacation_filename_year'];

            return $result;
        }
        $package = new WorkbookPackage($bytes);
        $strings = $package->sharedStrings();
        $sheets = $package->sheets();
        $months = $legend = [];
        foreach ($sheets as $name => $part) {
            $index = array_search(WorkbookReader::normalize($name), self::MONTHS, true);
            if ($index !== false) {
                if (isset($months[$index + 1])) {
                    $result['issues'][] = ['reason' => 'vacation_months_incomplete', 'sheet' => $name];
                    $result['coverage']['publishable'] = false;
                }
                $months[$index + 1] = $name;
            } elseif (WorkbookReader::normalize($name) === 'legende') {
                $this->readLegend($this->cells($package->xml($part), $strings), $legend);
            }
        }
        $result['coverage']['calendar_sheets'] = count($months);
        if (count($months) !== 12 || ! array_filter($legend)) {
            if (count($months) !== 12) {
                $result['issues'][] = ['reason' => 'vacation_months_incomplete', 'count' => 12 - count($months)];
            }
            if (! array_filter($legend)) {
                $result['issues'][] = ['reason' => 'vacation_legend_missing'];
            }
            $result['coverage']['publishable'] = false;
        }
        $properties = $package->xml('xl/workbook.xml')->getElementsByTagNameNS(WorkbookPackage::NS, 'workbookPr')->item(0);
        $epoch = new DateTimeImmutable(in_array($properties?->getAttribute('date1904'), ['1', 'true'], true) ? '1904-01-01' : '1899-12-30');
        foreach ($months as $month => $name) {
            $xml = $package->xml($sheets[$name]);
            $cells = $this->cells($xml, $strings);
            $header = $this->calendarHeader($cells, $month, $year, $epoch);
            if (isset($header['reason'])) {
                $result['issues'][] = ['sheet' => $name, ...$header];
                $result['coverage']['publishable'] = false;
                if ($header['reason'] === 'vacation_year_mismatch') {
                    $result['coverage']['year_mismatch']++;
                }

                continue;
            }
            $result['coverage']['calendar_days'] += count($header['dates']);
            if ($result['coverage']['publishable']) {
                $this->readMarks($name, $cells, $this->owners($xml), $header, $legend, $result);
            }
        }
        if (! $result['coverage']['publishable']) {
            $result['rows'] = [];
        }
        $result['coverage']['reported'] = count($result['rows']);

        return $result;
    }

    /** Keep formulas distinct from literals. Cached formula results are not employee or status declarations. */
    private function cells(DOMDocument $xml, array $strings): array
    {
        $xpath = new DOMXPath($xml);
        $xpath->registerNamespace('x', WorkbookPackage::NS);
        $rows = [];
        foreach ($xpath->query('/x:worksheet/x:sheetData/x:row/x:c') as $cell) {
            if (! preg_match('/^([A-Z]{1,3})([1-9]\d{0,6})$/D', $cell->getAttribute('r'), $address)) {
                continue;
            }
            $value = $cell->getElementsByTagNameNS(WorkbookPackage::NS, 'v')->item(0)?->textContent ?? '';
            $value = match ($cell->getAttribute('t')) {
                's' => ctype_digit($value) ? ($strings[(int) $value] ?? '') : '',
                'inlineStr' => $cell->getElementsByTagNameNS(WorkbookPackage::NS, 'is')->item(0)?->textContent ?? '',
                default => $value,
            };
            $formula = $cell->getElementsByTagNameNS(WorkbookPackage::NS, 'f')->length > 0;
            if ($formula || trim($value) !== '') {
                $rows[(int) $address[2]][$address[1]] = $formula ? null : trim($value);
            }
        }

        return $rows;
    }

    private function readLegend(array $rows, array &$legend): void
    {
        $tabular = WorkbookReader::normalize($rows[1]['B'] ?? '') === 'kürzel' && WorkbookReader::normalize($rows[1]['C'] ?? '') === 'bedeutung';
        foreach ($rows as $columns) {
            if ($tabular) {
                $code = mb_strtoupper($columns['B'] ?? '');
                $meaning = $columns['C'] ?? '';
            } elseif (preg_match('/^([A-ZÄÖÜ]{1,3})\s*=\s*([^=]{1,50})$/uD', $columns['A'] ?? '', $match)) {
                [, $code, $meaning] = $match;
            } else {
                continue;
            }
            if (! preg_match('/^[A-ZÄÖÜ]{1,3}$/uD', $code)) {
                continue;
            }
            $kind = self::KINDS[WorkbookReader::normalize($meaning)] ?? null;
            $definition = $kind ? ['kind' => $kind, 'meaning' => $meaning] : null;
            if (! array_key_exists($code, $legend) || ($legend[$code]['kind'] ?? '') === $kind) {
                $legend[$code] = $definition;
            } else {
                $legend[$code] = null;
            }
        }
    }

    private function calendarHeader(array $rows, int $month, int $year, DateTimeImmutable $epoch): array
    {
        if (! in_array(WorkbookReader::normalize($rows[3]['B'] ?? ''), ['mitarbeiter:in', 'mitarbeiter', 'mitarbeiter/in'], true)
            || ! preg_match('/^urlaub\s+(20\d\d)$/iuD', $rows[3]['D'] ?? '', $m)) {
            return ['reason' => 'vacation_calendar_header', 'cell' => 'B3', 'row' => 3];
        }
        if ((int) $m[1] !== $year) {
            return ['reason' => 'vacation_year_mismatch', 'cell' => 'D3', 'row' => 3];
        }
        $serial = ctype_digit($rows[4]['G'] ?? '');
        $row = $serial ? 4 : 5;
        $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $days = (int) $first->format('t');
        $dates = [];
        for ($day = 1; $day <= $days; $day++) {
            $column = Coordinate::stringFromColumnIndex(6 + $day);
            $value = $rows[$row][$column] ?? '';
            $expected = $first->modify('+'.($day - 1).' days');
            if ($serial && ctype_digit($value) && strlen($value) <= 5) {
                $given = $epoch->modify('+'.(int) $value.' days');
                if ((int) $given->format('Y') !== $year) {
                    return ['reason' => 'vacation_year_mismatch', 'cell' => $column.$row, 'row' => $row];
                }
                $value = $given->format('d.m');
            } elseif ($serial) {
                $value = '';
            }
            if ($value !== $expected->format('d.m')) {
                return ['reason' => 'vacation_calendar_header', 'cell' => $column.$row, 'row' => $row];
            }
            $dates[$column] = $expected->format('Y-m-d');
        }
        foreach (array_diff_key($rows[$row] ?? [], $dates) as $column => $value) {
            if (Coordinate::columnIndexFromString($column) > 6 + $days
                && (preg_match('/^\d{2}\.\d{2}$/D', $value ?? '') || ($serial && ctype_digit($value ?? '') && (int) $value >= 36000))) {
                return ['reason' => 'vacation_calendar_header', 'cell' => $column.$row, 'row' => $row];
            }
        }

        return ['row' => $row, 'dates' => $dates];
    }

    /** Personnel cells in the newer edition span two calendar lines. Never fill down an unmerged blank. */
    private function owners(DOMDocument $xml): array
    {
        $owners = [];
        foreach ($xml->getElementsByTagNameNS(WorkbookPackage::NS, 'mergeCell') as $cell) {
            if (preg_match('/^B([1-9]\d{0,6}):B([1-9]\d{0,6})$/D', $cell->getAttribute('ref'), $m)
                && (int) $m[2] === (int) $m[1] + 1) {
                $owners[(int) $m[2]] = (int) $m[1];
            }
        }

        return $owners;
    }

    private function readMarks(string $sheet, array $rows, array $owners, array $header, array $legend, array &$result): void
    {
        $dates = $header['dates'];
        $marks = $nameRows = [];
        foreach ($rows as $row => $values) {
            if ($row <= $header['row']) {
                continue;
            }
            $owner = $owners[$row] ?? $row;
            $name = $rows[$owner]['B'] ?? '';
            $normalized = WorkbookReader::normalize($name);
            if ($normalized !== '') {
                $nameRows[$normalized][$owner] = true;
            }
            foreach (array_intersect_key($values, $dates) as $column => $value) {
                $code = mb_strtoupper($value ?? '');
                $where = ['sheet' => $sheet, 'row' => $row, 'cell' => $column.$row];
                if ($normalized === '' || ! isset($legend[$code])) {
                    $counter = isset($legend[$code]) ? 'unidentified_subject' : 'unclassified';
                    $result['coverage'][$counter]++;
                    $result['issues'][] = [...$where, 'reason' => $counter === 'unclassified' ? 'vacation_unknown_mark' : 'vacation_unidentified_subject'];
                }
                if ($normalized !== '') {
                    $marks[$normalized][$dates[$column]][] = [...$where, 'code' => isset($legend[$code]) ? $code : null, 'subject' => $name];
                }
            }
        }
        foreach ($marks as $name => $days) {
            foreach ($days as $date => $entries) {
                $entry = $entries[0];
                $code = $entry['code'];
                $addresses = array_column($entries, 'cell');
                if (count($nameRows[$name]) > 1 || count(array_unique(array_column($entries, 'code'), SORT_REGULAR)) > 1) {
                    $result['coverage']['ambiguous']++;
                    $result['issues'][] = ['reason' => 'vacation_conflicting_marks', 'sheet' => $sheet, 'row' => $entry['row'], 'cell' => $entry['cell'], 'cells' => $addresses];

                    continue;
                }
                if ($code !== null) {
                    $result['rows'][] = [...$entry, 'date' => $date, ...$legend[$code], 'cells' => $addresses, 'source_status' => 'reported'];
                }
            }
        }
    }
}
