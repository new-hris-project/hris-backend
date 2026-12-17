<?php

namespace App\Services\Hris\Transactions;

/**
 * Other Income & Deduction: Editable items for one payroll month. The performance allowance (TP) can also be uploaded
 * here; that amount replaces the calculated one, so there is only one per employee and month.
 */
class OtherIncomeModule extends Module
{
    private const WHERE = ['Individual' => 'Individual Salary Changes', 'Items by Criteria' => 'Salary by Criteria', 'Items by Schedule' => 'Salary by Schedule'];

    public function problems(array $data, object $employee, ?int $id): array
    {
        $code = $data['kode_komponen_gaji'];
        $item = $this->master('/komponen_gaji', $code) ?? [];
        $method = (string) ($item['metode'] ?? '');
        $tp = $code === $this->policies->value('pay', 'tp_code');
        // an item calculated by THR (T01, T04 ...): the amount of the THR month replaces the formula of THR & Bonus for this employee, 0 =
        // no THR (the user, 13-12-2026: "diupload nol saja tanpa merubah setup THR"); the monthly payroll never pays it (Engine::monthly)
        $thr = strcasecmp((string) ($item['sistem'] ?? ''), 'THR') === 0;
        $amount = (string) ($data['upah'] ?? '');
        if ($amount === '' || str_starts_with(ltrim($amount), '-') || (! $thr && ! preg_match('/[1-9]/', $amount))) {
            return ['upah' => $thr ? 'Use 0 or a number above 0.' : 'Use a number above 0.'];
        }
        if ($thr) {
            return [];
        }
        // only Editable items, THR items and the performance allowance (the user, O-30, 17-12-2026): an Individual item is never
        // uploaded, also not with Monthly Upload Replaces = Yes (retired; Other Income posted before keeps replacing, PayrollData)
        if ($method !== 'Editable' && ! $tp) {
            $system = (string) ($item['sistem'] ?? '');
            if ($system === '' && strcasecmp($method, 'Individual') === 0) {
                return ['kode_komponen_gaji' => "$code is an Individual item: change it with Individual Salary Changes."];
            }
            $use = $system !== '' ? ": it is calculated by $system" : (isset(self::WHERE[$method]) ? ': use '.self::WHERE[$method] : '');

            return ['kode_komponen_gaji' => "$code is not an Editable item$use."];
        }
        if ($tp) {
            $other = $this->others('/ScreenSalaryAdjustment', $employee, $id)->where('period', $data['periode'])->get(['data'])
                ->contains(fn ($o) => (json_decode($o->data, true)['kode_komponen_gaji'] ?? '') === $code);
            if ($other) {
                return ['kode_komponen_gaji' => "This employee already has $code for {$data['periode']}. Cancel that record first."];
            }
        }
        // an employee who left before the month is paid only after Monthly Salary Terminated Employee put him in that month
        // (a wrong employee ID must not pay someone who left; the user, 12-12-2026). One who joined in the month before is
        // still paid with this month (cut-off).
        $resign = (string) ($employee->resign_date ?? '');
        $p = (string) $data['periode'];
        if ($resign !== '' && $resign < $p.'-01' && (string) ($employee->join_date ?? '') < date('Y-m-01', strtotime($p.'-01 -1 month'))
            && ! \Illuminate\Support\Facades\DB::connection('hris')->table('transactions')->where('type', '/terminated_salary')->where('employee_id', $employee->id)
                ->where('period', $p)->where('status', 'Posted')->exists()) {
            return ['periode' => 'This employee left on '.date('d-m-Y', strtotime($resign)).'. Process him first in Monthly Salary Terminated Employee for '.$p.', or pay with Mantan Pegawai.'];
        }
        // after leaving only the items of the salary template of the resign month are paid (findings A2-29, 16-12-2026)
        if ($resign !== '' && $resign < $p.'-01' && ($items = \App\Services\Hris\Payroll\TerminatedPay::items((int) $employee->id, substr($resign, 0, 10))) !== null && ! in_array($code, $items, true)) {
            return ['kode_komponen_gaji' => "$code is not in the salary template of this employee in the resign month."];
        }
        $paid = $this->paid((int) $employee->id, $data['periode'], $data['periode']);

        return $paid ? ['periode' => $paid] : [];
    }

    public function blocked(object $row, array $data): ?string
    {
        return $this->paid((int) $row->employee_id, $data['periode'], $data['periode']);
    }

    /** The text the Monthly Salary Editor writes in the description of its records. */
    public const EDITOR = 'Monthly Salary Editor';

    /**
     * The Monthly Salary Editor changes one employee while the month is Processed, without ungenerate (the user, 14-12-2026);
     * the screen calculates that employee again at once, and Post calculates again anyway. A posted month stays locked.
     */
    public function payrollLocked(int $employee, array $data, array $t, string $name, string $what): ?string
    {
        if (trim((string) ($data['deskripsi'] ?? '')) === self::EDITOR && preg_match('/^\d{4}-\d\d$/', (string) ($data['periode'] ?? ''))) {
            $months = app(\App\Services\Hris\PayrollMonthLock::class)->employee($employee, $data['periode'], $data['periode']);
            if ($months && ! in_array('Posted', $months, true)) {
                return null;
            }
        }

        return parent::payrollLocked($employee, $data, $t, $name, $what);
    }

}
