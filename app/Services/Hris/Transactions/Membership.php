<?php

namespace App\Services\Hris\Transactions;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The KPP and the BPJS registrations (NPP) of an employee follow the combination settings (the user, 05-12-2026), as Blue:
 * KPP Master › Members (kppMem), BU BPJS TK › Members (nppTkMem), BU BPJS Kesehatan › Members (nppKesMem). Since 11-12-2026 every
 * row is any combination of company (co), work location (loc), payroll location (ploc) and job level (lvl); for a BU BPJS the
 * company must also be that of the BU (the NPP belongs to it). The row that matches the most filled lists wins; a list without
 * ticks means any. A setting without rows is not used yet. The PPh 21 template is the template that has the company of the
 * employee as a member (pphTemplate); an employee who does not use it gets a C&B Diary exception.
 * When a posting moves the employee, the record that runs ends the day before and a new one starts on the effective date.
 */
final class Membership
{
    /** kind => [setting, column of the code, name, BU master] */
    private const KINDS = [
        'KPP' => ['kppMem', 'code', 'KPP', null, 'KPP Master › Members'],
        'BPJS_EMPLOYMENT' => ['nppTkMem', 'registration_code', 'BU BPJS TK', '/npp_bpjs_tk', 'BU BPJS TK › Members'],
        'BPJS_HEALTH' => ['nppKesMem', 'registration_code', 'BU BPJS Kesehatan', '/npp_bpjs_kes', 'BU BPJS Kesehatan › Members'],
    ];

    /** the column of the code per assignment type that apply() writes */
    private const COLUMN = ['KPP' => 'code', 'BPJS_EMPLOYMENT' => 'registration_code', 'BPJS_HEALTH' => 'registration_code', 'PPH_TEMPLATE' => 'code'];

    /**
     * @param array{company:string, location:string, payroll_location?:string, level:string} $e (no payroll location: a row with
     * payroll locations does not match) @param ?array<int, string> $only these kinds (New Employee checks
     * each on its own at save, UAT 11-12-2026) @return array<string, ?string> kind => code (null: no setting yet)
     */
    public static function resolve(array $e, ?array $only = null): array
    {
        $out = [];
        foreach ($only === null ? self::KINDS : array_intersect_key(self::KINDS, array_flip($only)) as $kind => [$key, , $name, $bu, $where]) {
            $rows = self::setting($key);
            if (! $rows) {
                $out[$kind] = null;

                continue;
            }
            $best = null;
            $score = -1;
            foreach ($rows as $m) {
                $code = (string) ($m['kpp'] ?? $m['npp'] ?? '');
                if ($code === '') {
                    continue;
                }
                $own = $bu ? self::buCompany($bu, $code) : null;
                if ($bu && $own === null) {
                    // a BU that is not active (or gone) is skipped
                    continue;
                }
                if ($bu && $own !== '' && $own !== (string) $e['company']) {
                    // the NPP belongs to the company of the BU (a BU without a company: any company, as before)
                    continue;
                }
                $co = $bu && $own !== '' ? [$own] : (array) ($m['co'] ?? []);
                if ($bu && $own !== '' && ($m['co'] ?? []) && ! in_array($own, array_map('strval', (array) $m['co']), true)) {
                    continue;
                }
                $sets = ['company' => $co, 'location' => (array) ($m['loc'] ?? []), 'payroll_location' => (array) ($m['ploc'] ?? []), 'level' => (array) ($m['lvl'] ?? [])];
                $n = 0;
                foreach ($sets as $k => $list) {
                    if (! $list) {
                        continue;
                    }
                    if (! in_array((string) ($e[$k] ?? ''), array_map('strval', $list), true)) {
                        continue 2;
                    }
                    $n++;
                }
                if ($n > 0 && $n > $score) {
                    [$best, $score] = [$code, $n];
                }
            }
            if ($best === null) {
                throw new HrisStop(409, 'NO_MAPPING', "No $name matches company {$e['company']}, work location {$e['location']}, payroll location ".(($e['payroll_location'] ?? '') !== '' ? $e['payroll_location'] : '-')." and job level {$e['level']}. Set it in $where first.");
            }
            $out[$kind] = $best;
        }

        return $out;
    }

