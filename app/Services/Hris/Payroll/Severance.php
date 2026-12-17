<?php

namespace App\Services\Hris\Payroll;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\SalaryService;
use App\Services\Hris\SalaryVault;
use Brick\Math\BigRational;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Severance per item (findings A4-31..A4-33, the user 17-12-2026; as the Pro-Int Severance Item / Severance Template / Editor).
 * - Severance Item (/severance_item): code, name, type Income / Deduction / Fixed Income / Fixed Deduction. A Fixed item takes its
 *   amount from another module: Annual Leave (+) the leave left, PPh-21 Severance Allowance the tax allowance (only with a gross-up
 *   PPh template), Annual Leave (-) the leave debt, PPh-21 Severance the severance tax, Loan the outstanding loan (employee part).
 *   "Editable value" only for Income / Deduction; "THP" = adds to / reduces the take-home pay.
 * - Severance Template (/severance_template): per salary template the items with a formula (salary items of the template and other
 *   severance items of the template), a service period (a table of Severance Setup) and an optional factor of the termination reason.
 * - Editor: per termination the items computed, the editable items changed by the user (kept in module_records, encrypted).
 */
final class Severance
{
    public const ITEM = '/severance_item';

    public const TEMPLATE = '/severance_template';

    public const EDITOR = '/severance_editor';

    public const PROCESS = '/severance';

    /** the saved values of the editable items per termination (module_records, private part encrypted) */
    public const EDITS = '_severance_edit';

    public const INCOME = 'Income';

    public const DEDUCTION = 'Deduction';

    public const FIXED_INCOME = 'Fixed Income';

    public const FIXED_DEDUCTION = 'Fixed Deduction';

    public const LEAVE_PLUS = 'Annual Leave (+)';

    public const TAX_ALLOWANCE = 'PPh-21 Severance Allowance';

    public const LEAVE_MINUS = 'Annual Leave (-)';

    public const TAX = 'PPh-21 Severance';

    public const LOAN = 'Loan';

    public const FIXED = [self::FIXED_INCOME => [self::LEAVE_PLUS, self::TAX_ALLOWANCE], self::FIXED_DEDUCTION => [self::LEAVE_MINUS, self::TAX, self::LOAN]];

    public const NONE = 'None';

    public const UP = 'Severance Pay (UP)';

    public const UPMK = 'Long Service Pay (UPMK)';

    public const UP_FACTOR = 'Severance Factor';

    public const UPMK_FACTOR = 'UPMK Factor';

    /** Severance Setup before it was saved (as SEV_DEF of the screen) */
    private const SETUP = ['up' => [[0, 1], [1, 2], [2, 3], [3, 4], [4, 5], [5, 6], [6, 7], [7, 8], [8, 9]],
        'upmk' => [[3, 2], [6, 3], [9, 4], [12, 5], [15, 6], [18, 7], [21, 8], [24, 10]], 'uphDiv' => 25];

    private static function bad(string $field, string $text): never
    {
        throw ValidationException::withMessages([$field => [$text]]);
    }

    private static function db()
    {
        return DB::connection('hris');
    }

    /** @return array<string, array<string, mixed>> code => data of the records of a master that are not deleted (Active only when asked) */
    private static function master(string $collection, bool $activeOnly = true, ?string $parent = null): array
    {
        $out = [];
        foreach (self::db()->table('master_records')->where('collection', $collection)->where('status', $activeOnly ? '=' : '<>', $activeOnly ? 'Active' : 'Deleted')
            ->orderBy('record_key')->get(['record_key', 'status', 'data']) as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            $out[(string) $r->record_key] = $d + ['__status' => $r->status];
        }

        return $out;
    }

    /* ======================================== the checks of the two masters ======================================== */

    /** MasterController calls this on Add and Edit of every master; only the two severance masters are checked. */
    public static function check(string $name, array $data, string $key, string $status, array $old = []): void
    {
        if ($name === self::ITEM) {
            self::checkItem(array_merge($old, $data), $key, $status);
        } elseif ($name === self::TEMPLATE) {
            self::checkTemplate(array_merge($old, $data), $key, $status);
        }
    }

