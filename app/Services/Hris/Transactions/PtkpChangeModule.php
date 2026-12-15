<?php

namespace App\Services\Hris\Transactions;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/**
 * PTKP Changes as in Blue (PPh-21 › PPh-21 Changes › PTKP Changes): the new PTKP and its Start Year are entered, then posted.
 * The user, 04-12-2026: a PTKP changes once a year, after the December payroll (the final closing) of the year before. So the
 * new PTKP starts on 1 January of the Start Year, one change per employee and year, and Post waits for that December payroll.
 * Posting ends the PTKP record that runs then on 31 December and adds the new one; Unpost puts the old one back.
 */
class PtkpChangeModule extends Module
{
    /**
     * The Start Year is not chosen (the user, 04-12-2026): it is the year after the last payroll month in HRIS
     * (payroll up to December 2026: 2027).
     */
    public static function startYear(): string
    {
        $last = DB::connection('hris')->table('payroll_runs')->where('type', 'Salary')->max('period');

        return (string) (($last ? (int) substr($last, 0, 4) : (int) substr(HrisTime::now(), 0, 4)) + 1);
    }

    public function defaults(): array
    {
        return ['tahun' => self::startYear()];
    }

    /**
     * An upload gives only the employee and the new PTKP (the user, 04-12-2026): the Start Year and its date are filled in
     * here; the existing PTKP is filled in by prepare().
     */
    public function hint(object $employee): array
    {
        return ['ptkp_lama' => $this->current($employee->id, self::startYear().'-01-01')?->code ?? ''];
    }

    public function onSave(array $in): array
    {
        $year = self::startYear();
        // the Reason is no longer asked (the user, 15-12-2026); an older record keeps its reason in its data
        unset($in['alasan']);

        return ['tahun' => $year, 'tanggal' => $year.'-01-01'] + $in;
    }

    public function prepare(array $data, ?object $employee = null): array
    {
        $data['tanggal'] = preg_match('/^\d{4}$/', $data['tahun']) ? $data['tahun'].'-01-01' : '';
        // the PTKP that runs on 1 January of the Start Year, shown as Existing next to the New one for the approval
        if ($employee !== null && $data['tanggal'] !== '') {
            $data['ptkp_lama'] = $this->current($employee->id, $data['tanggal'])?->code ?? '';
        }

        return $data;
    }

    public function problems(array $data, object $employee, ?int $id): array
    {
        $now = $this->current($employee->id, $data['tanggal']);
        // once a tax year, also against a PTKP record of that year from PPh-21 Employee Define or a Personal Data Change (the user, 15-12-2026)
        $taken = DB::connection('hris')->table('employee_assignments')->where('employee_id', $employee->id)->where('type', 'PTKP')->where('is_active', true)
            ->whereBetween('effective_from', [$data['tahun'].'-01-01', $data['tahun'].'-12-31'])->where('effective_from', '<>', substr((string) ($employee->join_date ?? ''), 0, 10))
            // a record posted by a PTKP change is found by the rule "unique" of the type, with its number
            ->where(fn ($q) => $q->whereNull('source_transaction_id')->orWhereNotIn('source_transaction_id', fn ($s) => $s->from('transactions')->select('id')->where('type', '/ptkp_change')))->value('effective_from');

        $waiting = $this->waiting($employee, $data['tahun']);

        return match (true) {
            $waiting !== null => ['tahun' => "A PTKP can change only once a year. Personal Data Change $waiting already changes the PTKP for {$data['tahun']}. Post or cancel it first."],
            $taken !== null => ['tahun' => "A PTKP can change only once a year. This employee already has a PTKP from $taken. Change or remove that record first."],
            $now !== null && $now->code === $data['kode_ptkp'] => ['kode_ptkp' => "The employee already has PTKP {$data['kode_ptkp']} in {$data['tahun']}."],
            $this->later($employee->id, $data['tanggal']) !== null => ['tahun' => 'The employee has a PTKP record that starts after 1 January '.$data['tahun'].'. Change that record first.'],
            default => [],
        };
    }

