<?php

namespace App\Services\Hris\Transactions;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The KPP and the BPJS registrations (NPP) of an employee follow the combination settings (the user, 05-12-2026), as Blue:
 * KPP Master › Company · Location · Level (kppMem), BU BPJS TK › Location · Level (nppTkMem; the company is that of the BU),
 * BU BPJS Kesehatan › Level (nppKesMem; the company is that of the BU). The row that matches the most of company, location
 * and job level wins; a list without ticks means any. A setting without rows is not used yet.
 * When a posting moves the employee, the record that runs ends the day before and a new one starts on the effective date.
 */
final class Membership
{
    /** kind => [setting, column of the code, name, BU master] */
    private const KINDS = [
        'KPP' => ['kppMem', 'code', 'KPP', null, 'KPP Master › Company · Location · Level'],
        'BPJS_EMPLOYMENT' => ['nppTkMem', 'registration_code', 'BU BPJS TK', '/npp_bpjs_tk', 'BU BPJS TK › Location · Level'],
        'BPJS_HEALTH' => ['nppKesMem', 'registration_code', 'BU BPJS Kesehatan', '/npp_bpjs_kes', 'BU BPJS Kesehatan › Job Level'],
    ];

    /**
     * @param array{company:string, location:string, level:string} $e @param ?array<int, string> $only these kinds (New Employee checks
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
                $co = $bu ? array_filter([$own]) : (array) ($m['co'] ?? []);
                $sets = ['company' => $co, 'location' => (array) ($m['loc'] ?? []), 'level' => (array) ($m['lvl'] ?? [])];
                $n = 0;
                foreach ($sets as $k => $list) {
                    if (! $list) {
                        continue;
                    }
                    if (! in_array($e[$k], array_map('strval', $list), true)) {
                        continue 2;
                    }
                    $n++;
                }
                if ($n > 0 && $n > $score) {
                    [$best, $score] = [$code, $n];
                }
            }
            if ($best === null) {
                throw new HrisStop(409, 'NO_MAPPING', "No $name matches company {$e['company']}, location {$e['location']} and job level {$e['level']}. Set it in $where first.");
            }
            $out[$kind] = $best;
        }

        return $out;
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
            $col = self::KINDS[$kind][1];
            $old = $db->table('employee_assignments')->where('employee_id', $employee)->where('type', $kind)->where('is_active', true)
                ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
                ->orderByDesc('effective_from')->lockForUpdate()->first();
            if ($old ? (string) $old->{$col} === $code : $kind !== 'KPP') {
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
