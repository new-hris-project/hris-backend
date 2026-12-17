<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Offboarding;
use Illuminate\Support\Facades\DB;

/**
 * Termination: posting sets the effective date as the resign date. The employee stays Active (termination in progress) until
 * that date and becomes Inactive the day after (EmployeeStatus); a past effective date makes it Inactive at once (the user,
 * 05-12-2026: "resignnya tgl 31 Dec 2026, skrg hrsnya masih active").
 */
class TerminationModule extends EmployeeModule
{
    /**
     * Re-UAT 13-12-2026: a transaction of another module dated after the effective date blocks the termination (the tester: business
     * trip, leave, overtime ...). The HRIS transaction types and their label; a record that ends after the effective date counts.
     */
    private const LATER_TYPES = ['/leave_schedule' => 'Leave / permit', '/leave_adjust' => 'Leave adjustment', '/employee_movement' => 'PCN',
        '/trn_pelanggaran' => 'Violation'];

    /** Re-UAT 13-12-2026: the Last Working Date is not a required input any more; empty = the effective date. */
    public function onSave(array $in): array
    {
        if (trim((string) ($in['tanggal_kerja_terakhir'] ?? '')) === '' && trim((string) ($in['tanggal_efektif'] ?? '')) !== '') {
            $in['tanggal_kerja_terakhir'] = $in['tanggal_efektif'];
        }

        return $in;
    }

    public function prepare(array $data, ?object $employee = null): array
    {
        // a record saved before 13-12-2026 without a Last Working Date: the effective date (Re-UAT 13-12-2026)
        if (($data['tanggal_kerja_terakhir'] ?? '') === '') {
            $data['tanggal_kerja_terakhir'] = $data['tanggal_efektif'];
        }
        $data['alasan_eksternal'] = $data['alasan_eksternal'] === '' ? $data['kode_terminasi'] : $data['alasan_eksternal'];
        if ($data['hitung_pesangon'] !== 'Yes') {
            $data['bayar_pesangon'] = '';
        }

        return $data;
    }

    public function problems(array $data, object $employee, ?int $id): array
    {
        if ($data['tanggal_efektif'] < $employee->join_date) {
            return ['tanggal_efektif' => 'The effective date is before the join date.'];
        }
        // UAT 11-12-2026: the minimum notice between the Applied Date and the Effective Date is not checked any more (upload and
        // manual input): "ketentuan untuk termination hrs xx hari dilepas dl saja".
        // UAT 11-12-2026: not before the last day of the closed payroll month (payroll November closed: 30 November at the earliest)
        $last = app(\App\Services\Hris\PayrollPeriod::class)->lastClosedDay();
        if ($last !== null && $data['tanggal_efektif'] < $last) {
            return ['tanggal_efektif' => 'Payroll '.substr($last, 0, 7).' is closed. The effective date can be '.$last.' at the earliest.'];
        }
        if ($why = $this->payrollProcessed((int) $employee->id, (string) $data['tanggal_efektif'])) {
            return ['tanggal_efektif' => $why];
        }
        if ($reason = $this->reasonNotForType($data, $employee)) {
            return ['kode_terminasi' => $reason];
        }
        if ($why = $this->laterRecord($data, $employee)) {
            return ['tanggal_efektif' => $why];
        }

        return [];
    }

    /**
     * Re-UAT 13-12-2026 (the tester: "payroll must be unprocessed before the termination is entered"): the salary of the effective
     * month is processed for the employee and not posted yet, or a later month is processed or posted, refuses the save. A posted
     * effective month is a late resignation (the user, 12-12-2026, see payrollLocked): the closed month rule above applies to it.
     */
    private function payrollProcessed(int $employee, string $date): ?string
    {
        $month = substr($date, 0, 7);
        $months = $this->payroll->results($employee, $month);
        if (($months[$month] ?? '') === 'Posted') {
            unset($months[$month]);
        }
        if (! $months) {
            return null;
        }
        $all = implode(', ', array_keys($months));
        $posted = array_keys(array_filter($months, fn ($s) => $s === 'Posted'));

        return "The salary payroll of $all is already processed for this employee".($posted ? ' ('.implode(', ', $posted).' posted)' : '')
            .'. Payroll must be unprocessed before the termination is entered: '.($posted ? 'unpost and ' : '')."ungenerate the payroll of $all in Payroll Process first.";
    }