    private static function checkItem(array $d, string $key, string $status): void
    {
        $type = (string) ($d['tipe'] ?? '');
        $fixed = (string) ($d['fixed_item'] ?? '');
        if (isset(self::FIXED[$type])) {
            if ($fixed === '') {
                self::bad('fixed_item', 'Choose the Fixed Item Name of a '.$type.' item.');
            }
            if (! in_array($fixed, self::FIXED[$type], true)) {
                self::bad('fixed_item', 'A '.$type.' item is one of: '.implode(', ', self::FIXED[$type]).'.');
            }
            if (($d['editable'] ?? 'No') === 'Yes') {
                self::bad('editable', 'Editable Value can be ticked only for an Income or Deduction item: a Fixed item takes its value from another module.');
            }
            // one active item per fixed value, else it is paid or deducted twice
            if ($status === 'Active') {
                foreach (self::master(self::ITEM) as $code => $x) {
                    if (strcasecmp($code, $key) !== 0 && ($x['fixed_item'] ?? '') === $fixed) {
                        self::bad('fixed_item', $fixed.' is already the item '.$code.'. Make that item inactive first.');
                    }
                }
            }
        } elseif ($fixed !== '') {
            self::bad('fixed_item', 'Only a Fixed Income or Fixed Deduction item has a Fixed Item Name.');
        }
        if (! preg_match('/^[A-Z][A-Z0-9_]{0,29}$/', $key)) {
            self::bad('kode', 'The code starts with a capital letter and has only capital letters, digits and _ (at most 30), so a formula can use it.');
        }
        if (in_array($key, array_map('strtoupper', array_keys(self::master('/komponen_gaji', false))), true)) {
            self::bad('kode', 'This code is a Salary Item code. A formula could not tell them apart: use another code.');
        }
    }

    private static function checkTemplate(array $d, string $key, string $status): void
    {
        $tpl = (string) ($d['kode_template'] ?? '');
        $code = (string) ($d['kode_item'] ?? '');
        $item = self::master(self::ITEM, false)[$code] ?? null;
        if ($item === null) {
            self::bad('kode_item', 'This severance item is not found.');
        }
        $type = (string) ($item['tipe'] ?? '');
        $fixed = (string) ($item['fixed_item'] ?? '');
        $formula = trim((string) ($d['formula'] ?? ''));
        $period = (string) ($d['service_period'] ?? '') ?: self::NONE;
        $useFactor = ($d['pakai_faktor'] ?? 'No') === 'Yes';
        $factor = (string) ($d['faktor'] ?? '');
        if (isset(self::FIXED[$type])) {
            if (in_array($fixed, [self::TAX, self::TAX_ALLOWANCE, self::LOAN], true) && $formula !== '') {
                self::bad('formula', $fixed.' takes its value from '.($fixed === self::LOAN ? 'Loan Administration' : 'the PPh 21 severance tax').': leave the formula empty.');
            }
            if ($period !== self::NONE) {
                self::bad('service_period', 'A Fixed item has no service period: choose None.');
            }
            if ($useFactor) {
                self::bad('pakai_faktor', 'A Fixed item has no factor.');
            }
        } elseif ($formula === '' && ($item['editable'] ?? 'No') !== 'Yes') {
            self::bad('formula', 'Fill the formula, for example I01 or (T11+T12)*0.15. Only an editable item may be without a formula.');
        }
        if ($useFactor && ! in_array($factor, [self::UP_FACTOR, self::UPMK_FACTOR], true)) {
            self::bad('faktor', 'Choose the factor: Severance Factor or UPMK Factor (Severance Setup, factor per termination reason).');
        }
        if (! $useFactor && $factor !== '') {
            self::bad('faktor', 'Tick Factor first, or leave the factor empty.');
        }
        if ($formula === '') {
            return;
        }
        try {
            $ast = self::parse($formula);
        } catch (\InvalidArgumentException $e) {
            self::bad('formula', $e->getMessage());
        }
        $salary = self::templateItems($tpl);
        $rows = self::templateRows($tpl, false);
        $items = self::master(self::ITEM, false);
        foreach (self::codes($ast) as $c) {
            if (strcasecmp($c, $code) === 0) {
                self::bad('formula', 'The formula of '.$code.' cannot use '.$code.' itself.');
            }
            if (in_array($c, $salary, true)) {
                continue;
            }
            if (isset($rows[$c])) {
                if (in_array($items[$c]['fixed_item'] ?? '', [self::TAX, self::TAX_ALLOWANCE], true)) {
                    self::bad('formula', $c.' is the PPh 21 severance tax: it is worked out from the other items, so a formula cannot use it.');
                }

                continue;
            }
            self::bad('formula', '"'.$c.'" is not a salary item of salary template '.$tpl.' nor a severance item of this template. Add that item to the template first.');
        }
        // no item may depend on itself through other items
        $rows[$code] = ['formula' => $formula];
        if (self::order($rows) === null) {
            self::bad('formula', 'This formula makes a circle: the items use each other.');
        }
    }

