<?php

namespace App\Services\Hris\Payroll;

use App\Services\Hris\ModuleStore;

/**
 * C&B Diary exceptions that override a mapped record for some months (the user, 11-12-2026): the company, location and
 * level map an employee to a KPP (e.g. GPA Merauke), but for a while the employee works at another place (GPA Site). An
 * Active exception "KPP" with a value and a start/end month makes the payroll and the KPP reports use that value in those
 * months. The same for the NPP of BPJS TK and BPJS Kesehatan, the PPh Template and the BPJS TK Template.
 *
 * The records of an employee are cut at the first day of the start month and the day after the end month, so every reader
 * that picks "the last record that starts on or before a date" (payroll, PPh detail, report lists) gets the exception.
 */
class CnbOverride
{
    /** exception type => [assignment type, field of the record, master of the value] */
    public const TYPES = [
        'KPP' => ['KPP', 'code', '/kpp'],
        'NPP BPJS TK' => ['BPJS_EMPLOYMENT', 'registration_code', '/npp_bpjs_tk'],
        'NPP BPJS Kesehatan' => ['BPJS_HEALTH', 'registration_code', '/npp_bpjs_kes'],
        // an employee who does not use the PPh 21 template of the company (members of PPh 21 Template, the user, 11-12-2026)
        'PPh 21 Template' => ['PPH_TEMPLATE', 'code', '/pph_template'],
        // the name before 11-12-2026: exceptions already saved keep working
        'PPh Template' => ['PPH_TEMPLATE', 'code', '/pph_template'],
        'BPJS TK Template' => ['BPJS_EMPLOYMENT', 'code', '/bpjs_tk'],
        // the template of BPJS Kesehatan, as the BPJS TK Template (the user, 15-12-2026)
        'BPJS Kesehatan Template' => ['BPJS_HEALTH', 'code', '/bpjs_kesehatan'],
    ];

    public static function isOverride(array $r): bool
    {
        return isset(self::TYPES[(string) ($r['type'] ?? '')]);
    }

    /**
     * The override exceptions of employees: employee id => assignment type => list of [field, value, from, to] with
     * from = first day of the start month and to = last day of the end month (null = open).
     *
     * @param  array<int, array<int, array>>|null  $rows  the exception fields per employee, when already loaded
     */
    public static function load(array $ids, ?array $rows = null): array
    {
        if ($rows === null) {
            $rows = [];
            $want = array_flip($ids);
            foreach (app(ModuleStore::class)->all('/cnb_exception', 'Active') as $r) {
                if (isset($want[$r->employee_id])) {
                    $rows[$r->employee_id][] = $r->fields;
                }
            }
        }
        $out = [];
        foreach ($rows as $id => $list) {
            foreach ($list as $r) {
                $t = self::TYPES[(string) ($r['type'] ?? '')] ?? null;
                $value = trim((string) ($r['value'] ?? ''));
                if ($t === null || $value === '' || ($r['from'] ?? '') === '') {
                    continue;
                }
                $to = (string) ($r['to'] ?? '');
                $out[$id][$t[0]][] = ['field' => $t[1], 'value' => $value, 'from' => substr((string) $r['from'], 0, 7).'-01',
                    'to' => $to === '' ? null : date('Y-m-t', strtotime(substr($to, 0, 7).'-01'))];
            }
        }

        return $out;
    }

    /**
     * The records of one employee and one type with the exceptions laid over them. $rows are sorted by start and have the
     * start in $from and the fields named by the exceptions ($map: exception field => key of the row).
     *
     * @param  array<int, array>  $rows
     * @param  array<int, array{field:string, value:string, from:string, to:?string}>  $ex
     * @param  array<string, string>  $map
     * @return array<int, array>
     */
    public static function apply(array $rows, array $ex, string $from, array $map): array
    {
        if (! $ex || ! $rows) {
            return $rows;
        }
        $points = array_column($rows, $from);
        foreach ($ex as $x) {
            $points[] = $x['from'];
            if ($x['to'] !== null) {
                $points[] = date('Y-m-d', strtotime($x['to'].' +1 day'));
            }
        }
        $points = array_values(array_unique(array_map('strval', $points)));
        sort($points);
        $out = [];
        foreach ($points as $d) {
            $base = null;
            foreach ($rows as $r) {
                $base = (string) $r[$from] <= $d ? $r : $base;
            }
            if ($base === null) {
                continue;
            }
            $r = $base;
            $r['_start'] ??= $base[$from];
            $r[$from] = $d;
            $r['_override'] = false;
            foreach ($ex as $x) {
                if ($x['from'] <= $d && ($x['to'] === null || $x['to'] >= $d) && isset($map[$x['field']])) {
                    $r[$map[$x['field']]] = $x['value'];
                    $r['_override'] = true;
                }
            }
            $last = $out ? $out[count($out) - 1] : null;
            if ($last !== null && array_diff_key($last, [$from => 1, '_start' => 1]) == array_diff_key($r, [$from => 1, '_start' => 1])) {
                continue;
            }
            $out[] = $r;
        }
        // _start: the start of the record itself (a membership date stays that of the membership)
        foreach ($out as &$r) {
            unset($r['_override']);
        }
        unset($r);

        return $out ?: $rows;
    }
}
