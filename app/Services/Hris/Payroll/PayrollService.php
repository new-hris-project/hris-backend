<?php

namespace App\Services\Hris\Payroll;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Offboarding;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;

/**
 * Monthly Salary and THR: Generate → Post → Transfer → Payment, and back. Every method runs in one database transaction
 * that reads the newest data (HrisController::fresh), because it reads after it waited for the locks.
 * The employees are always locked first and the run after them, as in the transactions, so a salary decision is never
 * posted or unposted while the payroll that uses it is calculated. Results are replaced by a new revision, never deleted.
 */
class PayrollService
{
    public const OPEN = ['Processed', 'Posted'];

    /** The statuses of a payment that is still prepared or paid (not canceled). */
    public const ACTIVE = ['Prepared', 'Paid', 'Not paid'];

    public const NO_SALARY = 'No salary data: no basic salary and no posted Salary Decision up to this month. The payroll is not processed; post a Salary Decision first.';

    /** @var array<int, array{employee_no:string, message:string}> employees whose calculation failed in the last generate */
    public array $errors = [];

    public function __construct(private PayrollData $data, private SalaryVault $vault, private EmployeeScope $scope, private ModuleStore $modules)
    {
    }

    /**
     * Calculates the results that are not posted yet. Posted results stay as they are.
     *
     * @param  string[]  $companies  @param string[]|null $numbers employee IDs, null = everyone of the companies
     * With a limit only that many employees after the employee id $after are done; the third value is the id to continue
     * after, or null when everyone is done. Each part is calculated and saved on its own.
     *
     * @return array{0:object, 1:int, 2:?int} the run, the number of results and where to continue
     */
    public function generate(object $user, string $type, string $code, string $period, array $companies, ?array $numbers, int $after = 0, ?int $limit = null, ?string $cutoff = null, array $opt = []): array
    {
        $setup = $type === 'THR' ? $this->setup($code) : null;
        // only who can be in this payroll, not every employee of the years (19,000 in 2026: the THR went through all of them in parts of 200;
        // the user, 13-12-2026: "jgn semua hal dilakukan terhadap 19 ribu data"): who has not left, who left from 12 months before the month
        // (a carried salary, a THR or bonus of a leaver), who is in Monthly Salary Terminated Employee for the month, and who already has a result
        $since = (new \DateTimeImmutable($period.'-01'))->modify('-12 months')->format('Y-m-d');
        $all = $this->scope->employees($user)->when($numbers !== null, fn ($q) => $q->whereIn('employees.employee_no', $numbers))->where('employees.id', '>', $after)
            ->when($numbers === null, fn ($q) => $q->where(fn ($w) => $w->whereNull('employees.resign_date')->orWhere('employees.resign_date', '>=', $since)
                ->orWhereIn('employees.id', fn ($s) => $s->select('employee_id')->from('transactions')->where('type', '/terminated_salary')->where('status', 'Posted')->where('period', $period))
                ->orWhereIn('employees.id', fn ($s) => $s->select('r.employee_id')->from('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')
                    ->where('p.type', $type)->where('p.code', $code)->where('p.period', $period)->where('r.status', '<>', 'Replaced'))))
            ->orderBy('employees.id')->when($limit !== null, fn ($q) => $q->limit($limit + 1))->pluck('employees.id')->all();
        $next = $limit !== null && count($all) > $limit ? $all[$limit - 1] : null;
        $this->inOrder($type, $period);
        $ids = $this->lock($limit !== null ? array_slice($all, 0, $limit) : $all);
        $run = $this->run($type, $code, $period, $user);
        $this->mayChange($run, $numbers === null ? null : $ids);
        // a month whose employees are all posted is finished: Generate there added the new employees of a later month (user, 03-12-2026)
        // Generate of chosen employees still works for those of them who are not posted, e.g. one employee who was unposted and
        // ungenerated in a posted month (the user, 10-12-2026)
        $chosenOpen = fn () => $this->scope->employees($user)->whereIn('employees.employee_no', $numbers)
            ->whereNotIn('employees.id', fn ($q) => $q->select('employee_id')->from('payroll_results')->where('run_id', $run->id)->where('status', 'Posted'))->exists();
        if ($after === 0 && $run->status === 'Posted' && $this->results($run)->exists() && ($numbers === null || ! $chosenOpen())) {
            throw new HrisStop(409, 'POSTED', 'Every employee of this month is posted. Generate is not possible; unpost the month first if it must be calculated again.');
        }
        if ($setup !== null) {
            $setup['cutoff'] = $this->cutoff($run, $setup, $cutoff);
            // the choices of THR Process Entry (Service Period by Month or by Date, PPh), kept with the run for Post (the user, 06-12-2026)
            $setup['opt'] = $opt ?: ($run->settings_encrypted ? $this->runOpt($run) : []);
        }
        $salaryCut = $setup === null ? $this->salaryCutoff($run, $cutoff) : null;
        // back to the Payroll Policy: the old date of this month must not be read as its own cut-off by load() (the user, 17-12-2026)
        if ($setup === null && $salaryCut === null && $run->cutoff_date) {
            $this->db()->table('payroll_runs')->where('id', $run->id)->update(['cutoff_date' => null]);
            $run->cutoff_date = null;
        }
        $this->data->load($ids, substr($period, 0, 4));
        if ($salaryCut !== null) {
            $this->data->cutoffDate($salaryCut);
        }
        $engine = new Engine($this->data);
        $thr = new Thr($this->data, $engine);
        $current = $this->db()->table('payroll_results')->where('run_id', $run->id)->where('status', '<>', 'Replaced')->whereIn('employee_id', $ids)->lockForUpdate()->get()->keyBy('employee_id');
        // per employee (A4-11, 17-12-2026): an employee whose own later month has results is not calculated again here
        $laterOf = $type === 'Salary' && config('hris.payroll_in_order', true) ? $this->laterResults($period, $ids) : [];
        $n = 0;
        foreach ($ids as $id) {
            $old = $current[$id] ?? null;
            $e = $this->data->employee($id, $period);
            // an employee who moved to another company still has the old result: it is replaced too
            $mine = in_array($e['company'], $companies, true) || ($old && in_array($old->company_code, $companies, true));
            if (! $mine || ($old && $old->status === 'Posted')) {
                continue;
            }
            if (isset($laterOf[$id])) {
                $this->errors[] = ['employee_no' => $e['no'], 'message' => self::month($laterOf[$id]).' already has results for this employee: ungenerate that month first.'];

                continue;
            }
            // no salary data (no basic salary and no posted Salary Decision up to the month): not processed (the user, 12-12-2026)
            if ($type !== 'THR' && in_array($e['company'], $companies, true) && $this->data->rules->eligible($e, $period) && ! $this->data->hasSalary($id, $period)) {
                $this->errors[] = ['employee_no' => $e['no'], 'message' => self::NO_SALARY];
                $this->replace($old, $user);

                continue;
            }
            // an employee whose calculation fails is reported and the others go on (Message Error of the screen, 03-12-2026)
            try {
                $totals = match (true) {
                    ! in_array($e['company'], $companies, true) => null,
                    $type === 'THR' => $thr->calculate($id, $period, $setup),
                    // an employee who left before the month is calculated only when Monthly Salary Terminated Employee put him in (12-12-2026)
                    default => $this->data->rules->eligible($e, $period) || $this->data->terminatedPay($id, $period) ? $engine->calculate($id, $period) : null,
                };
            } catch (HrisStop $x) {
                $this->errors[] = ['employee_no' => $e['no'], 'message' => $x->getMessage()];

                continue;
            } catch (\Throwable $x) {
                $this->errors[] = ['employee_no' => $e['no'], 'message' => 'The calculation failed ('.class_basename($x).'). Check the salary, template and masters of this employee.'];

                continue;
            }
            $this->replace($old, $user);
            if ($totals !== null) {
                $this->save($run, $e, $totals, 'Processed', $user);
                $n++;
            }
        }
        $this->touch($run, $user, ['engine_version' => Engine::VERSION, 'cutoff_date' => $setup['cutoff'] ?? $salaryCut, 'settings_encrypted' => $this->settings($run, $setup)]);

        return [$this->get($run->id), $n, $next];
    }

