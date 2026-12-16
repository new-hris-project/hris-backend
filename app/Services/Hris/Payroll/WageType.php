<?php

namespace App\Services\Hris\Payroll;

use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;

/**
 * Wage Type (setup master /wage_type, the user 16-12-2026): the types of pay are defined in setup, never by fixed names
 * (another company may name them differently). Our case: Upah, Non Upah, Insentif Kinerja (IK) are paid in the Monthly Salary
 * (tax category Regular); THR and Bonus in the THR & Bonus module (tax category Irregular). Every salary item belongs to one type
 * (/komponen_gaji.type = the code of the type) and every type of a process is paid on its own.
 *
 * The main type of a process is the active type with the lowest payment order (Upah): it closes the month (status Transferred /
 * Paid of the run) and takes every deduction; the other types are paid after it. An item without a type belongs to the main type.
 */
class WageType
{
    public const MONTHLY = 'Monthly Salary';

    public const THR_BONUS = 'THR & Bonus';

    /** The processes HRIS has, with the run type of each (Monthly Salary = Salary run, THR & Bonus = THR run). */
    public const PROCESSES = [self::MONTHLY => 'Salary', self::THR_BONUS => 'THR'];

    /** The tax category of each process: the engine taxes a Salary run as regular income and a THR run as irregular income. */
    public const TAX = [self::MONTHLY => 'Regular', self::THR_BONUS => 'Irregular'];

    /** The types of a database without the master (the seed of the migration), so an empty database works as before. */
    public const SEED = [
        ['kode' => 'UPAH', 'nama' => 'Upah', 'proses' => self::MONTHLY, 'tax_category' => 'Regular', 'urutan' => 1, 'pay_day' => 25, 'pay_month' => 'Same month'],
        ['kode' => 'NU', 'nama' => 'Non Upah', 'proses' => self::MONTHLY, 'tax_category' => 'Regular', 'urutan' => 2, 'pay_day' => 1, 'pay_month' => 'Next month'],
        ['kode' => 'IK', 'nama' => 'Insentif Kinerja', 'proses' => self::MONTHLY, 'tax_category' => 'Regular', 'urutan' => 3, 'pay_day' => 1, 'pay_month' => 'Next month'],
        ['kode' => 'THR', 'nama' => 'THR', 'proses' => self::THR_BONUS, 'tax_category' => 'Irregular', 'urutan' => 1],
        ['kode' => 'BONUS', 'nama' => 'Bonus', 'proses' => self::THR_BONUS, 'tax_category' => 'Irregular', 'urutan' => 2],
    ];

    /** @var array<string, array{code:string,name:string,process:string,run:string,tax_category:string,order:int,active:bool,pay_day:?int,pay_month:string}>|null */
    private ?array $types = null;

    /** @var array<string, string>|null item code => type value as stored */
    private ?array $items = null;

    private static ?self $me = null;

    private static ?int $app = null;

    /** One reading per application (a test builds a new one); forget() after a change of the masters. */
    private static function me(): self
    {
        if (self::$me === null || self::$app !== spl_object_id(app())) {
            [self::$me, self::$app] = [new self, spl_object_id(app())];
        }

        return self::$me;
    }

    /** Read again after a change of the Wage Type or Salary Item master. */
    public static function forget(): void
    {
        $me = self::me();
        $me->types = $me->items = null;
    }

