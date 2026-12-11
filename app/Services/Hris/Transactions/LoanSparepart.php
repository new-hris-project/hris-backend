<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\Payroll\Rules;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The spare part of a loan (the user, 10-12-2026): a loan type is linked to a salary item (e.g. Loan MOP > Biaya Sparepart), whose
 * amount comes from Salary by Criteria (location and level). The employee gets it every "interval" months while the loan runs
 * ("length" months, empty = the tenor). Set up per loan type, nothing is fixed in the code:
 *  - Waits for SPH = Yes: nothing is paid until the SPH is returned (Loan Application or menu Loan Sparepart > SPH Returned);
 *  - Back Pay = Yes: the months that were due before the first open payroll month are paid at once in that month, in the same item.
 * Loan Sparepart > Extend pays the same amount after the loan ended, up to a new end date.
 * The Salary by Schedule rows that this makes are marked legacy_table = loan_sparepart, legacy_id = "<loan transaction id>|<kind>|<uuid>".
 */
class LoanSparepart
{
    public const TABLE = 'loan_sparepart';

    public function __construct(private PayrollLock $payroll)
    {
    }

    /** The spare part setting of a loan type, or null when it has none or it is switched off. */
    public static function setting(?array $type): ?array
    {
        $code = (string) ($type['kode_komponen_gaji_jadwal'] ?? '');
        if ($code === '' || ($type['jadwal_sparepart'] ?? '') === 'Not scheduled' || ($type['status_sparepart'] ?? '') === 'Inactive') {
            return null;
        }

        return ['code' => $code, 'every' => max(1, (int) ($type['interval_jadwal'] ?? 0)), 'months' => (int) ($type['bulan_jadwal'] ?? 0),
            'sph' => ($type['sparepart_sph'] ?? '') === 'Yes', 'back' => ($type['sparepart_back_pay'] ?? 'Yes') !== 'No'];
    }

    /** First and last month (YYYY-MM) of the spare part of a loan. */
    public static function range(array $set, array $loan): array
    {
        $first = substr((string) $loan['effective_date'], 0, 7);
        $months = $set['months'] ?: max(1, (int) $loan['tenor']);

        return [$first, Rules::month($first, $months - 1)];
    }

    /**
     * Starts the spare part: from the month of $from (or the first month of the loan) on, moved past the months whose payroll of
     * the employee is posted; the earlier months that were due are paid at once in that month when Back Pay = Yes.
     *
     * @return list<int> the Salary by Schedule ids
     */
    public function start(int $loanId, array $set, array $loan, object $employee, object $user, ?string $from = null): array
    {
        [$first, $last] = self::range($set, $loan);
        $pd = app(PayrollData::class)->load([(int) $employee->id], substr($first, 0, 4));
        $amount = (new Engine($pd))->scheduleCriteriaAmount($pd->employee((int) $employee->id, $first), $set['code'], $first);
        if ($amount === null) {
            return [];
        }
        $pay = max($first, substr($from ?? $first, 0, 7));
        $posted = $this->payroll->posted((int) $employee->id, $pay);
        while (in_array($pay, $posted, true)) {
            $pay = Rules::month($pay, 1);
        }
        $missed = 0;
        $next = null;
        for ($m = $first; $m <= $last; $m = Rules::month($m, $set['every'])) {
            if ($m < $pay) {
                $missed++;
            } elseif ($next === null) {
                $next = $m;
            }
        }
        // an older schedule of the same item (e.g. the spare part of the previous loan) ends the month before this one starts,
        // unless a posted payroll already paid it after that (the user, 11-12-2026); Unpost of the loan gives its end back
        $ender = app(ScheduleEnd::class);
        foreach ($ender->older((int) $employee->id, $set['code'], Rules::first($first)) as $old) {
            try {
                $ender->end($old, Rules::last(Rules::month($first, -1)), $user, 'A new spare part starts with loan '.$loan['ref'], $loanId);
            } catch (\App\Http\Controllers\Hris\HrisStop) {
                // it stays: the new spare part is then not made (below), as before
            }
        }
        if ($this->taken((int) $employee->id, $set['code'], Rules::first($first), Rules::last($last))) {
            return [];
        }
        $ids = [];
        if ($next !== null) {
            $ids[] = $this->schedule($loanId, 'run', $employee, $user, $set['code'], $amount, $set['every'], Rules::first($next), Rules::last($last), $loan['ref']);
        }
        if ($missed > 0 && $set['back']) {
            $ids[] = $this->schedule($loanId, 'back', $employee, $user, $set['code'], Q::mul($amount, (string) $missed), 1, Rules::first($pay), Rules::last($pay), $loan['ref'].' back pay '.$missed.' month(s)');
        }

        return $ids;
    }

