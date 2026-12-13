<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/**
 * Save as Draft (the user, 04-12-2026): a form that is not finished is kept on the server, so it stays when the
 * program is handed over and anyone who may edit the same menu can go on with it, within the employees they may see.
 * The values are encrypted. A draft is not a record: it is not checked, approved, listed in reports or paid until it is
 * saved in its form. Saving and deleting a draft are in the audit trail (without the values).
 */
class DraftController extends HrisController
{
    private const MAX = 200000;

    private const ROUTE = ['required', 'string', 'regex:/^\/[A-Za-z0-9_]{2,60}$/'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema, private SalaryVault $vault,
        private EmployeeScope $scope)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $v = $request->validate(['route' => self::ROUTE]);
        $me = $this->may($request, $v['route']);
        $rows = $this->db()->table('form_drafts')->where('route', $v['route'])->orderBy('id')->get();
        $seen = $this->visible($me, $rows->pluck('employee_no')->filter()->unique()->all());
        $names = $this->db()->table('users')->whereIn('id', $rows->pluck('created_by')->merge($rows->pluck('updated_by'))->filter()->unique()->all())->pluck('name', 'id');
        $out = [];
        foreach ($rows as $d) {
            if ($this->mine($me, $d) || ($d->employee_no !== null && isset($seen[$d->employee_no]))) {
                $out[] = $this->view($d) + ['created_by_name' => $names[$d->created_by] ?? null, 'updated_by_name' => $names[$d->updated_by] ?? null];
            }
        }

        return $this->ok($out);
    }

    public function save(Request $request)
    {
        $v = $request->validate(['route' => self::ROUTE, 'id' => ['nullable', 'integer'], 'data' => ['required', 'array']]);
        $me = $this->may($request, $v['route'], true);
        $text = json_encode($v['data'], JSON_UNESCAPED_UNICODE);
        if ($text === false || strlen($text) > self::MAX) {
            throw new HrisStop(422, 'TOO_LARGE', 'This draft is too large to keep.');
        }
        $no = $v['data']['nik'] ?? $v['data']['employee_no'] ?? null;
        $no = is_scalar($no) && (string) $no !== '' ? mb_substr((string) $no, 0, 30) : null;
        if ($no !== null && ! $this->visible($me, [$no])) {
            throw new HrisStop(422, 'NOT_FOUND', 'This employee is not found or not in your data access.');
        }
        $row = ['employee_no' => $no, 'data_encrypted' => $this->vault->seal($this->purpose($v['route']), $text), 'updated_by' => $me->id, 'updated_at' => HrisTime::now()];
        $id = $v['id'] ?? null;
        $this->atomic(function () use (&$id, $row, $v, $me) {
            if ($id !== null) {
                $old = $this->own($me, $v['route'], (int) $id, true);
                $this->db()->table('form_drafts')->where('id', $old->id)->update($row);
            } else {
                $id = $this->db()->table('form_drafts')->insertGetId($row + ['route' => $v['route'], 'created_by' => $me->id, 'created_at' => HrisTime::now()]);
            }
            $this->audit->add(['action' => 'Save draft', 'route' => $v['route'], 'record' => 'Draft #'.$id.($row['employee_no'] ? ' '.$row['employee_no'] : '')], $me);
        });

        return $this->ok($this->view($this->db()->table('form_drafts')->where('id', $id)->first()));
    }

    public function destroy(Request $request, string $id)
    {
        $route = (string) ($this->db()->table('form_drafts')->where('id', (int) $id)->value('route') ?? throw new HrisStop(404, 'NOT_FOUND', 'This draft is not found.'));
        $me = $this->may($request, $route, true);
        $this->atomic(function () use ($me, $route, $id) {
            $d = $this->own($me, $route, (int) $id, true);
            $this->db()->table('form_drafts')->where('id', $d->id)->delete();
            $this->audit->add(['action' => 'Delete draft', 'route' => $route, 'record' => 'Draft #'.$d->id.($d->employee_no ? ' '.$d->employee_no : '')], $me);
        });

        return $this->ok(['id' => (int) $id]);
    }

    /** A draft of this menu that the user may see (its employee within the data access). */
    private function own(object $me, string $route, int $id, bool $lock): object
    {
        $q = $this->db()->table('form_drafts')->where('id', $id)->where('route', $route);
        $d = ($lock ? $q->lockForUpdate() : $q)->first();
        if (! $d || ! ($this->mine($me, $d) || ($d->employee_no !== null && $this->visible($me, [$d->employee_no])))) {
            throw new HrisStop(404, 'NOT_FOUND', 'This draft is not found. It may have been saved or deleted already.');
        }

        return $d;
    }

    /** @return array<string, true> the employee numbers of $nos that the user may see */
    private function visible(object $me, array $nos): array
    {
        return $nos ? array_fill_keys($this->scope->employees($me)->whereIn('employees.employee_no', $nos)->pluck('employees.employee_no')->map(fn ($x) => (string) $x)->all(), true) : [];
    }

    /**
     * A draft of an employee is shared within the data access; a draft without an employee (a Mass Salary or a New Employee
     * form, which can hold salaries) only with the user who made it, or an Administrator (pen test 13-12-2026).
     */
    private function mine(object $me, object $d): bool
    {
        return (int) $d->created_by === (int) $me->id || ($d->employee_no === null && $this->access->isAdmin($me));
    }

    /** Opening a draft needs the menu; saving or deleting one needs Add or Edit of it (pen test 13-12-2026). */
    private function may(Request $request, string $route, bool $change = false): object
    {
        $menus = $this->schema->transaction($route)['menus'] ?? $this->schema->menus($route);
        $edit = $menus['edit'] ?? $menus['open'];
        $this->allow($request, $route, $edit);
        $me = $this->user($request);
        if ($change && ! $this->access->canUse($me, $edit, 'Add') && ! $this->access->canUse($me, $edit, 'Edit')) {
            $this->allow($request, $route, $edit, 'Edit');
        }

        return $me;
    }

    private function purpose(string $route): string
    {
        return SalaryVault::purpose('form_drafts.data', $route);
    }

    private function view(object $d): array
    {
        return ['id' => (int) $d->id, 'route' => $d->route, 'employee_no' => $d->employee_no, 'created_at' => $d->created_at, 'updated_at' => $d->updated_at,
            'data' => json_decode((string) $this->vault->open($this->purpose($d->route), $d->data_encrypted), true) ?: (object) []];
    }
}
