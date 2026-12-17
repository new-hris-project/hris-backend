<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Payroll\CnbDiary;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** C&B Diary: Extend and Close of a posted record, and the records in force of an employee (the user, 16-12-2026). */
class CnbDiaryController extends HrisController
{
    private const MENU = CnbDiary::COLLECTION;

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema, private ModuleStore $store)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** Close (end earlier) or Extend (end later) an Active record. */
    public function end(Request $request, string $id): JsonResponse
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'action' => ['required', 'in:close,extend'], 'to' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500']]);
        $this->allow($request, self::MENU, $this->schema->modules()[self::MENU]['menus']['edit'], 'Edit');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($id, $v, $me) {
            $r = $this->store->query(self::MENU)->where('module_records.id', (int) $id)
                ->whereIn('module_records.employee_id', $this->scope->employees($me)->select('employees.id'))->lockForUpdate()->first()
                ?? throw new HrisStop(404, 'NOT_FOUND', 'This C&B Diary is not found.');
            if ((int) $r->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }

            return CnbDiary::changeEnd($r, $v['action'], $v['to'], $me, trim($v['reason']));
        }));
    }

    /** The C&B Diary records of one employee in force on a date (default today), for the screens that show the current data. */
    public function inForce(Request $request): JsonResponse
    {
        $v = $request->validate(['employee_no' => ['required', 'string', 'max:30'], 'date' => ['nullable', 'date_format:Y-m-d']]);
        $this->allow($request, self::MENU, array_values(array_unique(array_merge($this->schema->modules()[self::MENU]['menus']['open'], ['/salary_by_schedule', '/personal_data_center']))));
        $e = $this->scope->employees($this->user($request))->where('employees.employee_no', $v['employee_no'])->first(['employees.id'])
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
        $rows = CnbDiary::inForce([(int) $e->id], $v['date'] ?? HrisTime::today())[(int) $e->id] ?? [];

        return $this->ok(array_map(fn ($x) => array_diff_key($x, ['master' => 1]), $rows));
    }
}