    /** Every type, active or not, ordered by process, payment order and code. */
    public static function all(): array
    {
        $me = self::me();
        if ($me->types === null) {
            $rows = [];
            foreach (DB::connection('hris')->table('master_records')->where('collection', '/wage_type')->where('status', '!=', 'Deleted')->get(['record_key', 'status', 'data']) as $m) {
                $rows[] = (json_decode((string) $m->data, true) ?: []) + ['kode' => $m->record_key, '__active' => $m->status === 'Active'];
            }
            if ($rows === []) {
                $rows = array_map(fn ($x) => $x + ['__active' => true], self::SEED);
            }
            $out = [];
            foreach ($rows as $d) {
                $code = strtoupper(trim((string) ($d['kode'] ?? '')));
                $process = (string) ($d['proses'] ?? self::MONTHLY);
                if ($code === '') {
                    continue;
                }
                $out[$code] = ['code' => $code, 'name' => (string) ($d['nama'] ?? $code), 'process' => $process, 'run' => self::PROCESSES[$process] ?? 'Salary',
                    'tax_category' => (string) (($d['tax_category'] ?? '') ?: (self::TAX[$process] ?? 'Regular')), 'order' => (int) ($d['urutan'] ?? 0), 'active' => (bool) $d['__active'],
                    // the default payment day of the type (the user, 16-12-2026): day of the month, in the month of the payroll or the next one
                    'pay_day' => is_numeric($d['pay_day'] ?? null) ? (int) $d['pay_day'] : null, 'pay_month' => (string) (($d['pay_month'] ?? '') ?: 'Same month')];
            }
            uasort($out, fn ($a, $b) => [$a['run'], $a['order'], $a['code']] <=> [$b['run'], $b['order'], $b['code']]);
            $me->types = $out;
        }

        return $me->types;
    }

    /** The active types of a run type (Salary or THR), in payment order. */
    public static function types(string $run = 'Salary'): array
    {
        return array_values(array_filter(self::all(), fn ($t) => $t['active'] && $t['run'] === $run));
    }

    /** The code of the main type of a run type: the active type with the lowest payment order (Upah). */
    public static function main(string $run = 'Salary'): ?string
    {
        return self::types($run)[0]['code'] ?? null;
    }

    /**
     * The code of a type from a stored value: the code itself, or the name of a type (the words stored before the master:
     * "Upah", "Non Upah"; old payment rows and old screens send them). Null when the value names no type.
     */
    public static function code(?string $value): ?string
    {
        $v = strtoupper(trim((string) $value));
        if ($v === '') {
            return null;
        }
        $all = self::all();
        if (isset($all[$v])) {
            return $v;
        }
        foreach ($all as $t) {
            if (strtoupper($t['name']) === $v) {
                return $t['code'];
            }
        }

        return null;
    }

    /** The name of a type (the code when it is not in the master). */
    public static function name(?string $code): string
    {
        $c = self::code($code);

        return $c === null ? (string) $code : self::all()[$c]['name'];
    }

    /** The wage type code of a salary item, from the Salary Item master; null for an unknown item or an item without a type. */
    public static function of(string $itemCode): ?string
    {
        $me = self::me();
        if ($me->items === null) {
            $vault = app(SalaryVault::class);
            $me->items = [];
            foreach (DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->where('status', '!=', 'Deleted')->get(['collection', 'record_key', 'data']) as $m) {
                $d = $vault->openJson(json_decode((string) $m->data, true) ?: [], SalaryVault::purpose('master_records.data', $m->collection.'|'.$m->record_key));
                $me->items[strtoupper((string) $m->record_key)] = (string) ($d['type'] ?? '');
            }
        }

        return self::code($me->items[strtoupper($itemCode)] ?? null);
    }

    /**
     * Is a type value (as stored on an item) the main type of its process? An empty or unknown value counts as the main type,
     * as an item that was not "Non Upah" counted as Upah before. Replaces every check "type = Non Upah" with the same result.
     */
    public static function isMainValue(?string $value, string $run = 'Salary'): bool
    {
        $c = self::code($value);

        return $c === null || $c === self::main($run) || (self::all()[$c]['run'] ?? $run) !== $run;
    }

    /**
     * Is this wage type (code or name) the main type of its process (Upah for the Monthly Salary)? For a code that is no wage type
     * it is read as a salary item code: is the type of that item the main type (an item without a type counts as Upah)?
     */
    public static function isMain(string $code): bool
    {
        $c = self::code($code);
        if ($c === null) {
            return self::itemIsMain($code);
        }

        return $c === self::main(self::all()[$c]['run']);
    }

    /** Is a salary item of the main type of the Monthly Salary (Upah)? False for Non Upah, IK. */
    public static function itemIsMain(string $itemCode, string $run = 'Salary'): bool
    {
        return self::isMainValue(self::of($itemCode), $run);
    }

