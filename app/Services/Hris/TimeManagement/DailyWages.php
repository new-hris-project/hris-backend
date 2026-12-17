<?php

namespace App\Services\Hris\TimeManagement;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;

/**
 * Daily wages (the user, 11-12-2026; findings image38-40; findings A2-22..A2-25, 16-12-2026).
 * - Attendance Payment: a salary item paid per day: the days with a paid attendance code in the cut-off period of the company x
 *   the rate per day of its formula: the amount of the item for the employee (salary package of the month), a base item / the
 *   divisor of the row (user-defined), or a fixed amount per day.
 * - Attendance Penalty: the item of a penalty row: the days with its attendance code x the rate per day of the row (a base item /
 *   the divisor of the row, or a fixed amount per day). It is a deduction of the running payroll month.
 * - A day of an approved request of ESS (leave or permit) counts by the date its LAST approver approved it, not by its own date
 *   (ApprovedCodes); any other day (taps, ESS activity without a request, Schedule Leave & Absence, system) by its own date.
 * - The Daily cut-off of Payroll Policy, the same for every company (O-27, 17-12-2026; empty = its Monthly cut-off):
 *   period 2026-11 with cut-off 16 is 16-10-2026 to 15-11-2026; cut-off 1 is the calendar month.
 * - Daily Wages Calculation saves the result per employee, period and item; the monthly payroll pays (or deducts) only these
 *   results, so nothing comes into the payroll before the calculation. A month with a processed or posted payroll is not
 *   calculated again.
 */
class DailyWages
{
    /** Attendance Payment: the formulas of the rate per day */
    public const PAY_ITEM = 'Amount of the item per day';

    public const PAY_BASE = 'Base item / divisor';

    public const PAY_FIXED = 'Fixed amount per day';

    public const PAY_BASES = [self::PAY_ITEM, self::PAY_BASE, self::PAY_FIXED];

    public function __construct(private AttendanceStatus $status, private SalaryVault $vault, private PayrollLock $lock, private PolicyService $policies, private ApprovedCodes $approved)
    {
    }

    private function db()
    {
        return DB::connection('hris');
    }

    /** @return array<string, array> the active salary items by code (data) */
    private function masters(): array
    {
        $out = [];
        foreach ($this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', 'Active')->get(['record_key', 'data']) as $m) {
            $out[(string) $m->record_key] = json_decode((string) $m->data, true) ?: [];
        }

        return $out;
    }

    /** @return array<string, string[]> item => the paid statuses, of the active daily items */
    public function items(): array
    {
        $out = [];
        // an item set to Monthly in the salary item master does not read the attendance (the user, 14-12-2026)
        $masters = $this->masters();
        foreach ($this->db()->table('daily_items')->where('is_active', true)->orderBy('item_code')->pluck('item_code') as $c) {
            if (($masters[(string) $c]['value_type'] ?? '') !== 'Monthly') {
                $out[(string) $c] = [];
            }
        }
        foreach ($this->db()->table('daily_item_statuses')->where('is_active', true)->whereIn('item_code', array_keys($out))->orderBy('status_code')->get(['item_code', 'status_code']) as $s) {
            $out[(string) $s->item_code][] = (string) $s->status_code;
        }

        return $out;
    }

    /** @return array<string, array{basis:string, base_item_code:?string, divisor:?string, amount:?string}> the formula of each daily item */
    public function formulas(): array
    {
        $out = [];
        foreach ($this->db()->table('daily_items')->get(['item_code', 'basis', 'base_item_code', 'divisor', 'amount']) as $r) {
            $out[(string) $r->item_code] = ['basis' => in_array($r->basis, self::PAY_BASES, true) ? (string) $r->basis : self::PAY_ITEM, 'base_item_code' => $r->base_item_code,
                'divisor' => $r->divisor === null ? null : (string) $r->divisor, 'amount' => $r->amount === null ? null : (string) $r->amount];
        }

        return $out;
    }

    /**
     * The rows of Attendance Penalty in force on $to: the newest row of a code and item from its effective date (an inactive one
     * stops it), only of an active Deduction item calculated by Attendance Penalty that is not Monthly.
     *
     * @return array<int, array<string, mixed>>
     */
    public function penaltyRows(string $to): array
    {
        $now = [];
        foreach ($this->db()->table('attendance_penalties')->where('effective_from', '<=', $to)->orderBy('effective_from')->orderBy('id')->get() as $r) {
            $now[$r->leave_type.'|'.$r->item_code] = (array) $r;
        }
        $masters = $this->masters();

        return array_values(array_filter($now, fn ($r) => $r['is_active'] && ($masters[(string) $r['item_code']]['sistem'] ?? '') === PayrollData::ATTENDANCE_PENALTY
            && ($masters[(string) $r['item_code']]['value_type'] ?? '') !== 'Monthly'));
    }

