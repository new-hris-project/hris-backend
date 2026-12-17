<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeDetails;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\FieldRules;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryService;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Personal Data Center. An employee outside the data scope of the user is answered as "not found", so the answer does not
 * show that the employee exists. Employees are added, moved and resigned through transactions, not here.
 */
class EmployeeController extends HrisController
{
    private const LIST = ['id', 'employee_no', 'full_name', 'employment_status', 'company_code', 'department_code', 'job_title_code', 'job_level_code',
        'employee_type_code', 'physical_location_code', 'payroll_location_code', 'join_date', 'start_date', 'resign_date', 'version'];

    private const MORE = ['previous_employee_no', 'grade_code', 'cost_center_code', 'homebase_code', 'point_of_hire_code', 'start_date', 'contract_start', 'contract_end',
        'termination_code', 'gender', 'birth_date', 'birth_place', 'marital_status_code', 'religion_code', 'ethnicity_code', 'nationality_code', 'blood_type',
        'work_email', 'personal_email', 'phone_1', 'phone_2', 'home_phone', 'id_card_address', 'domicile_address', 'postal_code', 'tax_address'];

    private const NAMES = ['company_code' => '/perusahaan', 'department_code' => '/department', 'job_title_code' => '/posisi', 'job_level_code' => '/tingkat_jabatan',
        'employee_type_code' => '/tipe_karyawan', 'physical_location_code' => '/lokasi', 'payroll_location_code' => '/lokasi',
        'marital_status_code' => '/status_pernikahan', 'religion_code' => '/agama', 'ethnicity_code' => '/etnis', 'nationality_code' => '/negara'];

    private const FILTERS = ['company_code', 'department_code', 'job_title_code', 'job_level_code', 'employee_type_code', 'physical_location_code'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private FieldRules $rules, private SensitiveData $sensitive, private EmployeeDetails $lists)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /**
     * The details of the employees in the data scope (all, one, or a comma list = one page of a report), for the reports of Search Employee (POH, family,
     * education, identity cards, job experience). One query per section.
     */
    public function allDetails(Request $request)
    {
        $v = $request->validate(['sections' => ['nullable', 'string', 'max:200'], 'profiles' => ['nullable', 'string', 'max:200'], 'employee' => ['nullable', 'string', 'max:4000'], 'more' => ['nullable', 'boolean']]);
        $this->mayOpen($request);
        $known = config('hris_employee.sections');
        $want = array_values(array_intersect(array_map('trim', explode(',', $v['sections'] ?? '')), array_keys($known)));
        $people = $this->scope->employees($this->user($request))->when($v['employee'] ?? null, fn ($q, $x) => $q->whereIn('employees.employee_no', explode(',', $x)))
            ->get(array_merge(['employees.id', 'employees.employee_no', 'employees.is_foreign_worker'], array_map(fn ($k) => 'employees.'.$k, self::MORE)));
        $no = $people->pluck('employee_no', 'id');
        $out = ['poh' => (object) $people->pluck('point_of_hire_code', 'employee_no')->filter()->all(), 'details' => []];
        // every attribute of the employees, for the search criteria (gender, religion, birth date …)
        if (! empty($v['more'])) {
            $out['more'] = (object) $people->mapWithKeys(fn ($p) => [$p->employee_no => array_intersect_key((array) $p, array_flip(self::MORE)) + ['is_foreign_worker' => $p->is_foreign_worker ? 'Yes' : 'No']])->all();
        }
        foreach ($want as $section) {
            $rows = [];
            foreach ($this->db()->table('employee_details')->where('section', $section)->where('is_active', true)->whereIn('employee_id', $no->keys())->orderBy('employee_id')->orderBy('sequence')->get() as $d) {
                $rows[$no[$d->employee_id]][] = $this->detailView($d)['data'];
            }
            $out['details'][$section] = (object) $rows;
        }
        // the history that came with the migration of port 3100: job history, other status, salary history, leave
        $store = app(\App\Services\Hris\ModuleStore::class);
        // the salary history only for a user who may open Current Salary, as show() (pen test 13-12-2026)
        $profiles = ['jobh', 'ostat', 'leave'];
        if ($this->access->canOpen($this->user($request), $this->schema->menus(config('hris_employee.salary_menu'))['open'])) {
            $profiles[] = 'salary';
        }
        foreach (array_intersect(array_map('trim', explode(',', $v['profiles'] ?? '')), $profiles) as $p) {
            $rows = [];
            foreach ($store->query('profile:'.$p)->whereIn('employee_id', $no->keys())->orderBy('employee_id')->orderBy('id')->get() as $r) {
                $rows[$no[$r->employee_id]][] = $store->fields($r);
            }
            $out['profiles'][$p] = (object) $rows;
        }

        return $this->ok($out);
    }

