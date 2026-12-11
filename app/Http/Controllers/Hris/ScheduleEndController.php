<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\Transactions\ScheduleEnd;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** End Schedule in Salary by Schedule (the user, 11-12-2026): a posted schedule that was paid already ends after a chosen month. */
class ScheduleEndController extends HrisController
{
    private const MENU = '/salary_by_schedule';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema, private ScheduleEnd $ender)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function end(Request $request, string $id): JsonResponse
    {
        $v = $request->validate(['month' => ['required', 'date_format:Y-m'], 'reason' => ['required', 'string', 'max:500']]);
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)['edit'], 'Edit');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($id, $v, $me) {
            $t = $this->db()->table('transactions as t')->join('employees as e', 'e.id', '=', 't.employee_id')->where('t.id', (int) $id)->where('t.type', self::MENU)
                ->whereIn('t.employee_id', $this->scope->employees($me)->select('employees.id'))->first(['t.id', 't.employee_id', 'e.employee_no'])
                ?? throw new HrisStop(404, 'NOT_FOUND', 'This schedule is not found.');
            $this->db()->table('employees')->where('id', $t->employee_id)->lockForUpdate()->first(['id']);
            $old = $this->ender->end((int) $t->id, $v['month'].'-01', $me, $v['reason']);
            $this->audit->add(['action' => 'End Schedule', 'route' => self::MENU, 'record' => 'Schedule #'.$t->id.' '.$t->employee_no,
                'detail' => 'Ends '.$v['month'].' (was '.($old === '' ? 'open' : substr($old, 0, 7)).'): '.$v['reason']], $me);

            return ['id' => (int) $t->id, 'ends' => $v['month'], 'was' => $old];
        }));
    }

    /** Extend in Salary by Schedule (UAT 11-12-2026): a posted schedule ends after a later month. */
    public function extend(Request $request, string $id): JsonResponse
    {
        $v = $request->validate(['month' => ['required', 'date_format:Y-m'], 'reason' => ['required', 'string', 'max:500']]);
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)['edit'], 'Edit');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($id, $v, $me) {
            $t = $this->db()->table('transactions as t')->join('employees as e', 'e.id', '=', 't.employee_id')->where('t.id', (int) $id)->where('t.type', self::MENU)
                ->whereIn('t.employee_id', $this->scope->employees($me)->select('employees.id'))->first(['t.id', 't.employee_id', 'e.employee_no'])
                ?? throw new HrisStop(404, 'NOT_FOUND', 'This schedule is not found.');
            $this->db()->table('employees')->where('id', $t->employee_id)->lockForUpdate()->first(['id']);
            $old = $this->ender->extend((int) $t->id, $v['month'].'-01', $me, $v['reason']);
            $this->audit->add(['action' => 'Extend Schedule', 'route' => self::MENU, 'record' => 'Schedule #'.$t->id.' '.$t->employee_no,
                'detail' => 'Ends '.$v['month'].' (was '.substr($old, 0, 7).'): '.$v['reason']], $me);

            return ['id' => (int) $t->id, 'ends' => $v['month'], 'was' => $old];
        }));
    }
}
