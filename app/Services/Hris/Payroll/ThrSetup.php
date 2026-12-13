<?php

namespace App\Services\Hris\Payroll;

use App\Http\Controllers\Hris\HrisStop;
use Brick\Math\BigRational;

/**
 * The components and the length-of-service table of a THR Setup, as Blue's allowance group (the user, 05-12-2026).
 * Components, one per line: "T01 = I01+I02+I16+I99" (salary items of the employee), "T02 = 2*I01" (a rule such as 2x basic salary),
 * "B01 = Editable" (a bonus: the amount uploaded in Other Income & Deduction of the month, not prorated).
 * Length of service: "12=1; 60=2" = from 12 months 1x, from 60 months 2x (the highest row reached counts; below every row 1x).
 */
final class ThrSetup
{
    public const EDITABLE = 'Editable';

    /** @return array<int, array{code:string, editable:bool, terms:array<int, array{0:string, 1:string}>}> terms: [item code or '', factor] */
    public static function components(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\r\n;]+/', $text) as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! preg_match('/^([A-Za-z0-9_.-]+)\s*=\s*(.+)$/', $line, $m)) {
                throw self::bad('Line "'.$line.'": write it as ITEM = formula, for example T01 = I01+I02 or B01 = Editable.');
            }
            $code = strtoupper($m[1]);
            $expr = trim($m[2]);
            if (strcasecmp($expr, self::EDITABLE) === 0) {
                $out[] = ['code' => $code, 'editable' => true, 'terms' => []];

                continue;
            }
            $terms = [];
            if (! preg_match_all('/([+-])?\s*([^+-]+)/', $expr, $t, PREG_SET_ORDER)) {
                throw self::bad('Line "'.$line.'": the formula is empty.');
            }
            foreach ($t as [$all, $sign, $term]) {
                $factor = Q::n($sign === '-' ? -1 : 1);
                $item = '';
                foreach (array_map('trim', explode('*', preg_replace('/×|(?<=\d)\s*[xX]\s*(?=[A-Za-z0-9])|\s+[xX]\s+/u', '*', trim($term)))) as $p) {
                    if (is_numeric(str_replace(',', '.', $p))) {
                        $factor = Q::mul($factor, str_replace(',', '.', $p));
                    } elseif (preg_match('/^[A-Za-z][A-Za-z0-9_.-]*$/', $p) && $item === '') {
                        $item = strtoupper($p);
                    } else {
                        throw self::bad('Line "'.$line.'": "'.trim($term).'" is not a salary item or a number (use + - and *, for example 2*I01).');
                    }
                }
                $terms[] = [$item, $factor];
            }
            $out[] = ['code' => $code, 'editable' => false, 'terms' => $terms];
        }

        return $out;
    }

    /** @return array<int, array{0:int, 1:string}> [from months, times], highest first */
    public static function los(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\r\n;]+/', $text) as $row) {
            $row = trim($row);
            if ($row === '') {
                continue;
            }
            if (! preg_match('/^(\d+)\s*(?:=|:|->)\s*(\d+(?:[.,]\d+)?)$/', $row, $m)) {
                throw self::bad('Length of service "'.$row.'": write months=times, for example 12=1; 60=2.');
            }
            $out[] = [(int) $m[1], str_replace(',', '.', $m[2])];
        }
        usort($out, fn ($a, $b) => $b[0] <=> $a[0]);

        return $out;
    }

    public static function times(array $los, int $months): string
    {
        foreach ($los as [$from, $times]) {
            if ($months >= $from) {
                return $times;
            }
        }

        return '1';
    }

    /** The checks when a THR Setup is saved: the lines can be read and every item exists. @param callable(string):bool $exists */
    public static function check(array $data, callable $exists): void
    {
        $text = (string) ($data['komponen'] ?? '');
        $components = self::components($text);
        self::los((string) ($data['los'] ?? ''));
        if (! $components && (string) ($data['kode_komponen_gaji'] ?? '') === '') {
            throw self::bad('Fill the components, for example T01 = I01+I02+I16+I99.');
        }
        $seen = [];
        foreach ($components as $c) {
            if (isset($seen[$c['code']])) {
                throw self::bad('The item '.$c['code'].' is given twice.');
            }
            $seen[$c['code']] = true;
            foreach (array_merge([$c['code']], array_filter(array_column($c['terms'], 0))) as $code) {
                if (! $exists($code)) {
                    throw self::bad('The salary item '.$code.' is not found in Salary Items.');
                }
            }
        }
    }

    /** The item types of THR Item, as Blue: F = Formula, A = Average of the posted months, E = Editable (Other Income & Deduction) */
    public const TYPES = ['F', 'A', 'E'];

    /**
     * A Service Period template, as Blue: rows of start month, end month and ratio ("006/012", or a number such as 1 or 2 for a
     * length-of-service multiplier; the user, 06-12-2026). @return array<int, array{0:int, 1:int, 2:BigRational}>
     */
    public static function periods(string $json): array
    {
        $rows = json_decode($json, true);
        if (! is_array($rows) || ! $rows) {
            throw self::bad('Fill at least one row: start month, end month and ratio.');
        }
        $out = [];
        foreach (array_values($rows) as $i => $r) {
            $from = $r['from'] ?? null;
            $to = $r['to'] ?? null;
            if (! is_numeric($from) || ! is_numeric($to) || (int) $from < 0 || (int) $to < (int) $from) {
                throw self::bad('Row '.($i + 1).': the start and end month are numbers, the end not below the start.');
            }
            $q = self::ratio(trim((string) ($r['ratio'] ?? ''))) ?? throw self::bad('Row '.($i + 1).': write the ratio as 006/012, or a number such as 1 or 2.');
            $out[] = [(int) $from, (int) $to, $q];
        }
        usort($out, fn ($a, $b) => $a[0] <=> $b[0]);
        for ($i = 1; $i < count($out); $i++) {
            if ($out[$i][0] <= $out[$i - 1][1]) {
                throw self::bad('The rows '.$out[$i - 1][0].'-'.$out[$i - 1][1].' and '.$out[$i][0].'-'.$out[$i][1].' overlap.');
            }
        }

        return $out;
    }

    /** The ratio of a number of months, null when no row has it */
    public static function ratioOf(array $periods, int $months): ?BigRational
    {
        foreach ($periods as [$from, $to, $q]) {
            if ($months >= $from && $months <= $to) {
                return $q;
            }
        }

        return null;
    }

    /** @return array<int, array{code:string, type:string, terms:array, formula:string, period:string, start:string, end:string}> */
    public static function items(string $json): array
    {
        $rows = $json === '' ? [] : json_decode($json, true);
        if (! is_array($rows)) {
            throw self::bad('The THR items cannot be read.');
        }
        $out = [];
        foreach (array_values($rows) as $i => $r) {
            $code = strtoupper(trim((string) ($r['code'] ?? '')));
            $type = strtoupper(trim((string) ($r['type'] ?? '')));
            $n = 'Item '.($i + 1).($code !== '' ? ' ('.$code.')' : '');
            if ($code === '') {
                throw self::bad($n.': choose the item.');
            }
            if (! in_array($type, self::TYPES, true)) {
                throw self::bad($n.': the type is F (Formula), A (Average) or E (Editable).');
            }
            $formula = trim((string) ($r['formula'] ?? ''));
            $terms = [];
            if ($type !== 'E') {
                $c = $formula === '' ? null : self::components($code.' = '.$formula)[0];
                if ($c === null || $c['editable']) {
                    throw self::bad($n.': fill the formula, for example I01+I02 or 2*I01.');
                }
                $terms = $c['terms'];
            }
            $start = $end = '';
            if ($type === 'A') {
                $start = (string) ($r['start'] ?? '');
                $end = (string) ($r['end'] ?? '');
                $ym = '/^\d{4}-(0[1-9]|1[0-2])$/';
                if (! preg_match($ym, $start) || ! preg_match($ym, $end) || $end < $start || substr($start, 0, 4) !== substr($end, 0, 4)) {
                    throw self::bad($n.': fill the start and end period of the average (yyyy-mm, in one year, the end not before the start).');
                }
            }
            // a formula per salary template (Blue's Formula List: SILVER = I01+I02+I16+I99); the formula above for the other templates
            $byTpl = [];
            if ($type !== 'E') {
                foreach (preg_split('/[;\n]+/', (string) ($r['tpl'] ?? '')) as $line) {
                    if (trim($line) === '') {
                        continue;
                    }
                    if (! preg_match('/^\s*([A-Za-z0-9_.-]+)\s*=\s*(.+)$/', $line, $m)) {
                        throw self::bad($n.': write a template formula as TEMPLATE = formula, e.g. SILVER = I01+I02.');
                    }
                    $c = self::components($code.' = '.trim($m[2]))[0] ?? null;
                    if ($c === null || $c['editable']) {
                        throw self::bad($n.': the formula of template '.strtoupper($m[1]).' cannot be read.');
                    }
                    $byTpl[strtoupper($m[1])] = $c['terms'];
                }
            }
            $out[] = ['code' => $code, 'type' => $type, 'terms' => $terms, 'formula' => $formula, 'byTpl' => $byTpl, 'period' => strtoupper(trim((string) ($r['period'] ?? ''))), 'start' => $start, 'end' => $end];
        }

        return $out;
    }

    /** The terms of an item for the salary template of the employee: its own formula, else the formula of the item. */
    public static function termsFor(array $item, string $template): array
    {
        return $item['byTpl'][strtoupper($template)] ?? $item['terms'];
    }

    /** The criteria of Member Type Criteria (Blue's "Group Member By") and the employee values they read. */
    public const CRITERIA = ['Company' => 'company', 'Organization' => 'department', 'Job Level' => 'level', 'Job Title' => 'title', 'Location' => 'location',
        'Employment Type' => 'type', 'Religion' => 'religion', 'Business Group' => 'group'];

    /** Applies To of a THR setup: the field of the employee and the master of the codes. */
    public const APPLIES = ['Company' => ['company', '/perusahaan'], 'Work Location' => ['location', '/lokasi'], 'Business Group' => ['group', '/group_bisnis']];

    /** @return list<string> the codes of Applies To, upper case */
    public static function scopeCodes(array $t): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($x) => strtoupper(trim($x)), preg_split('/[,;\s]+/', (string) ($t['scope_codes'] ?? ''))), fn ($x) => $x !== '')));
    }

    /** The employee is one of Applies To (All employees, or nothing chosen = everyone). @param callable(string):string $group business group of a company */
    public static function applies(array $t, array $e, callable $group): bool
    {
        $by = (string) ($t['scope_by'] ?? '');
        if (! isset(self::APPLIES[$by])) {
            return true;
        }
        $value = $by === 'Business Group' ? $group((string) ($e['company'] ?? '')) : (string) ($e[self::APPLIES[$by][0]] ?? '');

        return in_array(strtoupper(trim($value)), self::scopeCodes($t), true);
    }

    /** @return list<string> the chosen criteria, in the order of CRITERIA */
    public static function memberBy(array $t): array
    {
        $on = array_map('trim', explode(',', (string) ($t['member_by'] ?? '')));

        return array_values(array_filter(array_keys(self::CRITERIA), fn ($k) => in_array($k, $on, true)));
    }

    /** @return array<string, true> the ticked combinations of the Member List, as "value;value" upper case */
    public static function members(array $t): array
    {
        $v = $t['members'] ?? [];
        $v = is_array($v) ? $v : (json_decode((string) $v, true) ?: []);

        return array_fill_keys(array_map(fn ($x) => strtoupper(trim((string) $x)), $v), true);
    }

    public static function memberKey(array $t, array $e): string
    {
        return strtoupper(implode(';', array_map(fn ($k) => trim((string) ($e[self::CRITERIA[$k]] ?? '')), self::memberBy($t))));
    }

    /**
     * The checks of a THR Name as Blue (member type set): the items, their salary items, the THR Item Master and the Service Period templates.
     * @param callable(string):bool $exists salary item @param callable(string):bool $thrItem active THR item @param callable(string):bool $period template
     */
    public static function checkName(array $data, callable $exists, callable $thrItem, callable $period): void
    {
        $member = (string) ($data['member'] ?? '');
        if ($member === 'Employee' && trim((string) ($data['karyawan'] ?? '')) === '') {
            throw self::bad('Member Type Employee: choose the employees.');
        }
        if ($member === 'Religion' && trim((string) ($data['agama'] ?? '')) === '') {
            throw self::bad('Member Type Religion: choose the religions.');
        }
        // Member Type Criteria: the Member List is ticked in its own tab after the THR Name is saved (until then nobody gets it)
        if ($member === 'Criteria' && self::members($data) !== [] && self::memberBy($data) === []) {
            throw self::bad('Member Type Criteria: choose the criteria (Group Member By) of the Member List.');
        }
        if ($member === 'Criteria') {
            foreach (array_keys(self::members($data)) as $k) {
                if (count(explode(';', $k)) !== count(self::memberBy($data))) {
                    throw self::bad('Member List: the combination '.$k.' does not have one value for each criterion.');
                }
            }
        }
        foreach (['min_mos' => 'Eligible months', 'min_days' => 'Eligible days', 'term_days' => 'Max. days for a terminated employee'] as $k => $label) {
            if (($data[$k] ?? '') !== '' && $data[$k] !== null && (! is_numeric($data[$k]) || (int) $data[$k] < 0 || (int) $data[$k] != $data[$k])) {
                throw self::bad($label.': a whole number from 0.');
            }
        }
        if (($data['prop_days'] ?? '') !== '' && $data['prop_days'] !== null && (! is_numeric($data['prop_days']) || (int) $data['prop_days'] != $data['prop_days'] || (int) $data['prop_days'] < 1 || (int) $data['prop_days'] > 400)) {
            throw self::bad('Proportional Days: a whole number from 1 to 400, e.g. 365.');
        }
        $seen = [];
        foreach (self::items((string) ($data['items'] ?? '')) as $it) {
            if (isset($seen[$it['code']])) {
                throw self::bad('The item '.$it['code'].' is given twice.');
            }
            $seen[$it['code']] = true;
            if (! $thrItem($it['code'])) {
                throw self::bad('The item '.$it['code'].' is not an active item of THR Item Master.');
            }
            if ($it['period'] !== '' && $it['period'] !== 'NONE' && ! $period($it['period'])) {
                throw self::bad('The service period '.$it['period'].' of the item '.$it['code'].' is not found.');
            }
            foreach (array_filter(array_merge(array_column($it['terms'], 0), ...array_map(fn ($x) => array_column($x, 0), array_values($it['byTpl'])))) as $code) {
                if (! $exists($code)) {
                    throw self::bad('The salary item '.$code.' in the formula of '.$it['code'].' is not found in Salary Items.');
                }
            }
        }
    }

    private static function ratio(string $s): ?BigRational
    {
        $s = str_replace(',', '.', $s);
        if (preg_match('/^(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/', $s, $m)) {
            return Q::zero($m[2]) ? null : Q::div($m[1], $m[2]);
        }

        return is_numeric($s) && (float) $s >= 0 ? Q::n($s) : null;
    }

    private static function bad(string $message): HrisStop
    {
        return new HrisStop(422, 'THR_SETUP', $message);
    }
}