    /**
     * The salary template of an employee from Salary Template › Members (the user, 12-12-2026): rows {tpl, co, loc, typ} of
     * company, work location and employment type; a list without ticks means any; the row that matches the most filled lists
     * wins. A row may have a start date (from; the user, 12-12-2026: the five templates start on 2027-01-01, SILVER until then):
     * a row that starts after the date is not used. Null when no row is in force yet (the template is chosen by hand, as before);
     * refused when rows are in force and none matches.
     *
     * @param array{company:string, location:string, type:string} $e
     */
    public static function salaryTemplate(array $e, string $date): ?string
    {
        $rows = array_values(array_filter(self::setting('salTplMem'), fn ($m) => (string) ($m['from'] ?? '') <= $date));
        if (! $rows) {
            return null;
        }
        $best = null;
        $score = -1;
        foreach ($rows as $m) {
            $code = (string) ($m['tpl'] ?? '');
            if ($code === '') {
                continue;
            }
            $n = 0;
            foreach (['company' => 'co', 'location' => 'loc', 'type' => 'typ'] as $k => $col) {
                $list = array_map('strval', (array) ($m[$col] ?? []));
                if (! $list) {
                    continue;
                }
                if (! in_array((string) ($e[$k] ?? ''), $list, true)) {
                    continue 2;
                }
                $n++;
            }
            if ($n > $score) {
                [$best, $score] = [$code, $n];
            }
        }
        if ($best === null) {
            throw new HrisStop(409, 'NO_MAPPING', "No salary template matches company {$e['company']}, work location {$e['location']} and employment type {$e['type']}. Set it in Salary Template › Members first.");
        }

        return $best;
    }

    /**
     * The PPh 21 template of a company: the active template that has the company in its members (the user, 11-12-2026; one
     * template may serve several companies). Refused when no template or more than one has the company.
     */
    public static function pphTemplate(string $company, string $location = '', string $type = ''): string
    {
        // PPh 21 Template › Members by company, work location and employment type (old HRIS mst_template_pph_detail_kriteria; the
        // user, 14-12-2026: migrasi 100%); without rows the companies of the templates count, as before
        $by = self::byMembers('pphTplMem', ['company' => $company, 'location' => $location, 'type' => $type], 'PPh 21 template', 'PPh 21 Template › Members');
        if ($by !== null) {
            return $by;
        }
        $hit = [];
        foreach (DB::connection('hris')->table('master_records')->where('collection', '/pph_template')->where('status', 'Active')->orderBy('record_key')->get(['record_key', 'data']) as $r) {
            $v = (json_decode((string) $r->data, true) ?: [])['companies'] ?? '';
            $list = array_map('strval', is_array($v) ? $v : array_map('trim', explode(',', (string) $v)));
            if (in_array($company, $list, true)) {
                $hit[] = (string) $r->record_key;
            }
        }
        if (count($hit) === 1) {
            return $hit[0];
        }
        throw new HrisStop(409, 'NO_MAPPING', $hit
            ? "Company $company is a member of more than one PPh 21 template (".implode(', ', $hit).'). Keep it in one template in PPh 21 Template › Members.'
            : "No PPh 21 template has company $company as a member. Add the company in PPh 21 Template › Members first.");
    }

    /** The BPJS TK template from BPJS TK Template › Members (old HRIS mst_bpjs_tk_detail; the user, 14-12-2026); null without rows. */
    public static function bpjsTkTemplate(string $company, string $location, string $type): ?string
    {
        return self::byMembers('bpjsTkTplMem', ['company' => $company, 'location' => $location, 'type' => $type], 'BPJS TK template', 'BPJS TK Template › Members');
    }

