<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\FieldRules;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\Transactions\Module;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transactions with approval: Open → Approved → Posted, and Canceled. Both the employee of today and the organization in
 * the transaction must be in the data scope of the user. Posting changes employee and payroll data; a type can only be
 * posted when its posting rules are on the server. Until then posting is refused, so nothing stops halfway.
 */
class TransactionController extends HrisController
{
    private const LIST = ['transactions.id', 'transactions.type', 'transactions.number', 'transactions.company_code', 'transactions.location_code', 'transactions.department_code',
        'transactions.job_level_code', 'transactions.transaction_date', 'transactions.effective_date', 'transactions.effective_to', 'transactions.period', 'transactions.reason_code',
        'transactions.description', 'transactions.status', 'transactions.is_historical', 'transactions.version', 'transactions.created_at', 'transactions.approved_at', 'transactions.posted_at',
        'transactions.canceled_at', 'employees.employee_no', 'employees.full_name'];

    /** the transactions that the Personal Data Center shows for one employee */
    private const PDC_TABS = ['/award_entry', '/trn_pelanggaran', '/employee_termination'];

    /** the names of the users who made, approved and posted a record (joined as creator, approver and poster) */
    private const NAMES = ['creator.name as created_by_name', 'approver.name as approved_by_name', 'poster.name as posted_by_name'];

    /** action => [button, status before, status after, reason needed] */
    private const PCN = '/employee_movement';

    private const SK = '/trn_personal_salary';