    /** the day of the month of the cut-off: Payroll Policy > Daily cut-off (A2-22), else its Monthly cut-off */
    public function defaultCutoff(): int
    {
        $pay = array_merge(config('hris.policy_default.pay'), array_filter($this->policies->get('pay'), fn ($v) => $v !== null && $v !== ''));

        return min(28, max(1, (int) ($pay['daily_cutoff'] ?? $pay['cutoff'] ?? 16) ?: 16));
    }

    /**
     * @return array<string, int> company => cut-off day: none any more. The Daily cut-off is global (the user, O-27, 17-12-2026):
     * one day in Payroll Policy for Attendance Payment, Attendance Penalty and Daily Wages; old rows of daily_cutoffs are ignored.
     */
    public function cutoffs(): array
    {
        return [];
    }

    /** @return array{0:string, 1:string} the first and the last day of the period for the cut-off day */
    public static function range(string $period, int $cutoff): array
    {
        $first = $period.'-01';
        if ($cutoff <= 1) {
            return [$first, date('Y-m-t', strtotime($first))];
        }
        $prev = date('Y-m', strtotime($first.' -1 month'));
        $day = fn (string $m, int $d) => $m.'-'.str_pad((string) min($d, (int) date('t', strtotime($m.'-01'))), 2, '0', STR_PAD_LEFT);

        return [$day($prev, $cutoff), $day($period, $cutoff - 1)];
    }

    /**
     * The attendance codes counted in the cut-off range per employee: a day of an approved ESS request when its last approval is
     * in the range (whatever its own date), any other day with a status when its own date is in the range. ESS that cannot be
     * read stops the calculation (nothing is saved).
     *
     * @param  array<int, object>  $employees  id, employee_no, physical_location_code, join_date, resign_date
     * @return array<int, array<int, array{date:string, code:string, approved:?string}>>
     */
    public function counted(array $employees, string $from, string $to): array
    {
        $days = $this->status->days($employees, $from, $to);
        $niks = array_map(fn ($e) => (string) $e->employee_no, $employees);
        $byApproval = $this->approved->approvedIn($niks, $from, $to);
        $requests = $this->approved->requestDays($niks, $from, $to);
        $error = $this->status->essError ?? $this->approved->error;
        if ($error !== null) {
            throw new HrisStop(503, 'ESS_UNAVAILABLE', 'Daily Wages Calculation needs the attendance of ESS: '.$error.' Nothing was calculated. Try again later.');
        }
        $out = [];
        foreach ($employees as $e) {
            $id = (int) $e->id;
            $no = (string) $e->employee_no;
            $out[$id] = [];
            foreach ($days[$id] ?? [] as $d => $day) {
                if ($day['status'] !== null && ! isset($requests[$no][$d])) {
                    $out[$id][] = ['date' => $d, 'code' => (string) $day['status'], 'approved' => null];
                }
            }
            $join = $e->join_date ? substr((string) $e->join_date, 0, 10) : '';
            foreach ($byApproval[$no] ?? [] as $r) {
                if ($r['date'] >= $join) {
                    $out[$id][] = $r;
                }
            }
        }

        return $out;
    }