    /**
     * A template from member rows {tpl, co, loc, typ} (company, work location, employment type; an empty list means any): the
     * row that matches the most filled lists wins. Null when the setting has no rows; refused when rows exist and none matches.
     *
     * @param array{company:string, location:string, type:string} $e
     */
    private static function byMembers(string $key, array $e, string $what, string $where): ?string
    {
        $rows = self::setting($key);
        if (! $rows) {
            return null;
        }
        $best = null;
        $score = -1;
        foreach ($rows as $m) {
            $code = (string) ($m['tpl'] ?? '');
            if ($code === '') {
                continue;
            }
            $n = 0;
            foreach (['company' => 'co', 'location' => 'loc', 'type' => 'typ'] as $k => $col) {
                $list = array_map('strval', (array) ($m[$col] ?? []));
                if (! $list) {
                    continue;
                }
                if (! in_array((string) ($e[$k] ?? ''), $list, true)) {
                    continue 2;
                }
                $n++;
            }
            if ($n > $score) {
                [$best, $score] = [$code, $n];
            }
        }
        if ($best === null) {
            throw new HrisStop(409, 'NO_MAPPING', "No $what matches company {$e['company']}, work location {$e['location']} and employment type {$e['type']}. Set it in $where first.");
        }

        return $best;
    }