    /**
     * Re-UAT 13-12-2026: a record of another module dated after the effective date (leave, permit, PCN, violation, overtime) or a
     * medical claim with a document date after it (the document date must be on or before the effective date) blocks the
     * termination. Canceled, rejected and deleted records do not count. Business trips are asked from ESS (EssTrips, 13-12-2026).
     */
    private function laterRecord(array $data, object $employee): ?string
    {
        $db = DB::connection('hris');
        $date = (string) $data['tanggal_efektif'];
        $d = fn ($x) => date('d-m-Y', strtotime(substr((string) $x, 0, 10)));
        $gone = ['Canceled', 'Rejected', 'Deleted'];
        $t = $db->table('transactions')->where('employee_id', $employee->id)->whereIn('type', array_keys(self::LATER_TYPES))->whereNotIn('status', $gone)
            ->where('is_historical', false)->whereRaw('COALESCE(effective_to, effective_date, transaction_date) > ?', [$date])
            ->orderByRaw('COALESCE(effective_date, transaction_date)')->first(['type', 'number', 'status', 'effective_date', 'effective_to', 'transaction_date']);
        if ($t) {
            $on = $t->effective_to && $t->effective_to !== $t->effective_date && $t->effective_date
                ? $d($t->effective_date).' to '.$d($t->effective_to) : $d($t->effective_date ?: ($t->effective_to ?: $t->transaction_date));

            return self::LATER_TYPES[$t->type].' '.($t->number ?: 'without number').' of '.$on.' ('.($t->status === 'Open' ? 'In Progress' : $t->status)
                .') is after the effective date '.$d($date).'. Cancel that record or choose a later effective date.';
        }
        $claim = $db->table('module_records')->where('collection', \App\Services\Hris\Bridge\EssMedicalPull::COLLECTION)->where('employee_id', $employee->id)
            ->whereNotIn('status', $gone)->where('record_date', '>', $date)->orderBy('record_date')->first(['record_key', 'record_date']);
        if ($claim) {
            return 'Medical claim '.$claim->record_key.' has the document date '.$d($claim->record_date).', after the effective date '.$d($date)
                .'. The document date of a medical claim must be on or before the effective date: cancel the claim or choose a later effective date.';
        }
        $ot = $db->table('attendance_days')->where('employee_id', $employee->id)->where('work_date', '>', $date)->where('overtime_minutes', '>', 0)
            ->orderBy('work_date')->value('work_date');
        if ($ot) {
            return 'Overtime of '.$d($ot).' is after the effective date '.$d($date).'. Remove that overtime or choose a later effective date.';
        }
        // full-api (Evan team, 13-12-2026): a business trip the employee travels on whose last day is after the effective date. The
        // trips are in ESS: asked from api-ess (EssTrips, hris/trip_rows); a server without ESS does not check them.
        $trips = app(\App\Services\Hris\EssTrips::class);
        if ($trips->ready()) {
            $rows = $trips->after([(string) $employee->employee_no], $date);
            if ($rows === null) {
                return 'The business trips of this employee could not be checked in ESS. Try again later.';
            }
            if ($trip = $rows[0] ?? null) {
                $on = $trip['last_day'] !== $trip['start_date'] ? $d($trip['start_date']).' to '.$d($trip['last_day']) : $d($trip['start_date']);

                return 'Business trip '.$trip['id'].' of '.$on.' ('.$trip['status'].') is after the effective date '.$d($date)
                    .'. Cancel that trip or close it with the actual return date in Business Trip, or choose a later effective date.';
            }
        }

        return null;
    }