    public function index(Request $request)
    {
        $v = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            // one value or several, comma separated (the filters of Personal Data Center; server paging 07-12-2026)
            'status' => ['nullable', 'string', 'max:200'],
            'sort' => ['nullable', 'string', 'max:300'],
            'page' => ['nullable', 'integer', 'between:1,100000'],
            'limit' => ['nullable', 'integer', 'between:1,250'],
        ] + array_fill_keys(self::FILTERS, ['nullable', 'string', 'max:4000']));
        $this->mayOpen($request);
        $limit = (int) ($v['limit'] ?? 50);
        $q = $this->scope->employees($this->user($request))->when($v['status'] ?? null, fn ($q, $x) => $q->whereIn('employment_status', explode(',', $x)));
        foreach (self::FILTERS as $f) {
            $q->when($v[$f] ?? null, fn ($q, $x) => $q->whereIn($f, explode(',', $x)));
        }
        if (($v['search'] ?? '') !== '') {
            // every word, in any order, in the ID or the name; dots and commas count as spaces (the user, 15-12-2026: not too strict)
            foreach (array_slice(preg_split('/[\s.,;]+/u', trim((string) $v['search']), -1, PREG_SPLIT_NO_EMPTY), 0, 6) as $word) {
                $like = '%'.addcslashes($word, '%_\\').'%';
                $q->where(fn ($w) => $w->where('employee_no', 'like', $like)->orWhere('full_name', 'like', $like));
            }
        }
        $total = (clone $q)->count();
        self::sorted($q, $v['sort'] ?? null, array_combine(['employee_no', 'full_name', 'join_date', 'resign_date', 'employee_type_code', 'job_level_code', 'job_title_code',
            'department_code', 'physical_location_code', 'company_code', 'employment_status'], ['employee_no', 'full_name', 'join_date', 'resign_date', 'employee_type_code', 'job_level_code', 'job_title_code',
            'department_code', 'physical_location_code', 'company_code', 'employment_status']));
        // with no sort chosen, active employees come first (the user, 15-12-2026: a search showed many leavers first)
        if (($v['sort'] ?? '') === '') {
            $q->orderByRaw("case when employment_status = 'Active' then 0 else 1 end");
        }
        $rows = $q->orderBy('full_name')->orderBy('id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get(self::LIST)->map(fn ($r) => (array) $r)->all();

        return $this->ok(['total' => $total, 'rows' => $rows, 'names' => $this->names($rows)]);
    }

    /** The employees a user can choose in a transaction: only job data, within the data scope. */
    public function options(Request $request)
    {
        $u = $this->user($request);
        $menus = array_map(fn ($t) => $this->schema->transaction($t)['menus']['open'], array_keys(config('hris_transactions')));
        foreach ([...$menus, $this->schema->menus(config('hris_employee.menu'))['open']] as $m) {
            if ($this->access->canOpen($u, $m)) {
                return $this->ok($this->scope->employees($u)->orderBy('full_name')->orderBy('id')
                    ->get(array_map(fn ($c) => 'employees.'.$c, [...array_diff(self::LIST, ['version']), 'contract_start', 'contract_end', 'grade_code', 'is_foreign_worker', 'termination_code'])));
            }
        }

        return $this->ok([]);
    }

    /** The salary in force on a date, within the data scope, for the salary menus. */
    public function salaries(Request $request)
    {
        // employee_no: only that employee (the Individual Salary Changes form needs one, not the whole company; the user, 13-12-2026)
        // Current Employee Salary (the user, 15-12-2026): searched on the server by status and ID or name, one page at a time
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'employee_no' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'in:Active,Inactive,All'], 'search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'between:1,100000'],
            'limit' => ['nullable', 'integer', 'between:1,250']]);
        $menu = config('hris_employee.salary_menu');
        $open = $this->schema->menus($menu)['open'];
        if (! $this->access->canOpen($this->user($request), [...$open, '/severance'])) {
            $this->allow($request, SalaryService::TYPE, $this->schema->transaction(SalaryService::TYPE)['menus']['open']);
        }
        $q = $this->scope->employees($this->user($request))->when($v['employee_no'] ?? null, fn ($q, $x) => $q->where('employees.employee_no', $x));
        $paged = isset($v['page']);
        if ($paged) {
            $st = $v['status'] ?? 'Active';
            $q->when($st === 'Active', fn ($q) => $q->where('employees.employment_status', 'Active'))
                ->when($st === 'Inactive', fn ($q) => $q->where('employees.employment_status', '<>', 'Active'));
            foreach (array_slice(preg_split('/[\s.,;]+/u', trim((string) ($v['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY), 0, 6) as $word) {
                $like = '%'.addcslashes($word, '%_\\').'%';
                $q->where(fn ($w) => $w->where('employees.employee_no', 'like', $like)->orWhere('employees.full_name', 'like', $like));
            }
            $total = (clone $q)->count();
            $limit = (int) ($v['limit'] ?? 25);
            $q->offset(((int) $v['page'] - 1) * $limit)->limit($limit);
        }
        $people = $q->orderBy('employees.employee_no')->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.department_code', 'employees.job_level_code', 'employees.employment_status']);
        $no = $people->pluck('employee_no', 'id');
        $all = app(SalaryService::class)->all($no->keys()->all(), $v['date']);

        $template = $this->db()->table('employee_assignments')->where('type', 'SALARY_TEMPLATE')->where('is_active', true)->whereIn('employee_id', $no->keys())
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $v['date']))->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $v['date']))
            ->orderBy('effective_from')->orderBy('id')->pluck('code', 'employee_id');

        $rows = $no->map(fn ($n, $id) => ['employee_no' => $n, 'basic' => $all[$id]['basic'], 'items' => (object) $all[$id]['items'], 'template' => $template[$id] ?? null])->values();
        if (! $paged) {
            return $this->ok($rows);
        }
        $who = $people->keyBy('employee_no');

        return $this->ok(['total' => $total, 'rows' => $rows->map(fn ($r) => $r + ['full_name' => $who[$r['employee_no']]->full_name, 'department_code' => $who[$r['employee_no']]->department_code,
            'job_level_code' => $who[$r['employee_no']]->job_level_code, 'employment_status' => $who[$r['employee_no']]->employment_status])->all()]);
    }

    /** The salary package of one employee in a month, as the Salary History shows it (port 3100 calculated it in the browser). */
    public function package(Request $request, string $id)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m'], 'after' => ['nullable', 'array'], 'after.*' => ['nullable', 'string', 'max:30'], 'cnb' => ['nullable', 'in:1']]);
        $menu = config('hris_employee.salary_menu');
        $this->allow($request, $menu, $this->schema->menus($menu)['open']);
        $row = $this->employee($request, (int) $id);
        $data = app(PayrollData::class)->load([$row->id], substr($v['period'], 0, 4));
        $p = (new Engine($data))->package($row->id, $v['period'], array_intersect_key($v['after'] ?? [], array_flip(['company', 'location', 'payroll_location', 'department', 'title', 'level', 'type'])));
        $end = date('Y-m-t', strtotime($v['period'].'-01'));
        $template = $this->db()->table('employee_assignments')->where('type', 'SALARY_TEMPLATE')->where('is_active', true)->where('employee_id', $row->id)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $end))->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $end))
            ->orderByDesc('effective_from')->orderByDesc('id')->value('code');
        $items = [];
        foreach ($p['items'] as [$code, $amount]) {
            // the cash benefits: income items only
            if (Q::cmp($amount, 0) > 0 && ! $data->isDeduction((string) $code)) {
                $items[(string) $code] = Q::text(Q::add($items[(string) $code] ?? 0, $amount));
            }
        }

        // the effective date of the salary decision in force: the last posted Salary Change or New Employee up to the month,
        // else the start of the employee (the user, 03-12-2026: the period of the payroll confused)
        $effective = $this->db()->table('transactions')->where('employee_id', $row->id)->where('status', 'Posted')->whereIn('type', ['/trn_personal_salary', '/new_employee'])
            ->where('effective_date', '<=', $end)->max('effective_date');
        // or the last Mass Salary Changes SK of the employee (the user, 11-12-2026)
        $mass = $this->db()->table('transactions as t')->join('transaction_employees as m', 'm.transaction_id', '=', 't.id')->where('m.employee_id', $row->id)
            ->where('t.type', \App\Services\Hris\SalaryService::MASS)->where('t.status', 'Posted')->where('t.effective_date', '<=', $end)->max('t.effective_date');
        $effective = max((string) $effective, (string) $mass) ?: ($row->start_date ?: $row->join_date);

        // cnb=1 (Current Salary, Display Personal Data Center): the C&B Diary of the month replaces the items (the user, 16-12-2026)
        $marks = [];
        if (isset($v['cnb'])) {
            [$items, $marks] = \App\Services\Hris\Payroll\CnbDiary::package((int) $row->id, $v['period'], $items);
        }

        return $this->ok(['period' => $v['period'], 'effective' => $effective, 'template' => $template, 'basic' => Q::text($p['basic']), 'items' => (object) $items, 'cnb' => (object) $marks]);
    }

    public function show(Request $request, string $id)
    {
        $this->mayOpen($request);
        $row = $this->employee($request, (int) $id);
        $details = $this->db()->table('employee_details')->where('employee_id', $row->id)->where('is_active', true)
            ->whereIn('section', array_keys(config('hris_employee.sections')))->orderBy('section')->orderBy('sequence')->get();
        $view = $this->view($row);
        $names = $this->names([$view]);
        if ($this->access->canOpen($this->user($request), $this->schema->menus(config('hris_employee.salary_menu'))['open'])) {
            $salary = app(SalaryService::class)->at($row->id, HrisTime::today());
            $view['base_salary'] = $salary['basic'];
            $view['salary_items'] = (object) $salary['items'];
        }

        return $this->ok(['employee' => $view, 'names' => $names,
            'details' => (object) $details->map(fn ($d) => $this->detailView($d))->groupBy('section')->all()]);
    }

    /**
     * Saves the employee fields as a Personal Data Change (the user, 11-12-2026): the employee changes only when the request
     * is approved and posted. The same as changes() with only the fields.
     */
    public function update(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'data' => ['required', 'array', 'max:100']]);

        return $this->changes($request, $id, ['version' => $v['version'], 'data' => $v['data'], 'details' => []]);
    }

    /**
     * One save of Personal Data Center as one Personal Data Change: the changed employee fields and the rows of the lists that
     * are added, changed or removed. Everything is checked now and again at Approve and Post; nothing of the employee changes
     * until the request is posted. Only one request per employee waits at a time.
     */
    public function saveChanges(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'data' => ['present', 'array', 'max:100'], 'details' => ['present', 'array', 'max:100'],
            'details.*.op' => ['required', 'in:add,edit,remove'], 'details.*.section' => ['required_if:details.*.op,add', 'nullable', 'string', 'max:50'],
            'details.*.detail' => ['required_unless:details.*.op,add', 'nullable', 'integer'], 'details.*.version' => ['required_unless:details.*.op,add', 'nullable', 'integer'],
            'details.*.data' => ['present', 'array', 'max:100']]);

        return $this->changes($request, $id, $v);
    }

    private function changes(Request $request, string $id, array $v)
    {
        $this->mayEdit($request);
        $me = $this->user($request);
        $pdc = app(\App\Services\Hris\PdcChange::class);

        return $this->ok($this->atomic(function () use ($request, $id, $v, $me, $pdc) {
            $row = $this->employee($request, (int) $id, true);
            if ((int) $row->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }
            $items = [];
            $errors = [];
            if ($v['data']) {
                try {
                    $items = $pdc->employeeItems($row, $v['data']);
                } catch (ValidationException $e) {
                    $errors += $e->errors();
                }
            }
            foreach ($v['details'] as $i => $x) {
                $d = $x['op'] === 'add' ? null : $this->detail($row->id, (int) $x['detail']);
                if ($d && ((int) $d->version !== (int) $x['version'] || ! $d->is_active)) {
                    throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
                }
                $section = $d ? $d->section : $x['section'];
                $this->section($section);
                try {
                    $items[] = $pdc->detailItem($row, $x['op'], $section, $d, $x['data']);
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $k => $m) {
                        $errors["details.$i.$k"] = $m;
                    }
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $r = $pdc->request($row, $items, $me, 'Changed in Personal Data Center.', HrisTime::today());
            $this->audit->add(['action' => 'Add', 'route' => \App\Services\Hris\PdcChange::MENU, 'record' => $r->number.' '.$row->employee_no,
                'detail' => 'Personal Data Center: '.implode(', ', array_map(fn ($c) => $c['field'] === '__employee' ? $c['column'] : $c['section'].' '.$c['op'], $items))], $me);

            return ['pending' => true, 'id' => $r->id, 'number' => $r->number, 'message' => "Saved as Personal Data Change {$r->number}, waiting for approval."];
        }), 201);
    }

    /**
     * The check of a new card number before the card is saved (the user, 11-12-2026), so the form shows the reason under Card
     * Number: the format of the type, a blacklisted candidate, or another employee who has it. It does not say who.
     */
    public function checkCard(Request $request, string $id)
    {
        $v = $request->validate(['tipe' => ['required', 'string', 'max:100'], 'no' => ['required', 'string', 'max:50']]);
        $this->mayEdit($request);
        $row = $this->employee($request, (int) $id, false);
        $no = trim($v['no']);
        $hash = $this->lists->sealed('number', 'employee:id_card', $no)['number_hash'];
        $problem = $this->lists->cardProblem($v['tipe'], $no)
            ?? (in_array($hash, $this->lists->blacklist(), true) ? 'This number belongs to a blacklisted candidate.' : $this->lists->otherOwner($row->id, $v['tipe'], $hash));

        return $this->ok(['problem' => $problem]);
    }

    /** A new row of a list, as a Personal Data Change (the user, 11-12-2026). */
    public function addDetail(Request $request, string $id)
    {
        $v = $request->validate(['section' => ['required', 'string', 'max:50'], 'data' => ['required', 'array', 'max:100']]);
        $row = $this->employee($request, (int) $id);

        return $this->changes($request, $id, ['version' => $row->version, 'data' => [], 'details' => [['op' => 'add', 'section' => $v['section'], 'data' => $v['data']]]]);
    }

    /** A changed row of a list, or with is_active = false a removed row, as a Personal Data Change (the user, 11-12-2026). */
    public function updateDetail(Request $request, string $id, string $detail)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'is_active' => ['required', 'boolean'], 'data' => ['present', 'array', 'max:100']]);
        $row = $this->employee($request, (int) $id);

        return $this->changes($request, $id, ['version' => $row->version, 'data' => [],
            'details' => [['op' => $v['is_active'] ? 'edit' : 'remove', 'detail' => (int) $detail, 'version' => $v['version'], 'data' => $v['data']]]]);
    }

    /** Shows the tax number, or the number of a card. It is written in the audit. */
    public function reveal(Request $request, string $id, ?string $detail = null)
    {
        $this->mayEdit($request);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $detail, $me) {
            $row = $this->employee($request, (int) $id, true);
            if ($detail === null) {
                $value = $this->sensitive->open('employee:tax_number', $row->tax_number_encrypted);
                $what = 'tax_number';
            } else {
                $d = $this->detail($row->id, (int) $detail);
                $value = $this->sensitive->open('employee:'.$d->section, $d->number_encrypted);
                $what = $d->section.' #'.$d->sequence;
            }
            $this->log($me, 'Show Number', $row->employee_no, null, null, $what);

            return ['value' => $value];
        }));
    }

    private function mayOpen(Request $request): void
    {
        $menu = config('hris_employee.menu');
        $this->allow($request, $menu, $this->schema->menus($menu)['open']);
    }

    private function mayEdit(Request $request): void
    {
        $menu = config('hris_employee.menu');
        $this->allow($request, $menu, $this->schema->menus($menu)['edit'], 'Edit');
    }

    private function employee(Request $request, int $id, bool $lock = false): object
    {
        $q = $this->scope->employees($this->user($request))->where('employees.id', $id);

        return ($lock ? $q->lockForUpdate() : $q)->first(['employees.*']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
    }

    private function detail(int $employee, int $id): object
    {
        return $this->db()->table('employee_details')->where('employee_id', $employee)->where('id', $id)->lockForUpdate()->first()
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
    }

    private function section(string $name): array
    {
        return config('hris_employee.sections')[$name] ?? throw new HrisStop(422, 'SECTION', 'This part of the employee data is not known.');
    }

    private function view(object $row): array
    {
        $r = array_intersect_key((array) $row, array_flip(array_merge(self::LIST, self::MORE)));
        $r['is_foreign_worker'] = $row->is_foreign_worker ? 'Yes' : 'No';
        $r['ktp_as_npwp'] = ($row->ktp_as_npwp ?? false) ? 'Yes' : 'No';
        // numbers are encrypted in the database only; the screen shows them whole (decision of the user, 03-12-2026)
        // only when the screen reads; what a change writes in the audit stays masked
        $r['tax_number'] = request()->isMethod('GET') ? $this->sensitive->open('employee:tax_number', $row->tax_number_encrypted) : SensitiveData::mask($row->tax_number_last4, $row->tax_number_encrypted !== null);

        return $r;
    }

    private function detailView(object $d): array
    {
        $s = config('hris_employee.sections')[$d->section] ?? ['fields' => []];
        $data = array_intersect_key(json_decode($d->data ?? '{}', true), $s['fields']);
        if (isset($s['number'])) {
            $data[$s['number']] = request()->isMethod('GET') ? $this->sensitive->open('employee:'.$d->section, $d->number_encrypted) : SensitiveData::mask($d->number_last4, $d->number_encrypted !== null);
        }

        return ['id' => $d->id, 'section' => $d->section, 'sequence' => $d->sequence, 'is_active' => (bool) $d->is_active, 'version' => $d->version, 'data' => $data];
    }

    /** The names of the codes on the screen, one query per master. */
    private function names(array $rows): object
    {
        $codes = [];
        foreach (self::NAMES as $column => $collection) {
            foreach ($rows as $r) {
                if (($r[$column] ?? '') !== '') {
                    $codes[$collection][] = (string) $r[$column];
                }
            }
        }
        $out = [];
        foreach ($codes as $collection => $list) {
            $out[$collection] = (object) $this->db()->table('master_records')->where('collection', $collection)
                ->whereIn('record_key', array_values(array_unique($list)))->pluck('name', 'record_key')->all();
        }

        return (object) $out;
    }

    private function log(object $me, string $action, string $employeeNo, ?array $before, ?array $after, ?string $detail = null): void
    {
        $this->audit->add(['action' => $action, 'route' => config('hris_employee.menu'), 'record' => $employeeNo, 'before' => $before, 'after' => $after, 'detail' => $detail], $me);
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
}