    /** @return string[] the salary items of a salary template (Salary Template Designer) and the basic salary items */
    private static function templateItems(string $tpl): array
    {
        $d = self::master('/template_gaji', false)[$tpl] ?? [];
        $list = array_values(array_filter(array_map(fn ($x) => strtoupper(trim($x)), explode(',', (string) ($d['tpl_items'] ?? '')))));

        return array_values(array_unique(array_merge($list, array_map('strtoupper', config('hris.basic_items')))));
    }

    /** @return array<string, array> item code => template row of a salary template */
    private static function templateRows(string $tpl, bool $activeOnly = true): array
    {
        $out = [];
        foreach (self::master(self::TEMPLATE, $activeOnly) as $r) {
            if ((string) ($r['kode_template'] ?? '') === $tpl) {
                $out[(string) $r['kode_item']] = $r;
            }
        }

        return $out;
    }

    /* ======================================== the formula ======================================== */

    /**
     * A formula of numbers, codes, + - * / and brackets, e.g. (T11+T12)*0.15. Returns a tree:
     * ['n', '1.5'] | ['c', 'I01'] | ['neg', x] | ['+'|'-'|'*'|'/', a, b].
     */
    public static function parse(string $text): array
    {
        if (mb_strlen($text) > 500) {
            throw new \InvalidArgumentException('The formula has at most 500 characters.');
        }
        preg_match_all('/\s*(\d+(?:[.,]\d+)?|[A-Za-z][A-Za-z0-9_]*|[-+*\/()]|\S)/', $text, $m);
        $tokens = $m[1];
        if ($tokens === []) {
            throw new \InvalidArgumentException('The formula is empty.');
        }
        $i = 0;
        $tree = self::sum($tokens, $i);
        if ($i < count($tokens)) {
            throw new \InvalidArgumentException('"'.$tokens[$i].'" is in the wrong place in the formula.');
        }

        return $tree;
    }

    private static function sum(array $t, int &$i): array
    {
        $x = self::product($t, $i);
        while (in_array($t[$i] ?? null, ['+', '-'], true)) {
            $op = $t[$i++];
            $x = [$op, $x, self::product($t, $i)];
        }

        return $x;
    }

    private static function product(array $t, int &$i): array
    {
        $x = self::atom($t, $i);
        while (in_array($t[$i] ?? null, ['*', '/'], true)) {
            $op = $t[$i++];
            $x = [$op, $x, self::atom($t, $i)];
        }

        return $x;
    }

    private static function atom(array $t, int &$i): array
    {
        $x = $t[$i++] ?? null;
        if ($x === null) {
            throw new \InvalidArgumentException('The formula ends too early.');
        }
        if ($x === '(') {
            $in = self::sum($t, $i);
            if (($t[$i++] ?? null) !== ')') {
                throw new \InvalidArgumentException('A bracket "(" is not closed.');
            }

            return $in;
        }
        if ($x === '-') {
            return ['neg', self::atom($t, $i)];
        }
        if (preg_match('/^\d/', $x)) {
            return ['n', str_replace(',', '.', $x)];
        }
        if (preg_match('/^[A-Za-z]/', $x)) {
            return ['c', strtoupper($x)];
        }
        throw new \InvalidArgumentException('"'.$x.'" cannot be used in a formula: use numbers, item codes, + - * / and brackets.');
    }

    /** @return string[] the codes a formula uses */
    public static function codes(array $tree): array
    {
        return match ($tree[0]) {
            'n' => [],
            'c' => [$tree[1]],
            'neg' => self::codes($tree[1]),
            default => array_values(array_unique(array_merge(self::codes($tree[1]), self::codes($tree[2])))),
        };
    }