    public function post(object $row, array $data, object $employee, object $user): array
    {
        $year = (int) $data['tahun'];
        if (! $this->closed($employee->id, $year - 1)) {
            throw new HrisStop(409, 'NOT_CLOSED', 'A PTKP changes once a year, after the December payroll. Post the payroll of December '.($year - 1).' first.');
        }
        if ($why = $this->paid($employee->id, $data['tanggal'])) {
            throw new HrisStop(409, 'PAYROLL_POSTED', 'The new PTKP counts from January '.$year.'. '.$why);
        }
        $db = DB::connection('hris');
        $now = HrisTime::now();
        $old = $this->current($employee->id, $data['tanggal'], true);
        $undo = ['old' => null, 'old_to' => null, 'old_active' => false];
        if ($old !== null) {
            $undo = ['old' => $old->id, 'old_to' => $old->effective_to, 'old_active' => $old->effective_from === $data['tanggal']];
            // a record that starts on the same day does not count any more; an older one ends the day before
            $db->table('employee_assignments')->where('id', $old->id)->update(($undo['old_active'] ? ['is_active' => false] : ['effective_to' => ($year - 1).'-12-31'])
                + ['version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $user->id]);
        }
        $undo['new'] = $db->table('employee_assignments')->insertGetId(['employee_id' => $employee->id, 'type' => 'PTKP', 'code' => $data['kode_ptkp'],
            'effective_from' => $data['tanggal'], 'effective_to' => $old?->effective_to, 'is_active' => true, 'source_transaction_id' => $row->id,
            'created_at' => $now, 'created_by' => $user->id]);

        return $undo;
    }

    public function blocked(object $row, array $data): ?string
    {
        return $this->paid($row->employee_id, $data['tanggal']);
    }

    public function unpost(object $row, array $data, array $undo, object $user): void
    {
        $db = DB::connection('hris');
        $now = HrisTime::now();
        $db->table('employee_assignments')->where('id', $undo['new'] ?? 0)->update(['is_active' => false, 'updated_at' => $now, 'updated_by' => $user->id]);
        if ($undo['old'] ?? null) {
            $old = $db->table('employee_assignments')->where('id', $undo['old'])->lockForUpdate()->first(['id', 'version']);
            $db->table('employee_assignments')->where('id', $old->id)->update(($undo['old_active'] ? ['is_active' => true] : ['effective_to' => $undo['old_to']])
                + ['version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $user->id]);
        }
    }

    /**
     * The December payroll of the year is posted: the employee's own December salary is posted, or, for an employee who
     * had no December salary (he joined later), a December salary of that year is posted for someone.
     */
    private function closed(int $employee, int $year): bool
    {
        $db = DB::connection('hris');
        $december = fn () => $db->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->where('p.period', $year.'-12');
        $own = $december()->where('r.employee_id', $employee)->pluck('r.status');

        return $own->isNotEmpty() ? $own->every(fn ($s) => $s === 'Posted') : $december()->where('r.status', 'Posted')->exists();
    }

    /** The PTKP record that runs on the date. */
    private function current(int $employee, string $date, bool $lock = false): ?object
    {
        return DB::connection('hris')->table('employee_assignments')->where('employee_id', $employee)->where('type', 'PTKP')->where('is_active', true)
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    /** A Personal Data Change that waits (Open or Approved) with a new PTKP for the year, from PPh-21 Employee Define or ESS (the user, 15-12-2026). */
    private function waiting(object $employee, string $year): ?string
    {
        $records = app(\App\Http\Controllers\Hris\EmployeeRecordController::class);
        foreach (DB::connection('hris')->table('personal_data_changes')->where('employee_id', $employee->id)->whereIn('status', ['Open', 'Approved'])->get(['number', 'changes_encrypted']) as $r) {
            foreach (json_decode((string) app(\App\Services\Hris\SensitiveData::class)->open('personal_data_change:'.$employee->id, $r->changes_encrypted), true) ?: [] as $c) {
                if (($c['field'] ?? '') === '__row' && ($c['kind'] ?? '') === 'PTKP' && ($c['op'] ?? '') === 'add'
                    && substr($records->ptkpStart($employee, substr((string) ($c['data']['effective_from'] ?? ''), 0, 10)), 0, 4) === $year) {
                    return $r->number;
                }
            }
        }

        return null;
    }

    private function later(int $employee, string $date): ?string
    {
        return DB::connection('hris')->table('employee_assignments')->where('employee_id', $employee)->where('type', 'PTKP')->where('is_active', true)
            ->where('effective_from', '>', $date)->value('effective_from');
    }
}
