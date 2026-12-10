<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\HrisTime;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\PolicyService;
use Illuminate\Support\Facades\DB;

/**
 * The rules of one type of transaction. All methods run in a database transaction in which the employee is locked, so
 * two changes for the same employee never check each other's old data.
 */
abstract class Module
{
    public function __construct(protected PolicyService $policies, protected PayrollLock $payroll)
    {
    }

    /** Values that the form shows before anything is typed, sent with the transaction types. */
    public function defaults(): array
    {
        return [];
    }

    /** What the form shows of the chosen employee before saving. */
    public function hint(object $employee): array
    {
        return [];
    }

    /** Values that the server fills in when the record is added or changed (not when it is approved or posted). */
    public function onSave(array $in): array
    {
        return $in;
    }

    /** Values that the server fills in. They replace what the user sent. */
    public function prepare(array $data, ?object $employee = null): array
    {
        return $data;
    }

    /**
     * The rules of the module, checked when the transaction is saved, approved and posted.
     *
     * @return array<string, string> field => message
     */
    public function problems(array $data, object $employee, ?int $id): array
    {
        return [];
    }

    /** Why this transaction cannot be approved or posted yet, or null. It can always be added and changed. */
    /**
     * True: the rules of the type are checked when the record is approved or posted, with the employee as he is then, and not
     * when it is saved. Several records of one employee can then be uploaded together; they are approved in date order.
     */
    public function checksOnApproval(): bool
    {
        return false;
    }

    /** The checks that do not depend on the employee, for a record that is checked on approval. */
    public function savedProblems(array $data): array
    {
        return [];
    }

    public function notDue(array $data): ?string
    {
        return null;
    }

    /** Why the record may not be approved now (a policy), or null. */
    public function refusesApproval(array $data): ?string
    {
        return null;
    }

    /** The field of the date that the user may change when posting (a policy), or null when it is fixed. */
    public function dateOnPost(): ?string
    {
        return null;
    }

    /** Decided on 1 December 2026: an SK and a PCN can be entered early, but count only from their effective date. */
    protected function notBefore(string $date, string $name): ?string
    {
        return $date > HrisTime::today() ? "This $name is effective on $date. It can be approved and posted from that date on." : null;
    }

    /** Changes the data of the employee. @return array what Unpost needs to put it back */
    public function post(object $row, array $data, object $employee, object $user): array
    {
        return [];
    }

    /** Why this transaction cannot be unposted now, or null. Nothing is changed. */
    public function blocked(object $row, array $data): ?string
    {
        return null;
    }

    /** Why an approved record may not be unapproved now, or null. Nothing is changed. */
    public function refusesUnapproval(object $row, array $data): ?string
    {
        return null;
    }

    /** Puts back what post() changed. */
    public function unpost(object $row, array $data, array $undo, object $user): void
    {
    }

    /** "payroll 2026-11 is posted …" when a posted payroll already used this transaction */
    protected function paid(int $employee, ?string $from, ?string $to = null): ?string
    {
        $periods = $from === null ? [] : $this->payroll->posted($employee, substr($from, 0, 7), $to === null ? null : substr($to, 0, 7));

        return $periods ? 'Payroll '.implode(', ', $periods).' is already posted. Unpost that payroll first.' : null;
    }

    /** The amount rows of a transaction with more than one amount, or null when the settings describe the only row. */
    public function lines(int $id, array $data, int $employeeId): ?array
    {
        return null;
    }

    protected function master(string $collection, string $key): ?array
    {
        $data = DB::connection('hris')->table('master_records')->where('collection', $collection)->where('record_key', $key)->value('data');

        return $data === null ? null : (json_decode($data, true) ?: []);
    }

    /** Other transactions of this type and employee that are not canceled. A locking read: it also sees the newest rows. */
    protected function others(string $type, object $employee, ?int $id)
    {
        return DB::connection('hris')->table('transactions')->where('type', $type)->where('employee_id', $employee->id)
            ->where('status', '<>', 'Canceled')->when($id, fn ($q) => $q->where('id', '<>', $id))->lockForUpdate();
    }
}