    /** @param array<string, mixed> $values code => amount; a code without a value counts 0 (an item the employee does not have) */
    public static function value(array $tree, array $values): BigRational
    {
        return match ($tree[0]) {
            'n' => Q::n($tree[1]),
            'c' => Q::n($values[$tree[1]] ?? 0),
            'neg' => Q::sub(0, self::value($tree[1], $values)),
            '+' => Q::add(self::value($tree[1], $values), self::value($tree[2], $values)),
            '-' => Q::sub(self::value($tree[1], $values), self::value($tree[2], $values)),
            '*' => Q::mul(self::value($tree[1], $values), self::value($tree[2], $values)),
            '/' => Q::zero($d = self::value($tree[2], $values)) ? Q::n(0) : Q::div(self::value($tree[1], $values), $d),
        };
    }

    /**
     * The order to work out the rows: an item after the items its formula uses; the PPh 21 items last. null = a circle.
     *
     * @param  array<string, array>  $rows  item code => template row
     * @return string[]|null
     */
    private static function order(array $rows): ?array
    {
        $uses = [];
        foreach ($rows as $code => $r) {
            $f = trim((string) ($r['formula'] ?? ''));
            try {
                $uses[$code] = $f === '' ? [] : array_values(array_filter(self::codes(self::parse($f)), fn ($c) => isset($rows[$c]) && $c !== $code));
            } catch (\InvalidArgumentException) {
                $uses[$code] = [];
            }
        }
        $out = [];
        $state = [];
        $visit = function (string $c) use (&$visit, &$out, &$state, $uses): bool {
            if (($state[$c] ?? 0) === 2) {
                return true;
            }
            if (($state[$c] ?? 0) === 1) {
                return false;
            }
            $state[$c] = 1;
            foreach ($uses[$c] as $u) {
                if (! $visit($u)) {
                    return false;
                }
            }
            $state[$c] = 2;
            $out[] = $c;

            return true;
        };
        $codes = array_keys($rows);
        sort($codes);
        foreach ($codes as $c) {
            if (! $visit((string) $c)) {
                return null;
            }
        }

        return $out;
    }

    /* ======================================== the editor ======================================== */

    /** @return object the termination with its employee: an approved or posted termination with Calculate Severance = Yes */
    public static function termination(int $id): object
    {
        $t = self::db()->table('transactions as t')->join('employees as e', 'e.id', '=', 't.employee_id')->where('t.id', $id)->where('t.type', '/employee_termination')
            ->whereIn('t.status', ['Approved', 'Posted'])->first(['t.id', 't.number', 't.status', 't.employee_id', 't.effective_date', 't.reason_code', 't.data', 'e.employee_no', 'e.full_name',
                'e.join_date', 'e.job_title_code', 'e.department_code', 'e.company_code']);
        if ($t === null || (json_decode((string) $t->data, true)['hitung_pesangon'] ?? '') !== 'Yes') {
            throw new HrisStop(404, 'NOT_FOUND', 'This termination is not found, not approved, or does not calculate severance.');
        }

        return $t;
    }

    /** the saved values of the editable items of a termination: [version, values] */
    public static function edits(int $termination): array
    {
        $store = app(ModuleStore::class);
        $r = $store->query(self::EDITS)->where('record_key', (string) $termination)->first();

        return $r ? [(int) $r->version, (array) ($store->fields($r)['values'] ?? [])] : [0, []];
    }

    /** the terminations already processed in Severance Pay Process (its result list) */
    public static function processed(): array
    {
        $list = app(ModuleStore::class)->setting('sev', []);

        return array_map('strval', array_column(is_array($list) ? $list : [], 'id'));
    }