    /**
     * Calculates the employees (ids, at most a few hundred per call) for the period.
     *
     * @param  array<int, object>  $employees  id, employee_no, company_code, physical_location_code, join_date, resign_date
     * @return array{calculated:int, locked:int, rows:int}
     */
    public function calculate(array $employees, string $period, int $userId): array
    {
        $items = $this->items();
        $forms = $this->formulas();
        $out = ['calculated' => 0, 'locked' => 0, 'rows' => 0];
        if (! $employees) {
            return $out;
        }
        $cut = $this->cutoffs();
        $default = $this->defaultCutoff();
        $data = app(PayrollData::class)->load(array_map(fn ($e) => (int) $e->id, $employees), substr($period, 0, 4));
        $engine = new Engine($data);
        $groups = [];
        foreach ($employees as $e) {
            // a processed month too (findings 11-12-2026: no change of the data of a processed payroll)
            if (isset($this->lock->results((int) $e->id, $period)[$period])) {
                $out['locked']++;

                continue;
            }
            $groups[implode('|', self::range($period, $cut[(string) $e->company_code] ?? $default))][] = $e;
        }
        foreach ($groups as $key => $list) {
            [$from, $to] = explode('|', $key);
            $penalties = $this->penaltyRows($to);
            if (! $items && ! $penalties) {
                continue;
            }
            $counted = $this->counted($list, $from, $to);
            foreach ($list as $e) {
                $package = $engine->package((int) $e->id, $period);
                $pack = [];
                foreach ($package['items'] as [$code, $amount]) {
                    $pack[(string) $code] = Q::n($amount)->abs();
                }
                $base = fn (?string $c) => in_array((string) $c, config('hris.basic_items'), true) ? Q::n($package['basic'])->abs() : ($pack[(string) $c] ?? Q::n(0));
                $codes = $counted[(int) $e->id] ?? [];
                $results = [];
                foreach ($items as $code => $paid) {
                    $f = $forms[$code] ?? ['basis' => self::PAY_ITEM, 'base_item_code' => null, 'divisor' => null, 'amount' => null];
                    $rate = match ($f['basis']) {
                        self::PAY_FIXED => Q::n($f['amount'] ?? 0),
                        self::PAY_BASE => Q::div($base($f['base_item_code']), Q::n($f['divisor'] ?: 1)),
                        default => $pack[$code] ?? null,
                    };
                    if ($rate === null || Q::zero($rate)) {
                        continue;
                    }
                    $dates = array_values(array_filter($codes, fn ($c) => in_array($c['code'], $paid, true)));
                    $results[$code] = [count($dates), $rate, Q::round(Q::mul($rate, count($dates))), $dates];
                }
                // Attendance Penalty: per item the rows of its codes, days x the rate of each row (A2-24/A2-25)
                foreach ($penalties as $r) {
                    $rate = $r['basis'] === \App\Http\Controllers\Hris\AttendancePenaltyController::FIXED ? Q::n($r['amount'] ?? 0)
                        : Q::div($base($r['base_item_code']), Q::n($r['divisor'] ?? \App\Http\Controllers\Hris\AttendancePenaltyController::divisor()));
                    $dates = array_values(array_filter($codes, fn ($c) => $c['code'] === (string) $r['leave_type']));
                    if (! $dates || Q::zero($rate)) {
                        continue;
                    }
                    $code = (string) $r['item_code'];
                    $now = $results[$code] ?? [0, $rate, Q::n(0), []];
                    // rows of one item with other rates keep the average rate per day
                    $same = $now[1] !== null && Q::cmp($now[1], $rate) === 0;
                    $results[$code] = [$now[0] + count($dates), $same ? $rate : null, Q::add($now[2], Q::round(Q::mul($rate, count($dates)))), array_merge($now[3], $dates)];
                }
                $this->save($e, $period, $from, $to, $results, $userId);
                $out['rows'] += count($results);
                $out['calculated']++;
            }
        }

        return $out;
    }

    /** the results of one employee; an item no longer calculated is not paid from an old result */
    private function save(object $e, string $period, string $from, string $to, array $results, int $userId): void
    {
        $this->db()->transaction(function () use ($e, $period, $from, $to, $results, $userId) {
            $now = HrisTime::now();
            foreach ($results as $code => [$n, $rate, $amount, $dates]) {
                // a penalty of several rows with other rates keeps the average rate per day
                $rate = $rate ?? Q::round(Q::div($amount, max(1, $n)), 2);
                $days = [];
                foreach ($dates as $d) {
                    $k = $d['date'];
                    for ($i = 2; isset($days[$k]); $i++) {
                        $k = $d['date'].'#'.$i;
                    }
                    $days[$k] = $d['code'].($d['approved'] ? ' approved '.$d['approved'] : '');
                }
                $purpose = fn (string $col) => SalaryVault::purpose("daily_wage_results.$col", (int) $e->id);
                $values = ['date_from' => $from, 'date_to' => $to, 'days' => $n, 'rate_encrypted' => $this->vault->seal($purpose('rate_encrypted'), Q::text($rate)),
                    'amount_encrypted' => $this->vault->seal($purpose('amount_encrypted'), Q::text($amount)),
                    'data' => json_encode((object) $days), 'is_active' => true, 'updated_at' => $now, 'updated_by' => $userId];
                $old = $this->db()->table('daily_wage_results')->where('employee_id', $e->id)->where('period', $period)->where('item_code', $code)->lockForUpdate()->first(['id', 'version']);
                if ($old) {
                    $this->db()->table('daily_wage_results')->where('id', $old->id)->update($values + ['version' => $old->version + 1]);
                } else {
                    $this->db()->table('daily_wage_results')->insert($values + ['employee_id' => $e->id, 'period' => $period, 'item_code' => $code, 'created_at' => $now, 'created_by' => $userId]);
                }
            }
            $this->db()->table('daily_wage_results')->where('employee_id', $e->id)->where('period', $period)->where('is_active', true)
                ->when($results, fn ($q) => $q->whereNotIn('item_code', array_map('strval', array_keys($results))))->update(['is_active' => false, 'updated_at' => $now, 'updated_by' => $userId]);
        });
    }

    /** @return array{rate:string, amount:string} */
    public function open(object $row): array
    {
        $p = fn (string $col) => SalaryVault::purpose("daily_wage_results.$col", (int) $row->employee_id);

        return ['rate' => (string) $this->vault->open($p('rate_encrypted'), $row->rate_encrypted), 'amount' => (string) $this->vault->open($p('amount_encrypted'), $row->amount_encrypted)];
    }
}
