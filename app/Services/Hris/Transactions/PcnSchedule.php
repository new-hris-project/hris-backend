<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryVault;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Salary by Criteria paid by Salary by Schedule follows a PCN, as in the old HRIS (UAT 09-12-2026: STT and the
 * communication allowance did not follow a PCN). It is used for each item of Salary by Criteria with Paid by Schedule = Yes
 * and Follows PCN = Yes (old is_pcn; without the field an item follows unless a Loan Type pays it, as the spare part), and
 * only when the criteria give the new job and place another amount than the old ones:
 * - no amount any more: the schedule rows that run end the day before the effective date, later rows are canceled;
 * - another amount: the same cycle goes on at the new amount (a running row ends and its next due month starts a new row;
 *   a later row is canceled and made again at the new amount);
 * - an amount and no row yet: as the old HRIS made it, Schedule Interval "first;every" (old schedule_interval, e.g. "36;24")
 *   pays once in the effective month, again "first" months later and then every "every" months.
 * Unposting cancels the added rows and puts the ended and canceled rows back.
 */
final class PcnSchedule
{
    private const TYPE = '/salary_by_schedule';

    /** the end of a row without an end (the old HRIS wrote 2099 or 2999) */
    private const OPEN_END = '2999-12-31';

    private const COLUMNS = ['company_code' => 'company', 'physical_location_code' => 'location', 'payroll_location_code' => 'payroll_location', 'department_code' => 'department',
        'job_title_code' => 'title', 'job_level_code' => 'level', 'employee_type_code' => 'type'];

