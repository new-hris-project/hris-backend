<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\Payroll\ThrSetup;
use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\ClearanceSetup;
use App\Services\Hris\ExitInterviewSetup;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\FieldRules;
use App\Services\Hris\HrisTime;
use App\Services\Hris\DevelopmentRecords;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\UsageService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The other modules: recruitment, development, medical, business trips and some payroll settings. Their fields are in
 * schema.json ("modules"). All fields are kept encrypted. A process goes Open → Approved → Closed, or Rejected or
 * Canceled; other lists are Active or Inactive. Records are never deleted.
 */
class ModuleController extends HrisController
{
    /** list modules that payroll reads: a record is used once a payroll was posted after it was added */
    private const PAYROLL_LISTS = ['/employee_npp_bpjs_kesehatan', '/employee_npp_bpjs_tk', '/employee_last_spt'];

    /**
     * The same record twice (the user, 14-12-2026): the fields that must be equal ("same", compared without case and spaces)
     * and the date range that must not overlap ("overlap"), per list without a code of its own. An employee list compares the
     * records of the same employee. Records Canceled, Rejected, Inactive or Deleted do not count; a record never conflicts with itself.
     */
    private const SAME = [
        '/cnb_exception' => ['same' => ['code', 'type'], 'overlap' => ['from', 'to'], 'field' => 'from', 'label' => 'item code, type and overlapping dates', 'end' => true],
        '/tp_ik_rate' => ['same' => ['period'], 'label' => 'period'],
        '/employee_npp_bpjs_kesehatan' => ['same' => ['bu'], 'overlap' => ['start_date', 'end_date'], 'label' => 'BU and overlapping dates'],
        '/employee_npp_bpjs_tk' => ['same' => ['mapped_npp'], 'overlap' => ['start_date', 'end_date'], 'label' => 'NPP and overlapping dates'],
        '/pdr_result' => ['same' => ['year'], 'label' => 'year'],
        '/training_record' => ['same' => ['training_name', 'training_date'], 'label' => 'training and date'],
        '/exit_interview' => ['same' => ['termination_no'], 'label' => 'termination number'],
        '/training_plan' => ['same' => ['title', 'start_date'], 'label' => 'title and start date'],
        '/reminder_setup' => ['same' => ['jenis', 'hari'], 'label' => 'kind and days'],
    ];

    /** status => next status => button */
    private const PROCESS = [
        'Open' => ['Approved' => 'Approve', 'Rejected' => 'Approve', 'Canceled' => 'Edit'],
        'Approved' => ['Open' => 'Approve', 'Closed' => 'Post'],
        'Closed' => ['Approved' => 'Unpost'],
    ];

    /** statuses that are not counted as the same record */
    private const NOT_COUNTED = ['Canceled', 'Rejected', 'Inactive', 'Deleted'];

    private const LIST = ['Active' => ['Inactive' => 'Delete'], 'Inactive' => ['Active' => 'Edit']];

    /**
     * A setup made as a draft (Exit Clearance and Exit Interview Setup, the user 05-12-2026): it is used once it is posted.
     * A draft can be changed and deleted; a posted one is never changed, only made Inactive, and Active again.
     */
    private const DRAFT = ['Open' => ['Active' => 'Post'], 'Active' => ['Inactive' => 'Edit'], 'Inactive' => ['Active' => 'Edit']];

    /**
     * A setup with an approval (the user, 04-12-2026): Open → Approved → Active (Post), or Open → Active at the approval when
     * the Payroll Policy says "Post on approval". Payroll only uses Active records.
     */
    private const APPROVE_THEN_POST = [
        'Open' => ['Approved' => 'Approve', 'Canceled' => 'Edit'],
        'Approved' => ['Open' => 'Approve', 'Active' => 'Post'],
        'Active' => ['Approved' => 'Unpost', 'Inactive' => 'Delete'],
        'Inactive' => ['Active' => 'Edit'],
    ];

