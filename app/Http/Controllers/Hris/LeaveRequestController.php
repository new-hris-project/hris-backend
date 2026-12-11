<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\EssOnBehalf;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Schedule Leave & Absence > New Leave / Absence (the user, 10-12-2026): a leave request as in mobile ESS, but HR picks the
 * employee first. It is not a separate menu. The request is made in ESS for that employee (EssOnBehalf): the same leave types,
 * balance, borrowing, unpaid days, checks and messages, and the leader approves it in ESS as always. Once approved, HRIS takes
 * it into the list of Schedule Leave & Absence (EssLeavePull).
 *
 * Rights (User Group), of the menu /leave_schedule: the menu lets the employee's leave, balance and requests be seen,
 * Add sends a new request, Edit cancels one (a pending request at once, an approved one by asking the leader), as Cancel of the
 * transactions. Only an Active employee the user may see (data scope).
 */
class LeaveRequestController extends HrisController
{
    public const MENU = '/leave_schedule';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private EssOnBehalf $ess)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /**
     * GET leave-request?from=&to= : the leave requests of all employees the user may see (data scope), whose leave dates fall in
     * the period, read from ESS (hris/leave_list, the list of get_trn_leave for many employees). Each row also gets the employee's
     * name and department in HRIS, and hris: the numbers of Schedule Leave & Absence it became once approved (EssLeavePull,
     * EssPermitPull). {rows, can:{add, cancel}}
     */
    public function index(Request $request)
    {
        $this->allow($request, self::MENU, [self::MENU]);
        $v = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        if (Carbon::parse($v['from'])->diffInDays(Carbon::parse($v['to'])) > 366) {
            throw new HrisStop(422, 'RANGE', 'Use a period of at most one year.');
        }
        $user = $this->user($request);
        $can = ['add' => $this->access->canUse($user, [self::MENU], 'Add'), 'cancel' => $this->access->canUse($user, [self::MENU], 'Edit')];
        // all employees: no list is sent; otherwise only the employees of the scope
        $niks = $this->access->dataScope($user)['all'] ? null
            : $this->scope->employees($user)->pluck('employees.employee_no')->map(fn ($n) => (string) $n)->all();
        if ($niks === []) {
            return $this->ok(['rows' => [], 'can' => $can]);
        }
        [$status, $json] = $this->ess->call('POST', 'leave_list', '', [], ['nik' => $niks, 'from' => $v['from'], 'to' => $v['to']]);
        if ($status >= 400 || ($json['success'] ?? true) === false || ! is_array($json['data'] ?? null)) {
            return $this->refused($status, $json);
        }
        $rows = $json['data'];
        $emp = $this->db()->table('employees')->whereIn('employee_no', array_values(array_unique(array_map(fn ($r) => (string) ($r['nik'] ?? ''), $rows))))
            ->get(['employee_no', 'full_name', 'department_code', 'employment_status'])->keyBy('employee_no');
        $taken = [];
        foreach (['cuti' => 'trn_cuti', 'izin' => 'trn_izin'] as $type => $source) {
            $ids = array_map(fn ($r) => (int) $r['id'], array_filter($rows, fn ($r) => ($r['type'] ?? '') === $type));
            if ($ids) {
                $this->db()->table('ess_links as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
                    ->where('l.source', $source)->whereIn('l.source_id', $ids)->where('l.state', 'posted')->orderBy('l.part')
                    ->get(['l.source_id', 't.number'])->each(function ($l) use (&$taken, $type) {
                        $taken[$type.$l->source_id][] = $l->number;
                    });
            }
        }
        $dept = [];
        foreach ($rows as &$r) {
            $e = $emp[(string) ($r['nik'] ?? '')] ?? null;
            $code = $e->department_code ?? null;
            $r['nama'] = $e->full_name ?? null;
            $r['employment_status'] = $e->employment_status ?? null;
            $r['department'] = $code === null ? null : ($dept[$code] ??= $this->masterName('/department', $code));
            $r['hris'] = $taken[($r['type'] ?? '').($r['id'] ?? '')] ?? [];
        }
        unset($r);

        return $this->ok(['rows' => $rows, 'can' => $can]);
    }

    /** GET leave-request/employees?search= : Active employees the user may see, [{nik, nama, jabatan, department}] */
    public function employees(Request $request)
    {
        $this->allow($request, self::MENU, [self::MENU]);
        $q = trim((string) $request->query('search', ''));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $rows = $this->scope->employees($this->user($request))->where('employees.employment_status', 'Active')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('employees.employee_no', 'like', $like)->orWhere('employees.full_name', 'like', $like)))
            ->orderBy('employees.full_name')->limit(30)->get(['employees.employee_no', 'employees.full_name']);

        return $this->ok($rows->map(fn ($r) => ['nik' => (string) $r->employee_no, 'nama' => $r->full_name])->all());
    }

    /**
     * GET leave-request/{nik}: what the Leave screens of mobile ESS show for this employee, read from ESS at once:
     * types (GET leave_type), summary (the leave block of the dashboard), holidays (get_holiday), approver, requests (get_trn_leave).
     * A part ESS refused comes back null with its message in errors, so the rest still shows.
     */
    public function show(Request $request, string $nik)
    {
        $this->allow($request, self::MENU, [self::MENU]);
        $employee = $this->employee($request, $nik);
        $parts = $this->ess->many(['types' => 'leave_type', 'summary' => 'leave_summary', 'holidays' => 'get_holiday', 'approver' => 'approver', 'requests' => 'get_trn_leave'], $nik);
        $out = ['employee' => $employee, 'errors' => (object) []];
        $errors = [];
        foreach ($parts as $name => [$status, $json]) {
            if ($name === 'types' && $status === 404 && array_key_exists('data', $json)) {
                // HrisOnBehalf: the employee is not in the ESS data (mst_biodata)
                throw new HrisStop(422, 'NOT_IN_ESS', 'This employee has no ESS data yet, so leave cannot be requested in ESS.');
            }
            if ($name === 'types' && ($status >= 400 || ($json['success'] ?? false) !== true)) {
                // without the leave types nothing can be requested
                throw new HrisStop($status >= 500 ? 502 : 422, (string) ($json['code'] ?? 'ESS_REFUSED'), (string) ($json['message'] ?? 'ESS could not answer.'));
            }
            $ok = $status < 400 && ($json['success'] ?? false) === true;
            $out[$name] = $ok ? ($json['data'] ?? null) : null;
            if (! $ok) {
                $errors[$name] = (string) ($json['message'] ?? 'ESS could not answer.');
            }
        }
        $out['errors'] = (object) $errors;
        $out['can'] = ['add' => $this->access->canUse($this->user($request), [self::MENU], 'Add'), 'cancel' => $this->access->canUse($this->user($request), [self::MENU], 'Edit')];

        return $this->ok($out);
    }

    /** POST leave-request/{nik} {kode_activity, date[], start_time?, end_time?, reason, image[] (base64)}: POST create_leave of ESS */
    public function store(Request $request, string $nik)
    {
        $this->allow($request, self::MENU, [self::MENU], 'Add');
        $employee = $this->employee($request, $nik);
        $v = $request->validate([
            'kode_activity' => ['required', 'string', 'max:30'],
            'date' => ['required', 'array', 'min:1', 'max:62'],
            'date.*' => ['required', 'date_format:Y-m-d', 'distinct'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:500'],
            'image' => ['nullable', 'array', 'max:10'],
            // a file of at most 2 MB, as ESS allows (base64 is a third larger)
            'image.*' => ['string', 'max:2800000'],
        ], ['reason.required' => 'Reason is required', 'date.required' => 'Please select leave date', 'kode_activity.required' => 'Leave type must be selected']);
        $body = ['kode_activity' => $v['kode_activity'], 'date' => array_values($v['date']), 'start_time' => $v['start_time'] ?? null,
            'end_time' => $v['end_time'] ?? null, 'reason' => trim($v['reason']), 'image' => array_values($v['image'] ?? [])];
        [$status, $json] = $this->ess->call('POST', 'create_leave', $nik, [], $body);
        if ($status >= 400 || ($json['success'] ?? false) !== true) {
            return $this->refused($status, $json);
        }
        $dates = $body['date'];
        sort($dates);
        $this->atomic(fn () => $this->audit->add(['action' => 'Add', 'route' => self::MENU, 'record' => $nik.' '.$employee['nama'],
            'detail' => 'Leave request in ESS: '.$body['kode_activity'].', '.count($dates).' day(s) '.$dates[0].($dates[0] !== end($dates) ? ' to '.end($dates) : '')], $this->user($request)));

        return $this->ok(['message' => (string) ($json['message'] ?? 'Leave has been created')]);
    }

    /** POST leave-request/{nik}/cancel {id, kode_activity, type (cuti|izin), reason}: PATCH cancel_leave of ESS */
    public function cancel(Request $request, string $nik)
    {
        $this->allow($request, self::MENU, [self::MENU], 'Edit');
        $employee = $this->employee($request, $nik);
        $v = $request->validate([
            'id' => ['required', 'regex:/^\d{1,12}$/'],
            'kode_activity' => ['required', 'string', 'max:30'],
            'type' => ['required', 'in:cuti,izin'],
            'reason' => ['required', 'string', 'max:500'],
        ], ['reason.required' => 'Reason is required']);
        [$status, $json] = $this->ess->call('PATCH', 'cancel_leave', $nik, [], ['id' => (string) $v['id'], 'kode_activity' => $v['kode_activity'], 'type' => $v['type'], 'reason' => trim($v['reason'])]);
        if ($status >= 400 || ($json['success'] ?? false) !== true) {
            return $this->refused($status, $json);
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Cancel', 'route' => self::MENU, 'record' => $nik.' '.$employee['nama'],
            'detail' => 'Leave request in ESS: '.$v['type'].' #'.$v['id'].' ('.$v['kode_activity'].'): '.(string) ($json['message'] ?? '')], $this->user($request)));

        return $this->ok(['message' => (string) ($json['message'] ?? 'Successfully canceled leave')]);
    }

    /** GET leave-request/{nik}/file?path= : an attachment of one of this employee's requests, as a download */
    public function file(Request $request, string $nik)
    {
        $this->allow($request, self::MENU, [self::MENU]);
        $this->employee($request, $nik);
        $path = (string) $request->query('path', '');
        // only a file of this employee's own requests, as get_trn_leave lists them
        [$status, $json] = $this->ess->call('GET', 'get_trn_leave', $nik);
        $mine = collect($status < 400 ? ($json['data'] ?? []) : [])->flatMap(fn ($r) => (array) ($r['image'] ?? []))->map(fn ($p) => (string) $p);
        if ($path === '' || ! $mine->contains($path)) {
            return $this->fail(404, 'NOT_FOUND', 'The file was not found.');
        }
        [$status, $json] = $this->ess->call('GET', 'getFile', $nik, ['file_path' => $path]);
        $bin = $status < 400 && is_string($json['data'] ?? null) ? base64_decode($json['data'], true) : false;
        if ($bin === false || $bin === '') {
            return $this->fail(404, 'NOT_FOUND', 'The file was not found.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bin) ?: 'application/octet-stream';
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($path)) ?: 'attachment';

        return response($bin, 200, ['Content-Type' => $mime, 'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store']);
    }

    /** the employee, Active and in the user's data scope: {nik, nama, jabatan, department, lokasi} */
    private function employee(Request $request, string $nik): array
    {
        if (! preg_match('/^[A-Za-z0-9._-]{1,30}$/', $nik)) {
            throw new HrisStop(404, 'NOT_FOUND', 'Employee not found.');
        }
        $e = $this->scope->employees($this->user($request))->where('employees.employee_no', $nik)
            ->first(['employees.employee_no', 'employees.full_name', 'employees.employment_status', 'employees.job_title_code', 'employees.department_code', 'employees.physical_location_code']);
        if (! $e) {
            throw new HrisStop(404, 'NOT_FOUND', 'Employee not found.');
        }
        if ($e->employment_status !== 'Active') {
            throw new HrisStop(422, 'NOT_ACTIVE', 'Only an Active employee can request leave.');
        }

        return ['nik' => (string) $e->employee_no, 'nama' => $e->full_name, 'jabatan' => $this->masterName('/posisi', $e->job_title_code),
            'department' => $this->masterName('/department', $e->department_code), 'lokasi' => $this->masterName('/lokasi', $e->physical_location_code)];
    }

    private function masterName(string $collection, ?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }
        $row = $this->db()->table('master_records')->where('collection', $collection)->where('record_key', $code)->value('name');

        return $row ?: $code;
    }

    /** a refusal of ESS as HRIS answers one: 422 with its message (and its code, e.g. unpaid_leave_approval_not_set) */
    private function refused(int $status, array $json)
    {
        $message = (string) ($json['message'] ?? 'ESS refused the request.');

        return response()->json(['success' => false, 'code' => (string) ($json['code'] ?? 'ESS_REFUSED'), 'message' => $message], $status >= 500 ? 502 : 422);
    }
}
