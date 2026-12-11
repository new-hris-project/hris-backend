<?php

namespace App\Services\Hris\Bridge;

use App\Services\Hris\PolicyService;
use Illuminate\Support\Facades\DB;

/**
 * The payslip of one employee for one month, for the ESS of the other team (GET hris-ess/payslip, the user, 08-12-2026).
 * The amounts are decrypted here and only for the logged-in employee, so they are no longer copied to the old trn_gaji_final.
 * Gives what the ESS PayslipService gave from trn_gaji_final, with the same rules:
 * - The newest Posted Salary result of that month; without one, the month before (once).
 * - Only take-home-pay lines (the old mst_komponen_gaji.take_home_pay; a code the old table lacks: every kind but Employer).
 * - When the employee joined after the cut-off date of the month before, the take-home-pay lines of all earlier posted months
 *   are added (the old rows had no payment date, so all of them counted).
 * - A component code is shown once: lines with the same code are added together. The totals are those of the month itself.
 * - The bank account: the active account of HRIS, only its last 4 digits.
 * - The position and department of the payslip itself (the posted result), by name (the user, 10-12-2026: the PDF of ESS
 *   showed "-" because the old trn_riwayat_posisi is no longer filled by HRIS).
 */
class EssPayslip
{
    public function __construct(private LegacyPayslipSync $sync, private PolicyService $policies)
    {
    }

    /** @return ?array<string, mixed> null when the employee has no posted payslip in that month or the month before */
    public function forMonth(object $employee, int $year, int $month): ?array
    {
        $posted = $this->sync->posted((int) $employee->id);
        $byMonth = [];
        foreach ($posted as $id => $r) {
            $byMonth[$r->period] = $id;
        }
        $want = sprintf('%04d-%02d', $year, $month);
        $prev = date('Y-m', strtotime("$want-01 -1 month"));
        $id = $byMonth[$want] ?? $byMonth[$prev] ?? null;
        if ($id === null) {
            return null;
        }
        $slip = $posted[$id];
        $day = (int) $this->policies->value('pay', 'cutoff');
        $joined = (string) ($slip->join_date ?? $slip->employee_join ?? '');
        $before = date('Y-m', strtotime($slip->period.'-01 -1 month'));
        $earlier = $joined !== '' && $joined > $this->sync->cutoff($before, $day)
            ? array_filter($posted, fn ($r) => $r->period < $slip->period) : [];

        $components = $this->sync->components();
        $counted = $this->sync->lines([$id => $slip] + $earlier, $components);
        $sides = ['income' => [], 'deduction' => []];
        foreach ($counted as $lines) {
            foreach ($lines['lines'] as $l) {
                if (! $l['thp']) {
                    continue;
                }
                $side = $l['deduction'] ? 'deduction' : 'income';
                $row = &$sides[$side][$l['code']];
                $row ??= ['kode' => $l['code'], 'nama' => $this->name($l['code'], $components), 'upah' => 0];
                $row['upah'] += $l['amount'];
                unset($row);
            }
        }
        ksort($sides['income'], SORT_STRING);
        ksort($sides['deduction'], SORT_STRING);
        $totals = $counted[$id]['totals'];

        return ['periode' => $this->sync->cutoff($slip->period, $day), 'tanggal_posting' => $slip->posted_at ? substr((string) $slip->posted_at, 0, 10) : '',
            'rapel' => 0, 'total_income' => $totals['total_income'], 'total_deduction' => $totals['total_deduction'], 'total_thp' => $totals['total_thp'],
            'income' => array_values($sides['income']), 'deduction' => array_values($sides['deduction']), 'bank' => $this->bank((int) $employee->id),
            'jabatan' => $this->master('/posisi', $slip->job_title_code), 'department' => $this->master('/department', $slip->department_code)];
    }

    private ?array $names = null;

    /** the name of a component: the old table, else the HRIS Salary Item, else the code */
    private function name(string $code, array $components): string
    {
        if (isset($components[mb_strtoupper($code)])) {
            return (string) $components[mb_strtoupper($code)]->nama;
        }
        $this->names ??= DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->pluck('name', 'record_key')->all();

        return (string) ($this->names[$code] ?? $code);
    }

    /** the name of a master record (the code when it has no name), or null without a code */
    private function master(string $collection, ?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return (string) (DB::connection('hris')->table('master_records')->where('collection', $collection)->where('record_key', $code)->value('name') ?: $code);
    }

    /** "<bank> - <holder> ****1234" of the active account, or "-" */
    private function bank(int $employeeId): string
    {
        $a = DB::connection('hris')->table('employee_bank_accounts')->where('employee_id', $employeeId)->where('is_active', 1)->orderByDesc('id')
            ->first(['bank_code', 'account_holder', 'account_last4']);
        if (! $a) {
            return '-';
        }
        $bank = DB::connection('hris')->table('master_records')->where('collection', '/bank')->where('record_key', $a->bank_code)->value('name') ?: $a->bank_code;

        return trim($bank.' - '.$a->account_holder).($a->account_last4 ? ' ****'.$a->account_last4 : '');
    }
}
