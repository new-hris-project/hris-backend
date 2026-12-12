<?php

namespace App\Services\Hris\Transactions;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled PCNs (the user, 12-12-2026): a PCN posted before its effective date changes nothing until that date. On the date
 * (daily job hris:pcn-apply-due, the first request of the day, and before Payroll Generate, Raw Data and the reports, so a
 * missed day does no harm) it is applied with the posting code of MovementModule, in the order of the effective dates, with an
 * audit row. Its undo data then holds what the posting changed, so Unpost works as for any posted PCN.
 */
class PcnDue
{
    public function __construct(private SalaryVault $vault, private AuditService $audit)
    {
    }

    /** once a day, on the first request of the day */
    public function daily(): void
    {
        if (Cache::add('hris.pcn-due.'.HrisTime::today(), 1, 90000)) {
            $this->apply();
        }
    }

    /**
     * Applies every scheduled PCN whose effective date has come (of the given employees only, when given).
     *
     * @param ?array<int, int> $employees
     * @return array{applied:int, failed:array<int, string>} failed: PCN id => why
     */
    public function apply(?array $employees = null): array
    {
        $rows = DB::connection('hris')->table('transactions')->where('type', '/employee_movement')->where('status', 'Posted')
            ->where('effective_date', '<=', HrisTime::today())->whereRaw('effective_date > DATE(posted_at)')
            ->when($employees !== null, fn ($q) => $q->whereIn('employee_id', $employees ?: [0]))
            ->orderBy('effective_date')->orderBy('id')->get(['id', 'undo_data']);
        $out = ['applied' => 0, 'failed' => []];
        foreach ($rows as $r) {
            if (! MovementModule::waiting($r->undo_data)) {
                continue;
            }
            try {
                $out['applied'] += $this->one((int) $r->id);
            } catch (\Throwable $e) {
                // the PCN stays scheduled and is tried again; a message of the rules (no KPP setting …) is kept, a database error is not
                $out['failed'][(int) $r->id] = $e instanceof \App\Http\Controllers\Hris\HrisStop ? $e->getMessage() : $e::class;
                Log::warning('Scheduled PCN '.$r->id.' was not applied: '.$out['failed'][(int) $r->id]);
            }
        }

        return $out;
    }

    private function one(int $id): int
    {
        return DB::connection('hris')->transaction(function () use ($id) {
            $db = DB::connection('hris');
            $row = $db->table('transactions')->where('id', $id)->lockForUpdate()->first();
            if (! $row || $row->status !== 'Posted' || ! MovementModule::waiting($row->undo_data) || (string) $row->effective_date > HrisTime::today()) {
                return 0;
            }
            $employee = $db->table('employees')->where('id', $row->employee_id)->lockForUpdate()->first();
            if (! $employee) {
                return 0;
            }
            $data = $this->open($row, 'data');
            // the change is made in the name of the user who posted it; the audit says that the effective date applied it
            $user = (object) ['id' => $row->posted_by, 'user_id' => 'SYSTEM', 'name' => 'HRIS: scheduled PCN'];
            $snapshot = $this->open($row, 'snapshot');
            $snapshot['employee'] = array_intersect_key((array) $employee, array_flip(['employee_no', 'full_name', 'company_code', 'department_code', 'job_title_code',
                'job_level_code', 'employee_type_code', 'physical_location_code', 'payroll_location_code']));
            $module = app(MovementModule::class);
            // entered while an earlier PCN of the employee waited: its rules are checked now, with the employee as that one left it
            if (! empty((json_decode((string) $row->undo_data, true) ?: [])['recheck']) && ($why = $module->applyProblems($data, $employee, (int) $row->id))) {
                throw new \App\Http\Controllers\Hris\HrisStop(409, 'RULES', implode(' ', $why));
            }
            $undo = $module->post($row, $data, $employee, $user) + ['applied_at' => HrisTime::now()];
            $db->table('transactions')->where('id', $row->id)->update(['undo_data' => $this->seal($row, 'undo_data', $undo), 'snapshot' => $this->seal($row, 'snapshot', $snapshot),
                'version' => $row->version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $row->posted_by]);
            $this->audit->add(['action' => 'Apply', 'route' => '/employee_movement', 'record' => ($row->number ?? '#'.$row->id).' '.$employee->employee_no,
                'before' => ['status' => 'Posted (scheduled)'], 'after' => ['status' => 'Posted'],
                'detail' => 'Scheduled PCN applied on its effective date '.date('d-m-Y', strtotime((string) $row->effective_date))], $user);

            return 1;
        });
    }

    private function open(object $row, string $column): array
    {
        return $this->vault->openJson(json_decode($row->{$column} ?? '{}', true) ?: [], SalaryVault::purpose('transactions.'.$column, (int) $row->employee_id));
    }

    private function seal(object $row, string $column, array $v): string
    {
        $v = $this->vault->sealJson($v, SalaryVault::purpose('transactions.'.$column, (int) $row->employee_id), config('hris.salary_fields'));

        return json_encode((object) $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
