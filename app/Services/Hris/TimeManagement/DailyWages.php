<?php

namespace App\Services\Hris\TimeManagement;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;

/**
 * Daily wages (the user, 11-12-2026; findings image38-40).
 * - A salary item set in Attendance Payment is paid per day: days with a paid attendance status in the cut-off period of the
 *   company x the rate of the employee (the amount of that item in the salary package of the month: individual or by criteria).
 * - The cut-off day of a company: period 2026-11 with cut-off 16 is 16-10-2026 to 15-11-2026; cut-off 1 is the calendar month.
 *   A company without its own day uses the cut-off day of the payroll policy.
 * - Daily Wages Calculation saves the result per employee, period and item; the monthly payroll pays the active results and
 *   never the monthly amount of a daily item. A month with a processed or posted payroll is not calculated again.
 */
class DailyWages
{
    public function __construct(private AttendanceStatus $status, private SalaryVault $vault, private PayrollLock $lock, private PolicyService $policies)
    {
    }

    private function db()
    {
        return DB::connection('hris');
    }

    /** @return array<string, string[]> item => the paid statuses, of the active daily items */
    public function items(): array
    {
        $out = [];
        // an item set to Monthly in the salary item master does not read the attendance (the user, 14-12-2026)
        $monthly = [];
        foreach ($this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', 'Active')->get(['record_key', 'data']) as $m) {
            if ((json_decode((string) $m->data, true)['value_type'] ?? '') === 'Monthly') {
                $monthly[(string) $m->record_key] = true;
            }
        }
        foreach ($this->db()->table('daily_items')->where('is_active', true)->orderBy('item_code')->pluck('item_code') as $c) {
            if (! isset($monthly[(string) $c])) {
                $out[(string) $c] = [];
            }
        }
        foreach ($this->db()->table('daily_item_statuses')->where('is_active', true)->whereIn('item_code', array_keys($out))->orderBy('status_code')->get(['item_code', 'status_code']) as $s) {
            $out[(string) $s->item_code][] = (string) $s->status_code;
        }

        return $out;
    }

    public function defaultCutoff(): int
    {
        $pay = array_merge(config('hris.policy_default.pay'), array_filter($this->policies->get('pay'), fn ($v) => $v !== null && $v !== ''));

        return min(28, max(1, (int) ($pay['cutoff'] ?? 16) ?: 16));
    }

    /** @return array<string, int> company => cut-off day */
    public function cutoffs(): array
    {
        return $this->db()->table('daily_cutoffs')->pluck('cutoff_day', 'company_code')->map(fn ($d) => (int) $d)->all();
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
     * Calculates the employees (ids, at most a few hundred per call) for the period.
     *
     * @param  array<int, object>  $employees  id, employee_no, company_code, physical_location_code, join_date, resign_date
     * @return array{calculated:int, locked:int, rows:int}
     */
    public function calculate(array $employees, string $period, int $userId): array
    {
        $items = $this->items();
        $out = ['calculated' => 0, 'locked' => 0, 'rows' => 0];
        if (! $items || ! $employees) {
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
            $days = $this->status->days($list, $from, $to);
            foreach ($list as $e) {
                $pack = [];
                foreach ($engine->package((int) $e->id, $period)['items'] as [$code, $amount]) {
                    $pack[(string) $code] = Q::n($amount)->abs();
                }
                $this->db()->transaction(function () use ($e, $period, $from, $to, $items, $pack, $days, $userId, &$out) {
                    $now = HrisTime::now();
                    $kept = [];
                    foreach ($items as $code => $paid) {
                        $rate = $pack[$code] ?? null;
                        if ($rate === null || Q::zero($rate)) {
                            continue;
                        }
                        $dates = [];
                        foreach ($days[(int) $e->id] ?? [] as $d => $day) {
                            if ($day['status'] !== null && in_array($day['status'], $paid, true)) {
                                $dates[$d] = $day['status'];
                            }
                        }
                        $n = count($dates);
                        $purpose = fn (string $col) => SalaryVault::purpose("daily_wage_results.$col", (int) $e->id);
                        $values = ['date_from' => $from, 'date_to' => $to, 'days' => $n, 'rate_encrypted' => $this->vault->seal($purpose('rate_encrypted'), Q::text($rate)),
                            'amount_encrypted' => $this->vault->seal($purpose('amount_encrypted'), Q::text(Q::round(Q::mul($rate, $n)))),
                            'data' => json_encode($dates), 'is_active' => true, 'updated_at' => $now, 'updated_by' => $userId];
                        $old = $this->db()->table('daily_wage_results')->where('employee_id', $e->id)->where('period', $period)->where('item_code', $code)->lockForUpdate()->first(['id', 'version']);
                        if ($old) {
                            $this->db()->table('daily_wage_results')->where('id', $old->id)->update($values + ['version' => $old->version + 1]);
                        } else {
                            $this->db()->table('daily_wage_results')->insert($values + ['employee_id' => $e->id, 'period' => $period, 'item_code' => $code, 'created_at' => $now, 'created_by' => $userId]);
                        }
                        $kept[] = $code;
                        $out['rows']++;
                    }
                    // an item that is no longer daily, or no longer in the package, is not paid from an old result
                    $this->db()->table('daily_wage_results')->where('employee_id', $e->id)->where('period', $period)->where('is_active', true)
                        ->when($kept, fn ($q) => $q->whereNotIn('item_code', $kept))->update(['is_active' => false, 'updated_at' => $now, 'updated_by' => $userId]);
                });
                $out['calculated']++;
            }
        }

        return $out;
    }

    /** @return array{rate:string, amount:string} */
    public function open(object $row): array
    {
        $p = fn (string $col) => SalaryVault::purpose("daily_wage_results.$col", (int) $row->employee_id);

        return ['rate' => (string) $this->vault->open($p('rate_encrypted'), $row->rate_encrypted), 'amount' => (string) $this->vault->open($p('amount_encrypted'), $row->amount_encrypted)];
    }
}
