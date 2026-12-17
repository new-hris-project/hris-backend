<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Payroll\Severance;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Severance Pay Editor (finding A4-31, the user 17-12-2026; as the Pro-Int editor): per approved termination with Calculate Severance
 * the severance per item of the Severance Template of the employee's salary template, the totals and the take-home pay. The user
 * may change the amount of an editable item until Severance Pay Process has processed the termination; the process uses the result.
 */
class SeveranceController extends HrisController
{
    private const MENUS = ['/severance_editor', '/severance'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private ModuleStore $store)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** The terminations of the scope with Calculate Severance, with the totals of the editor. */
    public function index(Request $request)
    {
        $this->allow($request, Severance::EDITOR, self::MENUS);
        $rows = $this->db()->table('transactions as t')->join('employees as e', 'e.id', '=', 't.employee_id')->where('t.type', '/employee_termination')
            ->whereIn('t.status', ['Approved', 'Posted'])->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(t.data, '$.hitung_pesangon')) = 'Yes'")
            ->whereIn('t.employee_id', $this->scope->employees($this->user($request))->select('employees.id'))->orderByDesc('t.effective_date')->orderBy('e.employee_no')
            ->limit(500)->get(['t.id', 't.number', 't.status', 't.employee_id', 't.effective_date', 't.reason_code', 't.data', 'e.employee_no', 'e.full_name', 'e.join_date',
                'e.job_title_code', 'e.department_code', 'e.company_code']);
        $done = Severance::processed();

        return $this->ok($rows->map(function ($t) use ($done) {
            $c = Severance::compute($t);

            return $this->head($t, $done) + ['template' => $c['template'], 'items' => count($c['rows']), 'error' => $c['error'], 'totals' => $c['totals']];
        })->values());
    }

    public function show(Request $request, string $id)
    {
        $this->allow($request, Severance::EDITOR, self::MENUS);
        $t = $this->mine($request, (int) $id);
        [$version] = Severance::edits((int) $t->id);

        return $this->ok($this->head($t, Severance::processed()) + ['version' => $version] + Severance::compute($t));
    }

    /** Saves the amounts of the editable items (only those). The version is 0 when nothing was saved before. */
    public function update(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:0'], 'values' => ['present', 'array', 'max:100'], 'values.*' => ['nullable', 'string', 'max:20']]);
        $this->allow($request, Severance::EDITOR, self::MENUS, 'Edit');
        $me = $this->user($request);
        $t = $this->mine($request, (int) $id);

        return $this->ok($this->fresh(function () use ($t, $v, $me) {
            $this->db()->table('employees')->where('id', $t->employee_id)->lockForUpdate()->first(['id']);
            if (in_array((string) $t->id, Severance::processed(), true)) {
                throw new HrisStop(409, 'PROCESSED', 'Severance Pay Process has processed this termination. Cancel it there first, then change the amounts.');
            }
            $editable = array_column(array_filter(Severance::compute($t)['rows'], fn ($r) => $r['editable']), 'code');
            $values = [];
            $errors = [];
            foreach ($v['values'] as $code => $amount) {
                $code = (string) $code;
                if (! in_array($code, $editable, true)) {
                    $errors['values.'.$code][] = 'The item '.$code.' is not an editable item of this severance.';

                    continue;
                }
                if ($amount === null || $amount === '') {
                    continue;
                }
                if (! preg_match('/^\d{1,15}(\.\d{1,2})?$/', $amount)) {
                    $errors['values.'.$code][] = 'Use an amount of 0 or more, with at most 2 decimals.';

                    continue;
                }
                $values[$code] = $amount;
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $key = (string) $t->id;
            $old = $this->store->query(Severance::EDITS)->where('record_key', $key)->lockForUpdate()->first();
            $cols = $this->store->columns(Severance::EDITS, $key, ['employee_no' => $t->employee_no], ['values' => $values]);
            if ($old) {
                $this->saveVersion('module_records', $old->id, $v['version'], $cols, $me);
            } elseif ((int) $v['version'] !== 0 || ! $this->db()->table('module_records')->insertOrIgnore($cols + ['collection' => Severance::EDITS, 'record_key' => $key,
                'employee_id' => $t->employee_id, 'status' => 'Active', 'created_at' => HrisTime::now(), 'created_by' => $me->id])) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this severance. Reload it and try again.');
            }
            // the amounts are wages: the audit only says what was changed
            $this->audit->add(['action' => 'Edit', 'route' => Severance::EDITOR, 'record' => $t->number ?: 'Termination '.$t->id, 'detail' => 'Editable items: '.(implode(', ', array_keys($values)) ?: 'none')], $me);
            [$version] = Severance::edits((int) $t->id);

            return $this->head($t, Severance::processed()) + ['version' => $version] + Severance::compute($t);
        }));
    }

    private function mine(Request $request, int $id): object
    {
        $t = Severance::termination($id);
        if (! $this->scope->employees($this->user($request))->where('employees.id', $t->employee_id)->exists()) {
            throw new HrisStop(404, 'NOT_FOUND', 'This termination is not found, not approved, or does not calculate severance.');
        }

        return $t;
    }

    private function head(object $t, array $done): array
    {
        $d = json_decode((string) $t->data, true) ?: [];
        $name = fn (string $c, ?string $k) => $k ? (string) ($this->db()->table('master_records')->where('collection', $c)->where('record_key', $k)->value('name') ?? '') : '';

        return ['id' => (int) $t->id, 'number' => $t->number, 'status' => $t->status, 'employee_no' => $t->employee_no, 'full_name' => $t->full_name, 'join_date' => $t->join_date,
            'effective_date' => $t->effective_date, 'reason_code' => $t->reason_code, 'reason' => $name('/__terminasi', $t->reason_code), 'payment' => (string) ($d['bayar_pesangon'] ?? ''),
            'job_title' => $name('/posisi', $t->job_title_code) ?: (string) $t->job_title_code, 'organization' => $name('/department', $t->department_code) ?: (string) $t->department_code,
            'processed' => in_array((string) $t->id, $done, true)];
    }
}
