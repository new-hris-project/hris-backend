<?php

namespace App\Services\Hris\Transactions;

use App\Http\Controllers\Hris\HrisStop;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Loan Sparepart (the user, 10-12-2026): for a posted loan whose type has a spare part (LoanSparepart)
 *  - SPH Returned: the SPH came back on "tanggal"; the spare part starts, with back pay when the loan type says so;
 *  - Extend: the spare part goes on after the loan up to "extend_to".
 * "loan_id" is the id of the posted loan transaction (kept in reason_code). Unpost removes what Post made.
 */
class LoanSparepartModule extends Module
{
    /** The posted loans of the employee whose loan type has a spare part, for the form. */
    public function hint(object $employee): array
    {
        $out = [];
        foreach ($this->loans((int) $employee->id) as $l) {
            $d = json_decode((string) $l->data, true) ?: [];
            $set = LoanSparepart::setting($this->master('/tipe_pinjaman', (string) ($d['loan_type'] ?? '')));
            if ($set === null) {
                continue;
            }
            [$first, $last] = LoanSparepart::range($set, $d);
            $out[] = ['id' => (string) $l->id, 'ref' => LoanModule::ref($l), 'loan_type' => (string) ($d['loan_type'] ?? ''), 'from' => $first, 'to' => $last,
                'waits_sph' => $set['sph'] ? 'Yes' : 'No', 'sph_returned' => ($d['sph_returned'] ?? '') === 'Yes' ? 'Yes' : 'No'];
        }

        return ['loans' => $out];
    }

    public function problems(array $data, object $employee, ?int $id): array
    {
        [$loan, $d, $set] = $this->loan($data, $employee);
        if ($loan === null) {
            return ['loan_id' => 'Choose a posted loan of this employee.'];
        }
        if ($set === null) {
            return ['loan_id' => 'The loan type of this loan has no active spare part (Loan Type > Sparepart).'];
        }
        $out = [];
        if ($data['action'] === 'SPH Returned') {
            if (! $set['sph']) {
                $out['action'] = 'The loan type does not wait for the SPH: the spare part started with the loan.';
            } elseif (($d['sph_returned'] ?? '') === 'Yes') {
                $out['action'] = 'The SPH of this loan is already returned.';
            } elseif ($this->others('/loan_sparepart', $employee, $id)->where('reason_code', (string) $loan->id)->where('data->action', 'SPH Returned')->exists()) {
                $out['action'] = 'This loan already has an SPH Returned record.';
            }
        } elseif (($data['extend_to'] ?? '') === '') {
            $out['extend_to'] = 'Give the new end date of the spare part.';
        } elseif ($data['extend_to'] < $data['tanggal']) {
            $out['extend_to'] = 'Must be on or after the Date.';
        }

        return $out;
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        [$loan, $d, $set] = $this->loan($data, $employee);
        $spare = app(LoanSparepart::class);
        $db = DB::connection('hris');
        try {
            if ($data['action'] === 'SPH Returned') {
                $ids = $spare->start((int) $loan->id, $set, $d + ['ref' => LoanModule::ref($loan)], $employee, $user, $data['tanggal']);
                // the loan shows the SPH too (Loan Application)
                $raw = json_decode((string) $loan->data, true) ?: [];
                $before = ['sph_returned' => $raw['sph_returned'] ?? '', 'sph_date' => $raw['sph_date'] ?? ''];
                $db->table('transactions')->where('id', $loan->id)->update(['data' => json_encode(['sph_returned' => 'Yes', 'sph_date' => $data['tanggal']] + $raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);

                return ['schedule_ids' => $ids, 'loan_before' => $before];
            }

            return ['schedule_ids' => $spare->extend((int) $loan->id, $employee, $user, $data['extend_to'], LoanModule::ref($loan))];
        } catch (DomainException $e) {
            throw new HrisStop(409, 'BLOCKED', $e->getMessage());
        }
    }

    public function blocked(object $row, array $data): ?string
    {
        $undo = json_decode((string) $row->undo_data, true) ?: [];

        return app(LoanSparepart::class)->paidBy((int) $row->employee_id, $undo['schedule_ids'] ?? []);
    }

    public function unpost(object $row, array $data, array $undo, object $user): void
    {
        LoanSparepart::remove($undo['schedule_ids'] ?? []);
        app(ScheduleEnd::class)->restoreFor((int) $data['loan_id'], $user);
        if (isset($undo['loan_before'])) {
            $db = DB::connection('hris');
            $loan = $db->table('transactions')->where('id', (int) $data['loan_id'])->lockForUpdate()->first(['id', 'data']);
            if ($loan) {
                $raw = json_decode((string) $loan->data, true) ?: [];
                $db->table('transactions')->where('id', $loan->id)->update(['data' => json_encode(array_merge($raw, $undo['loan_before']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
            }
        }
    }

    /** @return array{0: ?object, 1: array, 2: ?array} the loan transaction, its data and the spare part setting of its type */
    private function loan(array $data, object $employee): array
    {
        $id = (int) ($data['loan_id'] ?? 0);
        $loan = $id > 0 ? $this->loans((int) $employee->id)->firstWhere('id', $id) : null;
        if ($loan === null) {
            return [null, [], null];
        }
        $d = json_decode((string) $loan->data, true) ?: [];

        return [$loan, $d, LoanSparepart::setting($this->master('/tipe_pinjaman', (string) ($d['loan_type'] ?? '')))];
    }

    private function loans(int $employee)
    {
        return DB::connection('hris')->table('transactions')->where('type', '/employee_loan')->where('status', 'Posted')->where('employee_id', $employee)
            ->orderByDesc('effective_date')->lockForUpdate()->get(['id', 'number', 'data']);
    }
}
