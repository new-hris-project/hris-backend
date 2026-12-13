<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeDetails;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\NewEmployeeService;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * New Employee: Open → Approved → Posted, and Canceled. A candidate has no employee record until posting, so the data
 * scope follows the organization in the transaction.
 */
class NewEmployeeController extends HrisController
{
    private const LIST = ['id', 'number', 'subject_name', 'company_code', 'location_code', 'department_code', 'job_level_code', 'transaction_date', 'reason_code',
        'status', 'is_historical', 'version', 'created_at', 'approved_at', 'posted_at', 'canceled_at', 'cancel_reason'];

    /** action => [button, status before, status after, reason needed] */
    private const ACTIONS = [
        'approve' => ['Approve', 'Open', 'Approved', false],
        'unapprove' => ['Approve', 'Approved', 'Open', true],
        'cancel' => ['Edit', 'Open', 'Canceled', true],
        'post' => ['Post', 'Approved', 'Posted', false],
        'unpost' => ['Unpost', 'Posted', 'Approved', true],
    ];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private NewEmployeeService $service, private PolicyService $policies, private SalaryVault $vault)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $v = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            // one status or several, comma separated (the list "To process" = Open,Approved; server paging 07-12-2026)
            'status' => ['nullable', 'regex:/^(Open|Approved|Posted|Canceled)(,(Open|Approved|Posted|Canceled))*$/'],
            'counts' => ['nullable', 'in:1'],
            'with_data' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'between:1,100000'],
            'limit' => ['nullable', 'integer', 'between:1,250'],
            // the period filter of the list: the join date (the user, 13-12-2026: a November hire showed in a December period)
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $this->may($request);
        $limit = (int) ($v['limit'] ?? 50);
        // the number of records of each status, for the status filter (the user, 03-12-2026)
        $counts = isset($v['counts']) ? $this->query($request)->when($v['date_from'] ?? null, fn ($q, $x) => $q->where('transactions.transaction_date', '>=', $x))
            ->when($v['date_to'] ?? null, fn ($q, $x) => $q->where('transactions.transaction_date', '<=', $x))->groupBy('transactions.status')->pluck(DB::raw('count(*) as n'), 'transactions.status') : null;
        $q = $this->query($request)->when($v['status'] ?? null, fn ($q, $x) => $q->whereIn('transactions.status', explode(',', $x)));
        $period = fn ($q) => $q->when($v['date_from'] ?? null, fn ($q, $x) => $q->where('transactions.transaction_date', '>=', $x))
            ->when($v['date_to'] ?? null, fn ($q, $x) => $q->where('transactions.transaction_date', '<=', $x));
        $period($q);
        if (($v['search'] ?? '') !== '') {
            $like = '%'.addcslashes($v['search'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('transactions.subject_name', 'like', $like)->orWhere('transactions.number', 'like', $like));
        }
        $total = (clone $q)->count('transactions.id');
        if ($v['with_data'] ?? false) {
            $ids = $q->orderByDesc('transactions.id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)->pluck('transactions.id');

            return $this->ok(['total' => $total, 'rows' => $ids->map(fn ($id) => $this->view($this->row($request, $id)))->all()] + ($counts ? ['counts' => $counts] : []));
        }
        $rows = $q->orderByDesc('transactions.transaction_date')->orderByDesc('transactions.id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get([...array_map(fn ($c) => 'transactions.'.$c, self::LIST), 'employees.employee_no']);

        return $this->ok(['total' => $total, 'rows' => $rows] + ($counts ? ['counts' => $counts] : []));
    }

    public function show(Request $request, string $id)
    {
        $this->may($request);

        return $this->ok($this->view($this->row($request, (int) $id)));
    }

    public function store(Request $request)
    {
        $v = $request->validate(['request_id' => ['required', 'uuid'], 'data' => ['required', 'array', 'max:20']]);
        $this->may($request, 'Add');
        $me = $this->user($request);
        $requestId = strtolower($v['request_id']);

        return $this->ok(...$this->atomic(function () use ($request, $v, $me, $requestId) {
            $this->service->lock();
            $done = $this->db()->table('transactions')->where('request_id', $requestId)->lockForUpdate()->first(['id', 'type', 'created_by']);
            if ($done) {
                if ($done->type !== config('hris_new_employee.type') || (int) $done->created_by !== (int) $me->id) {
                    throw new HrisStop(409, 'REQUEST_USED', 'This request was already used. Reload the page and try again.');
                }

                return [$this->view($this->row($request, $done->id)), 200];
            }
            $data = $this->service->check($v['data'], [], $me, null);
            $id = $this->db()->table('transactions')->insertGetId($this->service->columns($data) + [
                'type' => config('hris_new_employee.type'), 'request_id' => $requestId, 'status' => 'Open', 'data' => $this->sealed(null, $data),
                'created_at' => HrisTime::now(), 'created_by' => $me->id,
            ]);
            $this->service->saveLines($id, null, $data);
            $view = $this->view($this->row($request, $id));
            $this->log($me, 'Add', $view, null, $view);
            // policy "No approval": what is saved is approved and posted at once, by the one who saved it
            if ($this->policies->postsOnSave('emp', 'post_ne')) {
                $view = $this->transition($request, $id, 'approve', ['version' => (int) $view['version']], $me, true);
            }

            return [$view, 201];
        }));
    }

    /** The upload check: which identity cards are already used by an employee. The answer does not say by whom. */
    public function checkCards(Request $request, EmployeeDetails $details)
    {
        $v = $request->validate(['cards' => ['present', 'array', 'max:20000'], 'cards.*.tipe' => ['nullable', 'string', 'max:100'], 'cards.*.no' => ['nullable', 'string', 'max:100'], 'cards.*.birth' => ['nullable', 'date_format:Y-m-d']]);
        $this->may($request, 'Add');

        return $this->ok($details->takenCards($v['cards']));
    }

    public function update(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'data' => ['required', 'array', 'max:20']]);
        $this->may($request, 'Edit');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $v, $me) {
            $this->service->lock();
            $row = $this->row($request, (int) $id, true);
            $this->needStatus($row, 'Open');
            $before = $this->view($row);
            $data = $this->service->check($v['data'], $this->opened($row), $me, $row->id);
            $this->saveVersion('transactions', $row->id, $v['version'], $this->service->columns($data) + ['data' => $this->sealed(null, $data)], $me);
            $this->service->saveLines($row->id, null, $data);
            $after = $this->view($this->row($request, $row->id));
            $this->log($me, 'Edit', $after, $before, $after);

            return $after;
        }));
    }

    public function action(Request $request, string $id, string $action)
    {
        [$button, $from, $to, $needsReason] = self::ACTIONS[$action];
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'reason' => [$needsReason ? 'required' : 'nullable', 'string', 'max:1000']]);
        $this->may($request, $button);
        $me = $this->user($request);

        return $this->ok($this->atomic(fn () => $this->transition($request, (int) $id, $action, $v, $me)));
    }

    /** One step of the status; $onSave: approved and posted right after it is saved (policy "No approval"). */
    private function transition(Request $request, int $id, string $action, array $v, object $me, bool $onSave = false): array
    {
        [, $from, $to] = self::ACTIONS[$action];
        {
            $this->service->lock();
            $row = $this->row($request, $id, true);
            $this->needStatus($row, $from);
            if ((int) $row->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }
            $alsoPost = $action === 'approve' && ! $this->policies->postsSeparately('emp', 'post_ne');
            $now = HrisTime::now();
            $save = match ($action) {
                'approve' => ['approved_at' => $now, 'approved_by' => $me->id],
                'unapprove' => ['approved_at' => null, 'approved_by' => null],
                // the employee ID is free again
                'cancel' => ['canceled_at' => $now, 'canceled_by' => $me->id, 'cancel_reason' => $v['reason'], 'number' => null],
                default => [],
            };
            if (in_array($action, ['approve', 'post'], true)) {
                $data = $this->service->recheck($this->opened($row), $me, $row->id);
                $employee = null;
                if ($alsoPost || $action === 'post') {
                    [$employee, $no] = $this->service->post($row->id, $data, $me);
                    // Unpost gives back an automatic employee ID
                    $save = ['number' => $no, 'employee_id' => $employee, 'posted_at' => $now, 'posted_by' => $me->id,
                        'undo_data' => json_encode(['automatic_no' => $data['profile']['employee_no'] === ''])] + $save;
                }
                $save += $this->service->columns($data) + ['data' => $this->sealed($employee, $data)];
                $this->service->saveLines($row->id, $employee, $data);
            } elseif ($action === 'unpost') {
                if ($row->employee_id === null || $row->undo_data === null) {
                    throw new HrisStop(409, 'BLOCKED', 'This employee was not posted on this server, so it cannot be unposted.');
                }
                // the same order as other changes of this employee
                $this->db()->table('employees')->where('id', $row->employee_id)->lockForUpdate()->first(['id']);
                $why = $this->service->blocked($row);
                if ($why !== null) {
                    throw new HrisStop(409, 'BLOCKED', $why);
                }
                $data = $this->opened($row);
                $this->service->unpost((int) $row->employee_id, $me);
                // an employee ID that was given by the server stays with this person
                $data['profile']['employee_no'] = $row->number;
                $save = ['employee_id' => null, 'posted_at' => null, 'posted_by' => null, 'undo_data' => null, 'data' => $this->sealed(null, $data)] + $this->service->columns($data);
                $this->service->saveLines($row->id, null, $data);
            }
            $this->saveVersion('transactions', $row->id, $v['version'], ['status' => $alsoPost ? 'Posted' : $to] + $save, $me);
            $after = $this->view($this->row($request, $row->id));
            $this->log($me, ucfirst($action), $after, ['status' => $from], ['status' => $to], $onSave ? 'Approved on save (policy: no approval)' : ($v['reason'] ?? null));
            if ($alsoPost) {
                $this->log($me, 'Post', $after, ['status' => 'Approved'], ['status' => 'Posted'], $onSave ? 'Posted on save (policy: no approval)' : 'Posted by the approval (policy)');
            }

            return $after;
        }
    }

    private function may(Request $request, ?string $button = null): void
    {
        $type = config('hris_new_employee.type');
        $this->allow($request, $type, $this->schema->menus($type)[$button === null ? 'open' : 'edit'], $button);
    }

    private function query(Request $request)
    {
        return $this->scope->transactions($this->user($request))->where('transactions.type', config('hris_new_employee.type'));
    }

    private function row(Request $request, int $id, bool $lock = false): object
    {
        $q = $this->query($request)->where('transactions.id', $id);
        if ($lock && (clone $q)->exists()) {
            $this->db()->table('transactions')->where('id', $id)->lockForUpdate()->first(['id']);
        }

        return $q->first(['transactions.*', 'employees.employee_no']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This transaction is not found.');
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

    private function sealed(?int $employee, array $data): string
    {
        return json_encode($this->vault->sealJson($data, SalaryVault::purpose('transactions.data', $employee ?? ''), config('hris.salary_fields')),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function opened(object $row): array
    {
        return $this->vault->openJson(json_decode($row->data, true, 64, JSON_THROW_ON_ERROR), SalaryVault::purpose('transactions.data', $row->employee_id ?? ''));
    }

    private function view(object $row): array
    {
        $out = ['employee_no' => $row->employee_no];
        foreach (self::LIST as $c) {
            $out[$c] = $row->{$c};
        }
        $out['is_historical'] = (bool) $row->is_historical;
        // who made it, for the list (the user, 03-12-2026)
        $out['created_by_name'] = isset($row->created_by) && $row->created_by ? $this->db()->table('users')->where('id', $row->created_by)->value('name') : null;
        // and who approved and posted it, for the approval steps
        $out['approved_by_name'] = isset($row->approved_by) && $row->approved_by ? $this->db()->table('users')->where('id', $row->approved_by)->value('name') : null;
        $out['posted_by_name'] = isset($row->posted_by) && $row->posted_by ? $this->db()->table('users')->where('id', $row->posted_by)->value('name') : null;
        $out['data'] = $row->is_historical ? null : $this->service->view($this->opened($row));
        // the items by criteria the payroll will pay, to see the whole salary before Post (the user, 03-12-2026)
        $out['criteria_items'] = $out['data'] ? $this->criteriaItems($out['data']) : null;

        return $out;
    }

    /** @var array<string, array{0: Engine, 1: PayrollData}> */
    private array $engines = [];

    /** The monthly amounts by code of the items by criteria, at the start date (or the join date). */
    private function criteriaItems(array $d): object
    {
        $p = $d['profile'] ?? [];
        $date = max((string) ($p['join_date'] ?? ''), (string) ($p['start_date'] ?? '')) ?: HrisTime::today();
        $year = substr($date, 0, 4);
        if (! isset($this->engines[$year])) {
            $data = app(PayrollData::class)->load([], $year);
            $this->engines[$year] = [new Engine($data), $data];
        }
        [$engine, $data] = $this->engines[$year];
        $template = (string) ($d['salary']['template'] ?? '');
        $items = array_values(array_filter(array_map('trim', explode(',', (string) ($data->master('/template_gaji', $template)['tpl_items'] ?? '')))));
        $own = json_decode((string) ($d['salary']['salary_items'] ?? ''), true);
        $out = [];
        $job = ['company' => $p['company_code'] ?? '', 'location' => $p['physical_location_code'] ?? '', 'payroll_location' => $p['payroll_location_code'] ?? '', 'department' => $p['department_code'] ?? '',
            'title' => $p['job_title_code'] ?? '', 'level' => $p['job_level_code'] ?? '', 'type' => $p['employee_type_code'] ?? ''];
        foreach ($engine->criteriaOfJob($job, $items, substr($date, 0, 7)) as $code => $amount) {
            if (! is_array($own) || ! isset($own[$code])) {
                $out[$code] = Q::text($amount);
            }
        }
        // the items paid from the salary decision that the job maps (e.g. Biaya Lokasi): Post puts them into the salary decision
        $out += $this->service->criteriaOfDecision($d);

        return (object) $out;
    }

    private function log(object $me, string $action, array $view, ?array $before, ?array $after, ?string $reason = null): void
    {
        $this->audit->add(['action' => $action, 'route' => config('hris_new_employee.type'), 'record' => '#'.$view['id'].($view['number'] ? ' '.$view['number'] : ''),
            'before' => $before, 'after' => $after, 'detail' => $reason], $me);
    }
}
