<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\Payroll\Rules;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Loan. Posting makes the loan in employee_loans. Unposting keeps that row: a loan only counts while its transaction is
 * Posted, and posting again writes the same row again. Amounts are calculated as decimals, never as floats.
 */
class LoanModule extends Module
{
    public function prepare(array $data, ?object $employee = null): array
    {
        $data['tenor'] = $data['tenor'] === '' ? '1' : $data['tenor'];
        // always the loan amount / tenor; the form cannot change it (UAT 09-12-2026). Whole rupiah, rounded down as the payroll of the old HRIS (the user, 10-12-2026);
        // the last installment is the rest of the loan (LoanSchedule)
        if (preg_match('/^[1-9]\d{0,11}$/', $data['tenor']) && is_numeric($data['total'])) {
            $data['amount_per_month'] = Q::text(Q::floor(Q::div($data['total'], $data['tenor'])));
        }

        return $data;
    }

    public function problems(array $data, object $employee, ?int $id): array
    {
        $out = [];
        if ($this->policies->value('loan', 'multi') !== 'Yes' && $this->hasLoan($employee, $id)) {
            $out['loan_type'] = 'This employee already has an active loan (Loan Policy).';
        }

        return $out;
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        $vault = app(SalaryVault::class);
        $seal = fn (string $column, string $amount) => $vault->seal(SalaryVault::purpose('employee_loans.'.$column, $employee->id), $amount);
        $values = [
            'employee_id' => $employee->id, 'loan_type_code' => $data['loan_type'], 'handover_date' => $data['handover_date'] === '' ? null : $data['handover_date'],
            'first_installment_period' => substr($data['effective_date'], 0, 7), 'principal_amount_encrypted' => $seal('principal_amount', $data['total']),
            'original_tenor' => $data['tenor'], 'tenor' => $data['tenor'], 'installment_amount_encrypted' => $seal('installment_amount', $data['amount_per_month']),
        ];
        $db = DB::connection('hris');
        $loan = $db->table('employee_loans')->where('transaction_id', $row->id)->lockForUpdate()->first(['id', 'version']);
        if ($loan) {
            $db->table('employee_loans')->where('id', $loan->id)->update($values + ['version' => $loan->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);

            return ['loan_id' => $loan->id] + $this->schedule($row, $data, $employee, $user);
        }

        return ['loan_id' => $db->table('employee_loans')->insertGetId($values + ['transaction_id' => $row->id, 'created_at' => HrisTime::now(), 'created_by' => $user->id])]
            + $this->schedule($row, $data, $employee, $user);
    }

    /** Unpost removes the Salary by Schedule that Disburse made (the loan row stays, see above). */
    public function unpost(object $row, array $data, array $undo, object $user): void
    {
        if (! empty($undo['schedule_id'])) {
            $db = DB::connection('hris');
            $db->table('transaction_lines')->where('transaction_id', $undo['schedule_id'])->delete();
            $db->table('transactions')->where('id', $undo['schedule_id'])->where('type', '/salary_by_schedule')->delete();
        }
    }

    /**
     * The spare part of a loan type, as the old HRIS (Loan Type › Sparepart Setting: salary item, interval, length, Schedule,
     * Status; UAT 09-12-2026). Disburse posts a Salary by Schedule of that item from the first installment month, every
     * "interval" months, for "length" months (empty = the tenor of the loan). The amount is the Salary by Criteria of the item
     * with Schedule = Yes for the employee (e.g. C1 Kalbar). Nothing when the setting is off or incomplete, when the criteria
     * give the employee nothing, or when the employee already has that item in those months. @return array{schedule_id?:int}
     */
    private function schedule(object $row, array $data, object $employee, object $user): array
    {
        $type = $this->master('/tipe_pinjaman', (string) $data['loan_type']) ?? [];
        $code = (string) ($type['kode_komponen_gaji_jadwal'] ?? '');
        $every = (int) ($type['interval_jadwal'] ?? 0) ?: 1;
        $months = (int) ($type['bulan_jadwal'] ?? 0) ?: (int) $data['tenor'];
        if ($code === '' || ($type['jadwal_sparepart'] ?? '') === 'Not scheduled' || ($type['status_sparepart'] ?? '') === 'Inactive' || $months < 1) {
            return [];
        }
        $first = substr($data['effective_date'], 0, 7);
        $pd = app(PayrollData::class)->load([(int) $employee->id], substr($first, 0, 4));
        $amount = (new Engine($pd))->scheduleCriteriaAmount($pd->employee((int) $employee->id, $first), $code, $first);
        if ($amount === null) {
            return [];
        }
        $from = Rules::first($first);
        $to = Rules::last(Rules::month($first, $months - 1));
        $db = DB::connection('hris');
        $had = $db->table('transaction_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->where('t.type', '/salary_by_schedule')
            ->where('t.employee_id', $employee->id)->where('t.status', '<>', 'Canceled')->where('l.item_code', $code)->where('t.effective_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('t.effective_to')->orWhere('t.effective_to', '>=', $from))->lockForUpdate()->exists();
        if ($had) {
            return [];
        }
        $vault = app(SalaryVault::class);
        $fields = ['kode_komponen_gaji' => $code, 'tanggal_awal' => $from, 'tanggal_akhir' => $to, 'interval_per_periode' => (string) $every, 'upah_per_periode' => Q::text($amount)];
        $now = HrisTime::now();
        $id = $db->table('transactions')->insertGetId([
            'type' => '/salary_by_schedule', 'employee_id' => $employee->id, 'company_code' => $employee->company_code, 'location_code' => $employee->physical_location_code,
            'department_code' => $employee->department_code, 'job_level_code' => $employee->job_level_code, 'transaction_date' => $from, 'effective_date' => $from, 'effective_to' => $to,
            'description' => 'Loan '.($row->number ?? '#'.$row->id),
            'data' => json_encode((object) $vault->sealJson($fields, SalaryVault::purpose('transactions.data', $employee->id), config('hris.salary_fields')), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'status' => 'Posted', 'created_at' => $now, 'created_by' => $user->id, 'approved_at' => $now, 'approved_by' => $user->id, 'posted_at' => $now, 'posted_by' => $user->id,
        ]);
        $db->table('transaction_lines')->insert(['transaction_id' => $id, 'line_no' => 1, 'item_code' => $code, 'quantity' => $every, 'effective_from' => $from, 'effective_to' => $to,
            'amount_encrypted' => $vault->seal(SalaryVault::purpose('transaction_lines.amount', $employee->id), $fields['upah_per_periode'])]);

        return ['schedule_id' => $id];
    }

    public function blocked(object $row, array $data): ?string
    {
        $loan = DB::connection('hris')->table('employee_loans')->where('transaction_id', $row->id)->lockForUpdate()->first(['id', 'eliminated_at'])
            ?? throw new LogicException('A posted loan has no loan record.');
        if ($loan->eliminated_at !== null) {
            return 'This loan is eliminated. Unpost the elimination first.';
        }
        // every change must be reversed; a reversal itself is not a reason to refuse
        $changes = DB::connection('hris')->table('employee_loan_changes')->where('loan_id', $loan->id)->lockForUpdate()->get(['id', 'type', 'reversal_of_id']);
        $reversed = $changes->pluck('reversal_of_id')->filter()->all();
        if ($changes->contains(fn ($c) => $c->type !== 'Reversal' && ! in_array($c->id, $reversed, false))) {
            return 'This loan already has installments or payments. Reverse them first.';
        }

        return $this->paid((int) $row->employee_id, $data['effective_date']);
    }

    private function hasLoan(object $employee, ?int $id): bool
    {
        $ids = $this->others('/employee_loan', $employee, $id)->pluck('id')->all();
        // a loan that was paid off before its end (eliminated) is not active
        $gone = DB::connection('hris')->table('employee_loans')->whereIn('transaction_id', $ids)->whereNotNull('eliminated_at')->lockForUpdate()->pluck('transaction_id')->all();

        return array_diff($ids, $gone) !== [];
    }
}