    /**
     * The active types of a process ("Monthly Salary" / "THR & Bonus", or the run type Salary / THR), in payment order:
     * rows code, name, process, tax_category, order, active, pay_day, pay_month.
     */
    public static function forProcess(string $process): array
    {
        return self::types(self::PROCESSES[$process] ?? $process);
    }

    /**
     * The process(es) a salary item may be paid in: an item calculated by THR (system THR) in THR & Bonus; an item calculated by a
     * module of the monthly salary (BPJS, PPh 21, Loan, attendance ...) in the Monthly Salary; any other item (Editable, Individual,
     * by criteria or schedule) in either, e.g. I57 THR or I24 Bonus as THR / Bonus (the user, 16-12-2026).
     */
    public static function itemProcesses(array $item): array
    {
        $sys = (string) ($item['sistem'] ?? '');

        return $sys === 'THR' ? [self::THR_BONUS] : ($sys !== '' ? [self::MONTHLY] : [self::MONTHLY, self::THR_BONUS]);
    }

    /**
     * The rules of a save of the masters (MasterController): a Wage Type is taxed by the category of its process and has its own
     * payment order; a type in use by an active Salary Item keeps its process and stays active; a Salary Item takes a type of the
     * process it is paid in.
     */
    public static function check(string $name, array $data, string $key, string $status, array $old = []): void
    {
        if ($name !== '/wage_type' && $name !== '/komponen_gaji') {
            return;
        }
        self::forget();
        $fail = fn (string $field, string $text) => throw \Illuminate\Validation\ValidationException::withMessages([$field => [$text]]);
        if ($name === '/komponen_gaji') {
            $code = self::code((string) ($data['type'] ?? ''));
            $want = self::itemProcesses($data + $old);
            if ($code !== null && ! in_array(self::all()[$code]['process'], $want, true)) {
                $fail('type', 'This item is paid in '.$want[0].': choose a wage type of '.$want[0].'.');
            }

            return;
        }
        $process = (string) ($data['proses'] ?? $old['proses'] ?? '');
        if (($data['tax_category'] ?? '') !== '' && isset(self::TAX[$process]) && $data['tax_category'] !== self::TAX[$process]) {
            $fail('tax_category', 'A wage type of '.$process.' is taxed as '.self::TAX[$process].' income.');
        }
        $order = $data['urutan'] ?? null;
        if ($order !== null && (! is_numeric($order) || (float) $order < 1 || floor((float) $order) != (float) $order)) {
            $fail('urutan', 'Give the payment order as a whole number, 1 or more.');
        }
        $day = $data['pay_day'] ?? null;
        if ($day !== null && $day !== '' && (! is_numeric($day) || (float) $day < 1 || (float) $day > 31 || floor((float) $day) != (float) $day)) {
            $fail('pay_day', 'Give the payment day as a day of the month, 1 to 31.');
        }
        $key = strtoupper($key);
        foreach (self::all() as $t) {
            if ($status === 'Active' && $t['active'] && $t['code'] !== $key && $t['process'] === $process && $order !== null && $t['order'] === (int) $order) {
                $fail('urutan', 'The payment order '.(int) $order.' is already used by '.$t['code'].' '.$t['name'].'.');
            }
        }
        $was = self::all()[$key] ?? null;
        if ($was !== null && ($status !== 'Active' || $was['process'] !== $process)) {
            $used = [];
            foreach (DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->where('status', 'Active')->get(['record_key', 'data']) as $m) {
                if (self::code((string) ((json_decode((string) $m->data, true) ?: [])['type'] ?? '')) === $key) {
                    $used[] = (string) $m->record_key;
                }
            }
            if ($used) {
                sort($used);
                $fail($status !== 'Active' ? 'proses' : 'proses', count($used).' active salary item(s) use this wage type ('.implode(', ', array_slice($used, 0, 10)).(count($used) > 10 ? ' ...' : '').'): give them another wage type first.');
            }
        }
    }

    /** The tax category of a type (Regular / Irregular). */
    public static function taxCategory(?string $code): ?string
    {
        $c = self::code($code);

        return $c === null ? null : self::all()[$c]['tax_category'];
    }
}
