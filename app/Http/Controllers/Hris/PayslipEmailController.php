<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\PayslipEmail;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Send Payslip to e-mail, part of menu Salary Slip (the user, 10-12-2026). Send: the ticked employees of a month, at most 100
 * per call (the screen sends in parts); only employees within the data scope of the user; button Export of Salary Slip.
 * List: the sends of a month (Sent / Failed with the reason), one page at a time.
 */
class PayslipEmailController extends HrisController
{
    private const MENU = '/salary_slip';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private PayslipEmail $mailer, private ModuleStore $modules)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function send(Request $request): JsonResponse
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m'], 'employees' => ['required', 'array', 'min:1', 'max:100'], 'employees.*' => ['string', 'max:20']]);
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)['edit'], 'Export');
        $me = $this->user($request);
        $people = $this->scope->employees($me)->whereIn('employees.employee_no', array_values(array_unique($v['employees'])))
            ->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.personal_email', 'employees.birth_date', 'employees.company_code',
                'employees.physical_location_code', 'employees.department_code', 'employees.job_level_code'])->keyBy('employee_no');
        $out = ['sent' => 0, 'failed' => []];
        foreach (array_unique($v['employees']) as $no) {
            $e = $people[$no] ?? null;
            if ($e === null) {
                $out['failed'][] = ['employee_no' => $no, 'reason' => 'Not found or outside your data access'];
                continue;
            }
            $r = $this->mailer->send($e, $v['period'], $me);
            $r['status'] === 'Sent' ? $out['sent']++ : $out['failed'][] = ['employee_no' => $no, 'reason' => $r['reason']];
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Send Payslip', 'result' => 'OK', 'route' => self::MENU,
            'detail' => $v['period'].': '.$out['sent'].' sent, '.count($out['failed']).' failed'], $me));

        return $this->ok($out);
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['period' => ['nullable', 'date_format:Y-m'], 'status' => ['nullable', 'in:Sent,Failed'], 'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'between:1,100000'], 'limit' => ['nullable', 'integer', 'between:1,250']]);
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)['open']);
        $ids = $this->scope->employees($this->user($request))->select('employees.id');
        $q = $this->modules->query(PayslipEmail::LOG)->join('employees as e', 'e.id', '=', 'module_records.employee_id')->whereIn('module_records.employee_id', $ids)
            ->when($v['period'] ?? null, fn ($q, $p) => $q->where('module_records.record_date', $p.'-01'))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('module_records.status', $s))
            ->when(($v['search'] ?? '') !== '', fn ($q) => $q->where(fn ($w) => $w->where('e.employee_no', 'like', '%'.addcslashes($v['search'], '%_\\').'%')
                ->orWhere('e.full_name', 'like', '%'.addcslashes($v['search'], '%_\\').'%')));
        $limit = (int) ($v['limit'] ?? 25);
        $total = (clone $q)->count('module_records.id');
        $rows = $q->orderByDesc('module_records.id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get(['module_records.*', 'e.employee_no', 'e.full_name'])->map(function ($r) {
                $f = $this->modules->fields($r);

                return ['employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'period' => $f['period'] ?? '', 'status' => $r->status,
                    'reason' => $f['reason'] ?? '', 'email' => $f['email'] ?? '', 'sent_at' => $f['sent_at'] ?? (string) $r->created_at];
            });

        return $this->ok(['total' => $total, 'rows' => $rows]);
    }
}
