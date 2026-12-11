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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Personal Data Change: a request to change sensitive personal data (as on port 3100). Open → Approved → Posted; the
 * employee changes only when it is posted, and Unpost puts the old values back. The changes are stored encrypted.
 */
class PersonalDataChangeController extends HrisController
{
    private const MENU = '/personal_data_change';

    /** field of port 3100 => column of the employee */
    private const FIELDS = ['nama' => 'full_name', 'jenis_kelamin' => 'gender', 'tempat_lahir' => 'birth_place', 'tanggal_lahir' => 'birth_date', 'kode_agama' => 'religion_code',
        'kode_status_pernikahan' => 'marital_status_code', 'kode_etnis' => 'ethnicity_code', 'kewarganegaraan' => 'nationality_code', 'tanggal_awal' => 'start_date'];

    /** columns that are not on the employee form; the start date is the first day with this company, e.g. after a transfer (03-12-2026) */
    private const MORE = ['start_date' => ['type' => 'date', 'required' => true]];

    /** action => [button, status before, status after] */
    private const ACTIONS = ['approve' => ['Approve', 'Open', 'Approved'], 'unapprove' => ['Approve', 'Approved', 'Open'], 'cancel' => ['Edit', ['Open', 'Approved'], 'Canceled'],
        'post' => ['Post', 'Approved', 'Posted'], 'unpost' => ['Unpost', 'Posted', 'Approved']];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private FieldRules $rules, private SensitiveData $sensitive, private EmployeeDetails $details)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $v = $request->validate(['status' => ['nullable', 'in:Open,Approved,Posted,Canceled'], 'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'between:1,100000'], 'limit' => ['nullable', 'integer', 'between:1,250']]);
        $this->may($request);
        $base = $this->db()->table('personal_data_changes as c')->join('employees as e', 'e.id', '=', 'c.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'));
        // one page with the total and the number of each status (server paging, the user, 07-12-2026); without a page the list as before
        if (isset($v['page'])) {
            if (($v['search'] ?? '') !== '') {
                $like = '%'.addcslashes($v['search'], '%_'.'\\').'%';
                $base->where(fn ($w) => $w->where('c.number', 'like', $like)->orWhere('e.employee_no', 'like', $like)->orWhere('e.full_name', 'like', $like));
            }
            $counts = (clone $base)->groupBy('c.status')->pluck(DB::raw('count(*) as n'), 'c.status');
            $q = $base->when($v['status'] ?? null, fn ($q, $x) => $q->where('c.status', $x));
            $limit = (int) ($v['limit'] ?? 50);
            $rows = $q->orderByDesc('c.id')->offset(((int) $v['page'] - 1) * $limit)->limit($limit)->get(['c.*', 'e.employee_no', 'e.full_name']);

            return $this->ok(['total' => isset($v['status']) ? (int) ($counts[$v['status']] ?? 0) : (int) $counts->sum(), 'counts' => $counts, 'rows' => $rows->map(fn ($r) => $this->view($r))->all()]);
        }
        $rows = $base->when($v['status'] ?? null, fn ($q, $x) => $q->where('c.status', $x))
            ->orderByDesc('c.id')->limit(2000)->get(['c.*', 'e.employee_no', 'e.full_name']);

        return $this->ok($rows->map(fn ($r) => $this->view($r))->all());
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'employee_no' => ['required', 'string', 'max:30'],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:1000'],
            'document' => ['nullable', 'string', 'max:255', 'regex:/\.(pdf|jpe?g|png)( · [^#]*(· #[0-9]+)?)?$/iu'], // a file name, or "name · size · #attachment" of the screens
            'changes' => ['required', 'array', 'min:1', 'max:20'],
            'changes.*.field' => ['required', 'string', 'max:50'],
            'changes.*.to' => ['present', 'nullable', 'string', 'max:255'],
            'changes.*.type' => ['nullable', 'string', 'max:50'],
        ]);
        $this->may($request, 'Add');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $me) {
            $e = $this->scope->employees($me)->where('employees.employee_no', $v['employee_no'])->lockForUpdate()->first(['employees.*']) ?? throw new HrisStop(422, 'EMPLOYEE', 'This employee is not found.');
            if ($this->db()->table('personal_data_changes')->where('employee_id', $e->id)->whereIn('status', ['Open', 'Approved'])->exists()) {
                throw new HrisStop(409, 'PENDING', 'A change request is already pending for this employee.');
            }
            $changes = [];
            foreach ($v['changes'] as $i => $c) {
                $changes[] = $this->change($e, $c, "changes.$i");
            }
            $changes = array_values(array_filter($changes, fn ($c) => (string) $c['from'] !== (string) $c['to']));
            if (! $changes) {
                throw ValidationException::withMessages(['changes' => ['Change at least one field.']]);
            }
            $now = HrisTime::now();
            $id = $this->db()->table('personal_data_changes')->insertGetId(['number' => 'new-'.bin2hex(random_bytes(8)), 'employee_id' => $e->id, 'request_date' => HrisTime::today(),
                'effective_date' => $v['effective_date'], 'reason' => $v['reason'], 'document' => $v['document'] ?? null, 'changes_encrypted' => $this->seal($e->id, $changes), 'created_at' => $now, 'created_by' => $me->id]);
            $this->db()->table('personal_data_changes')->where('id', $id)->update(['number' => sprintf('PDR/%s/%04d', substr(HrisTime::today(), 0, 4), $id)]);
            $view = $this->view($this->row($id));
            $this->audit->add(['action' => 'Add', 'route' => self::MENU, 'record' => $view['number'].' '.$e->employee_no, 'detail' => implode(', ', array_column($changes, 'field'))], $me);

            return $view;
        }), 201);
    }

    public function action(Request $request, string $id, string $action)
    {
        [$button, $from, $to] = self::ACTIONS[$action] ?? throw new HrisStop(404, 'NOT_FOUND', 'This action is not found.');
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->may($request, $button);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($id, $action, $from, $to, $v, $me) {
            $row = $this->db()->table('personal_data_changes')->where('id', (int) $id)->lockForUpdate()->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This request is not found.');
            $e = $this->scope->employees($me)->where('employees.id', $row->employee_id)->lockForUpdate()->first(['employees.*']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This request is not found.');
            if (! in_array($row->status, (array) $from, true)) {
                throw new HrisStop(409, 'STATUS', "This request is {$row->status}.");
            }
            $now = HrisTime::now();
            $save = ['status' => $to] + match ($action) {
                'approve' => ['approved_at' => $now, 'approved_by' => $me->id],
                'unapprove' => ['approved_at' => null, 'approved_by' => null],
                'cancel' => ['canceled_at' => $now, 'canceled_by' => $me->id],
                'post' => ['posted_at' => $now, 'posted_by' => $me->id],
                'unpost' => ['posted_at' => null, 'posted_by' => null],
            };
            // the rules again before Approve and Post (the user, 11-12-2026): masters, rules and other employees can have changed
            if ($action === 'approve' || $action === 'post') {
                app(PdcChange::class)->recheck($e, $this->open($row));
            }
            if ($action === 'post' || $action === 'unpost') {
                $items = $this->open($row);
                $this->apply($e, $items, $action === 'post', $me);
                // the edits of Personal Data Center (employee fields and rows of the lists); Unpost needs what posting did
                $e = $this->db()->table('employees')->where('id', $e->id)->first();
                $save['changes_encrypted'] = app(PdcChange::class)->seal($e->id, app(PdcChange::class)->apply($e, $items, $action === 'post', $me));
            }
            $this->saveVersion('personal_data_changes', $row->id, $v['version'], $save, $me);
            $view = $this->view($this->row($row->id));
            $this->audit->add(['action' => ucfirst($action), 'route' => self::MENU, 'record' => $row->number.' '.$e->employee_no, 'before' => ['status' => $row->status], 'after' => ['status' => $to]], $me);

            return $view;
        }));
    }

    /** One change with the value of today. A code or a name of a master is accepted. */
    private function change(object $e, array $c, string $at): array
    {
        if ($c['field'] === '__idcard') {
            $type = (string) ($c['type'] ?? '');
            $card = $this->card($e->id, $type);
            if ($card === null || trim((string) $c['to']) === '') {
                throw ValidationException::withMessages(["$at.to" => [$card === null ? 'This employee has no card of this type.' : 'Fill the new number.']]);
            }

            // the number fits its type and is not another employee's (UAT New Employee, the user, 11-12-2026)
            $to = preg_replace('/\s+/', '', (string) $c['to']);
            if (($why = $this->details->cardProblem($type, $to) ?? $this->details->otherOwner($e->id, $type, $this->details->sealed('number', 'employee:id_card', $to)['number_hash'])) !== null) {
                throw ValidationException::withMessages(["$at.to" => [$why]]);
            }

            return ['field' => '__idcard', 'type' => $type, 'from' => (string) $this->sensitive->open('employee:id_card', $card->number_encrypted), 'to' => preg_replace('/\s+/', '', (string) $c['to'])];
        }
        $column = self::FIELDS[$c['field']] ?? throw ValidationException::withMessages(["$at.field" => ['This field cannot be changed here.']]);
        $f = config('hris_employee.fields')[$column] ?? self::MORE[$column];
        $to = trim((string) $c['to']);
        if (($f['type'] ?? '') === 'ref' && $to !== '') {
            $m = $this->db()->table('master_records')->where('collection', $f['ref'])->where('status', 'Active')->where(fn ($q) => $q->where('record_key', $to)->orWhere('name', $to))->get(['record_key']);
            $to = $m->count() === 1 ? $m[0]->record_key : throw ValidationException::withMessages(["$at.to" => ['This is not found in the master, or the name is used twice. Use the code.']]);
        }
        try {
            $to = (string) ($this->rules->check([$column => $f], [$column => $to], [])[$column] ?? '');
        } catch (ValidationException $x) {
            throw ValidationException::withMessages(["$at.to" => [array_values($x->errors())[0][0]]]);
        }
        if ($column === 'start_date' && $e->join_date && $to < $e->join_date) {
            throw ValidationException::withMessages(["$at.to" => ['The start date cannot be before the join date.']]);
        }
        if ($column === 'start_date' && $e->resign_date && $to > $e->resign_date) {
            throw ValidationException::withMessages(["$at.to" => ['The start date cannot be after the resign date.']]);
        }
        if ($column === 'full_name') {
            $to = mb_strtoupper(preg_replace('/\s+/u', ' ', $to));
        }

        return ['field' => $c['field'], 'from' => (string) $e->{$column}, 'to' => $to];
    }

    /** Posts or takes back the changes. Data that was changed in another way since the request is not overwritten. */
    private function apply(object $e, array $changes, bool $post, object $me): void
    {
        $set = [];
        foreach ($changes as $c) {
            if (in_array($c['field'], ['__employee', '__detail', '__row'], true)) {
                continue; // PdcChange
            }
            [$was, $now] = $post ? [$c['from'], $c['to']] : [$c['to'], $c['from']];
            if ($c['field'] === '__idcard') {
                $card = $this->card($e->id, $c['type']);
                if ($card === null || (string) $this->sensitive->open('employee:id_card', $card->number_encrypted) !== (string) $was) {
                    throw new HrisStop(409, 'CHANGED', "The {$c['type']} number was changed in another way. Make a new request.");
                }
                $sealed = $this->details->sealed('number', 'employee:id_card', $now);
                // a family card is shared by a family; every other card number belongs to one employee
                // at posting, again: the same rule as New Employee (the user, 11-12-2026)
                if (($why = $this->details->otherOwner($e->id, $c['type'], $sealed['number_hash'])) !== null) {
                    throw new HrisStop(409, 'DUPLICATE', $why);
                }
                $this->db()->table('employee_details')->where('id', $card->id)->update($sealed + ['updated_at' => HrisTime::now(), 'updated_by' => $me->id]);

                continue;
            }
            $column = self::FIELDS[$c['field']];
            if ((string) $e->{$column} !== (string) $was) {
                throw new HrisStop(409, 'CHANGED', 'The employee data was changed in another way. Make a new request.');
            }
            $set[$column] = $now === '' ? null : $now;
        }
        if (array_key_exists('nationality_code', $set)) {
            // Foreign Worker follows the nationality (the user, 10-12-2026)
            $set['is_foreign_worker'] = \App\Services\Hris\Nationality::isForeign($set['nationality_code'], (bool) $e->is_foreign_worker);
        }
        // a payroll field (birth date, religion, nationality) waits while a month is processed and not posted (findings 11-12-2026)
        if (array_intersect(array_keys($set), \App\Services\Hris\PayrollMonthLock::EMPLOYEE_FIELDS)) {
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseEmployeeUndated((int) $e->id, ($post ? 'post' : 'unpost').' this request');
        }
        if ($set) {
            $this->db()->table('employees')->where('id', $e->id)->update($set + ['version' => $this->db()->raw('version + 1'), 'updated_at' => HrisTime::now(), 'updated_by' => $me->id]);
        }
    }

    private function card(int $employee, string $type): ?object
    {
        foreach ($this->db()->table('employee_details')->where('employee_id', $employee)->where('section', 'id_card')->where('is_active', true)->orderBy('sequence')->get() as $d) {
            if ((json_decode((string) $d->data, true)['tipe'] ?? $d->type_code) === $type) {
                return $d;
            }
        }

        return null;
    }

    private function view(object $r): array
    {
        // numbers are shown whole; they are encrypted in the database (decision of the user, 03-12-2026)
        $changes = request()->isMethod('GET') ? $this->open($r) : array_map(fn ($c) => $c['field'] === '__idcard' ? ['from' => SensitiveData::mask(substr($c['from'], -4), true), 'to' => SensitiveData::mask(substr($c['to'], -4), true)] + $c : $c, $this->open($r));
        // the edits of Personal Data Center are shown with a label; their numbers masked
        $changes = array_map(fn ($c) => in_array($c['field'], ['__employee', '__detail', '__row'], true) ? app(PdcChange::class)->shown($c) : $c, $changes);

        return ['id' => $r->id, 'number' => $r->number, 'employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'status' => $r->status, 'version' => $r->version,
            'request_date' => $r->request_date, 'effective_date' => $r->effective_date, 'reason' => $r->reason, 'document' => $r->document, 'changes' => $changes,
            'created_at' => $r->created_at, 'approved_at' => $r->approved_at, 'posted_at' => $r->posted_at];
    }

    private function row(int $id): object
    {
        return $this->db()->table('personal_data_changes as c')->join('employees as e', 'e.id', '=', 'c.employee_id')->where('c.id', $id)->first(['c.*', 'e.employee_no', 'e.full_name']);
    }

    private function seal(int $employee, array $changes): string
    {
        return $this->sensitive->seal('personal_data_change:'.$employee, json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))['encrypted'];
    }

    private function open(object $r): array
    {
        return json_decode((string) $this->sensitive->open('personal_data_change:'.$r->employee_id, $r->changes_encrypted), true) ?: [];
    }

    private function may(Request $request, ?string $button = null): void
    {
        $m = $this->schema->menus(self::MENU);
        $this->allow($request, self::MENU, $m[$button === null ? 'open' : 'edit'], $button);
    }
}