    /**
     * What a PCN does to the schedule rows of the employee from $date. $employee is the employee before the posting; $after
     * the columns the PCN changes (job_title_code …). @return array{add: array, close: array, cancel: array, warnings: string[]}
     * add [item, amount, every, from, to]; close [id, item, amount, every] (ends the day before $date); cancel [id, item, amount, every, from]
     */
    public static function plan(object $employee, array $after, string $date): array
    {
        $out = ['add' => [], 'close' => [], 'cancel' => [], 'warnings' => []];
        $db = DB::connection('hris');
        $p = substr($date, 0, 7);
        $pd = app(PayrollData::class)->load([(int) $employee->id], substr($p, 0, 4));
        $items = array_values(array_unique(array_column($pd->scheduleCriteria($p), 'code')));
        $loans = $db->table('master_records')->where('collection', '/tipe_pinjaman')->where('status', 'Active')->pluck('data')
            ->map(fn ($d) => (string) ((json_decode((string) $d, true) ?: [])['kode_komponen_gaji_jadwal'] ?? ''))->filter()->all();
        $crit = fn (string $code) => json_decode((string) $db->table('master_records')->where('collection', '/kriteria_gaji')->where('record_key', $code)->value('data'), true) ?: [];
        $items = array_values(array_filter($items, fn ($c) => ($crit($c)['pcn'] ?? '') === 'Yes' || (($crit($c)['pcn'] ?? '') === '' && ! in_array($c, $loans, true))));
        if (! $items) {
            return $out;
        }
        $base = $pd->employee((int) $employee->id, $p);
        $job = function (array $cols) use ($base, $pd) {
            $e = $base;
            foreach (self::COLUMNS as $col => $k) {
                if (($cols[$col] ?? '') !== '') {
                    $e[$k] = (string) $cols[$col];
                }
            }
            $e['grade'] = mb_strtoupper(mb_substr((string) $e['level'], 0, 1));
            $e['location_group'] = (string) ($pd->master('/lokasi', (string) $e['location'])['kode_lokasi_grup'] ?? '');
            $e['payroll_location_group'] = (string) ($pd->master('/lokasi', (string) ($e['payroll_location'] ?? ''))['kode_lokasi_grup'] ?? '');

            return $e;
        };
        $before = $job(array_intersect_key((array) $employee, self::COLUMNS));
        $now = $job($after);
        $engine = new Engine($pd);
        $vault = app(SalaryVault::class);
        $rows = $db->table('transactions as t')->join('transaction_lines as l', 'l.transaction_id', '=', 't.id')
            ->where('t.employee_id', $employee->id)->where('t.type', self::TYPE)->where('t.status', 'Posted')->whereIn('l.item_code', $items)
            ->where(fn ($q) => $q->whereNull('t.effective_to')->orWhere('t.effective_to', '>=', $date))
            ->orderBy('t.effective_date')->orderBy('t.id')->get(['t.id', 't.effective_date', 't.effective_to', 'l.item_code', 'l.amount_encrypted', 'l.quantity'])->groupBy('item_code');
        foreach ($items as $code) {
            $new = $engine->scheduleCriteriaAmount($now, $code, $p);
            $old = $engine->scheduleCriteriaAmount($before, $code, $p);
            // only an item whose criteria give the new job another amount (or none) is changed
            if ($old === null ? $new === null : ($new !== null && $old->isEqualTo($new))) {
                continue;
            }
            $mine = $rows[$code] ?? collect();
            foreach ($mine as $r) {
                $amount = (string) $vault->open(SalaryVault::purpose('transaction_lines.amount', (int) $employee->id), $r->amount_encrypted);
                $every = max(1, (int) $r->quantity);
                $to = (string) ($r->effective_to ?? self::OPEN_END);
                if ($r->effective_date < $date) {
                    $out['close'][] = [(int) $r->id, $code, $amount, $every];
                    if ($new !== null) {
                        // the next due month of the cycle of this row, on or after the effective date
                        $next = self::add($r->effective_date, (int) ceil(self::months($r->effective_date, $date) / $every) * $every);
                        if ($next < $date) {
                            $next = self::add($next, $every);
                        }
                        if ($next <= $to) {
                            $out['add'][] = [$code, Q::text($new), $every, $next, $to];
                        }
                    }
                } else {
                    $out['cancel'][] = [(int) $r->id, $code, $amount, $every, (string) $r->effective_date];
                    if ($new !== null) {
                        $out['add'][] = [$code, Q::text($new), $every, (string) $r->effective_date, $to];
                    }
                }
            }
            if ($new === null || count($mine)) {
                continue;
            }
            // no row yet: the cycle of the criteria (first;every)
            $nums = array_map('intval', array_values(array_filter(preg_split('/\D+/', (string) ($crit($code)['jadwal_interval'] ?? '')), fn ($x) => (int) $x > 0)));
            if (! $nums) {
                $out['warnings'][] = "$code: the new job gets ".Q::text($new).' by Salary by Criteria, but the criteria have no Schedule Interval. Set it in Salary by Criteria (e.g. 36;24), or add the Salary by Schedule by hand.';

                continue;
            }
            [$first, $every] = [$nums[0], $nums[count($nums) - 1]];
            $out['add'][] = [$code, Q::text($new), 1, $date, $date];
            // UAT 14-12-2026 (the user): a Non Upah item is paid on the 1st of the next month, so its repeating row starts one
            // month earlier (never in the month of the first row)
            $nonUpah = ! \App\Services\Hris\Payroll\WageType::isMainValue((string) ($pd->master('/komponen_gaji', $code)['type'] ?? ''));
            $out['add'][] = [$code, Q::text($new), $every, self::add($date, $nonUpah ? max(1, $first - 1) : $first), self::OPEN_END];
        }

        return $out;
    }

