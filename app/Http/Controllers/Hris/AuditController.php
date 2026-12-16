<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

class AuditController extends HrisController
{
    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema, private SalaryVault $vault)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** the C&B Diary tab of Audit Trail: the postings of salary and job changes (the user, 16-12-2026) */
    public const DIARY_ROUTES = ['/employee_movement', '/trn_personal_salary', '/ScreenSalaryAdjustment', '/new_employee'];

    public const DIARY_ACTIONS = ['Post', 'Unpost', 'Approve', 'Unapprove', 'Cancel', 'Reject', 'Add', 'Upload'];

    /**
     * Newest first; the next page starts before the last id of this page.
     * One menu Audit Trail with two tabs, each with its own right in User Access (the user, 16-12-2026):
     * All Activity needs /audit_trail; tab=cnb (C&B Diary) needs /trn_cnb_diary and reads only the diary menus and actions.
     */
    public function index(Request $request)
    {
        $cnb = $request->query('tab') === 'cnb';
        $this->allow($request, $cnb ? '/trn_cnb_diary' : '/audit_trail', [$cnb ? '/trn_cnb_diary' : '/audit_trail']);
        $v = $request->validate([
            'tab' => ['nullable', 'in:all,cnb'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'action' => ['nullable', 'string', 'max:50'],
            'record' => ['nullable', 'string', 'max:255'],
            'routes' => ['nullable', 'string', 'max:500'],
            'limit' => ['nullable', 'integer', 'between:1,250'],
            // one page of a screen (C&B Diary, 09-12-2026): page, actions that start with one of a comma list, a search
            'page' => ['nullable', 'integer', 'min:1'],
            'actions' => ['nullable', 'string', 'max:300'],
            'search' => ['nullable', 'string', 'max:100'],
            'search_routes' => ['nullable', 'string', 'max:500'],
        ]);
        if ($cnb) {
            // the server decides what the diary is, not the screen: only its menus and its actions
            $asked = array_filter(explode(',', (string) ($v['routes'] ?? '')));
            $v['routes'] = implode(',', $asked === [] ? self::DIARY_ROUTES : (array_intersect($asked, self::DIARY_ROUTES) ?: ['-']));
            $v['actions'] = implode(',', self::DIARY_ACTIONS);
        }
        $salary = $this->access->canOpen($this->user($request), $this->schema->menus(config('hris_employee.salary_menu'))['open']);
        $like = fn (string $x) => addcslashes($x, '%_\\');
        $query = $this->db()->table('audit_logs')
            ->when($v['before_id'] ?? null, fn ($q, $id) => $q->where('id', '<', $id))
            ->when($v['action'] ?? null, fn ($q, $a) => $q->where('action', $a))
            ->when($v['record'] ?? null, fn ($q, $r) => $q->where('record', $r))
            // several menus at once, for example the C&B Diary (salary and job changes)
            ->when($v['routes'] ?? null, fn ($q, $r) => $q->whereIn('route', explode(',', $r)))
            ->when($v['actions'] ?? null, fn ($q, $a) => $q->where(function ($w) use ($a, $like) {
                foreach (array_filter(explode(',', $a)) as $x) {
                    $w->orWhere('action', 'like', $like(trim($x)).'%');
                }
            }))
            // the search: number, detail, user or action; search_routes are the menus whose name matched on the screen
            ->when(trim((string) ($v['search'] ?? '')) !== '' ? trim($v['search']) : null, fn ($q, $s) => $q->where(function ($w) use ($s, $like, $v) {
                foreach (['record', 'detail', 'user_name', 'action'] as $c) {
                    $w->orWhere($c, 'like', '%'.$like($s).'%');
                }
                if (! empty($v['search_routes'])) {
                    $w->orWhereIn('route', explode(',', $v['search_routes']));
                }
            }));
        $total = null;
        if (isset($v['page'])) {
            $total = (clone $query)->count();
            $query->offset(((int) $v['page'] - 1) * (int) ($v['limit'] ?? 50));
        }
        $rows = $query->orderByDesc('id')->limit((int) ($v['limit'] ?? 50))
            ->get(['id', 'occurred_at', 'user_code', 'user_name', 'group_name', 'action', 'result', 'route', 'record', 'before_value', 'after_value', 'detail', 'ip_address', 'device'])
            ->map(function ($r) use ($salary) {
                foreach (['before_value', 'after_value'] as $c) {
                    $v = $r->{$c} === null ? null : json_decode($r->{$c}, true);
                    $r->{$c} = ! is_array($v) ? $v : ($salary ? $this->vault->openJson($v, AuditService::purpose($r->route, $r->record)) : $this->vault->maskJson($v));
                }

                return $r;
            });

        return $this->ok($total === null ? $rows : ['total' => $total, 'rows' => $rows]);
    }
}