    /** UAT 11-12-2026: a termination is posted in its payroll month (February 2028 waits until payroll February 2028 is open). */
    public function notPostable(array $data): ?string
    {
        return app(\App\Services\Hris\PayrollPeriod::class)->afterOpen($data['tanggal_efektif'] ?? null, 'The effective date of this termination');
    }

    /**
     * UAT 11-12-2026: a termination reason may name the employment types it is for (master Termination Reason, field
     * Employment Types): a permanent employee cannot get "end of contract". A reason without types fits every employee.
     */
    private function reasonNotForType(array $data, object $employee): ?string
    {
        $reason = json_decode((string) DB::connection('hris')->table('master_records')->where('collection', '/__terminasi')
            ->where('record_key', $data['kode_terminasi'] ?? '')->where('status', '!=', 'Deleted')->value('data'), true) ?: [];
        $types = array_values(array_filter(array_map('trim', explode(',', (string) ($reason['tipe_karyawan'] ?? '')))));
        if ($types === [] || in_array((string) $employee->employee_type_code, $types, true)) {
            return null;
        }

        return 'This termination reason is for employment type '.implode(', ', $types).' only; this employee is '.$employee->employee_type_code.'.';
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        // the clearance sheet is made by this posting, so the policy setting "clearance complete before posting" is gone (the user, 04-12-2026)
        $left = $data['tanggal_efektif'] < HrisTime::today();
        $undo = $this->change($employee, ($left ? ['employment_status' => 'Inactive'] : []) + ['resign_date' => $data['tanggal_efektif'],
            'last_working_date' => ($data['tanggal_kerja_terakhir'] ?? '') ?: null, 'termination_code' => $data['kode_terminasi']], $user);
        // the clearance sheet and the exit interview of the termination setup (the user, 04-12-2026)
        app(Offboarding::class)->open($row, $data, $employee, $user);
        // PPh-21 Employee Define: the PTKP, PPh template and KPP of the employee end on the effective date (UAT 09-12-2026)
        $undo['tax'] = $this->endTax((int) $employee->id, $data['tanggal_efektif'], $user);
        // BPJS Kesehatan and BPJS Ketenagakerjaan membership end on the effective date too; the payroll follows the membership
        // and the Personal Data Center shows it (the user, 11-12-2026: not an input of the termination, the result of the posting)
        $undo['bpjs'] = $this->endTax((int) $employee->id, $data['tanggal_efektif'], $user, ['BPJS_HEALTH', 'BPJS_EMPLOYMENT']);
        // the C&B Diary ends on the resign date (the user, 16-12-2026)
        $undo['cnb'] = \App\Services\Hris\Payroll\CnbDiary::endOnResign((int) $employee->id, $data['tanggal_efektif'], $user);

        return $undo;
    }

    public function unpost(object $row, array $data, array $undo, object $user): void
    {
        parent::unpost($row, $data, $undo, $user);
        app(Offboarding::class)->cancel($row, $user);
        $this->reopenTax($undo['tax'] ?? [], $user);
        $this->reopenTax($undo['bpjs'] ?? [], $user);
        \App\Services\Hris\Payroll\CnbDiary::restore($undo['cnb'] ?? [], $user, 'Termination unposted');
    }

    /**
     * A resignation told after the payroll of its month was posted (the user, 12-12-2026: "rutin terjadi karyawan yg resign namun
     * pemberitahuan setelah closing payroll"): the posted salary of the effective month does not block the posting; that salary
     * does not change and the final tax is done in PPh21 Final. A month that is only processed, or a later month, still blocks.
     */
    public function payrollLocked(int $employee, array $data, array $t, string $name, string $what): ?string
    {
        $range = $this->payrollMonths($data, $t);
        if ($range === null) {
            return null;
        }
        $lock = app(\App\Services\Hris\PayrollMonthLock::class);
        $months = $lock->employee($employee, $range[0], $range[1]);
        if (($months[$range[0]] ?? '') === 'Posted') {
            unset($months[$range[0]]);
        }

        return $lock->message($months, "$what this $name");
    }

