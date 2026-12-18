<?php

namespace App\Services\Hris\TimeManagement;

use App\Http\Controllers\Hris\HrisStop;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * The "First In And Last Out" report of the attendance machine (ZKBio, .xls or .xlsx), uploaded as it is (the user, 18-12-2026).
 * One row per person per day: Personnel ID, First in Time and Last Out Time (each with its reader). Both times are a tap; the
 * columns are found by their header, so their order does not matter.
 */
class MachineAttendanceFile
{
    private const ID = 'personnel id';

    private const IN = 'first in time';

    private const OUT = 'last out time';

    /** @return list<array{row:int, employee_no:string, tapped_at:string, reader:?string}> */
    public function taps(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $rows = $reader->load($path)->getSheet(0)->toArray(null, false, false, false);
        } catch (Throwable) {
            throw new HrisStop(422, 'FILE', 'This file cannot be read as an Excel workbook.');
        }
        [$head, $col] = $this->header($rows);
        $out = [];
        foreach (array_slice($rows, $head + 1, null, true) as $i => $r) {
            $no = trim((string) ($r[$col[self::ID]] ?? ''));
            if ($no === '') {
                continue;
            }
            foreach ([[self::IN, 'first in-reader name'], [self::OUT, 'last out-reader name']] as [$time, $where]) {
                $at = $this->time($r[$col[$time]] ?? null);
                if ($at !== null) {
                    $name = isset($col[$where]) ? trim((string) ($r[$col[$where]] ?? '')) : '';
                    $out[] = ['row' => $i + 1, 'employee_no' => $no, 'tapped_at' => $at, 'reader' => $name === '' ? null : mb_substr($name, 0, 50)];
                }
            }
        }

        return $out;
    }

    /** The header row is one of the first 20 rows (a title row comes first). */
    private function header(array $rows): array
    {
        foreach (array_slice($rows, 0, 20, true) as $i => $r) {
            $col = [];
            foreach ($r as $j => $v) {
                $col[mb_strtolower(trim((string) $v))] ??= $j;
            }
            if (isset($col[self::ID], $col[self::IN], $col[self::OUT])) {
                return [$i, $col];
            }
        }
        throw new HrisStop(422, 'FILE', 'This is not the First In And Last Out report of the attendance machine: the columns Personnel ID, First in Time and Last Out Time are not found.');
    }

    /** "2026-12-15 11:17:46" as the machine writes it, a day-first date, or an Excel date number. */
    private function time(mixed $v): ?string
    {
        if (is_int($v) || is_float($v)) {
            return $v > 0 ? ExcelDate::excelToDateTimeObject($v)->format('Y-m-d H:i:s') : null;
        }
        $v = trim((string) $v);
        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)[ T](\d\d?):(\d\d)(?::(\d\d))?$/', $v, $m)) {
            [, $y, $mo, $d, $h, $mi] = $m;
        } elseif (preg_match('#^(\d\d?)[-/](\d\d?)[-/](\d{4}) (\d\d?):(\d\d)(?::(\d\d))?$#', $v, $m)) {
            [, $d, $mo, $y, $h, $mi] = $m;
        } else {
            return null;
        }
        $s = $m[6] ?? '00';

        return checkdate((int) $mo, (int) $d, (int) $y) && $h < 24 && $mi < 60 && ($s === '' || $s < 60)
            ? sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s === '' ? 0 : $s) : null;
    }
}
