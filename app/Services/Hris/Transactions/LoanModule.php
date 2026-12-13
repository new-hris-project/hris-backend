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
        // a subsidized loan type (Loan Type Subsidi Perusahaan / Porsi Karyawan; USER DECISION C, 13-12-2026): "a loan of 10 million
        // with a company subsidy of 50% becomes 5 million". The Loan Amount (total) stays as entered; the loan of the employee is
        // total x employee_share, the share kept here once in the data. The installments, the balance and the payroll deduction
        // are of that part only, so the payroll never splits this loan again (PayrollData::loans).
        $data['employee_share'] = $this->employeeShare((string) ($data['loan_type'] ?? ''));
        $own = self::own($data);
        // two ways (the user, 10-12-2026): By Tenor gives the tenor and the system finds the installment; By Amount gives the
        // installment and the system finds the tenor. Either way the last installment is the rest of the loan (LoanSchedule).
        $data['loan_by'] = ($data['loan_by'] ?? '') === 'By Amount' ? 'By Amount' : 'By Tenor';
        if ($data['loan_by'] === 'By Amount') {
            $amount = (string) ($data['amount_per_month'] ?? '');
            if (preg_match('/^[1-9]\d{0,14}$/', $amount) && $own !== null && Q::pos($own) && Q::cmp($amount, $own) <= 0) {
                $data['tenor'] = Q::text(Q::ceil(Q::div($own, $amount)));
            }

            return $this->sph($data);
        }
        $data['tenor'] = $data['tenor'] === '' ? '1' : $data['tenor'];
        // always the loan amount / tenor; the form cannot change it (UAT 09-12-2026). Whole rupiah, rounded down as the payroll of the old HRIS (the user, 10-12-2026)
        if (preg_match('/^[1-9]\d{0,11}$/', $data['tenor']) && $own !== null) {
            $data['amount_per_month'] = Q::text(Q::floor(Q::div($own, $data['tenor'])));
        }

        return $this->sph($data);
    }

    /** The employee share of a loan type in percent: 100 when the company pays nothing (Loan Type Subsidi Perusahaan 0). */
    private function employeeShare(string $type): string
    {
        $m = $this->master('/tipe_pinjaman', $type) ?? [];
        $co = is_numeric($m['subsidi_perusahaan'] ?? null) ? Q::max(0, (string) $m['subsidi_perusahaan']) : Q::n(0);
        $emp = is_numeric($m['porsi_karyawan'] ?? null) ? Q::max(0, (string) $m['porsi_karyawan']) : Q::n(0);

        return Q::pos($co) ? Q::text(Q::div(Q::mul($emp, 100), Q::add($emp, $co))) : '100';
    }

    /**
     * The loan of the employee (USER DECISION C, 13-12-2026): Loan Amount x employee_share, whole rupiah; the company subsidy is
     * the rest. A loan saved before has no employee_share: its Loan Amount is the loan. Null when the Loan Amount is no number.
     */
    public static function own(array $data): ?string
    {
        if (! is_numeric($data['total'] ?? null)) {
            return null;
        }
        $share = (string) ($data['employee_share'] ?? '');

        return ! is_numeric($share) || Q::cmp($share, 100) === 0 ? Q::text($data['total']) : Q::text(Q::round(Q::pct($data['total'], $share)));
    }

    /** SPH Returned (the user, 10-12-2026): a date means the SPH is returned. */
    private function sph(array $data): array
    {
        $data['sph_returned'] = ($data['sph_date'] ?? '') !== '' ? 'Yes' : (($data['sph_returned'] ?? '') === 'Yes' ? 'Yes' : 'No');

        return $data;
    }

    public function problems(array $data, object $employee, ?int $id): array
    {
        $out = [];
        // UAT 11-12-2026: no loan that starts in a closed payroll month (payroll December open: not November any more)
        if ($closed = app(\App\Services\Hris\PayrollPeriod::class)->beforeOpen($data['effective_date'] ?? null, 'The first deduction period')) {
            $out['effective_date'] = $closed;
        }
        // Loan Type › Allowed Locations / Allowed Job Levels (the user, 12-12-2026: e.g. MOP/HT not for corporate, FKO level E
        // and below); an empty list means any. Checked at save and upload (both go through these problems).
        $type = $this->master('/tipe_pinjaman', (string) ($data['loan_type'] ?? '')) ?? [];
        $list = fn (string $k) => array_values(array_filter(array_map('trim', explode(',', (string) ($type[$k] ?? ''))), fn ($x) => $x !== ''));
        if (($locs = $list('allowed_locations')) && ! in_array((string) $employee->physical_location_code, $locs, true)) {
            $out['loan_type'] = 'This loan type is not for work location '.($employee->physical_location_code ?: '-').' (Loan Type › Allowed Locations).';
        } elseif (($lvls = $list('allowed_levels')) && ! in_array((string) $employee->job_level_code, $lvls, true)) {
            $out['loan_type'] = 'This loan type is not for job level '.($employee->job_level_code ?: '-').' (Loan Type › Allowed Job Levels).';
        }
        if (! isset($out['loan_type']) && $this->policies->value('loan', 'multi') !== 'Yes' && $this->hasLoan($employee, $id)) {
            $out['loan_type'] = 'This employee already has an active loan (Loan Policy).';
        }
        if (($data['loan_by'] ?? '') === 'By Amount') {
            $amount = (string) ($data['amount_per_month'] ?? '');
            if (! preg_match('/^[1-9]\d{0,14}$/', $amount)) {
                $out['amount_per_month'] = 'Give the installment per month in whole rupiah.';
            } elseif (($own = self::own($data)) !== null && Q::cmp($amount, $own) > 0) {
                $out['amount_per_month'] = 'The installment cannot be more than the loan of the employee (Loan Amount less the company subsidy).';
            }
        }
        if (($own = self::own($data)) !== null && Q::pos($data['total']) && ! Q::pos($own)) {
            $out['total'] = 'The company pays all of this loan type (Loan Type Porsi Karyawan 0): nothing is left to deduct.';
        }
        if (($data['sph_returned'] ?? '') === 'Yes' && ($data['sph_date'] ?? '') === '') {
            $out['sph_date'] = 'Give the date the SPH was returned.';
        }

        return $out;
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        $vault = app(SalaryVault::class);
        $seal = fn (string $column, string $amount) => $vault->seal(SalaryVault::purpose('employee_loans.'.$column, $employee->id), $amount);
        $values = [
            'employee_id' => $employee->id, 'loan_type_code' => $data['loan_type'], 'handover_date' => $data['handover_date'] === '' ? null : $data['handover_date'],
            'first_installment_period' => substr($data['effective_date'], 0, 7), 'principal_amount_encrypted' => $seal('principal_amount', self::own($data)),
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
        LoanSparepart::remove($undo['schedule_ids'] ?? []);
        app(ScheduleEnd::class)->restoreFor((int) $row->id, $user);
    }

    /** The spare part of the loan type (LoanSparepart): started here unless the type waits for the SPH and it is not returned yet. */
    private function schedule(object $row, array $data, object $employee, object $user): array
    {
        $set = LoanSparepart::setting($this->master('/tipe_pinjaman', (string) $data['loan_type']));
        if ($set === null || ($set['sph'] && ($data['sph_returned'] ?? '') !== 'Yes')) {
            return [];
        }

        return ['schedule_ids' => app(LoanSparepart::class)->start((int) $row->id, $set, $data + ['ref' => self::ref($row)], $employee, $user, $set['sph'] ? $data['sph_date'] : null)];
    }

    public static function ref(object $row): string
    {
        return (string) ($row->number ?: '#'.$row->id);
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
        // the SPH and the extensions of the spare part are separate records (menu Loan Sparepart)
        if (DB::connection('hris')->table('transactions')->where('type', '/loan_sparepart')->whereIn('status', ['Approved', 'Posted'])->where('reason_code', (string) $row->id)->lockForUpdate()->exists()) {
            return 'This loan has a posted Loan Sparepart (SPH Returned or Extend). Unpost that first.';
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
