<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\FieldRules;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * BPJS Kesehatan additional members of an employee (UAT 09-12-2026, as the old HRIS): each member in force in a month adds
 * the percentage of the BPJS Kesehatan Template to the deduction of the employee (Payroll Engine). Rights of the menu
 * BPJS Kesehatan Membership. A member is removed by making it inactive; it stays in the database.
 */
class BpjsFamilyController extends HrisController
{
    private const MENU = '/employee_bpjs_kesehatan';

    private const TABLE = 'employee_bpjs_health_family';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private FieldRules $rules)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** The members of one employee, all periods. */
    public function index(Request $request, string $id)
    {
        $this->may($request);
        $e = $this->employee($request, (int) $id);

        return $this->ok($this->db()->table(self::TABLE)->where('employee_id', $e->id)->where('is_active', true)
            ->orderBy('effective_from')->orderBy('id')->get()->map(fn ($r) => $this->view($r))->all());
    }

    /** The number of members in force today per employee the user may see: {employee_no: n}. */
    public function counts(Request $request)
    {
        $this->may($request);
        $today = substr(HrisTime::now(), 0, 10);

        return $this->ok($this->db()->table(self::TABLE.' as f')->join('employees as e', 'e.id', '=', 'f.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))
            ->where('f.is_active', true)->where('f.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('f.effective_to')->orWhere('f.effective_to', '>=', $today))
            ->groupBy('e.employee_no')->selectRaw('e.employee_no, count(*) as n')->pluck('n', 'employee_no')->map(fn ($n) => (int) $n)->all());
    }

    public function store(Request $request, string $id)
    {
        $v = $request->validate(['data' => ['required', 'array', 'max:10']]);
        $this->may($request, 'Add');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $v, $me) {
            $e = $this->employee($request, (int) $id, true);
            $cols = $this->columns($e, $v['data'], null);
            // a processed or posted payroll keeps the data it used (findings 11-12-2026)
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseRecord((int) $e->id, null, $cols, 'add this member');
            $new = $this->db()->table(self::TABLE)->insertGetId($cols + ['employee_id' => $e->id, 'is_active' => true, 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            $view = $this->view($this->db()->table(self::TABLE)->where('id', $new)->first());
            $this->log($me, 'Add', $e->employee_no, null, $view);

            return $view;
        }), 201);
    }

    /** With is_active = false the member does not count any more (Delete). */
    public function update(Request $request, string $id, string $member)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'is_active' => ['required', 'boolean'], 'data' => ['present', 'array', 'max:10']]);
        $this->may($request, 'Edit');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $member, $v, $me) {
            $e = $this->employee($request, (int) $id, true);
            $old = $this->db()->table(self::TABLE)->where('employee_id', $e->id)->where('id', (int) $member)->where('is_active', true)->lockForUpdate()->first()
                ?? throw new HrisStop(404, 'NOT_FOUND', 'This member is not found.');
            if (! $v['is_active'] && $v['data']) {
                throw new HrisStop(422, 'DATA', 'Do not change the data of a member that you remove.');
            }
            $save = $v['is_active'] ? $this->columns($e, $v['data'], $old) : ['is_active' => false];
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseRecord((int) $e->id, (array) $old, $save, $v['is_active'] ? 'change this member' : 'remove this member');
            $this->saveVersion(self::TABLE, $old->id, $v['version'], $save, $me);
            $after = $this->view($this->db()->table(self::TABLE)->where('id', $old->id)->first());
            $this->log($me, $v['is_active'] ? 'Edit' : 'Delete', $e->employee_no, $this->view($old), $after);

            return $after;
        }));
    }

    private function columns(object $e, array $in, ?object $old): array
    {
        $fields = config('hris_new_employee.bpjs_family');
        $known = $old ? array_map(fn ($k) => $old->{$k}, array_combine(array_keys($fields), array_keys($fields))) : [];
        $data = $this->rules->check($fields, $in, $known);
        $errors = [];
        if ($data['effective_to'] !== '' && $data['effective_to'] < $data['effective_from']) {
            $errors['effective_to'] = 'The end date is before the start date.';
        }
        // the same person twice in the same period would be charged twice
        $end = $data['effective_to'] === '' ? '9999-12-31' : $data['effective_to'];
        $twice = $this->db()->table(self::TABLE)->where('employee_id', $e->id)->where('is_active', true)->when($old, fn ($q) => $q->where('id', '<>', $old->id))
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($data['name']))])->where('effective_from', '<=', $end)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_from']))->lockForUpdate()->value('effective_from');
        if ($twice !== null) {
            $errors['name'] = "This person is already an additional member from $twice in this period.";
        }
        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $errors));
        }

        return array_map(fn ($x) => $x === '' ? null : $x, $data);
    }

    private function view(object $r): array
    {
        return ['id' => $r->id, 'version' => $r->version, 'is_active' => (bool) $r->is_active, 'name' => $r->name, 'relation_code' => $r->relation_code,
            'effective_from' => $r->effective_from, 'effective_to' => $r->effective_to, 'note' => $r->note];
    }

    private function may(Request $request, ?string $button = null): void
    {
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)[$button === null ? 'open' : 'edit'], $button);
    }

    private function employee(Request $request, int $id, bool $lock = false): object
    {
        $q = $this->scope->employees($this->user($request))->where('employees.id', $id);

        return ($lock ? $q->lockForUpdate() : $q)->first(['employees.*']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
    }

    private function log(object $me, string $action, string $employeeNo, ?array $before, ?array $after): void
    {
        $this->audit->add(['action' => $action, 'route' => self::MENU, 'record' => $employeeNo, 'before' => $before, 'after' => $after,
            'detail' => 'BPJS Kesehatan additional member'], $me);
    }
}