    /** Extends the spare part of a loan after its last month up to $to; the same amount and interval. @return list<int> */
    public function extend(int $loanId, object $employee, object $user, string $to, string $ref): array
    {
        $last = $this->rows($loanId)->where('t.employee_id', $employee->id)->orderByDesc('t.effective_to')->first(['t.id', 't.effective_date', 't.effective_to']);
        if (! $last) {
            throw new \DomainException('This loan has no spare part yet.');
        }
        if ($to <= $last->effective_to) {
            throw new \DomainException('The new end date must be after '.$last->effective_to.', the end of the spare part now.');
        }
        $line = DB::connection('hris')->table('transaction_lines')->where('transaction_id', $last->id)->orderBy('line_no')->first(['item_code', 'quantity', 'amount_encrypted']);
        $amount = app(SalaryVault::class)->open(SalaryVault::purpose('transaction_lines.amount', $employee->id), $line->amount_encrypted);
        $every = max(1, (int) $line->quantity);
        // the next month that is due after the end, counted from the start of that schedule
        $m = substr($last->effective_date, 0, 7);
        while ($m <= substr($last->effective_to, 0, 7)) {
            $m = Rules::month($m, $every);
        }
        if (Rules::first($m) > $to) {
            throw new \DomainException('Nothing is due up to '.$to.': the next month of the spare part is '.$m.'.');
        }

        return [$this->schedule($loanId, 'ext', $employee, $user, $line->item_code, Q::n($amount), $every, Rules::first($m), $to, $ref.' extended')];
    }

    /** Removes the given Salary by Schedule rows (Unpost). */
    public static function remove(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }
        $db = DB::connection('hris');
        $db->table('transaction_lines')->whereIn('transaction_id', $ids)->delete();
        $db->table('transactions')->whereIn('id', $ids)->where('type', '/salary_by_schedule')->where('legacy_table', self::TABLE)->delete();
    }

    /** The posted payroll months that already paid these rows: they cannot be removed then. */
    public function paidBy(int $employee, array $ids): ?string
    {
        $from = DB::connection('hris')->table('transactions')->whereIn('id', array_map('intval', $ids))->min('effective_date');
        $periods = $from === null ? [] : $this->payroll->posted($employee, substr((string) $from, 0, 7));

        return $periods ? 'Payroll '.implode(', ', $periods).' is already posted with this spare part. Unpost that payroll first.' : null;
    }

    /** The posted regular and extended spare part rows of a loan (not its back pay). */
    private function rows(int $loanId)
    {
        return DB::connection('hris')->table('transactions as t')->where('t.type', '/salary_by_schedule')->where('t.legacy_table', self::TABLE)->where('t.status', 'Posted')
            ->where(fn ($q) => $q->where('t.legacy_id', 'like', $loanId.'|run|%')->orWhere('t.legacy_id', 'like', $loanId.'|ext|%'))->lockForUpdate();
    }

    private function taken(int $employee, string $code, string $from, string $to): bool
    {
        return DB::connection('hris')->table('transaction_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->where('t.type', '/salary_by_schedule')
            ->where('t.employee_id', $employee)->where('t.status', '<>', 'Canceled')->where('l.item_code', $code)->where('t.effective_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('t.effective_to')->orWhere('t.effective_to', '>=', $from))->lockForUpdate()->exists();
    }

    private function schedule(int $loanId, string $kind, object $employee, object $user, string $code, $amount, int $every, string $from, string $to, string $ref): int
    {
        $vault = app(SalaryVault::class);
        $fields = ['kode_komponen_gaji' => $code, 'tanggal_awal' => $from, 'tanggal_akhir' => $to, 'interval_per_periode' => (string) $every, 'upah_per_periode' => Q::text($amount)];
        $now = HrisTime::now();
        $db = DB::connection('hris');
        $id = $db->table('transactions')->insertGetId([
            'type' => '/salary_by_schedule', 'employee_id' => $employee->id, 'company_code' => $employee->company_code, 'location_code' => $employee->physical_location_code,
            'department_code' => $employee->department_code, 'job_level_code' => $employee->job_level_code, 'transaction_date' => $from, 'effective_date' => $from, 'effective_to' => $to,
            'description' => 'Loan '.$ref, 'legacy_table' => self::TABLE, 'legacy_id' => $loanId.'|'.$kind.'|'.Str::uuid(),
            'data' => json_encode((object) $vault->sealJson($fields, SalaryVault::purpose('transactions.data', $employee->id), config('hris.salary_fields')), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'status' => 'Posted', 'created_at' => $now, 'created_by' => $user->id, 'approved_at' => $now, 'approved_by' => $user->id, 'posted_at' => $now, 'posted_by' => $user->id,
        ]);
        $db->table('transaction_lines')->insert(['transaction_id' => $id, 'line_no' => 1, 'item_code' => $code, 'quantity' => $every, 'effective_from' => $from, 'effective_to' => $to,
            'amount_encrypted' => $vault->seal(SalaryVault::purpose('transaction_lines.amount', $employee->id), $fields['upah_per_periode'])]);

        return $id;
    }
}
