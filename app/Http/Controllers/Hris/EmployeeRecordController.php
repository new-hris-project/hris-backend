<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeDetails;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\FieldRules;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PdcChange;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Records of an employee with a period: PTKP, KPP, PPh 21 template, BPJS ("kind" is the type) and bank accounts (BANK).
 * Two active records of the same kind never overlap. The salary template and the location are shown here too, but only
 * change through a salary decision and a PCN.
 */
class EmployeeRecordController extends HrisController
{
    private const BANK = 'BANK';

    /** the user who posts a Personal Data Change */
    private ?object $actor = null;

    private const READ_ONLY = ['SALARY_TEMPLATE' => '/current_salary', 'LOCATION' => '/personal_data_center'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private FieldRules $rules, private EmployeeDetails $details, private SensitiveData $sensitive)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request, string $id, string $kind)
    {
        $this->may($request, $kind);
        $row = $this->employee($request, (int) $id);

        $views = $this->records($row->id, $kind)->orderBy('effective_from')->orderBy('id')->get()->map(fn ($r) => $this->view($kind, $r))->all();

        // the C&B Diary in force today on the record in force ("cnb"; the user, 16-12-2026: it replaces the current data shown)
        return $this->ok(\App\Services\Hris\Payroll\CnbDiary::mark($kind, $views, array_fill_keys(array_keys($views), (int) $row->id), HrisTime::today()));
    }

    /**
     * The record in force today of several kinds for all employees the user may see (PPh-21 Employee Define,
     * the user, 03-12-2026): {kind: {employee_no: record}}.
     */
    public function current(Request $request)
    {
        // latest=1: also a record that ended (a terminated employee keeps the last one, with its End Date; UAT 09-12-2026)
        $v = $request->validate(['kinds' => ['required', 'string', 'max:200'], 'latest' => ['nullable', 'in:1']]);
        $latest = isset($v['latest']);
        $kinds = array_values(array_unique(array_filter(explode(',', $v['kinds']))));
        $today = substr(HrisTime::now(), 0, 10);
        $out = [];
        foreach ($kinds as $kind) {
            if ($kind === self::BANK) {
                throw new HrisStop(422, 'KIND', 'Bank accounts are read per employee.');
            }
            $this->may($request, $kind);
            $out[$kind] = [];
            $this->db()->table('employee_assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
                ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))
                ->where('a.type', $kind)->where('a.is_active', true)
                ->where(fn ($q) => $q->whereNull('a.effective_from')->orWhere('a.effective_from', '<=', $today))
                ->when(! $latest, fn ($w) => $w->where(fn ($q) => $q->whereNull('a.effective_to')->orWhere('a.effective_to', '>=', $today)))
                ->orderBy('a.effective_from')->orderBy('a.id')->get(['a.*', 'e.employee_no'])
                ->each(function ($r) use (&$out, &$ids, $kind) {
                    $out[$kind][$r->employee_no] = $this->view($kind, $r);
                    $ids[$r->employee_no] = (int) $r->employee_id;
                });
            // the C&B Diary in force today ("cnb" on the record; the user, 16-12-2026)
            $out[$kind] = \App\Services\Hris\Payroll\CnbDiary::mark($kind, $out[$kind], $ids ?? [], $today);
        }

        return $this->ok($out);
    }

    /**
     * All records of one kind of all employees the user may see, one page, newest start first (Employee KPP Changes, UAT
     * 09-12-2026): {total, rows}. Search on the employee ID or name, or the code.
     */
    public function history(Request $request)
    {
        $v = $request->validate(['kind' => ['required', 'string', 'max:50'], 'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'between:1,100000'], 'limit' => ['nullable', 'integer', 'between:1,5000'],
            'changes' => ['nullable', 'in:1'], 'period' => ['nullable', 'date_format:Y-m']]);
        if ($v['kind'] === self::BANK) {
            throw new HrisStop(422, 'KIND', 'Bank accounts are read per employee.');
        }
        $this->may($request, $v['kind']);
        $limit = (int) ($v['limit'] ?? 25);
        if (isset($v['changes'])) {
            return $this->changes($request, $v, $limit);
        }
        $limit = min($limit, 250);
        $q = $this->db()->table('employee_assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))
            ->where('a.type', $v['kind'])->where('a.is_active', true);
        if (($v['search'] ?? '') !== '') {
            $like = '%'.addcslashes($v['search'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('e.employee_no', 'like', $like)->orWhere('e.full_name', 'like', $like)->orWhere('a.code', 'like', $like));
        }
        $total = (clone $q)->count('a.id');
        $rows = $q->orderByDesc('a.effective_from')->orderByDesc('a.id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get(['a.*', 'e.employee_no', 'e.full_name', 'e.company_code', 'e.employment_status'])
            ->map(fn ($r) => $this->view($v['kind'], $r) + ['employee_id' => $r->employee_id, 'employee_no' => $r->employee_no, 'full_name' => $r->full_name,
                'company_code' => $r->company_code, 'employment_status' => $r->employment_status])->all();

        return $this->ok(['total' => $total, 'rows' => $rows]);
    }

    /**
     * Only the real changes (Employee KPP Changes, UAT 13-12-2026, as "KPP or Company Changes" of Blue): a record that follows
     * an earlier record of the employee with another code. The first record of an employee (a new hire) is not a change.
     * Each row: the period (month of the change), From and To company, KPP and the company NPWP of the KPP (Company NPWP
     * master; whole only for a user who may export), effective date and source. Filter on the period (Y-m) and the search.
     */
    private function changes(Request $request, array $v, int $limit)
    {
        $kind = $v['kind'];
        $all = $this->db()->table('employee_assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))
            ->where('a.type', $kind)->where('a.is_active', true)
            ->orderBy('a.employee_id')->orderBy('a.effective_from')->orderBy('a.id')
            ->get(['a.id', 'a.employee_id', 'a.code', 'a.effective_from', 'a.effective_to', 'a.source_transaction_id', 'e.employee_no', 'e.full_name', 'e.company_code', 'e.employment_status']);
        $out = [];
        $prev = null;
        foreach ($all as $r) {
            if ($prev !== null && $prev->employee_id === $r->employee_id && (string) $prev->code !== (string) $r->code) {
                $out[] = [$prev, $r];
            }
            $prev = $r;
        }
        $search = mb_strtolower(trim((string) ($v['search'] ?? '')));
        $out = array_values(array_filter($out, fn ($x) => (($v['period'] ?? '') === '' || substr((string) $x[1]->effective_from, 0, 7) === $v['period'])
            && ($search === '' || str_contains(mb_strtolower($x[1]->employee_no.' '.$x[1]->full_name.' '.$x[0]->code.' '.$x[1]->code), $search))));
        usort($out, fn ($a, $b) => [(string) $b[1]->effective_from, $b[1]->id] <=> [(string) $a[1]->effective_from, $a[1]->id]);
        $total = count($out);
        $page = array_slice($out, ((int) ($v['page'] ?? 1) - 1) * $limit, $limit);
        $full = $this->access->canUse($this->user($request), $this->schema->menus((string) config("hris_new_employee.assignments.$kind.menu"))['open'], 'Export');
        $npwp = [];
        $kppName = [];
        foreach ($this->db()->table('master_records')->where('collection', '/npwp_perusahaan')->where('status', 'Active')->orderBy('record_key')->get(['data']) as $m) {
            $d = json_decode((string) $m->data, true) ?: [];
            $k = (string) ($d['kode_kpp'] ?? '');
            if ($k === '' || isset($npwp[$k])) {
                continue;
            }
            $n = $d['npwp'] ?? null;
            $npwp[$k] = is_array($n) && isset($n['encrypted']) ? ($full ? (string) $this->sensitive->open('master:/npwp_perusahaan:npwp', $n['encrypted']) : (string) SensitiveData::mask($n['last4'] ?? '', true))
                : (is_string($n) ? $n : '');
            $kppName[$k] = (string) ($d['nama_kpp'] ?? '');
        }
        foreach ($this->db()->table('master_records')->where('collection', '/kpp')->where('status', '!=', 'Deleted')->get(['record_key', 'data']) as $m) {
            $kppName[$m->record_key] = (string) ((json_decode((string) $m->data, true) ?: [])['nama'] ?? ($kppName[$m->record_key] ?? ''));
        }
        $coName = $this->db()->table('master_records')->where('collection', '/perusahaan')->where('status', '!=', 'Deleted')->pluck('name', 'record_key')->all();
        $tx = $this->db()->table('transactions')->whereIn('id', array_filter(array_map(fn ($x) => $x[1]->source_transaction_id, $page)))->get(['id', 'type', 'number', 'company_code'])->keyBy('id');
        // the company of the employee in a month: that of the salary result of the month (else the last one before; else today's)
        $company = function (int $emp, string $period, bool $before) {
            $q = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $emp)->where('p.type', 'Salary')
                ->where('r.status', '<>', 'Replaced')->whereNotNull('r.company_code');

            return $before ? $q->where('p.period', '<', $period)->orderByDesc('p.period')->value('r.company_code')
                : $q->where('p.period', '>=', $period)->orderBy('p.period')->value('r.company_code');
        };
        $rows = [];
        foreach ($page as [$a, $b]) {
            $per = substr((string) $b->effective_from, 0, 7);
            $t = $b->source_transaction_id ? ($tx[$b->source_transaction_id] ?? null) : null;
            $from = (string) ($company((int) $b->employee_id, $per, true) ?: $b->company_code);
            $to = (string) (($t->company_code ?? null) ?: $company((int) $b->employee_id, $per, false) ?: $b->company_code);
            $side = fn (string $co, string $kpp) => ['company' => $co, 'company_name' => (string) ($coName[$co] ?? ''), 'kpp' => $kpp, 'kpp_name' => (string) ($kppName[$kpp] ?? ''), 'npwp' => (string) ($npwp[$kpp] ?? '')];
            $rows[] = ['id' => $b->id, 'period' => $per, 'employee_id' => $b->employee_id, 'employee_no' => $b->employee_no, 'full_name' => $b->full_name,
                'company_code' => $b->company_code, 'employment_status' => $b->employment_status, 'effective_from' => $b->effective_from, 'effective_to' => $b->effective_to,
                'from' => $side($from, (string) $a->code), 'to' => $side($to, (string) $b->code),
                'source' => $t ? trim($t->type.' '.($t->number ?? '')) : ($b->source_transaction_id ? 'Transaction #'.$b->source_transaction_id : 'Entered')];
        }

        return $this->ok(['total' => $total, 'rows' => $rows]);
    }

    /**
     * The BPJS registration (BU / NPP) and template of an employee by the mapping, as a New Employee gets them (UAT
     * 13-12-2026: the membership form fills them itself): Membership::resolve on the company, work location, payroll
     * location and job level of the employee today; the BPJS TK template of the payroll location, else the first active
     * template. {registration_code, code, message}: a code is null when the mapping gives none.
     */
    public function mapping(Request $request, string $id, string $kind)
    {
        if (! in_array($kind, ['BPJS_HEALTH', 'BPJS_EMPLOYMENT'], true)) {
            throw new HrisStop(404, 'NOT_FOUND', 'This kind of record has no mapping.');
        }
        $this->may($request, $kind);
        $e = $this->employee($request, (int) $id);
        $reg = null;
        $message = null;
        try {
            $reg = \App\Services\Hris\Transactions\Membership::resolve(['company' => (string) $e->company_code, 'location' => (string) $e->physical_location_code,
                'payroll_location' => (string) ($e->payroll_location_code ?? ''), 'level' => (string) $e->job_level_code], [$kind])[$kind];
        } catch (HrisStop $x) {
            $message = $x->getMessage();
        }
        $first = fn (string $c) => $this->db()->table('master_records')->where('collection', $c)->where('status', 'Active')->orderBy('id')->value('record_key');
        $code = null;
        if ($kind === 'BPJS_EMPLOYMENT') {
            $loc = $this->db()->table('master_records')->where('collection', '/lokasi')->where('record_key', (string) $e->payroll_location_code)->value('data');
            $code = (string) ((json_decode((string) $loc, true) ?: [])['kode_bpjs_tk'] ?? '') ?: null;
        }
        $code ??= $first($kind === 'BPJS_HEALTH' ? '/bpjs_kesehatan' : '/bpjs_tk');
        // ?record=<id>: why its provider, template and start date cannot change any more (null = they can)
        $record = (int) $request->query('record', 0);
        $locked = $record > 0 ? $this->bpjsLocked($e, $kind, $this->records($e->id, $kind)->where('id', $record)->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.')) : null;

        return $this->ok(['registration_code' => $reg, 'code' => $code, 'message' => $message, 'locked' => $locked]);
    }

    /**
     * What the waiting Personal Data Change of the employee changes in PPh-21 Employee Define (UAT 16-12-2026: a saved PPh End
     * Date looked lost while it waited for approval): {number, status, rows: [{kind, op, row_id, data}], fields: {column: to}}.
     */
    public function pending(Request $request, string $id)
    {
        $this->may($request, 'PPH_TEMPLATE');
        $e = $this->employee($request, (int) $id);
        $w = $this->db()->table('personal_data_changes')->where('employee_id', $e->id)->whereIn('status', ['Open', 'Approved'])->orderByDesc('id')->first();
        $rows = [];
        $fields = [];
        foreach ($w ? (json_decode((string) $this->sensitive->open('personal_data_change:'.$e->id, $w->changes_encrypted), true) ?: []) : [] as $c) {
            if (($c['field'] ?? '') === '__row' && in_array($c['kind'] ?? '', ['PTKP', 'PPH_TEMPLATE', 'KPP', 'LINK_PAYROLL'], true)) {
                $rows[] = ['kind' => $c['kind'], 'op' => $c['op'], 'row_id' => $c['row_id'] ?? null, 'data' => $c['data'] ?? []];
            } elseif (($c['field'] ?? '') === '__employee' && in_array($c['column'] ?? '', ['ktp_as_npwp', 'tax_number'], true)) {
                $fields[$c['column']] = $c['to'];
            }
        }

        return $this->ok(['number' => $w?->number, 'status' => $w?->status, 'rows' => $rows, 'fields' => (object) $fields]);
    }

    /**
     * The record of each month of a year by the rule of the payroll (PayrollData::pick: the last record that starts on or
     * before the last day of the month), with the salary result of that month (UAT 09-12-2026).
     */
    public function months(Request $request, string $id, string $kind)
    {
        $v = $request->validate(['year' => ['required', 'integer', 'between:2000,2100']]);
        if ($kind === self::BANK) {
            throw new HrisStop(422, 'KIND', 'Bank accounts have no months.');
        }
        $this->may($request, $kind);
        $row = $this->employee($request, (int) $id);
        $recs = $this->records($row->id, $kind)->where('is_active', true)->orderBy('effective_from')->orderBy('id')->get()
            ->map(fn ($r) => ['id' => $r->id, 'code' => (string) $r->code, 'from' => $r->effective_from, 'to' => $r->effective_to])->all();
        $year = (string) $v['year'];
        $pay = [];
        foreach ($this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $row->id)
            ->where('p.type', 'Salary')->whereIn('r.status', ['Processed', 'Posted'])->whereBetween('p.period', [$year.'-01', $year.'-12'])->get(['p.period', 'r.status']) as $r) {
            $pay[$r->period] = ($pay[$r->period] ?? '') === 'Posted' ? 'Posted' : $r->status;
        }
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $p = sprintf('%s-%02d', $year, $m);
            $last = (new \DateTimeImmutable($p.'-01'))->format('Y-m-t');
            // a month before the first record (before the join of a new hire) has none: blank, not the first record that the
            // payroll falls back to (UAT 13-12-2026: a November joiner showed the KPP from January)
            $r = $recs && (string) $recs[0]['from'] <= $last ? \App\Services\Hris\Payroll\PayrollData::pick($recs, $last) : null;
            $out[] = ['period' => $p, 'code' => $r['code'] ?? null, 'record_id' => $r['id'] ?? null, 'payroll' => $pay[$p] ?? null];
        }

        return $this->ok($out);
    }

    /** A new record, as a Personal Data Change (the user, 11-12-2026): it is added when the request is approved and posted. */
    public function store(Request $request, string $id, string $kind)
    {
        $v = $request->validate(['data' => ['required', 'array', 'max:20']]);
        $this->may($request, $kind, 'Add');

        return $this->asRequest($request, $id, $kind, 'add', null, null, $v['data']);
    }

    /** A changed record, or with is_active = false a removed one, as a Personal Data Change (the user, 11-12-2026). */
    public function update(Request $request, string $id, string $kind, string $record)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'is_active' => ['required', 'boolean'], 'data' => ['present', 'array', 'max:20']]);
        $this->may($request, $kind, 'Edit');
        if (! $v['is_active'] && $v['data']) {
            throw new HrisStop(422, 'DATA', 'Do not change the data of a record that you remove.');
        }

        return $this->asRequest($request, $id, $kind, $v['is_active'] ? 'edit' : 'remove', (int) $record, $v['version'], $v['data']);
    }

    /**
     * Deletes a bank account that was entered by mistake (UAT 11-12-2026: Delete in Employee Bank Account), as a Personal Data
     * Change. At posting the row is marked deleted and inactive (the application account may not remove rows of this table)
     * and no list shows it any more. The payments keep their own copy of the account, so a paid salary does not change; a
     * transfer that is prepared and not paid yet with this account stops the delete. Only bank accounts: the other records
     * stay in the history (Remove).
     */
    public function destroy(Request $request, string $id, string $kind, string $record)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        if ($kind !== self::BANK) {
            throw new HrisStop(409, 'READ_ONLY', 'Only a bank account can be deleted. Remove the record instead: it stays in the history.');
        }
        $this->may($request, $kind, 'Delete');

        return $this->asRequest($request, $id, $kind, 'delete', (int) $record, $v['version'], []);
    }

    private function asRequest(Request $request, string $id, string $kind, string $op, ?int $record, ?int $version, array $data)
    {
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $kind, $op, $record, $version, $data, $me) {
            $e = $this->employee($request, (int) $id, true);
            $r = app(PdcChange::class)->request($e, [$this->pdcItem($e, $kind, $op, $record, $version, $data)], $me, 'Changed in '.$this->menuName($kind).'.', HrisTime::today());

            return ['pending' => true, 'id' => $r->id, 'number' => $r->number, 'message' => "Saved as Personal Data Change {$r->number}, waiting for approval."];
        }), 201);
    }

    /**
     * A change of a record as an item of a Personal Data Change: checked as the form (rules, overlap, payroll lock) and
     * nothing written. Also the check again at Approve and Post.
     */
    public function pdcItem(object $e, string $kind, string $op, ?int $record, ?int $version, array $data): array
    {
        $this->fieldsOf($kind) ?? throw new HrisStop(404, 'NOT_FOUND', 'This kind of record is not known.');
        // the user, 12-12-2026: the KPP history is not added or changed by hand; it changes only through a PCN, a New Employee
        // or the KPP mapping (KPP Master > Members), which write the records themselves. A C&B Diary exception stays its own way.
        if ($kind === 'KPP') {
            throw new HrisStop(409, 'READ_ONLY', 'The KPP changes only through a PCN, a New Employee or the KPP mapping.');
        }
        $old = $record ? $this->record($e->id, $kind, $record) : null;
        if ($old && ($version !== null && (int) $old->version !== $version || ! $old->is_active)) {
            throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
        }
        $this->activeOnly($e, $kind, $op, $old, $data);
        $close = null;
        if ($op === 'add' || $op === 'edit') {
            $cols = $this->columns($e, $kind, $data, $old, $close, false);
            $this->refuseBpjsKey($e, $kind, $old, $cols);
            $this->refuseChange($e, $kind, $old ? (array) $old : null, $cols, $op === 'add' ? 'add this record' : 'change this record');
        } else {
            $this->refuseChange($e, $kind, (array) $old, ['is_active' => false], $op.' this record');
            if ($op === 'delete') {
                $this->notPrepared($e, $old);
            }
        }

        return ['field' => '__row', 'source' => 'record', 'kind' => $kind, 'op' => $op, 'row_id' => $record, 'version' => $old?->version, 'data' => $data,
            'menu' => $this->menuName($kind), 'label' => $this->menuName($kind).' ('.['add' => 'new', 'edit' => 'change', 'remove' => 'removed', 'delete' => 'deleted'][$op].')',
            'from' => $old ? $this->summary($kind, (array) $old) : '', 'to' => in_array($op, ['add', 'edit'], true) ? $this->summary($kind, $cols ?? []) : ''];
    }

    /**
     * A PTKP counts from 1 January (the user, 15-12-2026): a new PTKP entered during the year starts on 1 January of the next
     * year, except the first PTKP of the employment (from the join date). A PTKP changes only once a tax year, also against
     * PTKP Changes. A correction of a record keeps its start; a start date of a record moves only to 1 January or the join date.
     */
    private function ptkpYear(object $e, array &$data, ?object $old, array &$errors): void
    {
        $from = $data['effective_from'];
        $join = substr((string) ($e->join_date ?? ''), 0, 10);
        if ($old) {
            if (substr($from, 5) !== '01-01' && $from !== $join && $from !== substr((string) $old->effective_from, 0, 10)) {
                $errors['effective_from'] = 'A PTKP starts on 1 January or on the join date.';

                return;
            }
            // a correction of the code: refused once a salary of a year of the record is posted, migrated months too (the user, 15-12-2026)
            if ((string) ($data['code'] ?? $old->code) !== (string) $old->code && ($month = $this->postedSalary($e->id, (string) $old->effective_from, $old->effective_to)) !== null) {
                $errors['code'] = 'The PTKP of '.substr($month, 0, 4).' cannot be corrected: the salary of '.date('F Y', strtotime($month.'-01')).' is posted for this employee. A new PTKP counts from 1 January of the next year.';

                return;
            }
        } else {
            $from = $this->ptkpStart($e, $from);
            $data['effective_from'] = $from;
        }
        $year = substr($from, 0, 4);
        $change = $this->db()->table('transactions')->where('type', '/ptkp_change')->where('employee_id', $e->id)->whereNotIn('status', ['Canceled', 'Deleted'])
            ->whereBetween('effective_date', [$year.'-01-01', $year.'-12-31'])->when($old?->source_transaction_id, fn ($q) => $q->where('id', '<>', $old->source_transaction_id))->value('number');
        $other = $this->records($e->id, 'PTKP')->where('is_active', true)->when($old, fn ($q) => $q->where('id', '<>', $old->id))
            ->whereBetween('effective_from', [$year.'-01-01', $year.'-12-31'])->when($join !== '', fn ($q) => $q->where('effective_from', '<>', $join))->value('effective_from');
        if ($change !== null || $other !== null) {
            $errors['effective_from'] = 'A PTKP can change only once a year. This employee already has '.($change !== null ? "the PTKP change $change for $year. Cancel that record first." : "a PTKP from $other.");
        }
    }

    /**
     * The start of a new PTKP entered with the date $from: 1 January of the next year, unless the date is 1 January or the
     * join date, or it is the first PTKP of the employment (the user, 15-12-2026). Also used by PTKP Changes.
     */
    public function ptkpStart(object $e, string $from): string
    {
        $join = substr((string) ($e->join_date ?? ''), 0, 10);
        if ($from === '' || substr($from, 5) === '01-01' || $from === $join
            || ! $this->records($e->id, 'PTKP')->where('is_active', true)->where('effective_from', '<', $from)->when($join !== '', fn ($q) => $q->where('effective_from', '>=', $join))->exists()) {
            return $from;
        }

        return ((int) substr($from, 0, 4) + 1).'-01-01';
    }

    /** The first month (YYYY-MM) from $from to $to with a posted salary of the employee (run Posted, Transferred or Paid), or null. */
    private function postedSalary(int $employee, string $from, ?string $to): ?string
    {
        return $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employee)->where('p.type', 'Salary')
            ->where('r.status', 'Posted')->whereIn('p.status', ['Posted', 'Transferred', 'Paid'])->where('p.period', '>=', substr($from, 0, 7))
            ->when($to, fn ($q) => $q->where('p.period', '<=', substr((string) $to, 0, 7)))->orderBy('p.period')->value('p.period');
    }

    /** The fields of a BPJS membership that a processed payroll fixes: Provider (BU / NPP), Template, Start Membership. */
    private const BPJS_KEY = ['registration_code', 'code', 'effective_from'];

    /**
     * UAT 14-12-2026 (the user): once the salary payroll of a month in which a BPJS membership is in force is processed or
     * posted for the employee, its provider, template and start date stay as they are; the change is a PCN or a new
     * membership from the next month. The message, or null when the membership is free.
     */
    private function bpjsLocked(object $e, string $kind, object $old): ?string
    {
        if (! in_array($kind, ['BPJS_HEALTH', 'BPJS_EMPLOYMENT'], true) || ! $old->effective_from) {
            return null;
        }
        $months = array_keys(app(\App\Services\Hris\PayrollMonthLock::class)->employee((int) $e->id, (string) $old->effective_from,
            $old->effective_to ? (string) $old->effective_to : null));
        if (! $months) {
            return null;
        }
        $list = count($months) > 4 ? reset($months).' to '.end($months).' ('.count($months).' months)' : implode(', ', $months);

        return "The BPJS of $list is already processed with this membership: the provider, template and start date cannot change."
            .' Change it with a PCN or a new membership from the next month.';
    }

    /** Refuses a change of the provider, template or start of a BPJS membership that a processed payroll used. */
    private function refuseBpjsKey(object $e, string $kind, ?object $old, array $new): void
    {
        if ($old === null) {
            return;
        }
        $v = fn ($x, string $k) => $k === 'effective_from' ? substr((string) ($x ?? ''), 0, 10) : (string) ($x ?? '');
        $changed = array_filter(self::BPJS_KEY, fn ($k) => array_key_exists($k, $new) && $v($new[$k], $k) !== $v($old->{$k} ?? null, $k));
        if ($changed && ($why = $this->bpjsLocked($e, $kind, $old)) !== null) {
            throw new HrisStop(409, 'PAYROLL_PROCESSED', $why);
        }
    }

    /** Posts or takes back one item. Data that was changed in another way since is not overwritten. */
    public function pdcApply(object $e, array $c, bool $post, object $me): array
    {
        $this->actor = $me;
        $kind = $c['kind'];
        $table = $this->table($kind);
        $now = HrisTime::now();
        $lock = app(\App\Services\Hris\PayrollMonthLock::class);
        if ($post) {
            $close = null;
            if ($c['op'] === 'add') {
                $cols = $this->columns($e, $kind, $c['data'], null, $close, true);
                $this->refuseChange($e, $kind, null, $cols, 'add this record');
                $id = $this->db()->table($table)->insertGetId($cols + ['employee_id' => $e->id, 'is_active' => true, 'created_at' => $now, 'created_by' => $me->id] + ($kind === self::BANK ? [] : ['type' => $kind]));

                return $c + ['posted' => ['id' => $id, 'version' => 1, 'close' => $close]];
            }
            $old = $this->record($e->id, $kind, (int) $c['row_id']);
            if ((int) $old->version !== (int) $c['version'] || ! $old->is_active) {
                throw new HrisStop(409, 'CHANGED', 'This '.$this->menuName($kind).' record was changed in another way. Make a new request.');
            }
            $save = match ($c['op']) {
                'edit' => $this->columns($e, $kind, $c['data'], $old, $close, true) + ['is_active' => true],
                'remove' => ['is_active' => false],
                'delete' => ['is_active' => false, 'deleted_at' => $now, 'deleted_by' => $me->id],
            };
            if ($c['op'] === 'delete') {
                $this->notPrepared($e, $old);
            }
            if ($c['op'] === 'edit') {
                $this->refuseBpjsKey($e, $kind, $old, $save);
            }
            $this->refuseChange($e, $kind, (array) $old, $c['op'] === 'edit' ? $save : ['is_active' => false], $c['op'].' this record');
            $before = array_intersect_key((array) $old, $save);
            $this->db()->table($table)->where('id', $old->id)->update($save + ['version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);

            return $c + ['posted' => ['id' => $old->id, 'version' => $old->version + 1, 'before' => $before]];
        }
        $p = $c['posted'] ?? throw new HrisStop(409, 'CHANGED', 'This request cannot be unposted.');
        $row = $this->db()->table($table)->where('employee_id', $e->id)->where('id', $p['id'])->lockForUpdate()->first();
        if (! $row || (int) $row->version !== (int) $p['version']) {
            throw new HrisStop(409, 'CHANGED', 'This '.$this->menuName($kind).' record was changed in another way after posting. It cannot be unposted.');
        }
        $back = $c['op'] === 'add' ? ['is_active' => false] : $p['before'];
        $this->refuseChange($e, $kind, (array) $row, $c['op'] === 'add' ? ['is_active' => false] : $back + (array) $row, 'unpost this record');
        $this->db()->table($table)->where('id', $row->id)->update($back + ['version' => $row->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);
        // the record that the new one had ended runs again as before
        if (! empty($p['close'])) {
            $n = $this->db()->table($table)->where('id', $p['close']['id'])->where('version', $p['close']['version'] + 1)
                ->update(['effective_to' => $p['close']['was'], 'version' => $p['close']['version'] + 2, 'updated_at' => $now, 'updated_by' => $me->id]);
            if ($n !== 1) {
                throw new HrisStop(409, 'CHANGED', 'The record before this one was changed after posting. It cannot be unposted.');
            }
        }
        unset($c['posted']);

        return $c;
    }

    /**
     * UAT 14-12-2026: the tax and BPJS records of an employee who is not Active do not change (PPh-21 Employee Define, BPJS
     * Kesehatan / TK Membership), also at Approve and Post. Only the End Date of the PPh method may change: a leaver paid a THR
     * after leaving keeps the tax period to that month (the user, 14-12-2026).
     */
    private function activeOnly(object $e, string $kind, string $op, ?object $old, array $data): void
    {
        if (! in_array($kind, ['PTKP', 'PPH_TEMPLATE', 'KPP', 'LINK_PAYROLL', 'BPJS_HEALTH', 'BPJS_EMPLOYMENT'], true) || (string) ($e->employment_status ?? '') === 'Active') {
            return;
        }
        if ($kind === 'PPH_TEMPLATE' && $op === 'edit' && $old) {
            $other = array_filter(array_diff_key($data, ['effective_to' => 1]), fn ($v, $k) => trim((string) $v) !== trim((string) ($old->{$k} ?? '')), ARRAY_FILTER_USE_BOTH);
            if (! $other) {
                return;
            }
        }
        throw new HrisStop(409, 'INACTIVE', str_starts_with($kind, 'BPJS_') ? 'This employee is inactive. The BPJS membership cannot be changed.'
            : 'This employee is inactive. Only the PPh End Date can be changed.');
    }

    /** The parts of the period $from..$to that the record $old did not cover yet: every part for a new record. @return array<int, array{0:string,1:string}> */
    private function added(?object $old, string $from, string $to): array
    {
        if (! $old || $from === '') {
            return [[$from, $to]];
        }
        $was = substr((string) $old->effective_from, 0, 10);
        $wasTo = $old->effective_to === null ? '9999-12-31' : substr((string) $old->effective_to, 0, 10);
        $day = fn (string $d, string $n) => (new \DateTimeImmutable($d))->modify($n.' day')->format('Y-m-d');
        $out = [];
        if ($from < $was) {
            $out[] = [$from, min($to, $day($was, '-1'))];
        }
        if ($to > $wasTo) {
            $out[] = [max($from, $day($wasTo, '+1')), $to];
        }

        return $out;
    }

    /**
     * The payroll lock of a change of a record. A bank account is not read by the payroll calculation but by the transfer, which
     * takes the account active on its day and keeps its own copy (UAT 16-12-2026: Inactive was refused in December, processed
     * and not paid yet). So a bank account is refused only while a transfer prepared with it is not paid, or when a new period
     * leaves out the day a salary was paid to it.
     */
    private function refuseChange(object $e, string $kind, ?array $old, array $new, string $what): void
    {
        if ($kind !== self::BANK) {
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseRecord((int) $e->id, $old, $new, $what);

            return;
        }
        if ($old === null || ($old['account_hash'] ?? null) === null) {
            return;
        }
        $paid = fn (array $status) => $this->db()->table('payroll_payments as p')->join('payroll_results as r', 'r.id', '=', 'p.result_id')->join('payroll_runs as u', 'u.id', '=', 'p.run_id')
            ->where('r.employee_id', $e->id)->where('p.account_hash', $old['account_hash'])->whereIn('p.status', $status);
        $plain = fn (array $r) => array_filter($r, fn ($k) => ! in_array($k, ['version', 'updated_at', 'updated_by', 'account_encrypted'], true), ARRAY_FILTER_USE_KEY);
        if (array_intersect_key($plain($new), $old) == array_intersect_key($old, $plain($new))) {
            return;
        }
        if ($p = $paid(['Prepared'])->orderBy('u.period')->first(['u.period', 'u.type'])) {
            throw new HrisStop(409, 'PAYMENT_PREPARED', 'The '.($p->type === 'Salary' ? 'salary' : $p->type).' transfer of '.$p->period.' is prepared with this account and not paid yet.'
                ." Confirm that payment or cancel the transfer in Payroll Process first, then $what. Nothing was changed.");
        }
        if (! ($new['is_active'] ?? true)) {
            return;
        }
        $from = substr((string) ($new['effective_from'] ?? $old['effective_from'] ?? ''), 0, 10);
        $to = array_key_exists('effective_to', $new) ? substr((string) ($new['effective_to'] ?? ''), 0, 10) : substr((string) ($old['effective_to'] ?? ''), 0, 10);
        $p = $paid(['Paid'])->whereNotNull('p.payment_date')->where(fn ($q) => $q->where('p.payment_date', '<', $from)->when($to !== '', fn ($w) => $w->orWhere('p.payment_date', '>', $to)))
            ->orderBy('p.payment_date')->first(['u.period', 'p.payment_date']);
        if ($p) {
            $day = date('d M Y', strtotime($p->payment_date));
            throw new HrisStop(409, 'PAID', "The salary of {$p->period} was paid to this account on $day. The Start Date must be on or before that day and the End Date on or after it. Nothing was changed.");
        }
    }

    private function notPrepared(object $e, object $old): void
    {
        $prepared = ($old->account_hash ?? null) !== null && $this->db()->table('payroll_payments as p')->join('payroll_results as r', 'r.id', '=', 'p.result_id')
            ->where('r.employee_id', $e->id)->where('p.status', 'Prepared')->where('p.account_hash', $old->account_hash)->exists();
        if ($prepared) {
            throw new HrisStop(409, 'IN_USE', 'A prepared transfer uses this account. Confirm or cancel that transfer first, or make the account inactive.');
        }
    }

    private function menuName(string $kind): string
    {
        return ['BANK' => 'Employee Bank Account', 'PTKP' => 'Employee PTKP', 'KPP' => 'Employee KPP', 'PPH_TEMPLATE' => 'Employee PPh 21 Template', 'LINK_PAYROLL' => 'PPh-21 Link to Payroll',
            'BPJS_HEALTH' => 'BPJS Kesehatan Membership', 'BPJS_EMPLOYMENT' => 'BPJS Ketenagakerjaan Membership'][$kind] ?? $kind;
    }

    /** A short text of a record, the number masked. */
    private function summary(string $kind, array $r): string
    {
        $secret = $this->secret($kind);
        $out = [];
        foreach (array_keys($this->fieldsOf($kind) + config('hris_new_employee.period')) as $k) {
            if ($k === $secret) {
                if (($r[$secret.'_encrypted'] ?? null) !== null) {
                    $out[] = SensitiveData::mask($r[$secret.'_last4'] ?? null, true);
                }
            } elseif (($r[$k] ?? null) !== null && $r[$k] !== '') {
                $out[] = $k === 'is_member' ? ($r[$k] ? 'Member' : 'Not a member') : (string) $r[$k];
            }
        }

        return mb_substr(implode(' · ', $out), 0, 300);
    }

    /** Shows an account or member number. It is written in the audit. */
    public function reveal(Request $request, string $id, string $kind, string $record)
    {
        $this->may($request, $kind, 'Edit');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $kind, $record, $me) {
            $e = $this->employee($request, (int) $id, true);
            $r = $this->record($e->id, $kind, (int) $record);
            $this->log($me, 'Show Number', $kind, $e->employee_no, null, null, '#'.$r->id);

            return ['value' => $this->sensitive->open($this->purpose($kind), $r->{$this->secret($kind).'_encrypted'})];
        }));
    }

    private function may(Request $request, string $kind, ?string $button = null): void
    {
        $menu = $kind === self::BANK ? config('hris_new_employee.bank_menu') : config("hris_new_employee.assignments.$kind.menu");
        if ($menu === null && isset(self::READ_ONLY[$kind])) {
            if ($button !== null) {
                throw new HrisStop(409, 'READ_ONLY', 'This changes with a salary decision or a PCN.');
            }
            $menu = self::READ_ONLY[$kind];
        }
        if ($menu === null) {
            throw new HrisStop(404, 'NOT_FOUND', 'This kind of record is not known.');
        }
        $this->allow($request, $menu, $this->schema->menus($menu)[$button === null ? 'open' : 'edit'], $button);
    }

    /** @param  ?array  $close  the record that a new one ends: written only with $write (at posting) */
    private function columns(object $e, string $kind, array $in, ?object $old, ?array &$close = null, bool $write = true): array
    {
        $fields = $this->fieldsOf($kind) + config('hris_new_employee.period');
        $secret = $this->secret($kind);
        $known = [];
        foreach ($old ? array_keys($fields) : [] as $k) {
            $known[$k] = match (true) {
                $k === $secret => $old->{$secret.'_encrypted'},
                $k === 'is_member' => $old->is_member === null ? '' : ($old->is_member ? 'Yes' : 'No'),
                default => $old->{$k},
            };
        }
        $data = $this->rules->check($fields, $in, $known);
        $number = ! array_key_exists($secret, $data) ? $known[$secret] ?? null : ($data[$secret] === '' ? null : $data[$secret]);
        $errors = [];
        if ($data['effective_to'] !== '' && $data['effective_to'] < $data['effective_from']) {
            $errors['effective_to'] = 'The end date is before the start date.';
        }
        if ($kind === self::BANK && $data['account_type'] === 'TAB') {
            foreach (['bank_code' => $data['bank_code'], 'account' => $number, 'account_holder' => $data['account_holder']] as $k => $x) {
                if ($x === null || $x === '') {
                    $errors[$k] = 'This field is required.';
                }
            }
        }
        if ($kind === 'BPJS_HEALTH' && ($data['is_member'] === 'No') !== ($data['reason_code'] !== '')) {
            $errors['reason_code'] = $data['is_member'] === 'No' ? 'Choose why the employee is not registered.' : 'Only for an employee who is not registered.';
        }
        if (($data['is_member'] ?? '') === 'No' && $number !== null) {
            $errors['member_no'] = 'Leave this empty for an employee who is not registered.';
        }
        if ($kind === 'PTKP' && $data['effective_from'] !== '') {
            $this->ptkpYear($e, $data, $old, $errors);
        }
        if ($kind === 'BPJS_EMPLOYMENT' && ($data['code'] ?? '') !== '' && $data['effective_from'] !== '' && (! $old || (string) $old->code !== $data['code'] || substr((string) $old->effective_from, 0, 10) !== $data['effective_from'])) {
            // a BPJS TK Template is not used after its End Date (UAT 16-12-2026)
            $ends = $this->db()->table('master_records')->where('collection', '/bpjs_tk')->where('record_key', $data['code'])->value('effective_to');
            if ($ends !== null && $ends < $data['effective_from']) {
                $errors['code'] = 'This BPJS TK Template ends on '.date('d M Y', strtotime($ends)).'. Choose another template.';
            }
        }
        // the employee is locked, so nobody adds another period now
        $end = $data['effective_to'] === '' ? '9999-12-31' : $data['effective_to'];
        // a new record ends the one that runs then on the day before (the user, 05-12-2026: the old one becomes inactive by itself);
        // a bank account is ended by hand
        if (! $old && $kind !== self::BANK && ! $errors && $data['effective_from'] !== '') {
            $run = $this->records($e->id, $kind)->where('is_active', true)->where('effective_from', '<', $data['effective_from'])
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_from']))->lockForUpdate()->get();
            if (count($run) === 1) {
                $prev = $run[0];
                $close = (new \DateTimeImmutable($data['effective_from']))->modify('-1 day')->format('Y-m-d');
                if ($data['effective_to'] === '' && $prev->effective_to !== null) {
                    $data['effective_to'] = $prev->effective_to;
                    $end = $prev->effective_to;
                }
                $ends = $close;
                $close = ['id' => $prev->id, 'version' => $prev->version, 'was' => $prev->effective_to];
                if ($write) {
                    $this->db()->table($this->table($kind))->where('id', $prev->id)->update(['effective_to' => $ends, 'version' => $prev->version + 1,
                        'updated_at' => HrisTime::now(), 'updated_by' => ($this->actor ?? $this->user(request()))->id]);
                    $this->log(($this->actor ?? $this->user(request())), 'Edit', $kind, $e->employee_no, ['id' => $prev->id, 'effective_to' => $prev->effective_to], ['id' => $prev->id, 'effective_to' => $ends],
                        'Ended by the new record from '.$data['effective_from']);
                }
            }
        }
        // only the days that the change adds to the period (UAT 16-12-2026: an End Date of a membership was refused for a migrated
        // record that overlaps it already; a shorter period cannot overlap more)
        $overlap = null;
        foreach ($this->added($old, $data['effective_from'], $end) as [$a, $b]) {
            $overlap ??= $this->records($e->id, $kind)->where('is_active', true)->when($old, fn ($q) => $q->where('id', '<>', $old->id))->when($close, fn ($q) => $q->where('id', '<>', $close['id']))->where('effective_from', '<=', $b)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $a))->lockForUpdate()->value('effective_from');
        }
        if ($overlap !== null) {
            $errors['effective_from'] ??= "This period overlaps the record from $overlap. Fill the end date of that record first.";
        }
        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $errors));
        }
        $cols = array_map(fn ($x) => $x === '' ? null : $x, array_diff_key($data, [$secret => 1]));
        if (array_key_exists('is_member', $cols)) {
            $cols['is_member'] = $data['is_member'] === 'Yes';
        }

        return $cols + (array_key_exists($secret, $data) ? $this->details->sealed($secret, $this->purpose($kind), $data[$secret]) : []);
    }

    private function view(string $kind, object $r): array
    {
        $out = ['id' => $r->id, 'version' => $r->version, 'is_active' => (bool) $r->is_active, 'effective_from' => $r->effective_from, 'effective_to' => $r->effective_to,
            'source_transaction_id' => $r->source_transaction_id];
        $secret = $this->secret($kind);
        foreach (isset(self::READ_ONLY[$kind]) ? ['code'] : array_keys($this->fieldsOf($kind)) as $k) {
            $out[$k] = match (true) {
                // whole when the screen reads (decision of the user, 03-12-2026); masked in what a change writes in the audit
                $k === $secret => request()->isMethod('GET') ? $this->sensitive->open($this->purpose($kind), $r->{$secret.'_encrypted'}) : SensitiveData::mask($r->{$secret.'_last4'}, $r->{$secret.'_encrypted'} !== null),
                $k === 'is_member' => $r->is_member === null ? null : ($r->is_member ? 'Yes' : 'No'),
                default => $r->{$k},
            };
        }

        return $out;
    }

    private function fieldsOf(string $kind): array
    {
        return $kind === self::BANK ? config('hris_new_employee.bank') : config("hris_new_employee.assignments.$kind.fields");
    }

    private function table(string $kind): string
    {
        return $kind === self::BANK ? 'employee_bank_accounts' : 'employee_assignments';
    }

    private function secret(string $kind): string
    {
        return $kind === self::BANK ? 'account' : 'member_no';
    }

    private function purpose(string $kind): string
    {
        return $kind === self::BANK ? 'employee:bank_account' : 'employee:'.$kind;
    }

    private function records(int $employee, string $kind)
    {
        return $this->db()->table($this->table($kind))->where('employee_id', $employee)->when($kind !== self::BANK, fn ($q) => $q->where('type', $kind), fn ($q) => $q->whereNull('deleted_at'));
    }

    private function record(int $employee, string $kind, int $id): object
    {
        return $this->records($employee, $kind)->where('id', $id)->lockForUpdate()->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
    }

    private function employee(Request $request, int $id, bool $lock = false): object
    {
        $q = $this->scope->employees($this->user($request))->where('employees.id', $id);

        return ($lock ? $q->lockForUpdate() : $q)->first(['employees.*']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
    }

    private function log(object $me, string $action, string $kind, string $employeeNo, ?array $before, ?array $after, ?string $detail = null): void
    {
        $this->audit->add(['action' => $action, 'route' => config('hris_employee.menu'), 'record' => $employeeNo, 'before' => $before, 'after' => $after,
            'detail' => $kind.($detail === null ? '' : ': '.$detail)], $me);
    }
}