    private const ACTIONS = [
        'approve' => ['Approve', 'Open', 'Approved', false],
        'unapprove' => ['Approve', 'Approved', 'Open', true],
        'cancel' => ['Edit', 'Open', 'Canceled', true],
        'post' => ['Post', 'Approved', 'Posted', false],
        'unpost' => ['Unpost', 'Posted', 'Approved', true],
    ];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private FieldRules $rules, private PolicyService $policies, private SalaryVault $vault)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** The transactions this user can open, with their fields and buttons. */
    public function types(Request $request)
    {
        $u = $this->user($request);
        $out = [];
        foreach (array_keys(config('hris_transactions')) as $type) {
            $s = $this->schema->transaction($type);
            if ($this->access->canOpen($u, $s['menus']['open'])) {
                $out[] = ['type' => $type, 'title' => $s['title'], 'fields' => $s['fields'], 'posting' => isset(config('hris_transactions')[$type]['module']),
                    'defaults' => isset(config('hris_transactions')[$type]['module']) ? app(config('hris_transactions')[$type]['module'])->defaults() : [],
                    'buttons' => array_values(array_filter(['Add', 'Edit', 'Approve', 'Post', 'Unpost'], fn ($b) => $this->access->canUse($u, $s['menus']['edit'], $b)))];
            }
        }

        return $this->ok($out);
    }

    public function index(Request $request)
    {
        $v = $request->validate([
            'type' => ['required', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            // one employee or several, comma separated (one page of a report of Search Employee)
            'employee_no' => ['nullable', 'string', 'max:4000'],
            // one status or several, comma separated (the list "To process" = Open,Approved; server paging 07-12-2026)
            'status' => ['nullable', 'regex:/^(Open|Approved|Posted|Canceled)(,(Open|Approved|Posted|Canceled))*$/'],
            'period' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            // which date From - To reads: the transaction (effective) date, the entry date or either (dateRange)
            'date_by' => ['nullable', 'in:effective,entry,either'],
            'with_data' => ['nullable', 'in:1'],
            'sort' => ['nullable', 'string', 'max:300'],
            'page' => ['nullable', 'integer', 'between:1,100000'],
            'limit' => ['nullable', 'integer', 'between:1,250'],
            'counts' => ['nullable', 'in:1'],
            // Salary by Schedule (the user, 16-12-2026): one salary item, the employee status and the schedule status; items=1 adds the choice list of the items
            'item_code' => ['nullable', 'string', 'max:50'],
            'employee_status' => ['nullable', 'in:Active,Inactive'],
            'schedule_status' => ['nullable', 'in:active,inactive'],
            'items' => ['nullable', 'in:1'],
        ]);
        [$s] = $this->known($v['type']);
        // the Award, Violation and Termination tabs of the Personal Data Center read the records of one employee with the
        // access of that menu (findings 11-12-2026: violations did not show there)
        $one = ($v['employee_no'] ?? '') !== '' && ! str_contains($v['employee_no'], ',') && in_array($v['type'], self::PDC_TABS, true);
        $this->allow($request, $v['type'], [...$s['menus']['open'], ...($one ? ['/personal_data_center'] : [])]);
        $limit = (int) ($v['limit'] ?? 50);
        $q = $this->scope->transactions($this->user($request))->where('transactions.type', $v['type'])
            ->when($v['period'] ?? null, fn ($q, $x) => $q->where('transactions.period', $x))
            // the records of one employee (for example in self service): exact and indexed, much lighter than a search
            ->when($v['employee_no'] ?? null, fn ($q, $x) => $q->whereIn('employees.employee_no', explode(',', $x)))
            ->when($v['item_code'] ?? null, fn ($q, $x) => $q->whereExists(fn ($l) => $l->from('transaction_lines')->whereColumn('transaction_lines.transaction_id', 'transactions.id')->where('transaction_lines.item_code', $x)))
            ->when($v['employee_status'] ?? null, fn ($q, $x) => $q->where('employees.employment_status', $x));
        self::scheduleStatus($q, $v['schedule_status'] ?? null);
        self::dateRange($q, $v['date_from'] ?? null, $v['date_to'] ?? null, $v['date_by'] ?? 'effective');
        if (($v['search'] ?? '') !== '') {
            $like = '%'.addcslashes($v['search'], '%_\\').'%';
            // also the code and the name of the master in reason_code, e.g. the loan type of a loan ("motor" finds L03 PINJAMAN MOTOR; UAT 09-12-2026)
            $field = config('hris_transactions')[$v['type']]['reason'] ?? null;
            $ref = $field !== null ? ($s['fields'][$field]['ref'] ?? null) : null;
            $codes = $ref !== null ? $this->db()->table('master_records')->where('collection', $ref)->where('status', '!=', 'Deleted')
                ->where(fn ($w) => $w->where('record_key', 'like', $like)->orWhere('name', 'like', $like))->limit(500)->pluck('record_key')->all() : [];
            $q->where(fn ($w) => $w->where('transactions.number', 'like', $like)->orWhere('employees.employee_no', 'like', $like)
                ->orWhere('employees.full_name', 'like', $like)->orWhere('transactions.subject_name', 'like', $like)
                ->when($codes !== [], fn ($w) => $w->orWhereIn('transactions.reason_code', $codes)));
        }
        // the number of records of each status, for the status filter (the user, 03-12-2026)
        $counts = isset($v['counts']) ? (clone $q)->groupBy('transactions.status')->pluck(DB::raw('count(*) as n'), 'transactions.status') : null;
        $q->when($v['status'] ?? null, fn ($q, $x) => $q->whereIn('transactions.status', explode(',', $x)));
        // with the counts the total is known without a second scan of the transactions (load test 03-12-2026)
        $total = $counts !== null ? (int) (isset($v['status']) ? collect(explode(',', $v['status']))->sum(fn ($x) => (int) ($counts[$x] ?? 0)) : $counts->sum()) : (clone $q)->count('transactions.id');
        // who made each record, for the lists (the user, 03-12-2026)
        $q->leftJoin('users as creator', 'creator.id', '=', 'transactions.created_by');
        // and who approved and posted it, for the approval steps of the screens
        $q->leftJoin('users as approver', 'approver.id', '=', 'transactions.approved_by')->leftJoin('users as poster', 'poster.id', '=', 'transactions.posted_by');
        self::sorted($q, $v['sort'] ?? null, ['number' => 'transactions.number', 'employee_no' => 'employees.employee_no', 'full_name' => 'employees.full_name',
            'transaction_date' => 'transactions.transaction_date', 'status' => 'transactions.status', 'created_at' => 'transactions.created_at']);
        $rows = $q->orderByDesc('transactions.transaction_date')->orderByDesc('transactions.id')
            ->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get(isset($v['with_data']) ? [...self::LIST, 'transactions.employee_id', 'transactions.data', 'transactions.cancel_reason', ...self::NAMES] : [...self::LIST, ...self::NAMES]);
        if (isset($v['with_data'])) {
            $rows->each(function ($r) use ($s, $one, $v) {
                $r->data = (object) array_intersect_key($this->opened($r, 'data'), $s['fields']);
                // Termination Detail of the Personal Data Center: the BPJS memberships as the BPJS modules have them now (a posted
                // termination ends them on its effective date; the user, 11-12-2026)
                if ($one && $v['type'] === '/employee_termination') {
                    $r->bpjs = $this->bpjsEnd((int) $r->employee_id);
                }
                unset($r->employee_id);
            });
        }

        return $this->ok(['total' => $total, 'rows' => $rows] + ($counts ? ['counts' => $counts] : []) + (isset($v['items']) ? ['items' => $this->itemsOf($request, $v['type'])] : []));
    }

    /**
     * From - To of a list (full check 18-12-2026, U-28): "effective" = the transaction date (the effective date of a PCN), "entry" =
     * the day it was entered (created_at in the time of Jakarta), "either" = one of both. A PCN entered in December for 1 January is
     * then in the list of December and of January. A migrated record (is_historical) has no entry date of its own (on 3388 all were
     * written in December 2026), so only its transaction date counts.
     */
    private static function dateRange($q, ?string $from, ?string $to, string $by): void
    {
        if ($from === null && $to === null) {
            return;
        }
        $tz = new \DateTimeZone(config('app.display_timezone', 'Asia/Jakarta'));
        $utc = fn (string $day) => (new \DateTimeImmutable($day.' 00:00:00', $tz))->setTimezone(new \DateTimeZone(config('app.timezone', 'UTC')))->format('Y-m-d H:i:s');
        $effective = fn ($w) => $w->when($from, fn ($w, $x) => $w->where('transactions.transaction_date', '>=', $x))
            ->when($to, fn ($w, $x) => $w->where('transactions.transaction_date', '<=', $x));
        $entry = fn ($w) => $w->where('transactions.is_historical', false)->when($from, fn ($w, $x) => $w->where('transactions.created_at', '>=', $utc($x)))
            ->when($to, fn ($w, $x) => $w->where('transactions.created_at', '<', $utc(date('Y-m-d', strtotime($x.' +1 day')))));
        match ($by) {
            'entry' => $q->where($entry),
            'either' => $q->where(fn ($w) => $w->where($effective)->orWhere($entry)),
            default => $effective($q),
        };
    }

    /** A schedule in force today: posted, started and not ended (the user, 16-12-2026); not active = every other record (ended, not started, not posted). */
    private static function scheduleStatus($q, ?string $status): void
    {
        $today = HrisTime::today();
        if ($status === 'active') {
            $q->where('transactions.status', 'Posted')->where('transactions.effective_date', '<=', $today)
                ->where(fn ($w) => $w->whereNull('transactions.effective_to')->orWhere('transactions.effective_to', '>=', $today));
        } elseif ($status === 'inactive') {
            $q->where(fn ($w) => $w->where('transactions.status', '<>', 'Posted')->orWhereNull('transactions.effective_date')
                ->orWhere('transactions.effective_date', '>', $today)->orWhere('transactions.effective_to', '<', $today));
        }
    }

    /** The salary items of a list with lines (Salary by Schedule): the items its records use and the active items of the method "Items by Schedule", in the order of the item codes of the master. */
    private function itemsOf(Request $request, string $type): array
    {
        $used = $this->scope->transactions($this->user($request))->where('transactions.type', $type)->join('transaction_lines as tl', 'tl.transaction_id', '=', 'transactions.id')
            ->whereNotNull('tl.item_code')->distinct()->pluck('tl.item_code')->map(fn ($c) => strtoupper((string) $c))->flip();

        return $this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', '<>', 'Deleted')->orderBy('record_key')->get(['record_key', 'name', 'status', 'data'])
            ->filter(fn ($m) => $used->has(strtoupper($m->record_key)) || ($m->status === 'Active' && (json_decode((string) $m->data, true)['metode'] ?? '') === 'Items by Schedule'))
            ->map(fn ($m) => ['code' => $m->record_key, 'name' => (string) ($m->name ?? $m->record_key), 'status' => $m->status])->values()->all();
    }

    /** The latest BPJS Kesehatan, BPJS Ketenagakerjaan, PTKP, KPP and PPh template record of an employee: ended (it has an end date) and the end date. */
    private function bpjsEnd(int $employee): array
    {
        $out = [];
        foreach (['health' => 'BPJS_HEALTH', 'employment' => 'BPJS_EMPLOYMENT', 'ptkp' => 'PTKP', 'kpp' => 'KPP', 'pph_template' => 'PPH_TEMPLATE'] as $k => $kind) {
            $a = $this->db()->table('employee_assignments')->where('employee_id', $employee)->where('type', $kind)->where('is_active', true)
                ->orderByDesc('effective_from')->orderByDesc('id')->first(['effective_to']);
            // an end date far ahead (2999-01-01 of the old HRIS) is an open membership
            $ended = $a !== null && $a->effective_to !== null && $a->effective_to < '2900-01-01';
            $out[$k] = $a ? ['ended' => $ended, 'end' => $ended ? $a->effective_to : null] : null;
        }

        return $out;
    }

    /**
     * The order of a list page: "column:asc,column:desc", only the columns of the list (server paging, the user, 07-12-2026).
     *
     * @param  array<string, string|Closure>  $cols
     */
    private static function sorted($q, ?string $sort, array $cols): bool
    {
        $done = false;
        foreach (array_filter(explode(',', (string) $sort)) as $part) {
            [$k, $d] = array_pad(explode(':', $part, 2), 2, 'asc');
            $c = $cols[$k] ?? null;
            if ($c === null) {
                continue;
            }
            $dir = $d === 'desc' ? 'desc' : 'asc';
            $c instanceof \Closure ? $c($q, $dir) : $q->orderBy($c, $dir);
            $done = true;
        }

        return $done;
    }

    public function show(Request $request, string $id)
    {
        [$s, , $type] = $this->typeOf((int) $id);
        $this->allow($request, $type, $s['menus']['open']);

        return $this->ok($this->view($this->row($request, (int) $id)));
    }

    /** What the form shows of the chosen employee before saving, such as the existing PTKP (the user, 04-12-2026). */
    public function hint(Request $request)
    {
        $v = $request->validate(['type' => ['required', 'string', 'max:100'], 'employee_no' => ['required', 'string', 'max:30']]);
        [$s, $t] = $this->known($v['type']);
        $this->allow($request, $v['type'], $s['menus']['open']);
        $e = $this->scope->employees($this->user($request))->where('employees.employee_no', $v['employee_no'])->first(['employees.*']);
        if (! $e) {
            throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
        }

        return $this->ok(isset($t['module']) ? app($t['module'])->hint($e) : []);
    }

    /**
     * What posting a PCN also changes (KPP, BU BPJS, Salary by Criteria, Salary by Schedule), for the form (the values typed,
     * not saved yet) or for a saved record (id): shown before saving, approving and posting (UAT 09-12-2026).
     */
    public function effects(Request $request)
    {
        $v = $request->validate(['type' => ['required', 'string', 'max:100'], 'employee_no' => ['required_without:id', 'string', 'max:30'],
            'id' => ['nullable', 'integer'], 'data' => ['array', 'max:100']]);
        [$s, $t] = $this->known($v['type']);
        $this->allow($request, $v['type'], $s['menus']['open']);
        $module = isset($t['module']) ? app($t['module']) : null;
        if (! $module || ! method_exists($module, 'effects')) {
            return $this->ok((object) []);
        }
        $me = $this->user($request);
        if (! empty($v['id'])) {
            $row = $this->row($request, (int) $v['id']);
            if ($row->type !== $v['type']) {
                throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
            }
            if ($row->status === 'Posted' && ($kept = $this->postedEffects($row, $me)) !== null) {
                return $this->ok($kept);
            }
            if ($row->status === 'Posted') {
                // done: the job before the posting, and the records that the posting made
                $made = $this->db()->table('employee_assignments')->where('source_transaction_id', $row->id)->where('is_active', true)->whereIn('type', ['KPP', 'BPJS_EMPLOYMENT', 'BPJS_HEALTH'])
                    ->get(['type', 'code', 'registration_code', 'effective_from'])->map(fn ($a) => ['label' => ['KPP' => 'KPP', 'BPJS_EMPLOYMENT' => 'BU BPJS TK (NPP)', 'BPJS_HEALTH' => 'BU BPJS Kesehatan'][$a->type],
                        'from' => '', 'to' => $a->type === 'KPP' ? $a->code : $a->registration_code, 'date' => $a->effective_from])->all();

                return $this->ok(['posted' => true, 'before' => $row->snapshot ? $this->opened($row, 'snapshot')['employee'] ?? null : null, 'memberships' => $made]);
            }
            $e = $this->employeeOf($row);
            $in = $this->opened($row, 'data');
        } else {
            $e = $this->scope->employees($me)->where('employees.employee_no', $v['employee_no'])->first(['employees.*'])
                ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
            $in = $v['data'] ?? [];
        }
        $data = [];
        foreach (array_keys($s['fields']) as $k) {
            $data[$k] = is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        }
        if (! preg_match('/^\d{4}-\d\d-\d\d$/', $data['tanggal_efektif'] ?? '')) {
            $data['tanggal_efektif'] = '';
        }
        $amounts = $this->access->canOpen($me, ['/salary_by_schedule']) && $this->access->canOpen($me, ['/kriteria_gaji']);

        return $this->ok($module->effects($module->prepare($data, $e), $e, $amounts));
    }

    /**
     * The table "What the posting also changes" kept with a posted PCN (the user, 17-12-2026, A4-18: it stays as information),
     * with the job before the posting; amounts only for a user who may open them. Null for a PCN posted before it was kept.
     */
    private function postedEffects(object $row, object $me): ?array
    {
        $undo = $row->undo_data ? $this->opened($row, 'undo_data') : [];
        $kept = $undo['effects']['amounts'] ?? null;
        if (! is_array($kept)) {
            return null;
        }
        if (! ($this->access->canOpen($me, ['/salary_by_schedule']) && $this->access->canOpen($me, ['/kriteria_gaji']))) {
            foreach ($kept['criteria'] ?? [] as $i => $c) {
                $kept['criteria'][$i]['from'] = $kept['criteria'][$i]['to'] = null;
            }
            foreach (['add', 'close', 'cancel'] as $k) {
                foreach ($kept['schedule'][$k] ?? [] as $i => $s) {
                    $kept['schedule'][$k][$i]['amount'] = null;
                }
            }
        }

        return $kept + ['posted' => true, 'scheduled' => ! empty($undo['scheduled']), 'before' => $row->snapshot ? $this->opened($row, 'snapshot')['employee'] ?? null : null];
    }

    /** the next automatic number, or the number the user typed when the numbering is Manual (the user, 05-12-2026: every setup is settable) */
    private function number(array $setting, string $type, string $date, ?string $typed): string
    {
        if (($this->policies->numbering($setting[0], $setting[1])['method'] ?? 'Automatic') !== 'Manual') {
            return $this->policies->nextNumber($setting[0], $setting[1], $type, $date);
        }
        $typed = trim((string) $typed);
        if ($typed === '') {
            throw ValidationException::withMessages(['number' => ['Enter the number: the numbering of this transaction is Manual (Personnel Policy › Numbering).']]);
        }
        // the PCN Number has at most the length of Personnel Policy › PCN Number maximum length (default 25, UAT 11-12-2026)
        if ($setting === ['emp', 'pcn']) {
            $max = (int) ($this->policies->value('emp', 'pcn_no_len') ?? 0);
            $max = $max > 0 ? min(40, $max) : 25;
            if (mb_strlen($typed) > $max) {
                throw ValidationException::withMessages(['number' => ["The PCN Number has at most $max characters (Personnel Policy)."]]);
            }
        }
        if ($this->db()->table('transactions')->where('type', $type)->where('number', $typed)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['number' => ['This number is already used.']]);
        }

        return $typed;
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'type' => ['required', 'string', 'max:100'],
            'employee_no' => ['required', 'string', 'max:30'],
            'request_id' => ['required', 'uuid'],
            'data' => ['required', 'array', 'max:100'],
            // the number typed by the user when the numbering of this kind is Manual (Personnel Policy › Numbering)
            'number' => ['nullable', 'string', 'max:40', 'regex:~^[A-Za-z0-9/._-]+$~'],
        ], ['number.regex' => 'Use letters and digits (and / . _ -) only.']);
        $type = $v['type'];
        [$s, $t] = $this->known($type);
        $this->allow($request, $type, $s['menus']['edit'], 'Add');
        $me = $this->user($request);
        $requestId = strtolower($v['request_id']);
        $save = fn () => $this->atomic(function () use ($request, $v, $type, $s, $t, $me, $requestId) {
            if ($done = $this->alreadySaved($request, $requestId, $type, $v['employee_no'])) {
                return [$done, 200];
            }
            $e = $this->scope->employees($me)->where('employees.employee_no', $v['employee_no'])->lockForUpdate()->first(['employees.*']);
            if (! $e) {
                throw ValidationException::withMessages(['employee_no' => ['This employee is not found.']]);
            }
            $data = $this->checked($s, $t, $v['data'], [], $e, null, true);
            $cols = $this->columns($e->id, $t, $data);
            $id = $this->db()->table('transactions')->insertGetId($cols + [
                'type' => $type, 'employee_id' => $e->id, 'request_id' => $requestId,
                'number' => isset($t['number']) ? $this->number($t['number'], $type, $cols['transaction_date'], $v['number'] ?? null) : null,
                'company_code' => $e->company_code, 'location_code' => $e->physical_location_code,
                'department_code' => $e->department_code, 'job_level_code' => $e->job_level_code,
                'status' => 'Open', 'created_at' => HrisTime::now(), 'created_by' => $me->id,
            ]);
            $this->saveLine($id, $e->id, $t, $data);
            $view = $this->view($this->row($request, $id, true));
            $this->log($me, 'Add', $view, null, $view);
            // policy "No approval": what is saved is approved and posted at once, by the one who saved it
            if (isset($t['posting']) && $this->policies->postsOnSave(...$t['posting'])) {
                $view = $this->transition($request, $id, 'approve', ['version' => (int) $view['version']], $s, $t, $me, true);
            }

            return [$view, 201];
        });
        try {
            [$view, $status] = $save();
        } catch (UniqueConstraintViolationException $e) {
            // the same click arrived twice at the same time: the other one was saved first
            $view = $this->atomic(fn () => $this->alreadySaved($request, $requestId, $type, $v['employee_no'])) ?? throw $e;
            $status = 200;
        }

        return $this->ok($view, $status);
    }

    public function update(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'data' => ['required', 'array', 'max:100']]);
        [$s, $t, $type] = $this->typeOf((int) $id);
        $this->allow($request, $type, $s['menus']['edit'], 'Edit');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $v, $s, $t, $me) {
            $row = $this->row($request, (int) $id, true);
            $this->needStatus($row, 'Open');
            $before = $this->view($row);
            $old = $this->opened($row, 'data');
            $data = $this->checked($s, $t, $v['data'], $old, $this->employeeOf($row), $row->id, true);
            // the number, the employee and the organization stay as they were when the transaction was added
            $this->saveVersion('transactions', $row->id, $v['version'], $this->columns($row->employee_id, $t, $data, $old), $me);
            $this->saveLine($row->id, $row->employee_id, $t, $data);
            $after = $this->view($this->row($request, $row->id, true));
            $this->log($me, 'Edit', $after, $before, $after);

            return $after;
        }));
    }

    public function action(Request $request, string $id, string $action)
    {
        [$button, $from, $to, $needsReason] = self::ACTIONS[$action];
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'reason' => [$needsReason ? 'required' : 'nullable', 'string', 'max:1000']]);
        [$s, $t, $type] = $this->typeOf((int) $id);
        $this->allow($request, $type, $s['menus']['edit'], $button);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $action, $v, $s, $t, $me, $type) {
            $after = $this->transition($request, (int) $id, $action, $v, $s, $t, $me);
            // a PCN and its Salary Change are approved together (the user, 04-12-2026)
            if ($type === self::PCN && in_array($action, ['approve', 'unapprove'], true)) {
                $sk = $this->salaryChangeOf($request, (int) $id, $action, $v, $me);
                if ($sk !== null) {
                    $after['salary_change'] = $sk;
                }
            }

            return $after;
        }));
    }

    /**
     * The Salary Change of the same employee and the same effective date as the PCN goes with it: approved with the PCN, and
     * back to Open when the PCN is unapproved. When it cannot, the PCN is not changed either.
     */
    private function salaryChangeOf(Request $request, int $id, string $action, array $v, object $me): ?array
    {
        $pcn = $this->db()->table('transactions')->where('id', $id)->first(['employee_id', 'transaction_date']);
        $sk = $pcn?->employee_id ? $this->db()->table('transactions')->where('type', self::SK)->where('employee_id', $pcn->employee_id)
            ->where('transaction_date', $pcn->transaction_date)->where('status', self::ACTIONS[$action][1])->lockForUpdate()->first(['id', 'version', 'number']) : null;
        if ($sk === null) {
            return null;
        }
        [$s, $t] = $this->known(self::SK);
        $name = 'The Salary Change '.($sk->number ?: '#'.$sk->id).' of this PCN';
        if (! $this->access->canUse($me, $s['menus']['edit'], 'Approve')) {
            throw new HrisStop(403, 'NO_ACCESS', $name.' is '.($action === 'approve' ? 'approved' : 'unapproved').' with it, and you have no right to approve Salary Changes. Nothing was changed.');
        }
        try {
            return $this->transition($request, (int) $sk->id, $action, ['version' => (int) $sk->version, 'reason' => $v['reason'] ?? null], $s, $t, $me);
        } catch (HrisStop $e) {
            throw new HrisStop($e->status, $e->errorCode, $name.' cannot be '.($action === 'approve' ? 'approved' : 'unapproved').': '.$e->getMessage().' Nothing was changed.');
        } catch (ValidationException $e) {
            throw new HrisStop(422, 'SALARY_CHANGE', $name.' cannot be approved: '.collect($e->errors())->flatten()->first().' Open the Salary Change and correct it. Nothing was changed.');
        }
    }

    /** One step of the status; $onSave: approved and posted right after it is saved (policy "No approval"). */
    private function transition(Request $request, int $id, string $action, array $v, array $s, array $t, object $me, bool $onSave = false): array
    {
        [, $from, $to] = self::ACTIONS[$action];
        {
            $row = $this->row($request, $id, true);
            $this->needStatus($row, $from);
            $module = isset($t['module']) ? app($t['module']) : null;
            $alsoPost = $action === 'approve' && ! $this->policies->postsSeparately(...$t['posting']);
            if (! $module && ($alsoPost || in_array($action, ['post', 'unpost'], true))) {
                throw new HrisStop(501, 'NOT_READY', $action === 'approve'
                    ? 'The policy posts this transaction when it is approved, and posting is not ready on this server yet. Nothing was changed.'
                    : 'Posting is not ready on this server yet. Nothing was changed.');
            }
            // a page that is out of date is refused before the rules are checked
            if ((int) $row->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }
            $saved = $this->opened($row, 'data');
            // Policy PCN "Enable to change Effective Date when Posting PCN" (the user, 09-12-2026): the date given with Post is checked and kept
            $field = $action === 'post' || $alsoPost ? $module?->dateOnPost() : null;
            $date = $request->input('effective_date');
            if (is_string($date) && $date !== '' && $date !== ($saved[$field ?? ''] ?? null)) {
                if ($field === null) {
                    throw new HrisStop(409, 'POLICY', 'The policy does not allow changing the effective date when posting. Nothing was changed.');
                }
                if (! preg_match('/^\d{4}-\d\d-\d\d$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                    throw ValidationException::withMessages(['effective_date' => 'Give the date as YYYY-MM-DD.']);
                }
                $saved[$field] = $date;
            }
            $why = match ($action) {
                'approve' => $module?->refusesApproval($saved),
                'unapprove' => $module?->refusesUnapproval($row, $saved),
                default => null,
            };
            if ($why !== null) {
                throw new HrisStop(409, 'POLICY', $why);
            }
            $wait = in_array($action, ['approve', 'post'], true) ? $module?->notDue($saved) : null;
            $wait ??= $action === 'post' ? $module?->notPostable($saved) : null;
            if ($wait !== null) {
                throw new HrisStop(409, 'NOT_DUE', $wait);
            }
            $now = HrisTime::now();
            $posting = [];
            if (in_array($action, ['approve', 'post'], true) && $module?->checksOnApproval()) {
                $this->inOrder($row, $saved);
            }
            if (in_array($action, ['approve', 'post'], true)) {
                // masters, policies and the employee can have changed after the transaction was saved
                $employee = $this->employeeOf($row);
                $data = $this->checked($s, $t, array_intersect_key($saved, $s['fields']), [], $employee, $row->id);
                if ($alsoPost || $action === 'post') {
                    // a processed or posted payroll keeps its data: unpost and ungenerate it first (findings 11-12-2026)
                    if ($why = $module->payrollLocked((int) $row->employee_id, $data, $t, $s['title'], 'post')) {
                        throw new HrisStop(409, 'PAYROLL_PROCESSED', $why);
                    }
                    $posting = ['posted_at' => $now, 'posted_by' => $me->id, 'snapshot' => $this->sealed($row->employee_id, 'snapshot', $this->snapshot($s, $data, $employee)),
                        'undo_data' => $this->sealed($row->employee_id, 'undo_data', $module->post($row, $data, $employee, $me))];
                }
                // what was posted is what was checked
                $posting += $this->columns($row->employee_id, $t, $data, $saved);
                $this->saveLine($row->id, $row->employee_id, $t, $data);
            } elseif ($action === 'unpost') {
                $why = $module->blocked($row, $saved) ?? $module->payrollLocked((int) $row->employee_id, $saved, $t, $s['title'], 'unpost');
                if ($why !== null) {
                    throw new HrisStop(409, 'BLOCKED', $why);
                }
                $module->unpost($row, $saved, $this->opened($row, 'undo_data'), $me);
            }
            $this->saveVersion('transactions', $row->id, $v['version'], ['status' => $alsoPost ? 'Posted' : $to] + $posting + match ($action) {
                'post' => [],
                'unpost' => ['posted_at' => null, 'posted_by' => null, 'snapshot' => null, 'undo_data' => null],
                'approve' => ['approved_at' => $now, 'approved_by' => $me->id],
                'unapprove' => ['approved_at' => null, 'approved_by' => null],
                'cancel' => ['canceled_at' => $now, 'canceled_by' => $me->id, 'cancel_reason' => $v['reason']],
            }, $me);
            $after = $this->view($this->row($request, $row->id, true));
            $this->log($me, ucfirst($action), $after, ['status' => $from], ['status' => $to], $onSave ? 'Approved on save (policy: no approval)' : ($v['reason'] ?? null));
            if ($alsoPost) {
                $this->log($me, 'Post', $after, ['status' => 'Approved'], ['status' => 'Posted'], $onSave ? 'Posted on save (policy: no approval)' : 'Posted by the approval (policy)');
            }

            return $after;
        }
    }

    /** @return array{0:array, 1:array, 2:string} schema, settings, type */
    private function known(string $type): array
    {
        $t = config('hris_transactions')[$type] ?? null;
        $s = $this->schema->transaction($type);
        if (! $t || ! $s) {
            throw new HrisStop(404, 'NOT_FOUND', 'This type of transaction is not found.');
        }

        $t['__type'] = $type;

        return [$s, $t, $type];
    }

    /** @return array{0:array, 1:array, 2:string} */
    private function typeOf(int $id): array
    {
        $type = $this->db()->table('transactions')->where('id', $id)->value('type');
        if ($type === null || ! isset(config('hris_transactions')[$type])) {
            throw new HrisStop(404, 'NOT_FOUND', 'This transaction is not found.');
        }

        return $this->known($type);
    }

    private function row(Request $request, int $id, bool $lock = false): object
    {
        if ($lock) {
            // always the employee first, as when a transaction is added: two users never wait for each other
            $employee = $this->db()->table('transactions')->where('id', $id)->value('employee_id');
            $this->db()->table('employees')->where('id', $employee)->lockForUpdate()->first(['id']);
        }
        $q = $this->scope->transactions($this->user($request))->where('transactions.id', $id);

        if (! $lock) {
            $q->leftJoin('users as creator', 'creator.id', '=', 'transactions.created_by')->leftJoin('users as approver', 'approver.id', '=', 'transactions.approved_by')
                ->leftJoin('users as poster', 'poster.id', '=', 'transactions.posted_by');
        }

        return ($lock ? $q->lockForUpdate() : $q)->first(['transactions.*', 'employees.employee_no', 'employees.full_name', ...($lock ? [] : self::NAMES)])
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This transaction is not found.');
    }

    private function needStatus(object $row, string $status): void
    {
        if ($row->is_historical) {
            throw new HrisStop(409, 'HISTORICAL', 'This is a record from before HRIS. It cannot be changed.');
        }
        if ($row->status !== $status) {
            throw new HrisStop(409, 'STATUS', "This transaction is {$row->status}. This action needs the status $status.");
        }
    }

    /** The answer of the first request, when the same request comes again. */
    private function alreadySaved(Request $request, string $requestId, string $type, string $employeeNo): ?array
    {
        $found = $this->db()->table('transactions')->where('request_id', $requestId)->lockForUpdate()->first(['id', 'type', 'created_by']);
        if (! $found) {
            return null;
        }
        $used = new HrisStop(409, 'REQUEST_USED', 'This request was already used. Reload the page and try again.');
        if ($found->type !== $type || (int) $found->created_by !== (int) $this->user($request)->id) {
            throw $used;
        }
        $row = $this->row($request, $found->id);
        if (mb_strtolower((string) $row->employee_no) !== mb_strtolower($employeeNo)) {
            throw $used;
        }

        return $this->view($row);
    }

    /** The employee of a transaction, locked. The data scope was already checked with the transaction. */
    private function employeeOf(object $row): object
    {
        return $this->db()->table('employees')->where('id', $row->employee_id)->lockForUpdate()->first()
            ?? throw new HrisStop(409, 'NO_EMPLOYEE', 'This transaction has no employee.');
    }

    /** What the people and codes were called when it was posted. */
    private function snapshot(array $s, array $data, object $employee): array
    {
        $names = [];
        foreach ($s['fields'] as $k => $f) {
            if (isset($f['ref']) && ($data[$k] ?? '') !== '') {
                $names[$k] = $this->db()->table('master_records')->where('collection', $f['ref'])->where('record_key', $data[$k])->value('name');
            }
        }

        return ['employee' => array_intersect_key((array) $employee, array_flip(['employee_no', 'full_name', 'company_code', 'department_code', 'job_title_code',
            'job_level_code', 'employee_type_code', 'physical_location_code', 'payroll_location_code'])), 'names' => $names];
    }

    /** A JSON column of a transaction, with its salary amounts encrypted. */
    private function sealed(int $employeeId, string $column, array $v): string
    {
        $v = $this->vault->sealJson($v, SalaryVault::purpose('transactions.'.$column, $employeeId), config('hris.salary_fields'));

        return json_encode((object) $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function opened(object $row, string $column): array
    {
        return $this->vault->openJson(json_decode($row->{$column} ?? '{}', true), SalaryVault::purpose('transactions.'.$column, (int) $row->employee_id));
    }

    /** An earlier record of the same type and employee that is not done yet comes first. */
    private function inOrder(object $row, array $saved): void
    {
        $first = $this->db()->table('transactions')->where('type', $row->type)->where('employee_id', $row->employee_id)->where('id', '<>', $row->id)
            ->whereIn('status', ['Open', 'Approved'])->where('is_historical', false)
            ->where(fn ($q) => $q->where('effective_date', '<', $row->effective_date)->orWhere(fn ($q) => $q->where('effective_date', $row->effective_date)->where('id', '<', $row->id)))
            ->orderBy('effective_date')->orderBy('id')->first(['number', 'effective_date', 'status']);
        if ($first) {
            throw new HrisStop(409, 'ORDER', 'First process the earlier record of this employee: '.($first->number ?: 'without number').' of '.date('d-m-Y', strtotime($first->effective_date)).' ('.($first->status === 'Open' ? 'In Progress' : $first->status).').');
        }
    }

    private function checked(array $s, array $t, array $in, array $old, object $employee, ?int $id, bool $saving = false): array
    {
        if ($saving && isset($t['module'])) {
            $in = app($t['module'])->onSave($in);
        }
        $data = $this->rules->check($s['fields'], $in, $old);
        // an employee who left can still get a transaction of a date on or before the resign date (decision of the user, 02-12-2026)
        $date = substr((string) ($data[$t['date'] ?? ''] ?? ''), 0, 10);
        $date = strlen($date) === 7 ? $date.'-01' : $date;
        // a posted termination not yet in force counts as leaving (the user, 05-12-2026)
        if (($employee->employment_status !== 'Active' || \App\Services\Hris\EmployeeStatus::leaving($employee)) && empty($t['resigned']) && (empty($t['until_resign']) || $employee->resign_date === null || $date === '' || $date > $employee->resign_date)) {
            throw ValidationException::withMessages(['employee_no' => [! empty($t['until_resign']) && $employee->resign_date ? "This employee left on {$employee->resign_date}; the date of this record is later." : 'This employee is not active.']]);
        }
        /** @var Module|null $module */
        $module = isset($t['module']) ? app($t['module']) : null;
        if ($module) {
            $module->old = $old;
        }
        $this->limits($t, $data);
        if ($module && $saving && $module->checksOnApproval()) {
            // kept as typed; compared with the employee when it is approved
            $problems = $module->savedProblems($data) + $module->saveProblems($data, $employee, $id);
            if ($problems) {
                throw ValidationException::withMessages(array_map(fn ($m) => [$m], $problems));
            }
        } elseif ($module) {
            $data = $module->prepare($data, $employee);
            $this->limits($t, $data);
            $problems = $module->problems($data, $employee, $id);
            if ($problems) {
                throw ValidationException::withMessages(array_map(fn ($m) => [$m], $problems));
            }
        }
        // the new company, work location, organization or job level must be in the data access of the user (the user, 05-12-2026)
        if ($module && method_exists($module, 'target') && ($org = $module->target($data, $employee)) !== null) {
            $me = request()->attributes->get('hris_user');
            if (! $me || ! $this->scope->allows($me, $org)) {
                throw ValidationException::withMessages(['after_location' => ['This company, work location, organization or job level is outside your data access.']]);
            }
        }
        // last, so that a wrong field is reported first
        $this->duplicate($t, $data, $employee, $id);

        return $data;
    }

    /**
     * One employee cannot have the same transaction twice (the user, 04-12-2026): the rule "unique" of the type says
     * which fields must be equal ("same"), which date range must not overlap ("overlap"), or that only one may be open
     * at all ("one"). Records that were cancelled or deleted do not count. Checked on save, approve and post.
     */
    private function duplicate(array $t, array $data, object $employee, ?int $id): void
    {
        $u = $t['unique'] ?? null;
        if (! $u || ! isset($t['__type'])) {
            return;
        }
        // a date is compared by its day, a number by its value (2500000.00 = 2500000; all digits, not the first 10; 01 stays 01), the rest as it is (the user, 17-12-2026)
        $v = function (array $d, string $k): string {
            $s = trim((string) ($d[$k] ?? ''));
            if (preg_match('/^\d{4}-\d\d-\d\d/', $s)) {
                return substr($s, 0, 10);
            }

            return preg_match('/^(-?\d+?)(?:\.(\d*?)0*)?$/', $s, $m) ? $m[1].(($m[2] ?? '') !== '' ? '.'.$m[2] : '') : $s;
        };
        $others = $this->db()->table('transactions')->where('type', $t['__type'])->where('employee_id', $employee->id)->whereNotIn('status', ['Canceled', 'Deleted'])
            ->when($id, fn ($q) => $q->where('id', '<>', $id))->orderBy('id')->lockForUpdate()->get();
        foreach ($others as $o) {
            $d = $this->opened($o, 'data');
            $same = true;
            foreach ($u['same'] ?? [] as $k) {
                $same = $same && $v($d, $k) === $v($data, $k);
            }
            if (isset($u['overlap'])) {
                [$a, $b] = $u['overlap'];
                $same = $same && $v($data, $a) <= ($v($d, $b) ?: '9999-12-31') && $v($d, $a) <= ($v($data, $b) ?: '9999-12-31');
            }
            // a morning and an afternoon half day on the same day are two leaves
            if ($same && isset($u['halves'])) {
                $h = [$d[$u['halves']] ?? '', $data[$u['halves']] ?? ''];
                $same = ! (str_contains($h[0], 'Half') && str_contains($h[1], 'Half') && $h[0] !== $h[1]);
            }
            // an employee who joined again: a record before the new join date belongs to the earlier employment
            if ($same && ($u['one'] ?? false) && ! empty($employee->join_date) && $v($d, $u['field']) !== '' && $v($d, $u['field']) < substr((string) $employee->join_date, 0, 10)) {
                $same = false;
            }
            if ($same) {
                // the values in the message too, e.g. "the same loan type, loan amount and effective date (L01, 2,500,000, 01-12-2026)"
                $labels = $u['label'] ?? $u['same'] ?? [];
                $shown = array_map(fn ($k, $l) => preg_match('/^\d{4}-\d\d-\d\d$/', $x = $v($data, $k)) ? date('d-m-Y', strtotime($x)) : (preg_match('/^\d+$/', $x) && str_contains((string) $l, 'amount') ? number_format((float) $x) : $x), $u['same'] ?? [], $labels);
                $what = ($u['one'] ?? false) ? 'already has an open or posted record of this kind' : 'already has this record'.(isset($u['overlap']) ? ' in the same dates'
                    : ' with the same '.(count($labels) > 1 ? implode(', ', array_slice($labels, 0, -1)).' and '.end($labels) : implode('', $labels)).' ('.implode(', ', $shown).')');
                $field = $u['field'] ?? ($u['same'][0] ?? ($u['overlap'][0] ?? 'employee_no'));
                $record = ($o->number ?: '#'.$o->id).' ('.($o->status === 'Open' ? 'In Progress' : $o->status).')';
                // a type can give its own message (PTKP Changes: once a year, the user, 15-12-2026)
                throw ValidationException::withMessages([$field => [isset($u['message']) ? strtr($u['message'], [':record' => $record] + array_combine(array_map(fn ($k) => ':'.$k, $u['same'] ?? []), array_map(fn ($k) => $v($data, $k), $u['same'] ?? [])))
                    : 'This employee '.$what.': '.$record.'. Cancel or change that record first.']]);
            }
        }
    }

    private function limits(array $t, array $data): void
    {
        $errors = [];
        if (isset($t['period']) && ! preg_match('/^(19|20)\d\d-(0[1-9]|1[0-2])$/', $data[$t['period']])) {
            $errors[$t['period']][] = 'Use a month in the format YYYY-MM.';
        }
        foreach ($t['positive'] ?? [] as $k) {
            if ($data[$k] !== '' && ! preg_match('/[1-9]/', ltrim($data[$k], '-')) || str_starts_with($data[$k], '-')) {
                $errors[$k][] = 'Use a number above 0.';
            }
        }
        foreach ($t['whole'] ?? [] as $k) {
            if (str_contains($data[$k], '.')) {
                $errors[$k][] = 'Use a whole number.';
            }
        }
        foreach ($t['order'] ?? [] as [$a, $b]) {
            if ($data[$a] !== '' && $data[$b] !== '' && $data[$b] < $data[$a]) {
                $errors[$b][] = 'This date is before the start date.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function columns(int $employeeId, array $t, array $data, array $old = []): array
    {
        $get = fn (string $k) => isset($t[$k]) && ($data[$t[$k]] ?? '') !== '' ? $data[$t[$k]] : null;
        $period = $get('period');

        return [
            'transaction_date' => $period !== null ? $period.'-01' : $get('date'),
            'effective_date' => $get('effective'), 'effective_to' => $get('to'), 'period' => $period,
            'reason_code' => $get('reason'), 'description' => $get('description'),
            // fields that only the import knows stay as they are
            'data' => $this->sealed($employeeId, 'data', array_merge($old, $data)),
        ];
    }

    private function saveLine(int $id, int $employeeId, array $t, array $data): void
    {
        $rows = isset($t['module']) ? app($t['module'])->lines($id, $data, $employeeId) : null;
        if ($rows !== null) {
            $this->db()->table('transaction_lines')->where('transaction_id', $id)->delete();
            foreach ($rows as $i => $r) {
                $this->db()->table('transaction_lines')->insert($r + ['transaction_id' => $id, 'line_no' => $i + 1]);
            }

            return;
        }
        if (! isset($t['line'])) {
            return;
        }
        $get = fn (string $k) => isset($t['line'][$k]) && ($data[$t['line'][$k]] ?? '') !== '' ? $data[$t['line'][$k]] : null;
        $this->db()->table('transaction_lines')->updateOrInsert(['transaction_id' => $id, 'line_no' => 1], [
            'item_code' => $get('item'), 'amount_encrypted' => $this->vault->seal(SalaryVault::purpose('transaction_lines.amount', $employeeId), $get('amount')), 'quantity' => $get('quantity'), 'effective_from' => $get('from'), 'effective_to' => $get('to'),
        ]);
    }

    private function view(object $row): array
    {
        $fields = $this->schema->transaction($row->type)['fields'];
        $out = [];
        foreach (self::LIST as $c) {
            $c = explode('.', $c)[1];
            $out[$c] = $row->{$c};
        }
        $out['is_historical'] = (bool) $row->is_historical;
        $out['created_by_name'] = $row->created_by_name ?? null;
        // a row read with a lock (after Approve or Post) has no joined names: read them here
        $name = fn (?int $user): ?string => $user ? $this->db()->table('users')->where('id', $user)->value('name') : null;
        $out['created_by_name'] ??= $name($row->created_by ?? null);
        $out['approved_by_name'] = $row->approved_by_name ?? $name($row->approved_by ?? null);
        $out['posted_by_name'] = $row->posted_by_name ?? $name($row->posted_by ?? null);
        $out['cancel_reason'] = $row->cancel_reason;
        $out['data'] = array_intersect_key($this->opened($row, 'data'), $fields);
        // a posted PCN shows the job before the posting (the employee has the new one now; UAT 09-12-2026)
        if ($row->type === '/employee_movement' && ($row->snapshot ?? null)) {
            $out['before'] = $this->opened($row, 'snapshot')['employee'] ?? null;
        }
        $out['lines'] = $this->db()->table('transaction_lines')->where('transaction_id', $row->id)->orderBy('line_no')
            ->get()->map(function ($l) use ($row) {
                $open = fn (string $c) => $this->vault->open(SalaryVault::purpose('transaction_lines.'.$c, (int) $row->employee_id), $l->{$c.'_encrypted'});

                return ['line_no' => $l->line_no, 'item_code' => $l->item_code, 'previous_amount' => $open('previous_amount'), 'amount' => $open('amount'), 'rate' => $open('rate'),
                    'quantity' => $l->quantity, 'effective_from' => $l->effective_from, 'effective_to' => $l->effective_to, 'description' => $l->description];
            })->all();

        return $out;
    }

    private function log(object $me, string $action, array $view, ?array $before, ?array $after, ?string $reason = null): void
    {
        $this->audit->add(['action' => $action, 'route' => $view['type'], 'record' => ($view['number'] ?? '#'.$view['id']).' '.$view['employee_no'],
            'before' => $before, 'after' => $after, 'detail' => $reason], $me);
    }
}