    private const POST_ON_APPROVAL = [
        'Open' => ['Active' => 'Approve', 'Canceled' => 'Edit'],
        'Approved' => ['Open' => 'Approve', 'Active' => 'Post'],
        'Active' => ['Open' => 'Approve', 'Inactive' => 'Delete'],
        'Inactive' => ['Active' => 'Edit'],
    ];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private FieldRules $rules, private ModuleStore $store, private PolicyService $policies)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** The modules this user can open, with their fields and buttons. */
    public function types(Request $request)
    {
        $u = $this->user($request);
        $out = [];
        foreach ($this->schema->modules() as $name => $m) {
            if ($this->access->canOpen($u, $m['menus']['open'])) {
                $out[] = ['collection' => $name, 'title' => $m['title'], 'fields' => $m['fields'], 'employee' => $m['employee'], 'employee_scope' => $m['employee_scope'] ?? 'active', 'process' => $m['process'], 'auto' => (bool) ($m['auto'] ?? false), 'approval' => $this->approval($m),
                    'buttons' => array_values(array_filter(config('hris.buttons'), fn ($b) => $this->access->canUse($u, $m['menus']['edit'], $b)))];
            }
        }

        return $this->ok($out);
    }

    public function index(Request $request)
    {
        $v = $request->validate(['collection' => ['required', 'string', 'max:100'], 'status' => ['nullable', 'string', 'max:50'], 'employee_no' => ['nullable', 'string', 'max:30'], 'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'between:1,100000'], 'limit' => ['nullable', 'integer', 'between:1,250'],
            'where' => ['nullable', 'array', 'max:3'], 'where.*' => ['nullable', 'string', 'max:200']]);
        $m = $this->known($request, $v['collection']);
        // a module without an employee (e.g. the contract letter of a candidate): the search looks inside the opened fields
        $inData = ($v['search'] ?? '') !== '' && ! ($m['employee'] ?? false);
        $limit = (int) ($v['limit'] ?? 50);
        $q = $this->query($request, $v['collection'])->when($v['status'] ?? null, fn ($q, $x) => $q->where('module_records.status', $x))
            ->when($v['employee_no'] ?? null, fn ($q, $x) => $q->where('employees.employee_no', $x));
        // a list page: the search finds the employee (ID or name); the fields of a record are private and encrypted (server paging, 07-12-2026)
        if (($v['search'] ?? '') !== '' && ! $inData) {
            $like = '%'.addcslashes($v['search'], '%_'.'\\').'%';
            $q->where(fn ($w) => $w->where('employees.employee_no', 'like', $like)->orWhere('employees.full_name', 'like', $like));
        }
        $cols = ['module_records.*', 'employees.employee_no', 'employees.full_name'];
        // where[field]=a,b: a field of the record (encrypted), so it is compared after the server opens it;
        // only fields of the module, e.g. the pool of a candidate for the Recruitment board (07-12-2026)
        $where = array_filter($v['where'] ?? [], fn ($x, $k) => is_string($k) && isset($this->schema->modules()[$v['collection']]['fields'][$k]), ARRAY_FILTER_USE_BOTH);
        if ($where || $inData) {
            // a,b = one of the values; a..b = from a to b (dates, e.g. the purchase date of the Purchase Report)
            $want = array_map(fn ($x) => str_contains((string) $x, '..') ? explode('..', (string) $x, 2) : array_map('trim', explode(',', (string) $x)), $where);
            $range = array_map(fn ($x) => str_contains((string) $x, '..'), $where);
            $hit = [];
            for ($p = 0; ; $p++) {
                $chunk = (clone $q)->orderByDesc('module_records.id')->offset($p * 1000)->limit(1000)->get($cols);
                foreach ($chunk as $r) {
                    $row = $this->view($r);
                    foreach ($want as $k => $vals) {
                        $got = (string) ($row['data'][$k] ?? '');
                        if ($range[$k] ? ($got === '' || ($vals[0] !== '' && $got < $vals[0]) || ($vals[1] !== '' && $got > $vals[1])) : ! in_array($got, $vals, true)) {
                            continue 2;
                        }
                    }
                    if ($inData && mb_stripos(json_encode($row['data'], JSON_UNESCAPED_UNICODE), $v['search']) === false) {
                        continue;
                    }
                    $hit[] = $row;
                }
                if ($chunk->count() < 1000) {
                    break;
                }
            }

            return $this->ok(['total' => count($hit), 'rows' => array_slice($hit, ((int) ($v['page'] ?? 1) - 1) * $limit, $limit)]);
        }

        return $this->ok(['total' => (clone $q)->count(), 'rows' => $q->orderByDesc('module_records.id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get(['module_records.*', 'employees.employee_no', 'employees.full_name'])->map(fn ($r) => $this->view($r))]);
    }

    public function store(Request $request)
    {
        $v = $request->validate(['collection' => ['required', 'string', 'max:100'], 'request_id' => ['required', 'uuid'], 'employee_no' => ['nullable', 'string', 'max:30'], 'data' => ['required', 'array', 'max:100']]);
        $m = $this->known($request, $v['collection'], 'Add');
        $this->notAuto($m);
        $me = $this->user($request);

        return $this->ok(...$this->atomic(function () use ($request, $v, $m, $me) {
            $data = $this->rules->check($m['fields'], $v['data']);
            $this->checkSetup($v['collection'], $data);
            $e = $m['employee'] ? $this->employee($me, (string) ($v['employee_no'] ?? '')) : null;
            DevelopmentRecords::check($v['collection'], $data, fn (string $y) => $this->appraisalTaken($e?->id, $y, null), $this->planStatus(...));
            \App\Services\Hris\Payroll\LastSptCheck::check($v['collection'], $e?->id, $data, true);
            $this->activeOnly($m, $e);
            // a code of its own, or the number of the request: the same click never adds two records
            $key = ($data['kode'] ?? '') !== '' ? $data['kode'] : Str::lower($v['request_id']);
            $old = $this->store->query($v['collection'])->where('record_key', $key)->lockForUpdate()->first();
            if ($old) {
                if (($data['kode'] ?? '') !== '' || (int) $old->created_by !== (int) $me->id) {
                    throw new HrisStop(409, 'DUPLICATE', 'This code is already used.');
                }

                return [$this->view($this->row($request, $old->id)), 200];
            }
            $this->twin($v['collection'], $data, $e === null ? null : (int) $e->id, null);
            // a processed or posted payroll keeps the data it used (findings 11-12-2026)
            if (! ($m['process'] || $this->approval($m) || ($m['draft'] ?? false))) {
                app(\App\Services\Hris\PayrollMonthLock::class)->refuseModule($v['collection'], $e === null ? null : (int) $e->id, null, $data, 'add this record');
            }
            $id = $this->db()->table('module_records')->insertGetId($this->columns($v['collection'], $key, $data, $e) + [
                'collection' => $v['collection'], 'record_key' => $key, 'status' => $m['process'] || $this->approval($m) || ($m['draft'] ?? false) ? 'Open' : 'Active', 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            $view = $this->view($this->row($request, $id));
            $this->log($me, 'Add', $view);

            return [$view, 201];
        }));
    }

    public function update(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'data' => ['required', 'array', 'max:100']]);
        $name = $this->collectionOf((int) $id);
        $m = $this->known($request, $name, 'Edit');
        $this->notAuto($m);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $v, $m, $name, $me) {
            $row = $this->row($request, (int) $id, true);
            $old = $this->store->fields($row);
            // some fields are filled after the approval, such as the ticket and the hotel of a business trip
            $late = $row->status === 'Approved' && $v['data'] && ! array_diff(array_keys($v['data']), $m['after_approval'] ?? []);
            // a posted form is never changed, so what was used stays as it was: copy it to a new draft (the user, 05-12-2026)
            if (($m['draft'] ?? false) && $row->status !== 'Open') {
                throw new HrisStop(409, 'POSTED', 'This form is posted, so it cannot be changed. Copy it to a new draft, post that, and make this one Inactive.');
            }
            if (($m['process'] || $this->approval($m)) && $row->status !== 'Open' && ! $late) {
                throw new HrisStop(409, 'STATUS', "This record is {$row->status}. Only an Open record can be changed.");
            }
            $data = $this->rules->check($m['fields'], $v['data'], $old);
            $this->checkSetup($name, $data + $old);
            DevelopmentRecords::check($name, $data + $old, fn (string $y) => $this->appraisalTaken($row->employee_id, $y, (int) $row->id), $this->planStatus(...));
            \App\Services\Hris\Payroll\LastSptCheck::check($name, $row->employee_id === null ? null : (int) $row->employee_id, $data + $old, true);
            if (array_key_exists('kode', $data) && $data['kode'] !== ($old['kode'] ?? '')) {
                throw new HrisStop(422, 'CODE', 'The code cannot be changed.');
            }
            if (! in_array($row->status, self::NOT_COUNTED, true)) {
                $this->twin($name, $data + $old, $row->employee_id === null ? null : (int) $row->employee_id, (int) $row->id);
            }
            if ($row->status === 'Active') {
                app(\App\Services\Hris\PayrollMonthLock::class)->refuseModule($name, $row->employee_id === null ? null : (int) $row->employee_id, $old, $data + $old, 'change this record');
            }
            $this->saveVersion('module_records', $row->id, $v['version'], $this->store->columns($name, $row->record_key, [], $data + $old), $me);
            $view = $this->view($this->row($request, $row->id, true));
            $this->log($me, 'Edit', $view);

            return $view;
        }));
    }

    public function status(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'status' => ['required', 'string', 'max:50'], 'reason' => ['nullable', 'string', 'max:1000']]);
        $name = $this->collectionOf((int) $id);
        $m = $this->known($request, $name);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $v, $m, $name, $me) {
            $row = $this->row($request, (int) $id, true);
            $flow = match ($this->approval($m)) { 'post' => self::APPROVE_THEN_POST, 'approve' => self::POST_ON_APPROVAL, default => $m['process'] ? self::PROCESS : (($m['draft'] ?? false) ? self::DRAFT : self::LIST) };
            $button = $flow[$row->status][$v['status']] ?? throw new HrisStop(409, 'STATUS', "This record is {$row->status}. It cannot become {$v['status']}.");
            if (! $this->access->canUse($me, $m['menus']['edit'], $button)) {
                throw new HrisStop(403, 'NO_ACCESS', 'You have no access to this.');
            }
            if (in_array($v['status'], ['Rejected', 'Canceled'], true) && trim((string) ($v['reason'] ?? '')) === '') {
                throw new HrisStop(422, 'REASON', 'Fill the reason.');
            }
            // Last SPT: also Approve, Unapprove and Cancel wait while its months are processed (the user, 11-12-2026)
            \App\Services\Hris\Payroll\LastSptCheck::check($name, $row->employee_id === null ? null : (int) $row->employee_id, $this->store->fields($row));
            // a record that counts again (Inactive → Active) may not be the same as another
            if (in_array($row->status, self::NOT_COUNTED, true) && ! in_array($v['status'], self::NOT_COUNTED, true)) {
                $this->twin($name, $this->store->fields($row), $row->employee_id === null ? null : (int) $row->employee_id, (int) $row->id);
            }
            if ($row->status === 'Active' || $v['status'] === 'Active') {
                $f = $this->store->fields($row);
                app(\App\Services\Hris\PayrollMonthLock::class)->refuseModule($name, $row->employee_id === null ? null : (int) $row->employee_id, $f + ['__status' => $row->status], $f + ['__status' => $v['status']], 'change its status');
            }
            $this->saveVersion('module_records', $row->id, $v['version'], ['status' => $v['status']], $me);
            $view = $this->view($this->row($request, $row->id, true));
            $this->log($me, $v['status'], $view, $row->status.' → '.$v['status'].(($v['reason'] ?? '') === '' ? '' : ': '.$v['reason']));

            return $view;
        }));
    }

    /**
     * Deletes a record of a process that is Open and was never approved (the user, 04-12-2026): it is not used yet, so
     * it may go. The row is removed; the audit keeps who deleted it and which record (the fields can be private). Lists use Inactive instead.
     */
    public function destroy(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $name = $this->collectionOf((int) $id);
        $m = $this->known($request, $name, 'Delete');
        $this->notAuto($m);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $v, $m, $me) {
            $row = $this->row($request, (int) $id, true);
            $view = $this->view($row);
            $approved = $this->db()->table('audit_logs')->where('route', $row->collection)->whereIn('action', ['Approved', 'Active'])
                ->where(fn ($q) => $q->where('record', '#'.$row->id)->orWhere('record', 'like', '#'.$row->id.' %'))->exists();
            if ($m['draft'] ?? false) {
                if ($row->status !== 'Open') {
                    throw new HrisStop(409, 'STATUS', 'This form is posted, so it cannot be deleted. Make it Inactive instead.');
                }
            } elseif ($m['process'] || $this->approval($m)) {
                if ($row->status !== 'Open' || $approved) {
                    throw new HrisStop(409, 'STATUS', 'Only an Open record that was never approved can be deleted. Use Cancel.');
                }
            } elseif ($where = app(UsageService::class)->module($row->collection, $row, in_array($row->collection, self::PAYROLL_LISTS, true))) {
                // a list record is deleted when it was never used (the user, 05-12-2026)
                throw new HrisStop(409, 'USED', "This record is already used ($where), so it cannot be deleted. Make it Inactive instead.");
            }
            if ((int) $row->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }
            $this->saveVersion('module_records', $row->id, (int) $row->version, ModuleStore::deleted($row), $me);
            $this->audit->add(['action' => 'Delete', 'route' => $row->collection, 'record' => '#'.$row->id.($view['employee_no'] === null ? '' : ' '.$view['employee_no']),
                'before' => ['status' => $row->status], 'after' => ['status' => 'Deleted']], $me);

            return ['id' => $row->id, 'status' => 'Deleted'];
        }));
    }

    private function known(Request $request, string $name, ?string $button = null): array
    {
        $m = $this->schema->modules()[$name] ?? throw new HrisStop(404, 'NOT_FOUND', 'This module is not found.');
        $this->allow($request, $name, $m['menus'][$button === null ? 'open' : 'edit'], $button);

        return $m;
    }

    /** null, or how a setup with an approval goes: post (Approve then Post) or approve (Post on approval), from the Payroll Policy */
    private function approval(array $m): ?string
    {
        if (($m['approval'] ?? '') === '') {
            return null;
        }
        [$policy, $setting] = explode('.', $m['approval']);

        return $this->policies->postsSeparately($policy, $setting) ? 'post' : 'approve';
    }

    /** Offboarding Clearance and Exit Interview are made by the posting of a termination (the user, 04-12-2026) */
    private function notAuto(array $m): void
    {
        if ($m['auto'] ?? false) {
            throw new HrisStop(409, 'AUTO', 'This list is made when a termination is posted. It cannot be added or changed here.');
        }
    }

    /** THR Setup: the components and the length-of-service table can be read, and their salary items exist (the user, 05-12-2026) */
    private function checkSetup(string $collection, array $data): void
    {
        if ($collection === ExitInterviewSetup::SETUP) {
            ExitInterviewSetup::check($data, fn (string $c, string $code) => $code !== '' && ($c === ''
                ? $this->db()->table('employees')->where('employee_no', $code)->exists()
                : $this->db()->table('master_records')->where('collection', $c)->where('record_key', $code)->where('status', 'Active')->exists()));   // the sections and questions of the Form Exit Interview (the user, 05-12-2026)

            return;
        }
        if ($collection === ClearanceSetup::SETUP) {
            // the activities and items of the Form Check List Karyawan Berhenti (the user, 05-12-2026)
            ClearanceSetup::check($data, fn (string $c, string $code) => $code !== '' && ($c === ''
                ? $this->db()->table('employees')->where('employee_no', $code)->exists()
                : $this->db()->table('master_records')->where('collection', $c)->where('record_key', $code)->where('status', 'Active')->exists()));

            return;
        }
        if ($collection === '/cnb_exception') {
            // KPP, NPP, PPh Template, BPJS TK Template: a value of its master for some months (the user, 11-12-2026)
            $over = \App\Services\Hris\Payroll\CnbOverride::TYPES[(string) ($data['type'] ?? '')] ?? null;
            if ($over !== null) {
                $value = trim((string) ($data['value'] ?? ''));
                if ($value === '' || ! $this->db()->table('master_records')->where('collection', $over[2])->where('record_key', $value)->where('status', 'Active')->exists()) {
                    throw new HrisStop(422, 'VALUE', 'Value: choose an active '.$data['type'].' of its master.');
                }
                if (($data['to'] ?? '') !== '' && substr((string) $data['to'], 0, 7) < substr((string) $data['from'], 0, 7)) {
                    throw new HrisStop(422, 'TO', 'End month: not before the start month.');
                }

                return;
            }
            // C&B Diary: only salary items by criteria (UAT 11-12-2026; the user, 12-12-2026: an item by schedule is entered in
            // Salary by Schedule, not in the C&B Diary)
            $item = json_decode((string) $this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('record_key', (string) ($data['code'] ?? ''))
                ->where('status', 'Active')->value('data'), true) ?: [];
            // BPJS TK JHT (D03), JP (D08) and JKK JKM (I56) may be Not paid for some months, e.g. a member to the end of the
            // month before (the user, 15-12-2026); the company part follows the employee part in the payroll
            if (in_array((string) ($data['code'] ?? ''), ['D03', 'D08', 'I56'], true) && $item) {
                if (($data['type'] ?? '') !== 'Not paid') {
                    throw new HrisStop(422, 'TYPE', 'Exception: a BPJS TK item can only be Not paid.');
                }

                return;
            }
            if (($item['metode'] ?? '') !== 'Items by Criteria') {
                throw new HrisStop(422, 'CODE', ($item['metode'] ?? '') === 'Items by Schedule'
                    ? 'Code: an item by schedule is entered in Salary by Schedule, not in the C&B Diary.' : 'Code: choose a salary item with method Items by Criteria.');
            }

            return;
        }
        if ($collection === '/thr_item' && isset($data['kode'])) {
            // only a salary item calculated by another module = THR (findings of THR Setup, 12-12-2026)
            $item = json_decode((string) $this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('record_key', (string) $data['kode'])
                ->where('status', 'Active')->value('data'), true) ?: [];
            if (($item['sistem'] ?? '') !== 'THR') {
                throw new HrisStop(422, 'KODE', 'Salary Item: choose an active salary item with Calculated by another module = THR.');
            }

            return;
        }
        if ($collection === '/thr_service_period') {
            ThrSetup::periods((string) ($data['baris'] ?? ''));

            return;
        }
        if ($collection !== '/thr_setup') {
            return;
        }
        // Applies To: the codes of the chosen master (the user, 13-12-2026)
        $by = (string) ($data['scope_by'] ?? '');
        if (isset(ThrSetup::APPLIES[$by])) {
            $codes = ThrSetup::scopeCodes($data);
            if (! $codes) {
                throw new HrisStop(422, 'THR_SETUP', "Applies To $by: choose at least one code.");
            }
            $known = $this->db()->table('master_records')->where('collection', ThrSetup::APPLIES[$by][1])->where('status', 'Active')->whereIn('record_key', $codes)->pluck('record_key')->map(fn ($x) => strtoupper((string) $x))->all();
            if ($missing = array_diff($codes, $known)) {
                throw new HrisStop(422, 'THR_SETUP', 'Applies To '.$by.': '.implode(', ', $missing).' is not an active code of its master.');
            }
        }
        $items = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', '!=', 'Deleted')->pluck('record_key')->flip()->all();
        if (($data['member'] ?? '') !== '') {
            // THR Name and THR Item as Blue (the user, 06-12-2026)
            $active = fn (string $c) => $this->db()->table('module_records')->where('collection', $c)->where('status', 'Active')->pluck('record_key')->flip()->all();
            $thrItems = $active('/thr_item');
            $periods = $active('/thr_service_period');
            ThrSetup::checkName($data, fn (string $code) => isset($items[$code]), fn (string $code) => isset($thrItems[$code]), fn (string $code) => isset($periods[$code]));

            return;
        }
        ThrSetup::check($data, fn (string $code) => isset($items[$code]));
    }

    /** Another counted record of the list with the same natural key (SAME): refused on the field. */
    private function twin(string $name, array $data, ?int $employeeId, ?int $self): void
    {
        $u = self::SAME[$name] ?? null;
        if ($u === null) {
            return;
        }
        $v = fn (array $d, string $k) => mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) ($d[$k] ?? ''))) ?? '');
        $day = fn (array $d, string $k) => substr(trim((string) ($d[$k] ?? '')), 0, 10);
        $others = $this->store->query($name)->whereNotIn('status', self::NOT_COUNTED)
            ->when($this->schema->modules()[$name]['employee'], fn ($q) => $q->where('employee_id', $employeeId))
            ->when($self, fn ($q) => $q->where('id', '<>', $self))->orderBy('id')->lockForUpdate()->get();
        foreach ($others as $o) {
            $d = $this->store->fields($o);
            $same = true;
            foreach ($u['same'] as $k) {
                $same = $same && $v($d, $k) === $v($data, $k);
            }
            if ($same && isset($u['overlap'])) {
                [$a, $b] = $u['overlap'];
                $same = $day($data, $a) <= ($day($d, $b) ?: '9999-12-31') && $day($d, $a) <= ($day($data, $b) ?: '9999-12-31');
            }
            if ($same) {
                throw ValidationException::withMessages([$u['field'] ?? ($u['same'][0]) => ['The same record already exists (same '.$u['label'].': #'.$o->id.', '
                    .($o->status === 'Open' ? 'In Progress' : $o->status).'). '.(empty($u['end']) ? 'Change or cancel that record first.'
                    // C&B Diary (the user, 15-12-2026): two rows of the same type never overlap; the old row is ended first
                    : 'End that record first: set its To before the From of this one, or cancel it.')]]);
            }
        }
    }

    /** Another active appraisal result of the employee for the year. */
    private function appraisalTaken(?int $employeeId, string $year, ?int $self): bool
    {
        return $employeeId !== null && $this->store->query(DevelopmentRecords::APPRAISAL)->where('employee_id', $employeeId)->where('status', 'Active')
            ->when($self, fn ($q) => $q->where('id', '<>', $self))->lockForUpdate()->get()   // the fields of a record with an employee are sealed
            ->contains(fn ($r) => (string) ($this->store->fields($r)['year'] ?? '') === $year);
    }

    private function collectionOf(int $id): string
    {
        $name = $this->db()->table('module_records')->where('id', $id)->value('collection');

        return $name !== null && isset($this->schema->modules()[$name]) ? $name : throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
    }

    /** Records of an employee follow the data scope of the employee of today. */
    private function query(Request $request, string $name)
    {
        $q = $this->store->query($name)->leftJoin('employees', 'employees.id', '=', 'module_records.employee_id');

        return $this->schema->modules()[$name]['employee'] ? $q->whereIn('module_records.employee_id', $this->scope->employees($this->user($request))->select('employees.id')) : $q;
    }

    private function row(Request $request, int $id, bool $lock = false): object
    {
        $q = $this->query($request, $this->collectionOf($id))->where('module_records.id', $id);

        return ($lock ? $q->lockForUpdate() : $q)->first(['module_records.*', 'employees.employee_no', 'employees.full_name']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
    }

    /**
     * A new record is for an active employee (the user, 15-12-2026: the lists show active employees only). A module with
     * employee_scope "recent" also takes one who left since the first day of the previous month (the last pay, offboarding);
     * "all" takes every employee (no module uses it now: the PPh Income Master is for active employees, UAT 14-12-2026).
     */
    private function activeOnly(array $m, ?object $e): void
    {
        $scope = $m['employee_scope'] ?? 'active';
        if ($e === null || $scope === 'all' || $e->employment_status === 'Active') {
            return;
        }
        $from = date('Y-m-01', strtotime(substr(HrisTime::today(), 0, 7).'-01 -1 month'));
        if ($scope === 'recent' && (string) $e->resign_date !== '' && substr((string) $e->resign_date, 0, 10) >= $from) {
            return;
        }
        throw ValidationException::withMessages(['employee_no' => $scope === 'recent' ? 'Choose an active employee, or one who left since '.date('d-m-Y', strtotime($from)).'.' : 'Choose an active employee.']);
    }

    private function employee(object $me, string $no): object
    {
        return $this->scope->employees($me)->where('employees.employee_no', $no)->lockForUpdate()->first(['employees.*']) ?? throw new HrisStop(422, 'EMPLOYEE', 'This employee is not found.');
    }

    private function columns(string $name, string $key, array $data, ?object $e): array
    {
        return $this->store->columns($name, $key, [], $data) + ['employee_id' => $e?->id, 'company_code' => $e?->company_code, 'location_code' => $e?->physical_location_code,
            'department_code' => $e?->department_code, 'job_level_code' => $e?->job_level_code];
    }

    private function view(object $r): array
    {
        return ['id' => $r->id, 'collection' => $r->collection, 'employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'status' => $r->status, 'version' => $r->version,
            'created_at' => $r->created_at, 'updated_at' => $r->updated_at, 'data' => array_intersect_key($this->store->fields($r), $this->schema->modules()[$r->collection]['fields'])];
    }

    /** The fields can be private (health, salary, candidates), so the audit only says which record was changed. */
    private function log(object $me, string $action, array $view, ?string $detail = null): void
    {
        $this->audit->add(['action' => $action, 'route' => $view['collection'], 'record' => '#'.$view['id'].($view['employee_no'] === null ? '' : ' '.$view['employee_no']), 'detail' => $detail], $me);
    }

    /** The status of a training plan (Training History picks an approved or closed one), null when there is none. */
    private function planStatus(int $id): ?string
    {
        return $this->store->query(DevelopmentRecords::PLAN)->where('id', $id)->value('status');
    }

}
