<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\FieldRules;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PdcChange;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * BPJS Kesehatan additional members of an employee (UAT 09-12-2026, as the old HRIS): each member in force in a month adds
 * the percentage of the BPJS Kesehatan Template to the deduction of the employee (Payroll Engine). Rights of the menu
 * BPJS Kesehatan Membership. A member is removed by making it inactive; it stays in the database.
 */
class BpjsFamilyController extends HrisController
{
    private const MENU = '/employee_bpjs_kesehatan';

    private const TABLE = 'employee_bpjs_health_family';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private FieldRules $rules)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** The members of one employee, all periods. */
    public function index(Request $request, string $id)
    {
        $this->may($request);
        $e = $this->employee($request, (int) $id);

        $rows = $this->db()->table(self::TABLE)->where('employee_id', $e->id)->where('is_active', true)
            ->orderBy('effective_from')->orderBy('id')->get()->map(fn ($r) => $this->view($r))->all();

        // UAT 14-12-2026: a new member waits as a Personal Data Change until it is posted; the list shows it with the request
        // (pending = true, no id) so that a save does not look lost
        return $this->ok(array_merge($rows, $this->waiting($e)));
    }

    /** The members that the requests of the employee that are not posted yet (Open or Approved) add. */
    private function waiting(object $e): array
    {
        $out = [];
        foreach ($this->db()->table('personal_data_changes')->where('employee_id', $e->id)->whereIn('status', ['Open', 'Approved'])->orderBy('id')->get() as $r) {
            $items = json_decode((string) app(\App\Services\Hris\SensitiveData::class)->open('personal_data_change:'.$e->id, $r->changes_encrypted), true) ?: [];
            foreach ($items as $c) {
                if (($c['field'] ?? '') !== '__row' || ($c['source'] ?? '') !== 'bpjs_family' || ($c['op'] ?? '') !== 'add') {
                    continue;
                }
                $d = $c['data'] ?? [];
                $out[] = ['id' => null, 'version' => null, 'is_active' => true, 'name' => (string) ($d['name'] ?? ''), 'relation_code' => (string) ($d['relation_code'] ?? ''),
                    'effective_from' => ($d['effective_from'] ?? '') ?: null, 'effective_to' => ($d['effective_to'] ?? '') ?: null, 'note' => ($d['note'] ?? '') ?: null,
                    'pending' => true, 'status' => $r->status, 'request_id' => $r->id, 'request_number' => $r->number];
            }
        }

        return $out;
    }

    /** The number of members in force today per employee the user may see: {employee_no: n}. */
    public function counts(Request $request)
    {
        $this->may($request);
        $today = substr(HrisTime::now(), 0, 10);

        return $this->ok($this->db()->table(self::TABLE.' as f')->join('employees as e', 'e.id', '=', 'f.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))
            ->where('f.is_active', true)->where('f.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('f.effective_to')->orWhere('f.effective_to', '>=', $today))
            ->groupBy('e.employee_no')->selectRaw('e.employee_no, count(*) as n')->pluck('n', 'employee_no')->map(fn ($n) => (int) $n)->all());
    }

    /** A new member, as a Personal Data Change (the user, 11-12-2026): added when the request is approved and posted. */
    public function store(Request $request, string $id)
    {
        $v = $request->validate(['data' => ['required', 'array', 'max:10']]);
        $this->may($request, 'Add');

        return $this->asRequest($request, $id, 'add', null, null, $v['data']);
    }

    /** With is_active = false the member does not count any more (Delete). As a Personal Data Change (the user, 11-12-2026). */
    public function update(Request $request, string $id, string $member)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'is_active' => ['required', 'boolean'], 'data' => ['present', 'array', 'max:10']]);
        $this->may($request, 'Edit');
        if (! $v['is_active'] && $v['data']) {
            throw new HrisStop(422, 'DATA', 'Do not change the data of a member that you remove.');
        }

        return $this->asRequest($request, $id, $v['is_active'] ? 'edit' : 'remove', (int) $member, $v['version'], $v['data']);
    }

    private function asRequest(Request $request, string $id, string $op, ?int $member, ?int $version, array $data)
    {
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $op, $member, $version, $data, $me) {
            $e = $this->employee($request, (int) $id, true);
            $r = app(PdcChange::class)->request($e, [$this->pdcItem($e, 'BPJS_FAMILY', $op, $member, $version, $data)], $me, 'Changed in BPJS Kesehatan Membership.', HrisTime::today());

            return ['pending' => true, 'id' => $r->id, 'number' => $r->number, 'message' => "Saved as Personal Data Change {$r->number}, waiting for approval."];
        }), 201);
    }

    /** A change of a member as an item of a Personal Data Change: checked as the form, nothing written; also at Approve and Post. */
    public function pdcItem(object $e, string $kind, string $op, ?int $member, ?int $version, array $data): array
    {
        $old = $member ? $this->member($e, $member) : null;
        if ($old && $version !== null && (int) $old->version !== $version) {
            throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
        }
        $data = $this->fromFamily($e, $data);
        $save = $op === 'remove' ? ['is_active' => false] : $this->columns($e, $data, $old);
        app(\App\Services\Hris\PayrollMonthLock::class)->refuseRecord((int) $e->id, $old ? (array) $old : null, $save, $op.' this member');
        $text = fn (?array $r) => $r ? implode(' · ', array_filter([$r['name'] ?? '', $r['relation_code'] ?? '', $r['effective_from'] ?? '', $r['effective_to'] ?? ''])) : '';

        return ['field' => '__row', 'source' => 'bpjs_family', 'kind' => 'BPJS_FAMILY', 'op' => $op, 'row_id' => $member, 'version' => $old?->version, 'data' => $data,
            'menu' => 'BPJS Kesehatan Membership', 'label' => 'BPJS Kesehatan additional member ('.['add' => 'new', 'edit' => 'change', 'remove' => 'removed'][$op].')',
            'from' => $text($old ? (array) $old : null), 'to' => $op === 'remove' ? '' : $text($save)];
    }

    /** Posts or takes back one item. Data that was changed in another way since is not overwritten. */
    public function pdcApply(object $e, array $c, bool $post, object $me): array
    {
        $now = HrisTime::now();
        $lock = app(\App\Services\Hris\PayrollMonthLock::class);
        if ($post) {
            if ($c['op'] === 'add') {
                $cols = $this->columns($e, $c['data'], null);
                $lock->refuseRecord((int) $e->id, null, $cols, 'add this member');
                $id = $this->db()->table(self::TABLE)->insertGetId($cols + ['employee_id' => $e->id, 'is_active' => true, 'created_at' => $now, 'created_by' => $me->id]);

                return $c + ['posted' => ['id' => $id, 'version' => 1]];
            }
            $old = $this->member($e, (int) $c['row_id']);
            if ((int) $old->version !== (int) $c['version']) {
                throw new HrisStop(409, 'CHANGED', 'This BPJS Kesehatan member was changed in another way. Make a new request.');
            }
            $save = $c['op'] === 'remove' ? ['is_active' => false] : $this->columns($e, $c['data'], $old);
            $lock->refuseRecord((int) $e->id, (array) $old, $save, $c['op'].' this member');
            $before = array_intersect_key((array) $old, $save);
            $this->db()->table(self::TABLE)->where('id', $old->id)->update($save + ['version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);

            return $c + ['posted' => ['id' => $old->id, 'version' => $old->version + 1, 'before' => $before]];
        }
        $p = $c['posted'] ?? throw new HrisStop(409, 'CHANGED', 'This request cannot be unposted.');
        $row = $this->db()->table(self::TABLE)->where('employee_id', $e->id)->where('id', $p['id'])->lockForUpdate()->first();
        if (! $row || (int) $row->version !== (int) $p['version']) {
            throw new HrisStop(409, 'CHANGED', 'This BPJS Kesehatan member was changed in another way after posting. It cannot be unposted.');
        }
        $back = $c['op'] === 'add' ? ['is_active' => false] : $p['before'];
        $lock->refuseRecord((int) $e->id, (array) $row, $back + (array) $row, 'unpost this member');
        $this->db()->table(self::TABLE)->where('id', $row->id)->update($back + ['version' => $row->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);
        unset($c['posted']);

        return $c;
    }

    /**
     * UAT 14-12-2026: a member chosen from the family data (family_id = the row of the family list of the employee) gets the
     * name and the relation of that row; a typed name or relation that differs is refused. The request keeps the name and
     * the relation, not the id.
     */
    private function fromFamily(object $e, array $data): array
    {
        if (! array_key_exists('family_id', $data)) {
            return $data;
        }
        $fid = $data['family_id'];
        unset($data['family_id']);
        if ($fid === null || $fid === '') {
            return $data;
        }
        $f = is_scalar($fid) && ctype_digit((string) $fid) ? $this->db()->table('employee_details')->where('employee_id', $e->id)->where('section', 'family')
            ->where('is_active', true)->where('id', (int) $fid)->first() : null;
        if (! $f) {
            throw ValidationException::withMessages(['family_id' => ['This family member is not found in the family data of the employee.']]);
        }
        $fd = json_decode((string) $f->data, true) ?: [];
        $name = trim((string) (($f->name ?? '') ?: ($fd['nama'] ?? '')));
        $rel = $this->relation((string) (($f->type_code ?? '') ?: ($fd['rel'] ?? '')));
        $errors = [];
        if (trim((string) ($data['name'] ?? '')) !== '' && mb_strtolower(trim((string) $data['name'])) !== mb_strtolower($name)) {
            $errors['name'] = ['The name comes from the family data. Leave it empty.'];
        }
        if (trim((string) ($data['relation_code'] ?? '')) !== '' && (string) $data['relation_code'] !== $rel) {
            $errors['relation_code'] = ['The relation comes from the family data. Leave it empty.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return ['name' => $name, 'relation_code' => $rel] + $data;
    }

    /** The code in the Family Relation master of a relation of the family data (the code, the name, or an old word). */
    private function relation(string $v): string
    {
        $m = $this->db()->table('master_records')->where('collection', '/family_relation')->where('status', '!=', 'Deleted')->get(['record_key', 'name']);
        if ($v === '' || $m->contains('record_key', $v)) {
            return $v;
        }
        $syn = ['istri' => 'Spouse', 'suami' => 'Spouse', 'wife' => 'Spouse', 'husband' => 'Spouse', 'pasangan' => 'Spouse', 'anak' => 'Child', 'ayah' => 'Father',
            'bapak' => 'Father', 'ibu' => 'Mother', 'saudara' => 'Sibling', 'kakak' => 'Sibling', 'adik' => 'Sibling'];
        $l = mb_strtolower(trim($v));
        foreach ([$l, mb_strtolower($syn[$l] ?? '')] as $want) {
            $hit = $want === '' ? null : $m->first(fn ($r) => mb_strtolower(trim((string) $r->name)) === $want);
            if ($hit) {
                return (string) $hit->record_key;
            }
        }

        return $v;
    }

    private function member(object $e, int $id): object
    {
        return $this->db()->table(self::TABLE)->where('employee_id', $e->id)->where('id', $id)->where('is_active', true)->lockForUpdate()->first()
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This member is not found.');
    }

    private function columns(object $e, array $in, ?object $old): array
    {
        $fields = config('hris_new_employee.bpjs_family');
        $known = $old ? array_map(fn ($k) => $old->{$k}, array_combine(array_keys($fields), array_keys($fields))) : [];
        $data = $this->rules->check($fields, $in, $known);
        $errors = [];
        if ($data['effective_to'] !== '' && $data['effective_to'] < $data['effective_from']) {
            $errors['effective_to'] = 'The end date is before the start date.';
        }
        // the same person twice in the same period would be charged twice
        $end = $data['effective_to'] === '' ? '9999-12-31' : $data['effective_to'];
        $twice = $this->db()->table(self::TABLE)->where('employee_id', $e->id)->where('is_active', true)->when($old, fn ($q) => $q->where('id', '<>', $old->id))
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($data['name']))])->where('effective_from', '<=', $end)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_from']))->lockForUpdate()->value('effective_from');
        if ($twice !== null) {
            $errors['name'] = "This person is already an additional member from $twice in this period.";
        }
        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $errors));
        }

        return array_map(fn ($x) => $x === '' ? null : $x, $data);
    }

    private function view(object $r): array
    {
        return ['id' => $r->id, 'version' => $r->version, 'is_active' => (bool) $r->is_active, 'name' => $r->name, 'relation_code' => $r->relation_code,
            'effective_from' => $r->effective_from, 'effective_to' => $r->effective_to, 'note' => $r->note];
    }

    private function may(Request $request, ?string $button = null): void
    {
        $this->allow($request, self::MENU, $this->schema->menus(self::MENU)[$button === null ? 'open' : 'edit'], $button);
    }

    private function employee(Request $request, int $id, bool $lock = false): object
    {
        $q = $this->scope->employees($this->user($request))->where('employees.id', $id);

        return ($lock ? $q->lockForUpdate() : $q)->first(['employees.*']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
    }

    private function log(object $me, string $action, string $employeeNo, ?array $before, ?array $after): void
    {
        $this->audit->add(['action' => $action, 'route' => self::MENU, 'record' => $employeeNo, 'before' => $before, 'after' => $after,
            'detail' => 'BPJS Kesehatan additional member'], $me);
    }
}
