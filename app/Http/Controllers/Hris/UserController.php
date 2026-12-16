<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PasswordService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

class UserController extends HrisController
{
    private const JSON = ['initiator', 'extra_menus', 'extra_menu_release', 'extra_data_scope', 'admin_groups'];

    /** what only an Administrator sets: a user who administers some groups keeps them as they are (no one gives more than the group) */
    private const ADMIN_ONLY = ['is_admin_view', 'initiator', 'extra_menus', 'extra_menu_release', 'extra_data_scope', 'admin_groups'];

    private const SHOW = ['id', 'user_id', 'name', 'employee_no', 'email', 'group_id', 'is_admin_view', 'payroll', 'expires_on', 'initiator', 'extra_menus', 'extra_menu_release', 'extra_data_scope', 'must_change_password', 'locked_until', 'last_login_at', 'status', 'version', 'totp_enabled_at', 'admin_groups', 'inactive_reason'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private PasswordService $passwords)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $me = $this->user($request);
        $q = $this->db()->table('users')->orderBy('user_id');
        if (! $this->access->isAdmin($me)) {
            $q->whereIn('group_id', $this->access->adminGroups($me))->where('id', '<>', $me->id);
        }

        return $this->ok($q->get(self::SHOW)->map(fn ($u) => $this->view($u)));
    }

    /** The user groups a user may get from this administrator: every group of users for an Administrator, else its own groups. */
    public function groups(Request $request)
    {
        $me = $this->user($request);
        $q = $this->db()->table('access_groups')->orderBy('code');
        if (! $this->access->isAdmin($me)) {
            $q->whereIn('id', $this->access->adminGroups($me))->where('type', 'Ordinary');
        }

        return $this->ok($q->get(['id', 'code', 'name', 'type', 'status', 'member_rule'])
            ->filter(fn ($g) => (json_decode((string) $g->member_rule, true)['member'] ?? 'User') !== 'Non User')
            ->map(fn ($g) => ['id' => $g->id, 'code' => $g->code, 'name' => $g->name, 'type' => $g->type, 'status' => $g->status])->values());
    }

    /** A user who failed the password too often (Blue: Unblock User): the lock ends, the password stays. */
    public function unblock(Request $request, string $id)
    {
        $me = $this->user($request);
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return $this->ok($this->atomic(function () use ($id, $v, $me) {
            $old = $this->row((int) $id);
            $this->mine($me, $old);
            $this->saveVersion('users', $old['id'], $v['version'], ['failed_attempts' => 0, 'locked_until' => null], $me);
            $this->audit->add(['action' => 'Unblock', 'route' => '/user_manager', 'record' => $old['user_id'], 'detail' => 'The lock after wrong passwords ended'], $me);

            return $this->row($old['id']);
        }));
    }

    public function store(Request $request)
    {
        $v = $request->validate(['user_id' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._@-]+$/']] + $this->rules());
        $me = $this->user($request);
        $password = $this->passwords->oneTime();
        $row = $this->atomic(function () use ($v, $me, $password) {
            $this->lockAdministrators();
            $limit = app(\App\Services\Hris\AdministratorLimit::class);
            $before = $limit->snapshot();
            $this->group($v['group_id'], $me);
            $id = $this->db()->table('users')->insertGetId(['status' => 'Open'] + $this->limited($me, $this->values($v), null) + [
                'user_id' => $v['user_id'], 'password_hash' => $this->passwords->hash($password), 'must_change_password' => true,
                'created_at' => HrisTime::now(), 'created_by' => $me->id,
            ]);
            $limit->check($before);
            $row = $this->row($id);
            $this->audit->add(['action' => 'Add', 'route' => '/user_manager', 'record' => $v['user_id'], 'after' => $row], $me);

            return $row;
        });

        // shown once; only its hash is kept
        return $this->ok(['user' => $row, 'one_time_password' => $password], 201);
    }

    public function update(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']] + $this->rules());
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $me, $id) {
            $this->lockAdministrators();
            $old = $this->row((int) $id);
            $this->mine($me, $old);
            $limit = app(\App\Services\Hris\AdministratorLimit::class);
            $before = $limit->snapshot();
            $group = $this->group($v['group_id'], $me);
            if ($v['status'] === 'Open' && $old['status'] !== 'Open') {
                throw new HrisStop(422, 'STATUS', 'An activated user goes back to Inactive, not to Open.');
            }
            if ($old['id'] === (int) $me->id && ($v['status'] !== 'Active' || $group->type !== 'Administrator')) {
                throw new HrisStop(422, 'SELF', 'You cannot remove your own access.');
            }
            $values = $this->limited($me, $this->values($v), $old);
            if ($v['status'] === 'Inactive' && $old['status'] !== 'Inactive') {
                // Blue: the reason is asked when a user is made inactive
                $reason = trim((string) ($v['reason'] ?? ''));
                if (mb_strlen($reason) < 5) {
                    throw new HrisStop(422, 'REASON', 'Write why this user is made inactive (at least 5 characters).');
                }
                $values['inactive_reason'] = $reason;
            } elseif ($v['status'] !== 'Inactive') {
                $values['inactive_reason'] = null;
            }
            $this->saveVersion('users', $old['id'], $v['version'], $values, $me);
            $this->keepAnAdministrator();
            $limit->check($before);
            if ($v['status'] !== 'Active') {
                $this->sessions->endAll($old['id']);
            }
            $row = $this->row($old['id']);
            $this->audit->add(['action' => 'Edit', 'route' => '/user_manager', 'record' => $old['user_id'], 'before' => $old, 'after' => $row], $me);

            return $row;
        }));
    }

    /** Also unlocks the account. The user must change this password after signing in. */
    public function resetPassword(Request $request, string $id)
    {
        $me = $this->user($request);
        if ((int) $id === (int) $me->id) {
            throw new HrisStop(422, 'SELF', 'Use Change Password for your own account.');
        }
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $password = $this->passwords->oneTime();
        $row = $this->atomic(function () use ($id, $v, $me, $password) {
            $old = $this->row((int) $id);
            $this->mine($me, $old);
            $this->saveVersion('users', $old['id'], $v['version'], [
                'password_hash' => $this->passwords->hash($password), 'must_change_password' => true,
                'password_changed_at' => null, 'failed_attempts' => 0, 'locked_until' => null,
            ], $me);
            $this->sessions->endAll($old['id']);
            $this->audit->add(['action' => 'Reset Password', 'route' => '/user_manager', 'record' => $old['user_id'], 'detail' => 'All sessions of this user ended'], $me);

            return $this->row($old['id']);
        });

        return $this->ok(['user' => $row, 'one_time_password' => $password]);
    }

    /** A user who lost the phone: two-step sign-in is turned off; the user can turn it on again with a new app. */
    public function resetTwoFactor(Request $request, string $id)
    {
        $me = $this->user($request);
        if ((int) $id === (int) $me->id) {
            throw new HrisStop(422, 'SELF', 'Turn off your own two-step sign-in in your account.');
        }
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return $this->ok($this->atomic(function () use ($id, $v, $me) {
            $old = $this->row((int) $id);
            $this->mine($me, $old);
            $this->saveVersion('users', $old['id'], $v['version'], ['totp_secret_encrypted' => null, 'totp_enabled_at' => null, 'totp_last_step' => null], $me);
            $this->sessions->endAll($old['id']);
            $this->audit->add(['action' => 'Reset 2FA', 'route' => '/user_manager', 'record' => $old['user_id'], 'detail' => 'Two-step sign-in turned off; all sessions of this user ended'], $me);

            return $this->row($old['id']);
        }));
    }

    private function rules(): array
    {
        $route = ['string', 'max:150', 'regex:#^/[a-z0-9_/-]+$#'];

        return [
            'name' => ['required', 'string', 'max:255'],
            // every user ID belongs to an employee: it stops working the day after the employee leaves (the user, 05-12-2026).
            // Closing a user ID (status Inactive) is always allowed, also for an old user ID without an employee or of a leaver.
            'employee_no' => [\Illuminate\Validation\Rule::requiredIf(fn () => request()->input('status') !== 'Inactive'), 'nullable', 'string', 'max:30', function ($attr, $value, $fail) {
                if (request()->input('status') === 'Inactive') {
                    return;
                }
                $e = $this->db()->table('employees')->where('employee_no', (string) $value)->first(['join_date', 'resign_date', 'last_working_date']);
                if (! $e) {
                    $fail('Choose the employee of this user ID: this employee number is not found.');
                } elseif (\App\Services\Hris\EmployeeAccess::employeeEnded($e)) {
                    $fail('This employee has left the company: a user ID cannot be given to them.');
                }
            }],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'group_id' => ['required', 'integer'],
            'is_admin_view' => ['required', 'boolean'],
            // Crystal: Payroll = may the user see payroll data; User ID Expiration = the last day the user ID works
            'payroll' => ['nullable', 'boolean'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'initiator' => ['nullable'],
            'extra_menus' => ['nullable', 'array', 'max:500'], 'extra_menus.*' => $route,
            'extra_menu_release' => ['nullable', 'array', 'max:500'], 'extra_menu_release.*' => $route,
            'extra_data_scope' => ['nullable', 'array:add,rem'],
            'extra_data_scope.*' => ['array:loc,jl,org'],
            'extra_data_scope.*.*' => ['array', 'max:1000'],
            'extra_data_scope.*.*.*' => ['string', 'max:50'],
            'status' => ['required', 'in:Open,Active,Inactive'],
            'reason' => ['nullable', 'string', 'max:255'],
            // Blue Administrator View: the ordinary user groups whose users this user may manage
            'admin_groups' => ['nullable', 'array', 'max:200'], 'admin_groups.*' => ['integer', 'min:1'],
        ];
    }

    private function values(array $v): array
    {
        $o = array_intersect_key($v, array_flip(['name', 'employee_no', 'email', 'group_id', 'status']));
        $o['is_admin_view'] = (bool) $v['is_admin_view'];
        $o['payroll'] = (bool) ($v['payroll'] ?? true);
        $o['expires_on'] = $v['expires_on'] ?? null;
        foreach (self::JSON as $k) {
            $o[$k] = isset($v[$k]) ? json_encode($v[$k]) : null;
        }

        return $o;
    }

    /** A user who administers some groups works only on the users of those groups, never on itself; others are "not found". */
    private function mine(object $me, array $user): void
    {
        if (! $this->access->isAdmin($me) && ((int) $user['id'] === (int) $me->id || ! in_array((int) $user['group_id'], $this->access->adminGroups($me), true))) {
            throw new HrisStop(404, 'NOT_FOUND', 'This user is not found.');
        }
    }

    /** For a user who administers some groups: what only an Administrator sets stays as it was, and Payroll only if it has Payroll itself. */
    private function limited(object $me, array $values, ?array $old): array
    {
        if ($this->access->isAdmin($me)) {
            $ids = json_decode((string) ($values['admin_groups'] ?? 'null'), true) ?: [];
            if ($ids) {
                $ok = $this->db()->table('access_groups')->whereIn('id', $ids)->where('type', 'Ordinary')->get(['id', 'member_rule'])
                    ->filter(fn ($g) => (json_decode((string) $g->member_rule, true)['member'] ?? 'User') !== 'Non User')->count();
                if ($ok !== count(array_unique($ids))) {
                    throw new HrisStop(422, 'ADMIN_GROUPS', 'A user may administer only ordinary user groups of users.');
                }
                $values['admin_groups'] = json_encode(array_values(array_unique(array_map('intval', $ids))));
            } else {
                $values['admin_groups'] = null;
            }

            return $values;
        }
        foreach (self::ADMIN_ONLY as $k) {
            $was = $old[$k] ?? null;
            $values[$k] = $k === 'is_admin_view' ? (bool) $was : ($was === null ? null : json_encode($was));
        }
        if (! ($me->payroll ?? true)) {
            $values['payroll'] = $old ? (bool) $old['payroll'] : false;
        }

        return $values;
    }

    private function group(int $id, object $me): object
    {
        if (! $this->access->isAdmin($me) && ! in_array($id, $this->access->adminGroups($me), true)) {
            throw new HrisStop(422, 'GROUP', 'Choose one of the user groups you administer.');
        }
        $g = $this->db()->table('access_groups')->where('id', $id)->lockForUpdate()->first(['id', 'type', 'status', 'member_rule']);
        if (! $g || $g->status !== 'Active') {
            throw new HrisStop(422, 'GROUP', 'Choose an active access group.');
        }
        if ((json_decode((string) $g->member_rule, true)['member'] ?? 'User') === 'Non User') {
            throw new HrisStop(422, 'GROUP', 'This group has its members by criteria (Non User); choose a group of users.');
        }

        return $g;
    }

    private function row(int $id): array
    {
        $u = $this->db()->table('users')->where('id', $id)->lockForUpdate()->first(self::SHOW);
        if (! $u) {
            throw new HrisStop(404, 'NOT_FOUND', 'This user is not found.');
        }

        return $this->view($u);
    }

    private function view(object $u): array
    {
        $r = (array) $u;
        foreach (self::JSON as $k) {
            $r[$k] = $r[$k] === null ? null : json_decode($r[$k], true);
        }
        $r['is_admin_view'] = (bool) $r['is_admin_view'];
        $r['payroll'] = (bool) $r['payroll'];
        $r['must_change_password'] = (bool) $r['must_change_password'];
        $r['two_factor'] = $r['totp_enabled_at'] !== null;
        unset($r['totp_enabled_at']);

        return $r;
    }
}