    /**
     * Posts results. They are calculated again first, so changes after Generate count, as on port 3100.
     *
     * @param  int[]|null  $employees
     */
    public function post(object $user, object $run, ?array $employees): int
    {
        [$run, $rows] = $this->open($user, $run, $employees, 'Processed');
        $this->data->load($rows->pluck('employee_id')->all(), substr($run->period, 0, 4));
        if ($run->type !== 'THR' && $run->cutoff_date) {
            $this->data->cutoffDate(substr((string) $run->cutoff_date, 0, 10));
        }
        $engine = new Engine($this->data);
        $thr = new Thr($this->data, $engine);
        $setup = $run->type === 'THR' ? $this->setup($run->code) : null;
        // the cut-off date given at Generate
        if ($setup !== null && $run->cutoff_date) {
            $setup['cutoff'] = substr((string) $run->cutoff_date, 0, 10);
        }
        if ($setup !== null) {
            $setup['opt'] = $this->runOpt($run);
        }
        $gone = [];
        $paidBySalary = [];
        $same = [];
        foreach ($rows as $old) {
            $e = $this->data->employee($old->employee_id, $run->period);
            if ($run->type === 'THR') {
                $thr->keepBase($this->totals($old));
            }
            $totals = $run->type === 'THR' ? $thr->calculate($old->employee_id, $run->period, $setup)
                : ($this->data->rules->eligible($e, $run->period) && $this->data->hasSalary($old->employee_id, $run->period) ? $engine->calculate($old->employee_id, $run->period) : null);
            if ($totals === null) {
                $gone[] = $e['no'];

                continue;
            }
            if ($run->type === 'THR' && (! empty($totals['loans']) || ($totals['pay'] ?? 'Cash') === 'Monthly')) {
                $paidBySalary[] = $old->employee_id;
            }
            // the same result as at Generate: only the status changes (as Unpost); a new revision only when something changed
            // since Generate (Post of 3,201 employees took 45 s, the user 09-12-2026)
            if ($run->type !== 'THR' && $this->same($old, $e, $totals)) {
                $same[] = $old->id;

                continue;
            }
            $this->replace($old, $user);
            $id = $this->save($run, $e, $totals, 'Posted', $user);
            if ($run->type === 'THR') {
                $this->loanPayments($run, $id, (int) $old->employee_id, $totals, $user);
            }
        }
        $now = HrisTime::now();
        foreach (array_chunk($same, 1000) as $part) {
            $this->db()->table('payroll_results')->whereIn('id', $part)->update(['status' => 'Posted', 'posted_at' => $now, 'posted_by' => $user->id,
                'version' => DB::raw('version + 1'), 'updated_at' => $now, 'updated_by' => $user->id]);
        }
        $this->salaryAfter($paidBySalary, $run->period);
        if ($gone) {
            throw new HrisStop(409, 'NOT_ELIGIBLE', 'No longer in this payroll: '.implode(', ', array_slice($gone, 0, 10)).'. Ungenerate them, or correct the data. Nothing was posted.');
        }
        $this->touch($run, $user, ['engine_version' => Engine::VERSION, 'settings_encrypted' => $this->settings($run, $setup)]);

        return count($rows);
    }

    /**
     * Calculates processed salary results again and keeps them Processed (Monthly Salary Editor, the user 14-12-2026: edit one
     * employee without ungenerate). A posted result is not touched; Post calculates again anyway.
     * @param int[] $employees
     */
    public function recalculate(object $user, object $run, array $employees): int
    {
        if ($run->type !== 'Salary') {
            throw new HrisStop(422, 'TYPE', 'Only a monthly salary is calculated again here.');
        }
        [$run, $rows] = $this->open($user, $run, $employees, 'Processed');
        $this->data->load($rows->pluck('employee_id')->all(), substr($run->period, 0, 4));
        if ($run->cutoff_date) {
            $this->data->cutoffDate(substr((string) $run->cutoff_date, 0, 10));
        }
        $engine = new Engine($this->data);
        foreach ($rows as $old) {
            $e = $this->data->employee($old->employee_id, $run->period);
            if (! $this->data->rules->eligible($e, $run->period) || ! $this->data->hasSalary($old->employee_id, $run->period)) {
                throw new HrisStop(409, 'NOT_ELIGIBLE', 'No longer in this payroll: '.$e['no'].'. Ungenerate this employee, or correct the data.');
            }
            $totals = $engine->calculate($old->employee_id, $run->period);
            if ($this->same($old, $e, $totals)) {
                continue;
            }
            $this->replace($old, $user);
            $this->save($run, $e, $totals, 'Processed', $user);
        }
        $this->touch($run, $user);

        return count($rows);
    }