    public function blocked(object $row, array $data): ?string
    {
        if (DB::connection('hris')->table('payroll_results')->where('source_transaction_id', $row->id)->where('status', 'Posted')->sharedLock()->exists()) {
            return 'PPh21 Final is already processed. Cancel it in PPh21 Final first.';
        }

        return $this->salaryDone((int) $row->employee_id, $data['tanggal_efektif'], 'unposted');
    }

    /** UAT 09-12-2026: a termination cannot be unapproved once the salary of its month (or later) is processed. */
    public function refusesUnapproval(object $row, array $data): ?string
    {
        return $this->salaryDone((int) $row->employee_id, $data['tanggal_efektif'], 'unapproved');
    }

    /**
     * Finding A4-30 (17-12-2026): the salary of the effective month was processed or posted with this termination: its result
     * recorded the resign date (a late resignation was posted before the termination, so its result has none).
     */
    private function paidWithResign(int $employee, string $date): bool
    {
        return DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employee)
            ->where('p.type', 'Salary')->where('p.period', substr($date, 0, 7))->whereIn('r.status', ['Processed', 'Posted'])->where('r.resign_date', $date)->sharedLock()->exists();
    }

    /** "Payroll 2026-11 is already processed …" when a salary result of the effective month or later exists, processed or posted */
    private function salaryDone(int $employee, string $date, string $what): ?string
    {
        $months = $this->payroll->results($employee, substr($date, 0, 7));
        // the posted salary of the effective month itself: a late resignation, see payrollLocked; unless that salary was processed
        // with this termination (finding A4-30, 17-12-2026: prorated, final tax of the resign month)
        if (($months[substr($date, 0, 7)] ?? '') === 'Posted' && ! $this->paidWithResign($employee, $date)) {
            unset($months[substr($date, 0, 7)]);
        }
        if (! $months) {
            return null;
        }
        $posted = array_keys(array_filter($months, fn ($s) => $s === 'Posted'));
        $all = implode(', ', array_keys($months));

        return $posted
            ? "The salary of $all is already processed (".implode(', ', $posted).' is posted). Unpost and ungenerate the payroll of '.implode(', ', $posted).' first, ungenerate the other months, then this termination can be '.$what.'.'
            : "The salary of $all is already processed. Ungenerate the payroll of $all first, then this termination can be $what.";
    }

    /** @return array<int, array{id:int, to:?string, end:string}> the records that were ended, for unpost */
    private function endTax(int $employee, string $date, object $user, array $kinds = ['PTKP', 'PPH_TEMPLATE', 'KPP']): array
    {
        $db = DB::connection('hris');
        $out = [];
        foreach ($kinds as $kind) {
            $r = $db->table('employee_assignments')->where('employee_id', $employee)->where('type', $kind)->where('is_active', true)
                ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $date))
                ->orderByDesc('effective_from')->orderByDesc('id')->lockForUpdate()->first();
            if ($r) {
                $db->table('employee_assignments')->where('id', $r->id)->update(['effective_to' => $date, 'version' => $r->version + 1,
                    'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
                $out[] = ['id' => $r->id, 'to' => $r->effective_to, 'end' => $date];
            }
        }

        return $out;
    }

    /** Puts back the end dates that posting set, unless someone changed them since. */
    private function reopenTax(array $ended, object $user): void
    {
        $db = DB::connection('hris');
        foreach ($ended as $u) {
            $r = $db->table('employee_assignments')->where('id', $u['id'])->lockForUpdate()->first(['id', 'version', 'effective_to']);
            if ($r && $r->effective_to === $u['end']) {
                $db->table('employee_assignments')->where('id', $r->id)->update(['effective_to' => $u['to'], 'version' => $r->version + 1,
                    'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
            }
        }
    }
}