    /**
     * The severance of a termination per item (the editor). $values: the amounts of the editable items (code => amount); null =
     * the saved values.
     *
     * @return array{template:?string, rows:array, totals:array, error:?string, years:string, leave_days:string}
     */
    public static function compute(object $t, ?array $values = null): array
    {
        $date = (string) $t->effective_date;
        $emp = (int) $t->employee_id;
        $values ??= self::edits((int) $t->id)[1];
        $tpl = TerminatedPay::templates([$emp => $date])[$emp]['code'] ?? null;
        $out = ['template' => $tpl, 'rows' => [], 'totals' => [], 'error' => null, 'years' => '0', 'leave_days' => '0'];
        $rows = $tpl === null ? [] : self::templateRows($tpl);
        $items = self::master(self::ITEM, false);
        if ($tpl === null) {
            $out['error'] = 'The employee has no salary template on the effective date.';
        } elseif ($rows === []) {
            $out['error'] = 'Severance Template has no item for salary template '.$tpl.'.';
        }
        $order = self::order($rows) ?? [];
        if ($rows !== [] && $order === []) {
            $out['error'] = 'The formulas of Severance Template '.$tpl.' use each other in a circle.';
        }
        // the PPh 21 items last: they are worked out from the others
        $tax = array_values(array_filter($order, fn ($c) => in_array($items[$c]['fixed_item'] ?? '', [self::TAX, self::TAX_ALLOWANCE], true)));
        $order = array_merge(array_values(array_diff($order, $tax)), $tax);

        // the data of the other modules
        $salary = app(SalaryService::class)->at($emp, $date);
        $base = array_change_key_case($salary['items'], CASE_UPPER);
        foreach (config('hris.basic_items') as $b) {
            $base[strtoupper($b)] = $salary['basic'] ?? 0;
        }
        $months = 0;
        if ($t->join_date) {
            $j = new \DateTimeImmutable((string) $t->join_date);
            $e = new \DateTimeImmutable($date);
            $months = max(0, ((int) $e->format('Y') - (int) $j->format('Y')) * 12 + (int) $e->format('n') - (int) $j->format('n') - ((int) $e->format('j') < (int) $j->format('j') ? 1 : 0));
        }
        $years = Q::div($months, 12);
        $setup = app(ModuleStore::class)->setting('sevTab', []);
        $setup = is_array($setup) ? $setup + self::SETUP : self::SETUP;
        $reason = self::master('/__terminasi', false)[(string) $t->reason_code] ?? [];
        $factors = [self::UP_FACTOR => Q::n(is_numeric($reason['faktor'] ?? null) ? $reason['faktor'] : 0),
            self::UPMK_FACTOR => Q::n(is_numeric($reason['faktor_upmk'] ?? null) ? $reason['faktor_upmk'] : (($reason['upmk'] ?? '') === 'Yes' ? 1 : 0))];
        $leave = self::leaveDays($emp, (int) substr($date, 0, 4));
        $out['years'] = Q::text(Q::round($years, 2));
        $out['leave_days'] = Q::text($leave);

        $paid = [];
        $result = [];
        foreach ($order as $code) {
            $r = $rows[$code];
            $it = $items[$code] ?? [];
            $type = (string) ($it['tipe'] ?? '');
            $fixed = (string) ($it['fixed_item'] ?? '');
            $editable = ($it['editable'] ?? 'No') === 'Yes' && in_array($type, [self::INCOME, self::DEDUCTION], true);
            $formula = trim((string) ($r['formula'] ?? ''));
            $tree = null;
            if ($formula !== '') {
                try {
                    $tree = self::parse($formula);
                } catch (\InvalidArgumentException $e) {
                    $out['error'] ??= $code.': '.$e->getMessage();
                }
            }
            $calc = $tree ? self::value($tree, $base + $paid) : Q::n(0);
            $note = '';
            if ($fixed === self::LEAVE_PLUS || $fixed === self::LEAVE_MINUS) {
                $days = $fixed === self::LEAVE_PLUS ? Q::max(0, $leave) : Q::max(0, Q::sub(0, $leave));
                $wage = $tree ? $calc : Q::n($salary['basic'] ?? 0);
                $div = is_numeric($setup['uphDiv'] ?? null) && (float) $setup['uphDiv'] > 0 ? $setup['uphDiv'] : 25;
                $calc = Q::mul($days, Q::div($wage, $div));
                $note = Q::text($days).' day(s) × wage / '.$div;
            } elseif ($fixed === self::LOAN) {
                $calc = self::loanLeft($emp, substr($date, 0, 7));
            } elseif ($fixed === '') {
                $period = (string) ($r['service_period'] ?? self::NONE);
                $m = match ($period) {
                    self::UP => self::tier($setup['up'] ?? [], $years), self::UPMK => self::tier($setup['upmk'] ?? [], $years), default => null,
                };
                if ($m !== null) {
                    $calc = Q::mul($calc, $m);
                    $note = Q::text($m).' month(s) ('.($period === self::UP ? 'UP' : 'UPMK').')';
                }
                if (($r['pakai_faktor'] ?? 'No') === 'Yes') {
                    $f = $factors[(string) ($r['faktor'] ?? '')] ?? Q::n(0);
                    $calc = Q::mul($calc, $f);
                    $note = trim($note.' × '.Q::text($f).' ('.(string) $r['faktor'].')');
                }
            }
            if (in_array($fixed, [self::TAX, self::TAX_ALLOWANCE], true)) {
                $result[$code] = ['code' => $code, 'fixed' => $fixed];

                continue;
            }
            $original = Q::max(0, Q::round($calc));
            $amount = $editable && array_key_exists($code, $values) && is_numeric($values[$code]) ? Q::round($values[$code]) : $original;
            $paid[$code] = $amount;
            $result[$code] = ['code' => $code, 'original' => $original, 'paid' => $amount, 'note' => $note];
        }

        // the severance tax: on the taxed income items, with the tax allowance when the PPh template is gross-up
        $taxable = Q::n(0);
        foreach ($paid as $code => $amount) {
            $type = (string) ($items[$code]['tipe'] ?? '');
            if (in_array($type, [self::INCOME, self::FIXED_INCOME], true) && ($rows[$code]['kena_pajak'] ?? '') !== 'No') {
                $taxable = Q::add($taxable, $amount);
            }
        }
        $taxer = new Tax([], [], [], [], array_values(self::master('/pph_pesangon')), []);
        $allowanceCode = null;
        $taxCode = null;
        foreach ($result as $code => $x) {
            if (($x['fixed'] ?? '') === self::TAX_ALLOWANCE) {
                $allowanceCode = $code;
            } elseif (($x['fixed'] ?? '') === self::TAX) {
                $taxCode = $code;
            }
        }
        $allowance = Q::n(0);
        if ($allowanceCode !== null && self::grossUp($emp, $date)) {
            for ($k = 0; $k < 60; $k++) {
                $next = $taxer->severance(Q::add($taxable, $allowance))['tax'];
                if (Q::cmp($next, $allowance) === 0) {
                    break;
                }
                $allowance = $next;
            }
        }
        $taxAmount = $taxer->severance(Q::add($taxable, $allowance))['tax'];
        if ($allowanceCode !== null) {
            $result[$allowanceCode] = ['code' => $allowanceCode, 'original' => $allowance, 'paid' => $allowance, 'note' => Q::pos($allowance) ? 'gross-up' : 'not a gross-up PPh template'];
        }
        if ($taxCode !== null) {
            $result[$taxCode] = ['code' => $taxCode, 'original' => $taxAmount, 'paid' => $taxAmount, 'note' => 'on '.Q::text(Q::add($taxable, $allowance))];
        }

        // the rows in the order of the codes, with the totals
        ksort($result);
        $tot = ['income_thp' => Q::n(0), 'income_non_thp' => Q::n(0), 'deduction_thp' => Q::n(0), 'deduction_non_thp' => Q::n(0), 'up' => Q::n(0), 'upmk' => Q::n(0), 'leave' => Q::n(0)];
        foreach ($result as $code => $x) {
            $it = $items[$code] ?? [];
            $type = (string) ($it['tipe'] ?? '');
            $income = in_array($type, [self::INCOME, self::FIXED_INCOME], true);
            $thp = ($it['thp'] ?? 'No') === 'Yes';
            $k = ($income ? 'income' : 'deduction').($thp ? '_thp' : '_non_thp');
            $tot[$k] = Q::add($tot[$k], $x['paid']);
            $period = (string) ($rows[$code]['service_period'] ?? self::NONE);
            if ($type === self::INCOME && $period === self::UP) {
                $tot['up'] = Q::add($tot['up'], $x['paid']);
            } elseif ($type === self::INCOME && $period === self::UPMK) {
                $tot['upmk'] = Q::add($tot['upmk'], $x['paid']);
            } elseif (($it['fixed_item'] ?? '') === self::LEAVE_PLUS) {
                $tot['leave'] = Q::add($tot['leave'], $x['paid']);
            }
            $out['rows'][] = ['code' => $code, 'name' => (string) ($it['nama'] ?? $code), 'type' => $type, 'side' => $income ? 'Income' : 'Deduction', 'fixed_item' => (string) ($it['fixed_item'] ?? ''),
                'thp' => $thp, 'editable' => ($it['editable'] ?? 'No') === 'Yes' && in_array($type, [self::INCOME, self::DEDUCTION], true),
                'formula' => (string) ($rows[$code]['formula'] ?? ''), 'service_period' => $period, 'note' => $x['note'] ?? '',
                'original' => Q::text($x['original']), 'paid' => Q::text($x['paid'])];
        }
        $out['totals'] = array_map(fn ($v) => Q::text($v), $tot) + [
            'income' => Q::text(Q::add($tot['income_thp'], $tot['income_non_thp'])),
            'deduction' => Q::text(Q::add($tot['deduction_thp'], $tot['deduction_non_thp'])),
            'tax' => Q::text($taxCode !== null ? $taxAmount : 0),
            'thp' => Q::text(Q::sub($tot['income_thp'], $tot['deduction_thp'])),
        ];

        return $out;
    }