    /** @param int[]|null $employees */
    public function unpost(object $user, object $run, ?array $employees): int
    {
        [$run, $rows] = $this->open($user, $run, $employees, 'Posted');
        $final = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('p.type', 'Final Tax')->where('r.status', 'Posted')->whereBetween('p.period', [$run->period, substr($run->period, 0, 4).'-12'])
            ->whereIn('r.employee_id', $rows->pluck('employee_id'))->sharedLock()->pluck('e.employee_no')->all();
        if ($final) {
            throw new HrisStop(409, 'BLOCKED', 'PPh21 Final is already processed for '.implode(', ', array_slice($final, 0, 10)).'. Cancel it in PPh21 Final first.');
        }
        $this->thrBeforeSalary($run, $rows->pluck('employee_id')->all());
        $this->laterMonthOpen($run, $rows->pluck('employee_id')->all());
        $this->salaryBeforeNext($run, $rows->pluck('employee_id')->all());
        if ($run->type === 'THR') {
            // a THR that paid a loan or is paid with the salary is part of the monthly payroll from its month: unpost that first
            $linked = $rows->filter(function ($r) {
                $t = $this->totals($r);

                return ! empty($t['loans']) || ($t['pay'] ?? 'Cash') === 'Monthly';
            });
            $this->salaryAfter($linked->pluck('employee_id')->all(), $run->period);
            $this->reverseLoanPayments($rows->pluck('id')->all(), $user);
        }
        $this->db()->table('payroll_results')->whereIn('id', $rows->pluck('id'))->update(['status' => 'Processed', 'posted_at' => null, 'posted_by' => null,
            'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        $this->touch($run, $user);

        return count($rows);
    }

    /** Takes results out of the payroll. The transactions, masters and settings do not change. @param int[]|null $employees */
    public function ungenerate(object $user, object $run, ?array $employees): int
    {
        [$run, $rows] = $this->open($user, $run, $employees, null);
        $this->thrBeforeSalary($run, $rows->pluck('employee_id')->all());
        $this->laterMonthOpen($run, $rows->pluck('employee_id')->all());
        $this->salaryBeforeNext($run, $rows->pluck('employee_id')->all());
        $posted = $rows->where('status', 'Posted')->count();
        if ($posted) {
            throw new HrisStop(409, 'POSTED', "$posted employee(s) are still posted. Unpost them first.");
        }
        foreach ($rows as $r) {
            $this->replace($r, $user);
        }
        // the changes of the Monthly Salary Editor belong to the generated salary: ungenerate cancels them, so a new Generate
        // starts again from the data (the user, 14-12-2026)
        if ($run->type === 'Salary') {
            $this->cancelEditorChanges($run, $rows->pluck('employee_id')->map(fn ($x) => (int) $x)->all(), $user);
        }
        $this->touch($run, $user);

        return count($rows);
    }

    /** Cancels the Other Income & Deduction records that the Monthly Salary Editor wrote for these employees and this month. */
    private function cancelEditorChanges(object $run, array $employees, object $user): void
    {
        $now = HrisTime::now();
        foreach (array_chunk($employees, 500) as $part) {
            $rows = $this->db()->table('transactions')->where('type', '/ScreenSalaryAdjustment')->where('period', $run->period)->whereIn('employee_id', $part)
                ->whereIn('status', ['Open', 'Approved', 'Posted'])->lockForUpdate()->get(['id', 'employee_id', 'data', 'version']);
            foreach ($rows as $t) {
                $d = $this->vault->openJson(json_decode((string) $t->data, true) ?: [], SalaryVault::purpose('transactions.data', $t->employee_id));
                if (trim((string) ($d['deskripsi'] ?? '')) !== \App\Services\Hris\Transactions\OtherIncomeModule::EDITOR) {
                    continue;
                }
                $this->db()->table('transactions')->where('id', $t->id)->update(['status' => 'Canceled', 'canceled_at' => $now, 'canceled_by' => $user->id,
                    'cancel_reason' => 'Ungenerate of the salary '.$run->period, 'version' => (int) $t->version + 1, 'updated_at' => $now, 'updated_by' => $user->id]);
            }
        }
    }

    /**
     * Prepares the payments with the bank account of today. Every result must be posted.
     * A monthly salary is paid per Wage Type (master /wage_type, the user 16-12-2026; before: Upah and Non Upah, 02-12-2026). The
     * main type (lowest payment order, Upah) is paid first and closes the month; each other type (Non Upah, IK) is the income of
     * its salary items and is paid after it, on its own. Every deduction comes from the main type. THR is one part (All).
     */
    public function transfer(object $user, object $run, string $date, ?string $part = null, ?array $employees = null): int
    {
        $part = $this->part($run, $part);
        $other = $this->other($part);
        $chosen = null;
        if ($employees !== null) {
            // chosen employees (the user, 15-12-2026): a posted month, or one already transferred or paid (e.g. one employee calculated
            // again); another type after the main transfer of the month. Who already has a transfer of the part is skipped
            [$run, $ids] = $this->some($user, $run, $employees, $other ? ['Transferred', 'Paid'] : ['Posted', 'Transferred', 'Paid']);
            $done = $this->employeePayments($run, $ids, self::ACTIVE, $part)->pluck('r.employee_id')->all();
            $chosen = array_values(array_diff($ids, $done));
        } elseif ($other) {
            $run = $this->whole($user, $run, ['Transferred', 'Paid']);
            if ($this->partDate($run, $part, 'transfer_date') !== null) {
                throw new HrisStop(409, 'STATUS', 'The '.WageType::name($part).' transfer is already prepared.');
            }
        } else {
            $run = $this->whole($user, $run, ['Posted']);
        }
        if ($run->type === 'THR' && ($this->runOpt($run)['pay'] ?? 'Cash') === 'Monthly') {
            throw new HrisStop(409, 'MONTHLY', 'This THR is paid with the monthly salary (Payment Monthly), so it has no transfer of its own.');
        }
        $rows = $this->results($run)->when($chosen !== null, fn ($q) => $q->whereIn('employee_id', $chosen)->where('payroll_results.status', 'Posted'))->get(['id', 'employee_id', 'totals_encrypted']);
        if ($chosen !== null && $rows->isEmpty()) {
            throw new HrisStop(422, 'EMPTY', 'There is nothing to transfer: the chosen employees are not posted or already have a '.WageType::name($part).' transfer.');
        }
        if ($part !== 'All' && ! $other) {
            // the month keeps the items of each type from its first transfer: a later change of the master does not move a paid amount
            $this->freeze($run, $user);
        }
        $map = $part === 'All' ? [] : $this->partItems($run);
        $today = HrisTime::today();
        $accounts = $this->db()->table('employee_bank_accounts')->whereIn('employee_id', $rows->pluck('employee_id'))->where('is_active', true)->where('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->orderBy('effective_from')->orderBy('id')->get()->keyBy('employee_id');
        $sequence = $this->db()->table('payroll_payments')->where('run_id', $run->id)->selectRaw('result_id, MAX(sequence) n')->groupBy('result_id')->pluck('n', 'result_id');
        $n = 0;
        foreach ($rows as $r) {
            $t = $this->totals($r);
            $a = $accounts[$r->employee_id] ?? null;
            $amount = $part === 'All' ? ($run->type === 'THR' ? Q::sub($t['total'], $t['pph'], $t['loan'] ?? 0) : Q::n($t['thp']))
                : $this->amounts($t, $map)[$part];
            // a part without an amount is not paid (most employees have no Non Upah)
            if ($part !== 'All' && Q::zero($amount)) {
                continue;
            }
            $this->db()->table('payroll_payments')->insert(['run_id' => $run->id, 'result_id' => $r->id, 'sequence' => ($sequence[$r->id] ?? 0) + 1, 'part' => $part,
                'method' => $a === null ? 'No account' : ($a->account_type === 'CASH' ? 'Cash' : 'Transfer'), 'bank_code' => $a?->bank_code, 'account_holder' => $a?->account_holder,
                'account_encrypted' => $a?->account_encrypted, 'account_hash' => $a?->account_hash, 'account_last4' => $a?->account_last4,
                'amount_encrypted' => $this->vault->seal(SalaryVault::purpose('payroll_payments.amount', $r->employee_id), Q::text($amount)),
                'created_at' => HrisTime::now(), 'created_by' => $user->id]);
            $n++;
        }
        if ($chosen !== null) {
            if ($other) {
                if ($this->partDate($run, $part, 'transfer_date') === null) {
                    $this->setPart($run, $user, $part, ['transfer_date' => $date]);
                }
                $this->touch($run, $user, [], true);
            } else {
                $this->touch($run, $user, $run->status === 'Posted' ? ['status' => 'Transferred', 'transfer_date' => $date] : [], true);
            }

            return $n;
        }
        if ($other) {
            $this->setPart($run, $user, $part, ['transfer_date' => $date]);
        }
        $this->touch($run, $user, $other ? [] : ['status' => 'Transferred', 'transfer_date' => $date], true);

        return $n;
    }

    public function cancelTransfer(object $user, object $run, ?string $part = null, ?array $employees = null): int
    {
        if ($employees === null) {
            $this->laterMonthOpen($run);
        }
        $part = $this->part($run, $part);
        $other = $this->other($part);
        if ($employees !== null) {
            [$run, $ids] = $this->some($user, $run, $employees, ['Transferred', 'Paid']);
            $this->laterMonthOpen($run, $ids);
            $paid = $this->employeePayments($run, $ids, ['Paid', 'Not paid'], $part)->distinct()->pluck('e.employee_no')->all();
            if ($paid) {
                throw new HrisStop(409, 'STATUS', 'Cancel the '.WageType::name($part).' payment of '.implode(', ', array_slice($paid, 0, 10)).' first.');
            }
            if ($part !== 'All' && ! $other && ($later = $this->otherParts($run)) && ($nu = $this->employeePayments($run, $ids, self::ACTIVE, $later)->distinct()->pluck('e.employee_no')->all())) {
                throw new HrisStop(409, 'STATUS', 'Cancel the '.$this->names($later).' transfer of '.implode(', ', array_slice($nu, 0, 10)).' first.');
            }
            $pid = $this->paymentIds($run, $ids, ['Prepared'], $part) ?: $this->unready($ids, 'cancel');
            $n = $this->db()->table('payroll_payments')->whereIn('id', $pid)->update(['status' => 'Canceled', 'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
            // the last transfer of the part canceled: the month is back before the transfer
            $left = $this->hasPayments($run, self::ACTIVE, $part);
            if (! $left && $other) {
                $this->setPart($run, $user, $part, ['transfer_date' => null, 'payment_date' => null]);
            }
            $this->touch($run, $user, $left || $other ? [] : ['status' => $this->openStatus($run), 'transfer_date' => null, 'payment_date' => null], true);

            return $n;
        }
        if ($other) {
            $run = $this->whole($user, $run, ['Transferred', 'Paid']);
            if ($this->partDate($run, $part, 'transfer_date') === null || $this->partDate($run, $part, 'payment_date') !== null) {
                throw new HrisStop(409, 'STATUS', $this->partDate($run, $part, 'transfer_date') === null ? 'There is no '.WageType::name($part).' transfer to cancel.' : 'Cancel the '.WageType::name($part).' payment first.');
            }
        } else {
            $run = $this->whole($user, $run, ['Transferred']);
            if ($part !== 'All' && ($done = array_values(array_filter($this->otherParts($run), fn ($p) => $this->partDate($run, $p, 'transfer_date') !== null)))) {
                throw new HrisStop(409, 'STATUS', 'Cancel the '.$this->names($done).' transfer first.');
            }
        }
        $n = $this->payments($run, 'Prepared', $part)->update(['status' => 'Canceled', 'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        if ($other) {
            $this->setPart($run, $user, $part, ['transfer_date' => null]);
        }
        $this->touch($run, $user, $other ? [] : ['status' => 'Posted', 'transfer_date' => null], true);

        return $n;
    }

    public function pay(object $user, object $run, string $date, ?string $part = null, ?array $employees = null): int
    {
        $part = $this->part($run, $part);
        $other = $this->other($part);
        if ($employees !== null) {
            [$run, $ids] = $this->some($user, $run, $employees, ['Transferred', 'Paid']);
            $pid = $this->paymentIds($run, $ids, ['Prepared'], $part) ?: $this->unready($ids, 'pay (prepare the transfer first)');
            $set = fn (array $ids, array $v) => $this->db()->table('payroll_payments')->whereIn('id', $ids)->where('status', 'Prepared')->update($v + ['version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
            $set($this->db()->table('payroll_payments')->whereIn('id', $pid)->where('method', 'No account')->pluck('id')->all(), ['status' => 'Not paid']);
            $held = app(Offboarding::class)->held($ids, date('Y-m-t', strtotime($run->period.'-01')));
            if ($held) {
                $set($this->employeePayments($run, $held, ['Prepared'], $part)->whereIn('pp.id', $pid)->pluck('pp.id')->all(), ['status' => 'Not paid']);
            }
            $n = $set($pid, ['status' => 'Paid', 'payment_date' => $date]);
            // nothing of the part waits any more: the month is paid
            $wait = $this->hasPayments($run, ['Prepared'], $part);
            if (! $wait && $other && $this->partDate($run, $part, 'payment_date') === null) {
                $this->setPart($run, $user, $part, ['payment_date' => $date]);
            }
            $this->touch($run, $user, $wait || $other ? [] : ($run->status === 'Transferred' ? ['status' => 'Paid', 'payment_date' => $date] : []), true);

            return $n;
        }
        if ($other) {
            $run = $this->whole($user, $run, ['Transferred', 'Paid']);
            if ($this->partDate($run, $part, 'transfer_date') === null || $this->partDate($run, $part, 'payment_date') !== null) {
                throw new HrisStop(409, 'STATUS', $this->partDate($run, $part, 'transfer_date') === null ? 'Prepare the '.WageType::name($part).' transfer first.' : 'The '.WageType::name($part).' payment is already confirmed.');
            }
        } else {
            $run = $this->whole($user, $run, ['Transferred']);
        }
        // no active bank account (none, or made inactive to hold the salary): not paid, listed as Not paid (the user, 04-12-2026)
        $this->payments($run, 'Prepared', $part)->where('method', 'No account')->update(['status' => 'Not paid', 'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        // the exit clearance of a leaver is not complete: the final salary is held, listed as Not paid (Form Check List Karyawan Berhenti, the user 05-12-2026)
        $held = app(Offboarding::class)->held($this->results($run)->pluck('employee_id')->all(), date('Y-m-t', strtotime($run->period.'-01')));
        if ($held) {
            $this->payments($run, 'Prepared', $part)->whereIn('result_id', $this->results($run)->whereIn('payroll_results.employee_id', $held)->select('payroll_results.id'))
                ->update(['status' => 'Not paid', 'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        }
        $n = $this->payments($run, 'Prepared', $part)->update(['status' => 'Paid', 'payment_date' => $date, 'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        if ($other) {
            $this->setPart($run, $user, $part, ['payment_date' => $date]);
        }
        $this->touch($run, $user, $other ? [] : ['status' => 'Paid', 'payment_date' => $date], true);

        return $n;
    }

    public function cancelPayment(object $user, object $run, ?string $part = null, ?array $employees = null): int
    {
        if ($employees === null) {
            $this->laterMonthOpen($run);
        }
        $part = $this->part($run, $part);
        $other = $this->other($part);
        if ($employees !== null) {
            [$run, $ids] = $this->some($user, $run, $employees, ['Transferred', 'Paid']);
            $this->laterMonthOpen($run, $ids);
            if ($part !== 'All' && ! $other && ($later = $this->otherParts($run)) && ($nu = $this->employeePayments($run, $ids, self::ACTIVE, $later)->distinct()->pluck('e.employee_no')->all())) {
                throw new HrisStop(409, 'STATUS', 'Cancel the '.$this->names($later).' payment and transfer of '.implode(', ', array_slice($nu, 0, 10)).' first.');
            }
            $pid = $this->paymentIds($run, $ids, ['Paid', 'Not paid'], $part) ?: $this->unready($ids, 'cancel');
            $n = $this->db()->table('payroll_payments')->whereIn('id', $pid)->update(['status' => 'Prepared', 'payment_date' => null, 'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
            // the last payment of the part canceled: the month is back to transferred
            $left = $this->hasPayments($run, ['Paid', 'Not paid'], $part);
            if (! $left && $other) {
                $this->setPart($run, $user, $part, ['payment_date' => null]);
            }
            $this->touch($run, $user, $left || $other ? [] : ($run->status === 'Paid' ? ['status' => 'Transferred', 'payment_date' => null] : []), true);

            return $n;
        }
        if ($other) {
            $run = $this->whole($user, $run, ['Transferred', 'Paid']);
            if ($this->partDate($run, $part, 'payment_date') === null) {
                throw new HrisStop(409, 'STATUS', 'There is no '.WageType::name($part).' payment to cancel.');
            }
        } else {
            $run = $this->whole($user, $run, ['Paid']);
        }
        $this->payments($run, 'Not paid', $part)->update(['status' => 'Prepared', 'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        $n = $this->payments($run, 'Paid', $part)->update(['status' => 'Prepared', 'payment_date' => null, 'version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        if ($other) {
            $this->setPart($run, $user, $part, ['payment_date' => null]);
        }
        $this->touch($run, $user, $other ? [] : ['status' => 'Transferred', 'payment_date' => null], true);

        return $n;
    }

    /** Posted when every result that counts is posted, else Processed. */
    private function openStatus(object $run): string
    {
        $n = $this->results($run)->selectRaw("COUNT(*) n, SUM(payroll_results.status = 'Posted') posted")->first();

        return $n->n > 0 && (int) $n->posted === (int) $n->n ? 'Posted' : 'Processed';
    }

    /**
     * The part of a step: THR is always All; a monthly salary pays the main wage type (Upah) unless another type of the month is
     * asked. The code or the name of the type may be sent ("Non Upah" = NU).
     */
    public function part(object $run, ?string $part): string
    {
        if ($run->type === 'THR') {
            return 'All';
        }
        $code = WageType::code($part) ?? ((string) $part === '' ? $this->mainPart() : null);
        if ($code === null || ! in_array($code, $this->parts($run), true)) {
            throw new HrisStop(422, 'PART', 'This month has no payment of the wage type '.$part.'.');
        }

        return $code;
    }

    /** The code of the main wage type of the Monthly Salary (Upah): it closes the month. */
    public function mainPart(): string
    {
        return WageType::main('Salary') ?? 'UPAH';
    }

    /** A wage type that is paid after the main type (Non Upah, IK). */
    private function other(string $part): bool
    {
        return $part !== 'All' && $part !== $this->mainPart();
    }

    /** The parts of a run in payment order: All for THR; the main wage type and the other types of the month for a Salary run. */
    public function parts(object $run): array
    {
        return $run->type === 'THR' ? ['All'] : array_merge([$this->mainPart()], array_keys($this->partItems($run)));
    }

    /** The other parts of a Salary run (not the main type). */
    private function otherParts(object $run): array
    {
        return array_keys($this->partItems($run));
    }

    private function names(array $parts): string
    {
        return implode(' and ', array_map(fn ($p) => WageType::name($p), $parts));
    }

    /**
     * The other wage types of a Salary run with their income items, in payment order: the items recorded for the month (from its
     * first transfer, or from the migration for the months made before the master: Upah / Non Upah with IK inside Non Upah), else
     * the Salary Item master of today.
     *
     * @return array<string, array<string, true>>
     */
    public function partItems(object $run): array
    {
        if ($run->type === 'THR') {
            return [];
        }
        $main = $this->mainPart();
        $rows = $this->db()->table('payroll_run_parts')->where('run_id', $run->id)->whereNotNull('items')->get(['wage_type', 'items']);
        $out = [];
        if ($rows->isNotEmpty()) {
            $order = array_flip(array_keys(WageType::all()));
            foreach ($rows->sortBy(fn ($r) => [$order[$r->wage_type] ?? PHP_INT_MAX, $r->wage_type])->values() as $r) {
                if ($r->wage_type !== $main) {
                    $out[$r->wage_type] = array_fill_keys(array_map('strval', json_decode((string) $r->items, true) ?: []), true);
                }
            }

            return $out;
        }
        foreach (WageType::types('Salary') as $t) {
            if ($t['code'] !== $main) {
                $out[$t['code']] = $this->typeItems($t['code']);
            }
        }

        return $out;
    }

    /** The codes of the income items of a wage type (master Salary Item). @return array<string, true> */
    public function typeItems(string $type): array
    {
        $codes = [];
        foreach ($this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', '!=', 'Deleted')->get(['collection', 'record_key', 'data']) as $m) {
            $d = $this->vault->openJson(json_decode($m->data, true) ?: [], SalaryVault::purpose('master_records.data', $m->collection.'|'.$m->record_key));
            if (WageType::code((string) ($d['type'] ?? '')) === $type && ($d['iod'] ?? '') !== 'Deduction') {
                $codes[(string) $m->record_key] = true;
            }
        }

        return $codes;
    }

    /** Records the items of each other type of the month at its first transfer (once). */
    private function freeze(object $run, object $user): void
    {
        if ($run->type === 'THR' || $this->db()->table('payroll_run_parts')->where('run_id', $run->id)->whereNotNull('items')->exists()) {
            return;
        }
        WageType::forget();
        foreach ($this->partItems($run) as $code => $items) {
            $this->db()->table('payroll_run_parts')->updateOrInsert(['run_id' => $run->id, 'wage_type' => $code],
                ['items' => json_encode(array_map('strval', array_keys($items))), 'created_at' => HrisTime::now(), 'created_by' => $user->id]);
        }
    }

    /** A date of another part of a run (transfer_date / payment_date). */
    private function partDate(object $run, string $part, string $column): ?string
    {
        return $this->db()->table('payroll_run_parts')->where('run_id', $run->id)->where('wage_type', $part)->value($column);
    }

    private function setPart(object $run, object $user, string $part, array $values): void
    {
        $q = $this->db()->table('payroll_run_parts')->where('run_id', $run->id)->where('wage_type', $part);
        if ((clone $q)->exists()) {
            $q->update($values + ['version' => DB::raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        } else {
            $this->db()->table('payroll_run_parts')->insert($values + ['run_id' => $run->id, 'wage_type' => $part, 'created_at' => HrisTime::now(), 'created_by' => $user->id]);
        }
    }

    /** Is the part of a run paid (the main type: the run is Paid; another type: its payment date)? */
    public function partPaid(object $run, string $part): bool
    {
        return $part === 'All' || ! $this->other($part) ? $run->status === 'Paid' : $this->partDate($run, $part, 'payment_date') !== null;
    }

    /** The parts of a run for the screens: code, name, main, the income items of the part, and the transfer and payment dates. */
    public function partInfo(object $run): array
    {
        if ($run->type === 'THR') {
            return [];
        }
        $dates = $this->db()->table('payroll_run_parts')->where('run_id', $run->id)->get(['wage_type', 'transfer_date', 'payment_date'])->keyBy('wage_type');
        $out = [];
        $items = $this->partItems($run);
        foreach ($this->parts($run) as $p) {
            $main = ! $this->other($p);
            // the income items of the part (the main type: every other item and every deduction)
            $out[] = ['code' => $p, 'name' => WageType::name($p), 'main' => $main, 'items' => $main ? null : array_map('strval', array_keys($items[$p] ?? [])),
                'transfer_date' => $main ? $run->transfer_date : ($dates[$p]->transfer_date ?? null), 'payment_date' => $main ? ($run->status === 'Paid' ? $run->payment_date : null) : ($dates[$p]->payment_date ?? null)];
        }

        return $out;
    }

    /** The codes of the income items of every type other than the main type (master Salary Item; before: the type Non Upah). */
    public function nonWageItems(): array
    {
        $codes = [];
        foreach (WageType::types('Salary') as $t) {
            if ($t['code'] !== $this->mainPart()) {
                $codes += $this->typeItems($t['code']);
            }
        }

        return $codes;
    }

    /**
     * The amount of each part of a result: each other type is the positive income of its items, in payment order and never more
     * than what is left of the take home pay; the main type is the rest, so it is never below zero and takes every deduction.
     *
     * @param  array<string, array<string, true>>  $map  partItems()
     * @return array<string, \Brick\Math\BigRational> main type first
     */
    public function amounts(array $t, array $map): array
    {
        $thp = Q::n($t['thp'] ?? 0);
        $left = Q::cmp($thp, 0) > 0 ? $thp : Q::n(0);
        $out = [];
        $sum = Q::n(0);
        foreach ($map as $code => $items) {
            $x = Q::n(0);
            foreach ($t['comp'] ?? [] as $c) {
                if (isset($items[(string) ($c[2] ?? $c[0])]) && Q::cmp($c[1], 0) > 0) {
                    $x = Q::add($x, $c[1]);
                }
            }
            $x = Q::min($x, $left);
            $left = Q::sub($left, $x);
            $sum = Q::add($sum, $x);
            $out[$code] = $x;
        }

        return [$this->mainPart() => Q::sub($thp, $sum)] + $out;
    }

    /**
     * Upah and Non Upah of a result: the main type and all other types together (as before the Wage Type master).
     *
     * @return array{0:\Brick\Math\BigRational, 1:\Brick\Math\BigRational}
     */
    public function split(array $t, array $nonWage)
    {
        $a = $this->amounts($t, ['other' => $nonWage]);

        return [$a[$this->mainPart()], $a['other']];
    }

    public function get(int $id): object
    {
        return $this->withStatus($this->db()->table('payroll_runs')->where('id', $id)->whereIn('type', ['Salary', 'THR'])->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This payroll is not found.'));
    }

    /**
     * The results of a run. A result of an employee that was unposted later (a hidden record ~id) does not count any more:
     * nobody can see or ungenerate it, so it must not keep the month Processed (~2051 in November 2026, the user, 04-12-2026).
     */
    public function results(object $run)
    {
        return $this->db()->table('payroll_results')->where('payroll_results.run_id', $run->id)->where('payroll_results.status', '<>', 'Replaced')
            ->whereNotIn('payroll_results.employee_id', fn ($q) => $q->select('id')->from('employees')->where('employee_no', 'like', EmployeeScope::UNPOSTED.'%'));
    }

    /** Processed or Posted from the results that count; the steps after Posted (Transferred, Paid) and history keep their status. */
    public function withStatus(object $run): object
    {
        if (! $run->is_historical && in_array($run->status, self::OPEN, true)) {
            $n = $this->results($run)->selectRaw("COUNT(*) n, SUM(payroll_results.status = 'Posted') posted")->first();
            $run->status = $n->n > 0 && (int) $n->posted === (int) $n->n ? 'Posted' : 'Processed';
        }

        return $run;
    }

    public function totals(object $result): array
    {
        return json_decode($this->vault->open(SalaryVault::purpose('payroll_results.totals', $result->employee_id), $result->totals_encrypted), true, 64, JSON_THROW_ON_ERROR);
    }

    /** The processed result has the same totals and the same employee data as the result calculated now. */
    private function same(object $old, array $e, array $totals): bool
    {
        $cols = ['company_code' => $e['company'], 'physical_location_code' => $e['location'], 'payroll_location_code' => $e['payroll_location'],
            'department_code' => $e['department'], 'job_title_code' => $e['title'], 'job_level_code' => $e['level'], 'employee_type_code' => $e['type'],
            'cost_center_code' => $e['cost_center'], 'join_date' => $e['join'], 'resign_date' => $e['resign'], 'tax_status_code' => $totals['ptkp'] ?? null,
            'tax_category' => $totals['cat'] ?? null];
        foreach ($cols as $k => $v) {
            if ((string) ($old->$k ?? '') !== (string) ($v ?? '')) {
                return false;
            }
        }
        try {
            return $this->totals($old) === json_decode(json_encode(Q::plain($totals), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), true);
        } catch (\Throwable) {
            return false;
        }
    }

    public function sealTotals(int $employee, array $totals): string
    {
        return $this->vault->seal(SalaryVault::purpose('payroll_results.totals', $employee), json_encode(Q::plain($totals), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * The rows of a payslip: item code, kind and amount. Company BPJS is income and deduction, as on port 3100.
     *
     * @return array<int, array{0:string, 1:string, 2:string}>
     */
    /** the loan lines of a salary slip: per salary item when the result has them, else one D01 line (with the loan paid by a THR of the month) */
    private static function loanLines(array $c): array
    {
        $parts = $c['loans'] ?? [];
        if ($parts === [] || ! Q::zero(Q::sub(array_reduce($parts, fn ($s, $v) => Q::add($s, $v), 0), $c['loan'] ?? 0))) {
            return [['D01', 'Deduction', Q::add($c['loan'] ?? 0, $c['thrLoan'] ?? 0)]];
        }
        $out = [];
        foreach ($parts as $code => $v) {
            $out[] = [(string) $code, 'Deduction', $v];
        }
        if (! Q::zero($c['thrLoan'] ?? 0)) {
            $out[] = ['D01', 'Deduction', $c['thrLoan']];
        }

        return $out;
    }

    public static function slip(string $type, array $c): array
    {
        if ($type === 'THR') {
            $rows = [...array_map(fn ($p) => [(string) $p[0], 'Income', Q::text($p[1])], $c['parts'] ?? []), ['D04', 'Tax', Q::text($c['pph'] ?? 0)]];
            if (Q::pos($c['loan'] ?? 0)) {
                $rows[] = ['D01', 'Deduction', Q::text($c['loan'])];
            }

            return $rows;
        }
        $t = $c['tk'] ?? [];
        $risk = Q::add($t['jkk'] ?? 0, $t['jkm'] ?? 0);
        $rows = [[config('hris.basic_items')[0], 'Income', $c['basic'] ?? 0]];
        foreach ($c['comp'] ?? [] as $x) {
            // [code, amount]; a result of port 3100 has [name, amount, code]
            // a negative amount of an Income item stays an income (Engine::isIncome); other negative amounts are deductions
            $minus = Q::cmp($x[1], 0) < 0 && ! in_array((string) $x[0], $c['minusIncome'] ?? [], true);
            $rows[] = [(string) ($x[2] ?? $x[0]) ?: '-', $minus ? 'Deduction' : 'Income', $minus ? Q::n($x[1])->abs() : Q::n($x[1])];
        }
        // a THR paid with this salary (Payment Monthly)
        foreach ($c['thrParts'] ?? [] as $x) {
            $rows[] = [(string) $x[0], 'Income', Q::n($x[1])];
        }
        $rows = [...$rows, ['I56', 'Income', $risk], ['I59', 'Income', $c['kesC'] ?? 0], ['D03', 'Deduction', $t['jhtE'] ?? 0], ['D04', 'Tax', ($c['dt'] ?? false) ? 0 : ($c['pph'] ?? 0)],
            ['D05', 'Deduction', $risk], ['D06', 'Deduction', $c['kesE'] ?? 0], ['D07', 'Deduction', $c['kesC'] ?? 0], ['D08', 'Deduction', $t['jpE'] ?? 0], ...self::loanLines($c),
            ['I60', 'Employer', $t['jpC'] ?? 0], ['I62', 'Employer', $t['jhtC'] ?? 0]];
        // the deductions (and the tax D04) in the order of their codes, ascending (UAT 13-12-2026: D01, D03, D04 ... not the loans last);
        // the incomes and the employer parts keep their order. Stable: two lines of one code stay as they were.
        $kind = fn (array $r) => in_array($r[1], ['Deduction', 'Tax'], true) ? 1 : ($r[1] === 'Employer' ? 2 : 0);
        $at = array_keys($rows);
        array_multisort(array_map($kind, $rows), array_map(fn ($r) => $kind($r) === 1 ? (string) $r[0] : '', $rows), SORT_NATURAL, $at, $rows);

        return array_values(array_map(fn ($r) => [$r[0], $r[1], Q::text($r[2])], array_filter($rows, fn ($r) => ! Q::zero($r[2]))));
    }

    private function save(object $run, array $e, array $totals, string $status, object $user): int
    {
        $now = HrisTime::now();
        $revision = (int) $this->db()->table('payroll_results')->where('run_id', $run->id)->where('employee_id', $e['id'])->max('revision') + 1;
        $id = $this->db()->table('payroll_results')->insertGetId(['run_id' => $run->id, 'employee_id' => $e['id'], 'revision' => $revision, 'status' => $status,
            'company_code' => $e['company'], 'physical_location_code' => $e['location'], 'payroll_location_code' => $e['payroll_location'], 'department_code' => $e['department'],
            'job_title_code' => $e['title'], 'job_level_code' => $e['level'], 'employee_type_code' => $e['type'], 'cost_center_code' => $e['cost_center'],
            'join_date' => $e['join'], 'resign_date' => $e['resign'], 'tax_status_code' => $totals['ptkp'], 'tax_category' => $totals['cat'], 'totals_encrypted' => $this->sealTotals($e['id'], $totals),
            'posted_at' => $status === 'Posted' ? $now : null, 'posted_by' => $status === 'Posted' ? $user->id : null, 'created_at' => $now, 'created_by' => $user->id]);
        $purpose = SalaryVault::purpose('payroll_result_lines.amount', $e['id']);
        $this->db()->table('payroll_result_lines')->insert(array_map(fn ($r, $i) => ['result_id' => $id, 'line_no' => $i + 1, 'item_code' => $r[0], 'kind' => $r[1],
            'amount_encrypted' => $this->vault->seal($purpose, $r[2])], $rows = self::slip($run->type, $totals), array_keys($rows)));

        return $id;
    }

    /** The loan payments of a posted THR, in the history of the loans (employee_loan_changes). */
    private function loanPayments(object $run, int $resultId, int $employee, array $totals, object $user): void
    {
        foreach ($totals['loans'] ?? [] as [$loan, $amount]) {
            $this->db()->table('employee_loan_changes')->insert(['loan_id' => $loan, 'type' => 'Payment', 'period' => $run->period, 'change_date' => HrisTime::today(),
                'amount_encrypted' => $this->vault->seal(SalaryVault::purpose('employee_loan_changes.amount', $employee), Q::text($amount)),
                'source_type' => ($totals['seq'] ?? 'Same') === 'Next' ? 'THR>' : 'THR', 'source_id' => 'result:'.$resultId,
                'description' => 'THR '.$run->code.' '.$run->period, 'created_at' => HrisTime::now(), 'created_by' => $user->id]);
        }
    }

    /** Unposting a THR reverses its loan payments; the history keeps both. @param int[] $results */
    private function reverseLoanPayments(array $results, object $user): void
    {
        $sources = array_map(fn ($id) => 'result:'.$id, $results);
        foreach (array_chunk($sources, 1000) as $part) {
            $rows = $this->db()->table('employee_loan_changes as c')->where('c.type', 'Payment')->whereIn('c.source_type', ['THR', 'THR>'])->whereIn('c.source_id', $part)
                ->whereNotExists(fn ($q) => $q->from('employee_loan_changes as r')->whereColumn('r.reversal_of_id', 'c.id'))->lockForUpdate()->get();
            foreach ($rows as $c) {
                $this->db()->table('employee_loan_changes')->insert(['loan_id' => $c->loan_id, 'type' => 'Reversal', 'period' => $c->period, 'change_date' => HrisTime::today(),
                    'amount_encrypted' => $c->amount_encrypted, 'source_type' => $c->source_type, 'source_id' => $c->source_id, 'reversal_of_id' => $c->id,
                    'description' => 'Unpost '.$c->description, 'created_at' => HrisTime::now(), 'created_by' => $user->id]);
            }
        }
    }

    /** A THR that pays a loan or is paid with the salary needs the monthly payroll of its month and later not posted yet. @param int[] $employees */
    /**
     * A THR is part of the tax of its month: once the monthly salary of that month (or later) is processed, the THR cannot be
     * unposted or ungenerated; ungenerate that salary first (the user, 13-12-2026: "bnr2 hrs sequence tidak boleh suka2").
     */
    private function thrBeforeSalary(object $run, array $employees): void
    {
        if ($run->type !== 'THR' || $employees === []) {
            return;
        }
        $done = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('p.type', 'Salary')->whereIn('r.status', ['Processed', 'Posted'])->where('p.period', '>=', $run->period)->whereIn('r.employee_id', $employees)
            ->orderBy('e.employee_no')->distinct()->sharedLock()->pluck('e.employee_no')->all();
        if ($done) {
            throw new HrisStop(409, 'SALARY_PROCESSED', 'The monthly salary of '.$run->period.' or later is already processed for '.implode(', ', array_slice($done, 0, 10))
                .(count($done) > 10 ? ' and '.(count($done) - 10).' more' : '').'. The THR is part of the tax of that month: ungenerate that salary first. Nothing was changed.');
        }
    }

    /**
     * The salary of a month cannot be unposted or ungenerated while a later month is processed for the employee: that month
     * took its carry, its loans and its tax from this one (the user, 13-12-2026: November was unposted while December was generated).
     */
    /**
     * Monthly salary goes back month by month too (the user, 15-12-2026: "tidak bs unposting tanpa berurutan periodenya, guna
     * menjaga kestabilan data"): a month is unposted, ungenerated or its transfer or payment canceled only while no later month
     * has results. Ungenerate the later month first.
     */
    /**
     * Per employee (the user, 17-12-2026, A4-11: "penjagaan proses gaji harus berurut liatnya by employee saja"): only the employees
     * concerned count - their own later month - not a later month of another employee. Null = every employee of the run.
     *
     * @param int[]|null $employees
     */
    private function laterMonthOpen(object $run, ?array $employees = null): void
    {
        if ($run->type !== 'Salary' || ! config('hris.payroll_in_order', true)) {
            return;
        }
        $ids = $employees ?? $this->db()->table('payroll_results')->where('run_id', $run->id)->where('status', '<>', 'Replaced')->pluck('employee_id')->all();
        $later = $this->laterResults($run->period, $ids);
        if ($later !== []) {
            $nos = $this->db()->table('employees')->whereIn('id', array_slice(array_keys($later), 0, 10))->orderBy('employee_no')->pluck('employee_no', 'id');
            $list = $nos->map(fn ($no, $id) => $no.' ('.self::month($later[$id]).')')->values()->implode(', ');
            throw new HrisStop(409, 'LATER_MONTH', 'Monthly salary goes back month by month per employee: '.$list.(count($later) > 10 ? ' and '.(count($later) - 10).' more' : '')
                .' already '.(count($later) === 1 ? 'has' : 'have').' a later month with results. Ungenerate that month for '.(count($later) === 1 ? 'this employee' : 'them')
                .' first, then change '.self::month($run->period).'. Nothing was changed.');
        }
    }

    /**
     * The employees who have a monthly salary result (any status but Replaced) in a month after the period, with their last such month.
     *
     * @param int[] $ids
     * @return array<int, string> employee id => last later period
     */
    private function laterResults(string $period, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 1000) as $part) {
            $rows = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')
                ->where('p.period', '>', $period)->where('r.status', '<>', 'Replaced')->whereIn('r.employee_id', $part)
                ->groupBy('r.employee_id')->selectRaw('r.employee_id, max(p.period) as period')->sharedLock()->get();
            foreach ($rows as $r) {
                $out[(int) $r->employee_id] = $r->period;
            }
        }

        return $out;
    }

    private function salaryBeforeNext(object $run, array $employees): void
    {
        if ($run->type !== 'Salary' || $employees === []) {
            return;
        }
        $later = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('p.type', 'Salary')->whereIn('r.status', ['Processed', 'Posted'])->where('p.period', '>', $run->period)->whereIn('r.employee_id', $employees)
            ->selectRaw('min(p.period) as period, count(distinct r.employee_id) as n')->sharedLock()->first();
        if ($later && (int) $later->n > 0) {
            throw new HrisStop(409, 'LATER_SALARY', 'The monthly salary of '.$later->period.' is already processed for '.$later->n.' of these employees. Ungenerate the later month first. Nothing was changed.');
        }
    }

    private function salaryAfter(array $employees, string $period): void
    {
        if ($employees === []) {
            return;
        }
        $posted = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('p.type', 'Salary')->where('r.status', 'Posted')->where('p.period', '>=', $period)->whereIn('r.employee_id', $employees)
            ->orderBy('e.employee_no')->distinct()->sharedLock()->pluck('e.employee_no')->all();
        if ($posted) {
            throw new HrisStop(409, 'SALARY_POSTED', 'The monthly payroll from '.$period.' is already posted for '.implode(', ', array_slice($posted, 0, 10)).
                '. This THR pays a loan or is paid with the salary: unpost that payroll first. Nothing was changed.');
        }
    }

    private function replace(?object $old, object $user): void
    {
        if ($old) {
            $this->db()->table('payroll_results')->where('id', $old->id)->update(['status' => 'Replaced', 'version' => $old->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        }
    }

    /** @return int[] the employees, locked in a fixed order */
    private function lock(array $ids): array
    {
        sort($ids);
        foreach (array_chunk($ids, 1000) as $part) {
            $this->db()->table('employees')->whereIn('id', $part)->orderBy('id')->lockForUpdate()->pluck('id');
        }

        return array_map('intval', $ids);
    }

    /**
     * Monthly salary goes month by month (the user, 15-12-2026: "Jan 2026 blm proses tp user uda bs proses di Mar 2026, itu jelas
     * salah"): a new month opens only when the month before it has reached the bank transfer (Transferred or Paid), and no month
     * may be opened before a month that already exists. A month that is already open can be generated again. The first month of
     * the database has no month before it. THR and bonus runs are not in this order.
     */
    private function inOrder(string $type, string $period): void
    {
        if ($type !== 'Salary' || ! config('hris.payroll_in_order', true)) {
            return;
        }
        $runs = $this->db()->table('payroll_runs')->where('type', 'Salary');
        if ((clone $runs)->where('period', $period)->exists()) {
            return;
        }
        $later = (clone $runs)->where('period', '>', $period)->min('period');
        if ($later !== null) {
            throw new HrisStop(409, 'ORDER', 'Monthly salary goes month by month: '.self::month($later).' is already open, so '.self::month($period).' cannot be opened now.');
        }
        $last = (clone $runs)->where('period', '<', $period)->orderByDesc('period')->first(['period', 'status']);
        if ($last === null) {
            return;
        }
        $before = (new \DateTimeImmutable($period.'-01'))->modify('-1 month')->format('Y-m');
        if ($last->period !== $before) {
            throw new HrisStop(409, 'ORDER', 'Monthly salary goes month by month: process '.self::month($before).' first (the last month is '.self::month($last->period).').');
        }
        if (! in_array($last->status, ['Transferred', 'Paid'], true)) {
            throw new HrisStop(409, 'ORDER', self::month($period).' opens after the bank transfer of '.self::month($before).' (now '.$last->status.'). Post and transfer '.self::month($before).' first.');
        }
    }

    private static function month(string $period): string
    {
        return (new \DateTimeImmutable($period.'-01'))->format('F Y');
    }

    private function run(string $type, string $code, string $period, object $user): object
    {
        $key = ['type' => $type, 'code' => $code, 'period' => $period];
        $this->db()->table('payroll_runs')->insertOrIgnore($key + ['engine_version' => Engine::VERSION, 'created_at' => HrisTime::now(), 'created_by' => $user->id]);

        return $this->db()->table('payroll_runs')->where($key)->lockForUpdate()->first();
    }

    /**
     * A transferred or paid month can still change the chosen employees whose transfer and payment are canceled (the user,
     * 15-12-2026: cancel transfer / payment, unpost and ungenerate one employee); the whole month needs its payment and transfer canceled.
     *
     * @param int[]|null $employees
     */
    private function mayChange(object $run, ?array $employees = null): void
    {
        if ($run->is_historical) {
            throw new HrisStop(409, 'HISTORICAL', 'This month is recorded payroll history. It cannot be changed.');
        }
        if (in_array($run->status, self::OPEN, true)) {
            return;
        }
        if ($employees === null) {
            throw new HrisStop(409, 'STATUS', 'Cancel the payment and the transfer first, or choose the employees.');
        }
        $busy = $this->employeePayments($run, $employees, self::ACTIVE)->distinct()->orderBy('e.employee_no')->pluck('e.employee_no')->all();
        if ($busy) {
            throw new HrisStop(409, 'PAID', 'Cancel the payment and the transfer of '.implode(', ', array_slice($busy, 0, 10)).(count($busy) > 10 ? ' and '.(count($busy) - 10).' more' : '').' first.');
        }
    }

    /** The payments of these employees in the run with one of the statuses, of one part. */
    private function employeePayments(object $run, array $employees, array $status, string|array $part = 'All')
    {
        return $this->db()->table('payroll_payments as pp')->join('payroll_results as r', 'r.id', '=', 'pp.result_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('pp.run_id', $run->id)->whereIn('pp.status', $status)->whereIn('r.employee_id', $employees)
            ->when($part !== 'All', fn ($q) => $q->whereIn('pp.part', $this->partValues($part)));
    }

    /** Whether the run still has payments of the part with one of the statuses. */
    private function hasPayments(object $run, array $status, string $part): bool
    {
        return $this->db()->table('payroll_payments')->where('run_id', $run->id)->whereIn('status', $status)
            ->when($part !== 'All', fn ($q) => $q->whereIn('part', $this->partValues($part)))->exists();
    }

    /** The chosen employees of a run for a step of the transfer or payment: locked, inside the data access of the user. */
    private function some(object $user, object $run, array $employees, array $status): array
    {
        $allowed = $this->scope->employees($user)->whereIn('employees.id', $employees)->pluck('employees.id')->all();
        $ids = $this->lock($this->results($run)->whereIn('employee_id', $allowed)->pluck('employee_id')->all());
        $run = $this->locked($run);
        if ($run->is_historical) {
            throw new HrisStop(409, 'HISTORICAL', 'This month is recorded payroll history. It cannot be changed.');
        }
        if (! in_array($run->status, $status, true)) {
            throw new HrisStop(409, 'STATUS', 'This payroll is '.$run->status.'. This step needs the status '.implode(' or ', $status).'.');
        }
        if (! $ids) {
            throw new HrisStop(422, 'EMPTY', 'There is nothing to do for the chosen employees.');
        }

        return [$run, $ids];
    }

    /** Payment rows of these employees: the step changes only them. */
    private function paymentIds(object $run, array $ids, array $status, string $part): array
    {
        return $this->employeePayments($run, $ids, $status, $part)->lockForUpdate()->pluck('pp.id')->all();
    }

    private function unready(array $ids, string $what): never
    {
        throw new HrisStop(422, 'EMPTY', 'There is nothing to '.$what.' for the chosen employees.');
    }

    /** The chosen results of a run that can be changed, with everything locked. @return array{0:object, 1:\Illuminate\Support\Collection} */
    private function open(object $user, object $run, ?array $employees, ?string $status): array
    {
        $allowed = $this->scope->employees($user)->when($employees !== null, fn ($q) => $q->whereIn('employees.id', $employees))->pluck('employees.id')->all();
        $ids = $this->lock($this->results($run)->whereIn('employee_id', $allowed)->pluck('employee_id')->all());
        $run = $this->locked($run);
        $this->mayChange($run, $employees === null ? null : $ids);
        $rows = $this->results($run)->whereIn('employee_id', $ids)->when($status !== null, fn ($q) => $q->where('status', $status))->orderBy('employee_id')->lockForUpdate()->get();
        if ($rows->isEmpty()) {
            throw new HrisStop(422, 'EMPTY', 'There is nothing to do for the chosen employees.');
        }

        return [$run, $rows];
    }

    /** For steps of the whole month: the user must have access to every employee in it. */
    private function whole(object $user, object $run, array $status): object
    {
        $ids = $this->lock($this->results($run)->pluck('employee_id')->all());
        $run = $this->locked($run);
        if ($run->is_historical) {
            throw new HrisStop(409, 'HISTORICAL', 'This month is recorded payroll history. It cannot be changed.');
        }
        if (! in_array($run->status, $status, true)) {
            throw new HrisStop(409, 'STATUS', 'This payroll is '.$run->status.'. This step needs the status '.implode(' or ', $status).'.');
        }
        if ($this->scope->employees($user)->whereIn('employees.id', $ids)->count() !== count($ids)) {
            throw new HrisStop(403, 'SCOPE', 'This step is for the whole month, and some employees are outside your data access.');
        }

        return $run;
    }

    private function locked(object $run): object
    {
        $now = $this->db()->table('payroll_runs')->where('id', $run->id)->lockForUpdate()->first();
        if ((int) $now->version !== (int) $run->version) {
            throw new HrisStop(409, 'CHANGED', 'Someone else changed this payroll. Reload it and try again.');
        }

        return $this->withStatus($now);
    }

    /** Payments of a part; the main type also takes the payments of before the parts (All). */
    private function payments(object $run, string $status, string $part = 'All')
    {
        return $this->db()->table('payroll_payments')->where('run_id', $run->id)->where('status', $status)
            ->when($part !== 'All', fn ($q) => $q->whereIn('part', $this->partValues($part)));
    }

    /** The stored values of one part or of several: the code of the wage type and its name (rows of before the master: "Non Upah"); the main type also All. */
    public function partValues(string|array $part): array
    {
        $out = [];
        foreach ((array) $part as $p) {
            array_push($out, $p, WageType::name($p), ...($this->other($p) ? [] : ['All']));
        }

        return array_values(array_unique($out));
    }

    private function touch(object $run, object $user, array $values = [], bool $keepStatus = false): void
    {
        if (! $keepStatus && in_array($run->status, self::OPEN, true)) {
            $n = $this->results($run)->selectRaw("COUNT(*) n, SUM(payroll_results.status = 'Posted') posted")->first();
            $values['status'] = $n->n > 0 && (int) $n->posted === (int) $n->n ? 'Posted' : 'Processed';
        }
        $this->db()->table('payroll_runs')->where('id', $run->id)->update($values + ['version' => $run->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
    }

    private function setup(string $code): array
    {
        $r = $this->modules->query('/thr_setup')->where('record_key', $code)->where('status', 'Active')->first();

        return $r ? $this->modules->fields($r) : throw new HrisStop(422, 'SETUP', 'This THR type is not active in THR Setup.');
    }

    /**
     * The cut-off date of a THR: given at Generate, so one THR name serves every year (as Blue; the user, 04-12-2026).
     * Without one: the date of this THR already calculated, or the date of an old THR name of the same year.
     */
    private function cutoff(object $run, array $setup, ?string $asked): string
    {
        $have = $run->cutoff_date ? substr((string) $run->cutoff_date, 0, 10) : null;
        $old = (string) ($setup['cutoff'] ?? '');
        $date = $asked ?: $have ?: (substr($old, 0, 4) === substr($run->period, 0, 4) ? substr($old, 0, 10) : '');
        if ($date === '') {
            throw new HrisStop(422, 'CUTOFF', 'Fill the cut-off date of this THR.');
        }
        if ($have !== null && $have !== $date && $this->results($run)->exists()) {
            throw new HrisStop(409, 'CUTOFF', 'This THR is calculated with the cut-off date '.$have.'. Ungenerate it first to use another date.');
        }

        return $date;
    }

    /**
     * The cut-off date of a Salary month (the user, 12-12-2026): normally the 15th of the Payroll Policy, but some months use another
     * date, so Generate may give one. It must be in the month, and it stays with the month until it is ungenerated.
     */
    private function salaryCutoff(object $run, ?string $asked): ?string
    {
        $have = $run->cutoff_date ? substr((string) $run->cutoff_date, 0, 10) : null;
        if ($asked === null || $asked === '') {
            // no date: a month not calculated (or ungenerated) follows the Payroll Policy again, e.g. cut-off day 23 pays a join on
            // the 21st this month (the user, 17-12-2026); a date given before stayed for ever. A calculated month keeps its date.
            return $this->results($run)->exists() ? $have : null;
        }
        if (substr($asked, 0, 7) !== $run->period) {
            throw new HrisStop(422, 'CUTOFF', 'The cut-off date must be in '.$run->period.'.');
        }
        // a month calculated with the Payroll Policy (no date) or another date keeps it until it is ungenerated
        if ($have !== $asked && $this->results($run)->exists()) {
            throw new HrisStop(409, 'CUTOFF', 'This month is calculated with '.($have ? 'the cut-off date '.$have : 'the cut-off of the Payroll Policy').'. Ungenerate it first to use another date.');
        }

        return $asked;
    }

    /** The THR Process Entry choices kept in the settings of a run */
    public function runOpt(object $run): array
    {
        if (! $run->settings_encrypted) {
            return [];
        }
        $s = json_decode($this->vault->open(SalaryVault::purpose('payroll_runs.settings', "$run->type|$run->code|$run->period"), $run->settings_encrypted), true);

        return (array) ($s['thr']['opt'] ?? []);
    }

    /** The rules of this calculation, to explain a result later. */
    private function settings(object $run, ?array $setup): string
    {
        return $this->vault->seal(SalaryVault::purpose('payroll_runs.settings', "$run->type|$run->code|$run->period"),
            json_encode($this->data->settings() + ['thr' => $setup], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function db()
    {
        return DB::connection('hris');
    }
}
