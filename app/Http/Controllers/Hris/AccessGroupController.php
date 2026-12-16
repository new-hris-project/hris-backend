<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccessGroupController extends HrisController
{
    private const JSON = ['member_rule', 'criteria', 'data_scope'];

    public function index()
    {
        return $this->ok($this->db()->table('access_groups')->orderBy('code')->pluck('id')->map(fn ($id) => $this->row($id, false)));
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'type' => ['required', 'in:Administrator,Company Administrator,Ordinary'],
        ] + $this->rules());
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $me) {
            $this->lockAdministrators();
            $this->check($v['type'], $v, null);
            $id = $this->db()->table('access_groups')->insertGetId($this->values($v) + [
                'code' => $v['code'], 'type' => $v['type'], 'is_core' => false, 'created_at' => HrisTime::now(), 'created_by' => $me->id,
            ]);
            $this->rights($id, $v);
            $row = $this->row($id);
            $this->audit->add(['action' => 'Add', 'route' => '/user_manager', 'record' => $v['code'], 'after' => $row], $me);

            return $row;
        }), 201);
    }

    /** The code and type do not change: a different type would change the rights of every member. */
    public function update(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']] + $this->rules());
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $me, $id) {
            $this->lockAdministrators();
            $limit = app(\App\Services\Hris\AdministratorLimit::class);
            $before = $limit->snapshot();
            $old = $this->row((int) $id);
            if ($v['status'] !== 'Active' && ($old['is_core'] || $old['id'] === (int) $me->group_id)) {
                throw new HrisStop(422, 'GROUP', $old['is_core'] ? 'A core group stays active.' : 'You cannot make your own group inactive.');
            }
            $this->check($old['type'], $v, $old['id']);
            $this->saveVersion('access_groups', $old['id'], $v['version'], $this->values($v), $me);
            $this->rights($old['id'], $v);
            $this->keepAnAdministrator();
            $limit->check($before, 'status');
            if ($v['status'] !== 'Active') {
                $this->sessions->endGroup($old['id']);
            }
            $row = $this->row($old['id']);
            $this->audit->add(['action' => 'Edit', 'route' => '/user_manager', 'record' => $old['code'], 'before' => $old, 'after' => $row], $me);

            return $row;
        }));
    }

    /** A group without users is deleted (the user, 05-12-2026). A core group and your own group stay. */
    public function destroy(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $me, $id) {
            $this->lockAdministrators();
            $old = $this->row((int) $id);
            if ($old['is_core'] || $old['id'] === (int) $me->group_id) {
                throw new HrisStop(422, 'GROUP', $old['is_core'] ? 'A core group is not deleted.' : 'You cannot delete your own group.');
            }
            if ((int) $old['version'] !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this group. Reload it and try again.');
            }
            if ($this->db()->table('users')->where('group_id', $old['id'])->exists()) {
                throw new HrisStop(409, 'USED', 'This group has users, so it cannot be deleted. Move the users to another group, or make the group Inactive.');
            }
            $this->db()->table('access_group_companies')->where('group_id', $old['id'])->delete();
            $this->db()->table('access_group_menus')->where('group_id', $old['id'])->delete();
            $this->db()->table('access_groups')->where('id', $old['id'])->delete();
            $this->keepAnAdministrator();
            $this->audit->add(['action' => 'Delete', 'route' => '/user_manager', 'record' => $old['code'], 'before' => $old], $me);

            return ['id' => $old['id'], 'status' => 'Deleted'];
        }));
    }

    /** The employees who are members of a Non User group: those who meet every kind of its criteria (one code of a kind is enough). */
    public function members(string $id)
    {
        $g = $this->row((int) $id, false);
        $q = $this->db()->table('employees')->where('employment_status', 'Active')->where('employee_no', 'not like', '~%');
        $col = ['company' => 'company_code', 'organization' => 'department_code', 'job_title' => 'job_title_code', 'job_level' => 'job_level_code',
            'location' => 'physical_location_code', 'employee_type' => 'employee_type_code'];
        $by = [];
        foreach ((array) ($g['member_rule']['criteria'] ?? []) as $c) {
            $by[$c['kind']][] = $c['code'];
        }
        if (($g['member_rule']['member'] ?? 'User') !== 'Non User' || ! $by) {
            return $this->ok([]);
        }
        foreach ($by as $kind => $codes) {
            $q->whereIn($col[$kind], $codes);
        }

        return $this->ok($q->orderBy('employee_no')->limit(5000)->get(['employee_no', 'full_name', 'company_code', 'department_code', 'job_title_code', 'job_level_code', 'physical_location_code']));
    }

    /** A Company Administrator needs its companies; a Non User group has no users. */
    private function check(string $type, array $v, ?int $id): void
    {
        if ($type === 'Company Administrator' && ! $v['companies']) {
            throw new HrisStop(422, 'GROUP', 'Choose the companies of this Company Administrator group (Company Trustee).');
        }
        if (($v['member_rule']['member'] ?? 'User') === 'Non User') {
            if ($type !== 'Ordinary') {
                throw new HrisStop(422, 'GROUP', 'Only an Ordinary group can have the members by criteria (Non User).');
            }
            if (empty($v['member_rule']['criteria'])) {
                throw new HrisStop(422, 'GROUP', 'Add at least one criterion of the members (Member by Criteria).');
            }
            if ($id !== null && $this->db()->table('users')->where('group_id', $id)->exists()) {
                throw new HrisStop(422, 'GROUP', 'This group has users. Move them to another group before the members become Non User.');
            }
        }
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'member_rule' => ['required', 'array:member,trustee,criteria'],
            // Member Type (Crystal): User = users join the group; Non User = the employees who meet the criteria are its members
            'member_rule.member' => ['nullable', 'in:User,Non User'],
            'member_rule.criteria' => ['nullable', 'array', 'max:500'],
            'member_rule.criteria.*' => ['array:kind,code'],
            'member_rule.criteria.*.kind' => ['required', 'in:company,organization,job_title,job_level,location,employee_type'],
            'member_rule.criteria.*.code' => ['required', 'string', 'max:50'],
            'member_rule.trustee' => ['required', 'in:All,Selected'],
            'criteria' => ['required', 'array:org,jl,loc,dep'],
            'criteria.*' => ['boolean'],
            'data_scope' => ['present', 'array:loc,jl,org'],
            'data_scope.*' => ['array', 'max:1000'],
            'data_scope.*.*' => ['string', 'max:50'],
            'companies' => ['present', 'array', 'max:500'],
            'companies.*' => ['string', 'max:20', 'distinct'],
            'menus' => ['present', 'array', 'max:500'],
            'menus.*' => ['array:route,buttons'],
            'menus.*.route' => ['required', 'string', 'max:150', 'regex:#^/[a-z0-9_/-]+$#', 'distinct'],
            'menus.*.buttons' => ['present', 'array'],
            'menus.*.buttons.*' => ['string', Rule::in(config('hris.buttons'))],
            'status' => ['required', 'in:Active,Inactive'],
        ];
    }

    private function values(array $v): array
    {
        $v['criteria'] = array_map('boolval', $v['criteria']);

        return ['name' => $v['name'], 'status' => $v['status']] + array_map('json_encode', array_intersect_key($v, array_flip(self::JSON)));
    }

    private function rights(int $id, array $v): void
    {
        $this->db()->table('access_group_companies')->where('group_id', $id)->delete();
        $this->db()->table('access_group_menus')->where('group_id', $id)->delete();
        $this->db()->table('access_group_companies')->insert(array_map(fn ($c) => ['group_id' => $id, 'company_code' => $c], $v['companies']));
        $this->db()->table('access_group_menus')->insert(array_map(fn ($m) => [
            'group_id' => $id, 'menu_route' => $m['route'], 'buttons' => json_encode(array_values(array_unique($m['buttons']))),
        ], $v['menus']));
    }

    private function row(int $id, bool $lock = true): array
    {
        $q = $this->db()->table('access_groups')->where('id', $id);
        $g = ($lock ? $q->lockForUpdate() : $q)->first(['id', 'code', 'name', 'type', 'is_core', 'member_rule', 'criteria', 'data_scope', 'status', 'version']);
        if (! $g) {
            throw new HrisStop(404, 'NOT_FOUND', 'This access group is not found.');
        }
        $r = (array) $g;
        foreach (self::JSON as $k) {
            $r[$k] = $r[$k] === null ? null : json_decode($r[$k], true);
        }
        $r['is_core'] = (bool) $r['is_core'];
        $r['companies'] = $this->db()->table('access_group_companies')->where('group_id', $id)->orderBy('company_code')->pluck('company_code')->all();
        $r['menus'] = $this->db()->table('access_group_menus')->where('group_id', $id)->orderBy('menu_route')->get()
            ->map(fn ($m) => ['route' => $m->menu_route, 'buttons' => json_decode($m->buttons, true)])->all();

        return $r;
    }
}