    /** months of wage of a table of Severance Setup [[from years, months], ...]: the highest row reached */
    private static function tier(array $table, BigRational $years): BigRational
    {
        $m = Q::n(0);
        usort($table, fn ($a, $b) => Q::cmp($a[0] ?? 0, $b[0] ?? 0));
        foreach ($table as $row) {
            if (is_array($row) && is_numeric($row[0] ?? null) && is_numeric($row[1] ?? null) && Q::cmp($years, $row[0]) >= 0) {
                $m = Q::n($row[1]);
            }
        }

        return $m;
    }

    /** the annual leave balance of the year (negative = leave debt) */
    private static function leaveDays(int $emp, int $year): BigRational
    {
        $sum = self::db()->table('leave_entries')->where('employee_id', $emp)->where('leave_type_code', 'Annual Leave')->where('entitlement_year', $year)->sum('days');

        return Q::n((string) ($sum ?: 0));
    }

    /** the loans left after the installment of the resign month, the part of the employee (Loan Type "Porsi Karyawan") */
    private static function loanLeft(int $emp, string $period): BigRational
    {
        $vault = app(SalaryVault::class);
        $types = self::master('/tipe_pinjaman', false);
        $loans = self::db()->table('employee_loans as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->where('l.employee_id', $emp)->where('t.status', 'Posted')
            ->get(['l.id', 'l.loan_type_code', 'l.first_installment_period', 'l.tenor', 'l.installment_amount_encrypted', 'l.principal_amount_encrypted', 'l.eliminated_at',
                DB::raw("JSON_EXTRACT(t.data, '$.employee_share') as employee_share")]);
        $pays = LoanSchedule::pays(array_fill_keys($loans->pluck('id')->all(), $emp), $vault);
        $left = Q::n(0);
        foreach ($loans as $l) {
            if ($l->eliminated_at !== null && substr((string) $l->eliminated_at, 0, 7) <= $period) {
                continue;
            }
            $open = fn (string $c) => Q::n($vault->open(SalaryVault::purpose('employee_loans.'.$c, $emp), $l->{$c.'_encrypted'}) ?? 0);
            $at = LoanSchedule::at(['from' => $l->first_installment_period, 'tenor' => (int) $l->tenor, 'amount' => $open('installment_amount'), 'principal' => $open('principal_amount'),
                'pays' => $pays[$l->id] ?? []], $period);
            $x = $at['left'];
            $m = $types[(string) $l->loan_type_code] ?? [];
            $co = is_numeric($m['subsidi_perusahaan'] ?? null) ? $m['subsidi_perusahaan'] : 0;
            $own = is_numeric($m['porsi_karyawan'] ?? null) ? $m['porsi_karyawan'] : 0;
            // a loan saved with employee_share is already the part of the employee (as PayrollData)
            if ($l->employee_share === null && Q::pos($co) && Q::pos(Q::add($co, $own))) {
                $x = Q::div(Q::mul($x, $own), Q::add($co, $own));
            }
            $left = Q::add($left, $x);
        }

        return Q::round($left);
    }

    /** the PPh Template of the employee on the date is a gross-up template */
    private static function grossUp(int $emp, string $date): bool
    {
        $code = null;
        foreach (self::db()->table('employee_assignments')->where('employee_id', $emp)->where('type', 'PPH_TEMPLATE')->where('is_active', true)
            ->orderBy('effective_from')->orderBy('id')->get(['code', 'effective_from']) as $a) {
            if ($code === null || $a->effective_from === null || (string) $a->effective_from <= $date) {
                $code = (string) $a->code;
            }
        }
        $v = $code === null ? '' : (string) ((self::master('/pph_template', false)[$code] ?? [])['metode'] ?? $code);

        return stripos($v, 'gross up') !== false || stripos($v, 'gross-up') !== false;
    }
}