    /**
     * Gives the employee the codes from the date. @param array<string, ?string> $codes @return array<int, array> what unpost puts back
     */
    public static function apply(int $employee, array $codes, string $date, int $source, object $user): array
    {
        $db = DB::connection('hris');
        $now = HrisTime::now();
        $before = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $undo = [];
        foreach ($codes as $kind => $code) {
            if ($code === null) {
                continue;
            }
            $col = self::COLUMN[$kind];
            $old = $db->table('employee_assignments')->where('employee_id', $employee)->where('type', $kind)->where('is_active', true)
                ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
                ->orderByDesc('effective_from')->lockForUpdate()->first();
            if ($old ? (string) $old->{$col} === $code : ! in_array($kind, ['KPP', 'PPH_TEMPLATE'], true)) {
                // the same code, or a BPJS without a record yet (the membership itself is entered by HR)
                continue;
            }
            $u = ['kind' => $kind, 'old' => $old?->id, 'old_to' => $old?->effective_to, 'old_active' => $old !== null && $old->effective_from === $date];
            if ($old) {
                $db->table('employee_assignments')->where('id', $old->id)->update(($u['old_active'] ? ['is_active' => false] : ['effective_to' => $before])
                    + ['version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $user->id]);
            }
            $copy = $old ? array_diff_key((array) $old, array_flip(['id', 'version', 'created_at', 'created_by', 'updated_at', 'updated_by', 'legacy_table', 'legacy_id'])) : ['employee_id' => $employee, 'type' => $kind];
            $u['new'] = $db->table('employee_assignments')->insertGetId([$col => $code, 'effective_from' => $date, 'effective_to' => $old?->effective_to, 'is_active' => true,
                'source_transaction_id' => $source, 'created_at' => $now, 'created_by' => $user->id] + $copy);
            $undo[] = $u;
        }

        return $undo;
    }

    /** @param array<int, array> $undo */
    public static function undo(array $undo, object $user): void
    {
        $db = DB::connection('hris');
        $now = HrisTime::now();
        foreach (array_reverse($undo) as $u) {
            $db->table('employee_assignments')->where('id', $u['new'])->update(['is_active' => false, 'updated_at' => $now, 'updated_by' => $user->id]);
            if ($u['old']) {
                $old = $db->table('employee_assignments')->where('id', $u['old'])->lockForUpdate()->first(['id', 'version']);
                $db->table('employee_assignments')->where('id', $old->id)->update(($u['old_active'] ? ['is_active' => true] : ['effective_to' => $u['old_to']])
                    + ['version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $user->id]);
            }
        }
    }

    /** the parts a salary template may combine for its members (the user, 12-12-2026: chosen when the template is made) */
    public const SALARY_DIMS = ['Company' => ['co', '/perusahaan'], 'Work Location' => ['loc', '/lokasi'], 'Employment Type' => ['typ', '/tipe_karyawan']];

    /**
     * Salary Template › Members, checked on save (the user, 12-12-2026): every template chooses its combination (mem_dims,
     * e.g. "Company + Work Location"); a member row of it gives one active code for each part of that combination and none
     * for the other parts, an optional start date (from), and the same combination may not be twice with the same date.
     *
     * @return list<array{tpl:string, co:list<string>, loc:list<string>, typ:list<string>, from?:string}>
     */
    public static function checkSalaryMembers(array $rows): array
    {
        $db = DB::connection('hris');
        $tpl = $db->table('master_records')->where('collection', '/template_gaji')->pluck('data', 'record_key')->map(fn ($d) => json_decode((string) $d, true) ?: [])->all();
        $codes = [];
        foreach (self::SALARY_DIMS as [, $c]) {
            $codes[$c] = array_flip($db->table('master_records')->where('collection', $c)->where('status', 'Active')->pluck('record_key')->map('strval')->all());
        }
        $out = [];
        $seen = [];
        $bad = [];
        foreach (array_values($rows) as $i => $m) {
            $n = 'Member row '.($i + 1);
            $code = (string) ($m['tpl'] ?? '');
            if (! isset($tpl[$code])) {
                $bad[] = "$n: salary template “{$code}” does not exist.";

                continue;
            }
            $dims = array_filter(array_map('trim', explode('+', (string) ($tpl[$code]['mem_dims'] ?? ''))));
            if (! $dims) {
                $bad[] = "$n: set the member combination of salary template $code first.";

                continue;
            }
            $r = ['tpl' => $code];
            foreach (self::SALARY_DIMS as $label => [$k, $c]) {
                $list = array_values(array_filter(array_map(fn ($x) => trim((string) $x), (array) ($m[$k] ?? [])), 'strlen'));
                if (in_array($label, $dims, true)) {
                    if (count($list) !== 1) {
                        $bad[] = "$n: choose one $label.";
                    } elseif (! isset($codes[$c][$list[0]])) {
                        $bad[] = "$n: $label {$list[0]} is not an active code.";
                    }
                } elseif ($list) {
                    $bad[] = "$n: template $code does not combine $label; leave it empty.";
                }
                $r[$k] = $list;
            }
            $from = (string) ($m['from'] ?? '');
            if ($from !== '') {
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
                if (! $d || $d->format('Y-m-d') !== $from) {
                    $bad[] = "$n: Valid From must be a date.";
                }
                $r['from'] = $from;
            }
            $key = json_encode([$r['co'], $r['loc'], $r['typ'], $from]);
            if (isset($seen[$key])) {
                $bad[] = "$n: the same combination and Valid From is already in member row {$seen[$key]}.";
            }
            $seen[$key] = $i + 1;
            $out[] = $r;
        }
        if ($bad) {
            throw new HrisStop(422, 'INVALID', implode(' ', array_slice($bad, 0, 10)).(count($bad) > 10 ? ' … and '.(count($bad) - 10).' more.' : ''));
        }

        return $out;
    }

    private static function setting(string $key): array
    {
        $store = app(ModuleStore::class);
        $r = $store->query('_setting')->where('record_key', $key)->first();
        $v = $r ? $store->fields($r)['value'] ?? [] : [];

        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }

    private static function buCompany(string $collection, string $code): ?string
    {
        $data = DB::connection('hris')->table('master_records')->where('collection', $collection)->where('record_key', $code)->where('status', 'Active')->value('data');

        return $data === null ? null : (string) ((json_decode($data, true) ?: [])['kode_perusahaan'] ?? '');
    }
}