    /** Carries out a plan. @return array what undo() needs */
    public static function apply(array $plan, object $employee, string $date, object $pcn, object $user): array
    {
        $db = DB::connection('hris');
        $vault = app(SalaryVault::class);
        $now = HrisTime::now();
        $before = (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $purpose = fn (string $c) => SalaryVault::purpose($c, (int) $employee->id);
        $seal = fn (array $v, string $c) => json_encode((object) $vault->sealJson($v, $purpose('transactions.'.$c), config('hris.salary_fields')), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $undo = ['added' => [], 'closed' => [], 'canceled' => []];
        foreach ($plan['close'] as [$id]) {
            $t = $db->table('transactions')->where('id', $id)->lockForUpdate()->first();
            if (! $t || $t->status !== 'Posted') {
                continue;
            }
            $data = $vault->openJson(json_decode($t->data ?? '{}', true) ?: [], $purpose('transactions.data'));
            $undo['closed'][] = ['id' => $id, 'to' => $t->effective_to, 'data_to' => $data['tanggal_akhir'] ?? null];
            $data['tanggal_akhir'] = $before;
            $db->table('transactions')->where('id', $id)->update(['effective_to' => $before, 'data' => $seal($data, 'data'), 'version' => $t->version + 1, 'updated_at' => $now, 'updated_by' => $user->id]);
            $db->table('transaction_lines')->where('transaction_id', $id)->update(['effective_to' => $before]);
        }
        foreach ($plan['cancel'] ?? [] as [$id]) {
            $n = $db->table('transactions')->where('id', $id)->where('status', 'Posted')->update(['status' => 'Canceled', 'canceled_at' => $now, 'canceled_by' => $user->id,
                'cancel_reason' => 'Replaced by PCN '.($pcn->number ?? $pcn->id), 'updated_at' => $now, 'updated_by' => $user->id]);
            if ($n) {
                $undo['canceled'][] = $id;
            }
        }
        foreach ($plan['add'] as [$item, $amount, $every, $from, $to]) {
            $data = ['kode_komponen_gaji' => $item, 'tanggal_awal' => $from, 'tanggal_akhir' => $to, 'interval_per_periode' => (string) $every, 'upah_per_periode' => (string) $amount];
            $id = $db->table('transactions')->insertGetId([
                'type' => self::TYPE, 'employee_id' => $employee->id, 'request_id' => (string) Str::uuid(),
                'company_code' => $employee->company_code, 'location_code' => $employee->physical_location_code, 'department_code' => $employee->department_code, 'job_level_code' => $employee->job_level_code,
                'transaction_date' => $from, 'effective_date' => $from, 'effective_to' => $to,
                'description' => 'From PCN '.($pcn->number ?? $pcn->id), 'data' => $seal($data, 'data'),
                'status' => 'Posted', 'approved_at' => $now, 'approved_by' => $user->id, 'posted_at' => $now, 'posted_by' => $user->id,
                'created_at' => $now, 'created_by' => $user->id,
            ]);
            $db->table('transaction_lines')->insert(['transaction_id' => $id, 'line_no' => 1, 'item_code' => $item,
                'amount_encrypted' => $vault->seal($purpose('transaction_lines.amount'), (string) $amount), 'quantity' => $every, 'effective_from' => $from, 'effective_to' => $to]);
            $undo['added'][] = $id;
        }

        return $undo;
    }

    public static function undo(array $undo, object $user): void
    {
        $db = DB::connection('hris');
        $vault = app(SalaryVault::class);
        $now = HrisTime::now();
        foreach ($undo['added'] ?? [] as $id) {
            $db->table('transactions')->where('id', $id)->where('status', 'Posted')
                ->update(['status' => 'Canceled', 'canceled_at' => $now, 'canceled_by' => $user->id, 'cancel_reason' => 'The PCN that made it was unposted', 'updated_at' => $now, 'updated_by' => $user->id]);
        }
        foreach ($undo['canceled'] ?? [] as $id) {
            $db->table('transactions')->where('id', $id)->where('status', 'Canceled')
                ->update(['status' => 'Posted', 'canceled_at' => null, 'canceled_by' => null, 'cancel_reason' => null, 'updated_at' => $now, 'updated_by' => $user->id]);
        }
        foreach ($undo['closed'] ?? [] as $c) {
            $t = $db->table('transactions')->where('id', $c['id'])->lockForUpdate()->first();
            if (! $t) {
                continue;
            }
            $purpose = SalaryVault::purpose('transactions.data', (int) $t->employee_id);
            $data = $vault->openJson(json_decode($t->data ?? '{}', true) ?: [], $purpose);
            $data['tanggal_akhir'] = $c['data_to'];
            $db->table('transactions')->where('id', $t->id)->update(['effective_to' => $c['to'],
                'data' => json_encode((object) $vault->sealJson($data, $purpose, config('hris.salary_fields')), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'version' => $t->version + 1, 'updated_at' => $now, 'updated_by' => $user->id]);
            $db->table('transaction_lines')->where('transaction_id', $t->id)->update(['effective_to' => $c['to']]);
        }
    }

    /** whole months from the month of $a to the month of $b */
    private static function months(string $a, string $b): int
    {
        return ((int) substr($b, 0, 4) * 12 + (int) substr($b, 5, 2)) - ((int) substr($a, 0, 4) * 12 + (int) substr($a, 5, 2));
    }

    /** $date plus whole months; the day stays (at most 28, so it exists in every month) */
    private static function add(string $date, int $months): string
    {
        return (new DateTimeImmutable(substr($date, 0, 7).'-01'))->modify("+$months months")->format('Y-m-').str_pad((string) min(28, (int) substr($date, 8, 2)), 2, '0', STR_PAD_LEFT);
    }
}
