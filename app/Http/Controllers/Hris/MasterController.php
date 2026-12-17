<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\FieldRules;
use App\Services\Hris\HrisTime;
use App\Services\Hris\JobProfile;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\Payroll\WageType;
use App\Services\Hris\RecruitmentSetup;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\SessionService;
use App\Services\Hris\UsageService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Masters (city, organization, job title, bank …). Records are never removed, only made inactive, and their key does not change. */
class MasterController extends HrisController
{
    private const KEEP = ['id', 'collection', 'record_key', 'name', 'parent_key', 'effective_from', 'effective_to', 'status', 'data', 'version', 'created_at', 'updated_at'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private SchemaService $schema, private FieldRules $rules, private SensitiveData $sensitive, private SalaryVault $vault, private UsageService $usage)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** The masters this user can open, with their fields and buttons. */
    public function collections(Request $request)
    {
        $u = $this->user($request);
        $out = [];
        foreach ($this->schema->collections() as $name) {
            $c = $this->schema->collection($name);
            if ($this->access->canOpen($u, $c['menus']['open'])) {
                $out[] = ['collection' => $name, 'title' => $c['title'], 'key' => $c['key'], 'fields' => $c['fields'],
                    'buttons' => array_values(array_filter(['Add', 'Edit'], fn ($b) => $this->access->canUse($u, $c['menus']['edit'], $b)))];
            }
        }

        return $this->ok($out);
    }

    public function index(Request $request)
    {
        $v = $request->validate([
            'collection' => ['required', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:Active,Inactive'],
            'parent_key' => ['nullable', 'string', 'max:191'],
            'sort' => ['nullable', 'string', 'max:300'],
            'page' => ['nullable', 'integer', 'between:1,100000'],
            'limit' => ['nullable', 'integer', 'between:1,250'],
        ]);
        $c = $this->known($v['collection']);
        $this->allow($request, $v['collection'], $c['menus']['open']);
        $limit = (int) ($v['limit'] ?? 50);
        $q = $this->visible($this->user($request), $v['collection'], $c)
            ->when($v['status'] ?? null, fn ($q, $x) => self::byStatus($q, $v['collection'], $x))
            ->when($v['parent_key'] ?? null, fn ($q, $x) => $q->where('parent_key', $x))
            ->when($v['search'] ?? null, fn ($q, $x) => $this->search($q, $x));
        $total = (clone $q)->count();
        $cols = ['record_key' => 'record_key', 'name' => 'name', 'status' => 'status'];
        foreach ($c['fields'] as $k => $fd) {
            if (empty($fd['secret']) && preg_match('/^[A-Za-z0-9_]+$/', (string) $k)) {
                $cols[$k] = fn ($q, $dir) => $q->orderByRaw("JSON_UNQUOTE(JSON_EXTRACT(data, '$.\"".$k."\"')) ".$dir);
            }
        }
        self::sorted($q, $v['sort'] ?? null, $cols);
        $rows = $q->orderBy('record_key')->orderBy('id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)->get(self::KEEP);

        return $this->ok(['total' => $total, 'rows' => $rows->map(fn ($r) => $this->view($r, $c))]);
    }

    /**
     * All lists in one answer, for the start of the screens. A list the user can open has all its fields; a list that is
     * only used for choices has the code, the name and the parent of its active records. Salary masters are never included.
     */
    public function bundle(Request $request)
    {
        $u = $this->user($request);
        $out = [];
        foreach ($this->schema->collections() as $name) {
            $c = $this->schema->collection($name);
            $full = $this->access->canOpen($u, $c['menus']['open']);
            if (isset(config('hris.salary_masters')[$name]) || (! $full && empty($c['lookup']))) {
                continue;
            }
            $q = $this->visible($u, $name, $c)->orderBy('record_key')->orderBy('id');
            $out[$name] = ['full' => $full, 'rows' => $full ? $q->get(self::KEEP)->map(fn ($r) => $this->view($r, $c))
                : self::byStatus($q, $name, 'Active')->get(['record_key', 'name', 'parent_key'])];
        }

        return $this->ok((object) $out);
    }

    /** Codes and names for the choice lists of other screens. Only lists that other fields refer to, without their data. */
    public function lookup(Request $request)
    {
        $v = $request->validate(['collection' => ['required', 'string', 'max:100'], 'search' => ['nullable', 'string', 'max:100'], 'parent_key' => ['nullable', 'string', 'max:191']]);
        $c = $this->known($v['collection']);
        if (empty($c['lookup'])) {
            $this->allow($request, $v['collection'], $c['menus']['open']);
        }
        $rows = self::byStatus($this->visible($this->user($request), $v['collection'], $c), $v['collection'], 'Active')
            ->when($v['parent_key'] ?? null, fn ($q, $x) => $q->where('parent_key', $x))
            ->when($v['search'] ?? null, fn ($q, $x) => $this->search($q, $x))
            ->orderBy('record_key')->limit(100)->get(['record_key', 'name', 'parent_key']);

        return $this->ok($rows);
    }

    public function store(Request $request)
    {
        $v = $request->validate(['collection' => ['required', 'string', 'max:100'], 'status' => ['nullable', 'in:Active,Inactive'], 'data' => ['required', 'array', 'max:200']]);
        $name = $v['collection'];
        $c = $this->known($name);
        $this->allow($request, $name, $c['menus']['edit'], 'Add');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $name, $c, $me) {
            $data = $this->sparepart($name, app(RecruitmentSetup::class)->check($name, $this->rules->check($c['fields'], $v['data'])));
            $data = app(JobProfile::class)->check($name, $data, [], $v['data']);
            $this->inScope($me, $c, $data);
            $key = $this->key($c, $data);
            $data = $this->salaryMethod($name, $data);
            $this->salaryItem($name, $data, $key);
            WageType::check($name, $data, $key, $v['status'] ?? 'Active');
            \App\Services\Hris\Payroll\Severance::check($name, $data, $key, $v['status'] ?? 'Active');
            \App\Services\Hris\Transactions\ViolationModule::checkLevel($name, $data);
            $data = $this->pphTemplateNew($name, $data);
            $cols = $this->columns($name, $c, $data, $key);
            $this->noOverlap($name, $data, 0, $v['status'] ?? 'Active');
            // a processed or posted payroll keeps the data it used (findings 11-12-2026)
            if (($v['status'] ?? 'Active') === 'Active') {
                app(\App\Services\Hris\PayrollMonthLock::class)->refuseMaster($name, null, $data, 'add this record');
            }
            $id = $this->db()->table('master_records')->insertGetId($cols + [
                'collection' => $name, 'record_key' => $key, 'status' => $v['status'] ?? 'Active',
                'data' => $this->sealed($name, $key, $this->seal($name, $c, $data, [])), 'created_at' => HrisTime::now(), 'created_by' => $me->id,
            ]);
            $row = $this->view($this->row($id), $c);
            $this->audit->add(['action' => 'Add', 'route' => $name, 'record' => $key, 'after' => $row], $me);

            return $row;
        }), 201);
    }

    public function update(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'status' => ['required', 'in:Active,Inactive'], 'data' => ['present', 'array', 'max:200']]);
        $me = $this->user($request);
        [$name, $c] = $this->openOne($request, (int) $id, 'Edit');

        return $this->ok($this->atomic(function () use ($v, $id, $name, $c, $me) {
            $row = $this->row((int) $id);
            $old = $this->opened($row);
            $this->inScope($me, $c, $old);
            $data = $this->sparepart($name, app(RecruitmentSetup::class)->check($name, $this->rules->check($c['fields'], $v['data'], $old)));
            $data = app(JobProfile::class)->check($name, $data, $old, $v['data']);
            $this->inScope($me, $c, $data);
            $data = $this->salaryMethod($name, $data);
            $this->salaryItem($name, $data, (string) $row->record_key);
            WageType::check($name, $data, (string) $row->record_key, $v['status'], $old);
            \App\Services\Hris\Payroll\Severance::check($name, $data, (string) $row->record_key, $v['status'], $old);
            \App\Services\Hris\Transactions\ViolationModule::checkLevel($name, $data, $old);
            $this->pphTemplateKept($name, $data, $old);
            foreach ($c['key'] as $k) {
                if ((string) ($data[$k] ?? '') !== (string) ($old[$k] ?? '')) {
                    throw ValidationException::withMessages([$k => ['The key of a record does not change. Make this record inactive and add a new one.']]);
                }
            }
            if ($name === '/bpjs_tk') {
                $this->ratesKept($data, $old);
                $v['status'] = $this->templateEnd(array_merge($old, $data), $v['status']);
            }
            $this->noOverlap($name, $data + $old, (int) $row->id, $v['status']);
            // a processed or posted payroll keeps the data it used (findings 11-12-2026)
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseMaster($name, ['__status' => $row->status] + $old, ['__status' => $v['status']] + array_merge($old, $data), 'change this record');
            $cols = $this->columns($name, $c, $data, $row->record_key, $old);
            // fields that only the import knows stay as they are
            $this->saveVersion('master_records', $row->id, $v['version'],
                $cols + ['status' => $v['status'], 'data' => $this->sealed($name, $row->record_key, array_merge($old, $this->seal($name, $c, $data, $old)))], $me);
            $new = $this->view($this->row($row->id), $c);
            $this->audit->add(['action' => 'Edit', 'route' => $name, 'record' => $row->record_key, 'before' => $this->view($row, $c), 'after' => $new], $me);

            return $new;
        }));
    }

    /**
     * Deletes a record that was never used (the user, 05-12-2026). A used record is made Inactive instead. The application account
     * may not delete rows, so the record is marked Deleted: its code and name are freed and it is never read again.
     */
    public function destroy(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $me = $this->user($request);
        [$name, $c] = $this->openOne($request, (int) $id, 'Delete');

        return $this->ok($this->atomic(function () use ($v, $name, $c, $me, $id) {
            $row = $this->row((int) $id);
            if ($row->status === 'Deleted') {
                throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
            }
            $old = $this->opened($row);
            $this->inScope($me, $c, $old);
            if ((int) $row->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }
            if ($this->db()->table('master_records')->where('collection', $name)->where('parent_key', $row->record_key)->where('status', '!=', 'Deleted')->exists()) {
                throw new HrisStop(409, 'USED', 'This record has records under it. Make it Inactive instead.');
            }
            // a criteria of the job profile is used when a job title has a value for it (15-12-2026)
            if ($name === JobProfile::CRITERIA && ($n = app(JobProfile::class)->used((string) $row->record_key))) {
                throw new HrisStop(409, 'USED', "This criteria has a value in $n job title(s), so it cannot be deleted. Make it Inactive instead.");
            }
            if ($where = $this->usage->master($name, (string) $row->record_key, (int) $row->id)) {
                throw new HrisStop(409, 'USED', "This record is already used ($where), so it cannot be deleted. Make it Inactive instead.");
            }
            $key = mb_substr($row->record_key, 0, 160).'~deleted'.$row->id;
            $this->saveVersion('master_records', $row->id, (int) $row->version, ['status' => 'Deleted', 'record_key' => $key,
                'name' => $row->name === null ? null : mb_substr($row->name, 0, 160).' (deleted)', 'data' => $this->sealed($name, $key, $old)], $me);
            $this->audit->add(['action' => 'Delete', 'route' => $name, 'record' => $row->record_key, 'before' => $this->view($row, $c), 'after' => ['status' => 'Deleted']], $me);

            return ['id' => $row->id, 'status' => 'Deleted'];
        }));
    }

    /**
     * PPh Template · PPh Items (the user, 15-12-2026, as "PPh-21 Components" of the old HRIS): the only place where the salary
     * items of a PPh Template are added, moved or removed. Per template each salary item is in one PPh item (01-07, 10) and in
     * Netto or Gross Up. Gross Up and Netto follow the method: a Mix template has both, a Gross Up template only Gross Up,
     * the other methods only Netto. A template without items taxes nothing (NONE). Saved in the template (pph_items, gu_comp)
     * with its version, the audit and the payroll month lock like every master change.
     */
    public function pphItems(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'op' => ['required', 'in:add,edit,delete'],
            'items' => ['required', 'array', 'min:1', 'max:200'], 'items.*' => ['required', 'string', 'max:20', 'distinct'],
            'pph' => ['required_unless:op,delete', 'nullable', 'string', 'in:'.implode(',', \App\Services\Hris\Payroll\PphDetail::ITEMS)],
            'part' => ['required_unless:op,delete', 'nullable', 'in:Netto,Gross Up']]);
        $me = $this->user($request);
        [$name, $c] = $this->openOne($request, (int) $id, 'Edit');
        if ($name !== '/pph_template') {
            throw new HrisStop(404, 'NOT_FOUND', 'This PPh Template is not found.');
        }

        return $this->ok($this->atomic(function () use ($v, $id, $name, $c, $me) {
            $row = $this->row((int) $id);
            if ($row->status === 'Deleted') {
                throw new HrisStop(404, 'NOT_FOUND', 'This PPh Template is not found.');
            }
            $old = $this->opened($row);
            [$map, $gu] = self::pphLists($old);
            $codes = array_map(fn ($x) => strtoupper(trim($x)), $v['items']);
            $guOf = fn (string $code) => $code === 'I01' ? 'BASIC' : $code;
            if ($v['op'] !== 'delete') {
                $method = (string) ($old['metode'] ?? '');
                $only = stripos($method, 'mix') !== false ? null : (stripos($method, 'gross up') !== false ? 'Gross Up' : 'Netto');
                if ($only !== null && $v['part'] !== $only) {
                    throw ValidationException::withMessages(['part' => ['This template is '.($method ?: 'not Mix').': its items are '.$only.'. Only a PPh Mix template has Netto and Gross Up.']]);
                }
                if (! $this->db()->table('master_records')->where('collection', '/komponen_pph')->where('record_key', $v['pph'])->where('status', 'Active')->exists()) {
                    throw ValidationException::withMessages(['pph' => ['This PPh item is not active in PPh Component.']]);
                }
            }
            if ($v['op'] === 'add') {
                $known = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', 'Active')->whereIn('record_key', $codes)->pluck('record_key')->map(fn ($x) => strtoupper($x))->all();
                foreach ($codes as $code) {
                    if (! in_array($code, $known, true)) {
                        throw ValidationException::withMessages(['items' => [$code.' is not an active salary item.']]);
                    }
                    if (array_key_exists($code, $map)) {
                        throw ValidationException::withMessages(['items' => [$code.' is already in PPh item '.($map[$code] ?: '–').' of this template ('.(in_array($guOf($code), $gu, true) ? 'Gross Up' : 'Netto').').']]);
                    }
                    $map[$code] = $v['pph'];
                }
            } else {
                if ($v['op'] === 'edit' && count($codes) !== 1) {
                    throw ValidationException::withMessages(['items' => ['Edit one salary item at a time.']]);
                }
                foreach ($codes as $code) {
                    if (! array_key_exists($code, $map)) {
                        throw ValidationException::withMessages(['items' => [$code.' is not in this template.']]);
                    }
                    if ($v['op'] === 'delete') {
                        unset($map[$code]);
                    } else {
                        $map[$code] = $v['pph'];
                    }
                }
            }
            foreach ($codes as $code) {
                $gu = array_values(array_diff($gu, [$guOf($code)]));
                if ($v['op'] !== 'delete' && $v['part'] === 'Gross Up') {
                    $gu[] = $guOf($code);
                }
            }
            $data = ['pph_items' => $map === [] ? 'NONE' : implode(',', array_map(fn ($k, $n) => $k.':'.$n, array_keys($map), $map)), 'gu_comp' => implode(',', array_values(array_unique($gu)))];
            if ((int) $row->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this template. Reload it and try again.');
            }
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseMaster($name, ['__status' => $row->status] + $old, ['__status' => $row->status] + array_merge($old, $data), 'change the salary items of this template');
            $this->saveVersion('master_records', $row->id, (int) $row->version, ['data' => $this->sealed($name, $row->record_key, array_merge($old, $data))], $me);
            $this->audit->add(['action' => 'Edit', 'route' => '/pph_template_items', 'record' => $row->record_key, 'detail' => ucfirst($v['op']).' '.implode(', ', $codes).($v['op'] === 'delete' ? '' : ' → '.$v['pph'].' '.$v['part']),
                'before' => ['pph_items' => $old['pph_items'] ?? '', 'gu_comp' => $old['gu_comp'] ?? ''], 'after' => $data], $me);

            return ['id' => (int) $row->id, 'version' => (int) $row->version + 1] + $data;
        }));
    }

    /** @return array{0: array<string, string>, 1: string[]} the salary items of a template (code => PPh item) and its Gross Up list */
    public static function pphLists(array $t): array
    {
        $map = [];
        $v = trim((string) ($t['pph_items'] ?? ''));
        if ($v !== '' && strtoupper($v) !== 'NONE') {
            foreach (preg_split('/[,\s]+/', $v) as $x) {
                [$code, $n] = array_pad(explode(':', $x, 2), 2, '');
                $code = strtoupper(trim($code));
                if ($code !== '' && ! array_key_exists($code, $map)) {
                    $map[$code] = trim($n) === '' ? '' : str_pad(trim($n), 2, '0', STR_PAD_LEFT);
                }
            }
        }

        return [$map, array_values(array_filter(array_map(fn ($x) => strtoupper(trim($x)), explode(',', (string) ($t['gu_comp'] ?? '')))))];
    }

    /** A new PPh Template has no salary items yet (nothing is taxed): they are added in PPh Template · PPh Items. */
    private function pphTemplateNew(string $name, array $data): array
    {
        if ($name !== '/pph_template') {
            return $data;
        }
        if (trim((string) ($data['pph_items'] ?? '')) !== '' && strtoupper(trim((string) $data['pph_items'])) !== 'NONE' || trim((string) ($data['gu_comp'] ?? '')) !== '') {
            throw ValidationException::withMessages(['pph_items' => ['Add the salary items of a PPh Template in PPh Template · PPh Items.']]);
        }

        return ['pph_items' => 'NONE', 'gu_comp' => ''] + $data;
    }

    /** The salary items of a PPh Template change only in PPh Template · PPh Items. */
    private function pphTemplateKept(string $name, array $data, array $old): void
    {
        if ($name !== '/pph_template') {
            return;
        }
        foreach (['pph_items', 'gu_comp'] as $k) {
            if (array_key_exists($k, $data) && trim((string) $data[$k]) !== trim((string) ($old[$k] ?? ''))) {
                throw ValidationException::withMessages([$k => ['Change the salary items of a PPh Template in PPh Template · PPh Items.']]);
            }
        }
    }

    /** Shows one protected number. It is written in the audit first. */
    public function reveal(Request $request, string $id)
    {
        $v = $request->validate(['field' => ['required', 'string', 'max:100']]);
        $me = $this->user($request);
        [$name, $c] = $this->openOne($request, (int) $id, 'Edit');
        if (empty($c['fields'][$v['field']]['secret'])) {
            throw new HrisStop(422, 'FIELD', 'This is not a protected field.');
        }

        return $this->ok($this->atomic(function () use ($id, $v, $name, $c, $me) {
            $row = $this->row((int) $id);
            $data = $this->opened($row);
            $this->inScope($me, $c, $data);
            $value = $this->sensitive->open($this->purpose($name, $v['field']), $data[$v['field']]['encrypted'] ?? null);
            $this->audit->add(['action' => 'Show Number', 'route' => $name, 'record' => $row->record_key, 'detail' => $v['field']], $me);

            return ['value' => $value];
        }));
    }

    /** The rates of BPJS TK in force from a later start date (the user, 11-12-2026): the rates saved before stay in the history. */
    public function newRates(Request $request, string $id)
    {
        $pct = ['required', 'numeric', 'min:0', 'max:100'];
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'start_date' => ['required', 'date_format:Y-m-d'],
            'jkk' => $pct, 'jk' => $pct, 'jpk' => $pct, 'jht_p' => $pct, 'jht_tk' => $pct, 'jp_p' => $pct, 'jp_tk' => $pct]);
        $me = $this->user($request);
        [$name, $c] = $this->openOne($request, (int) $id, 'Edit');
        if ($name !== '/bpjs_tk') {
            throw new HrisStop(404, 'NOT_FOUND', 'This record has no rates.');
        }

        return $this->ok($this->atomic(function () use ($v, $id, $name, $c, $me) {
            $row = $this->row((int) $id);
            $old = $this->opened($row);
            if ($row->status !== 'Active') {
                throw new HrisStop(409, 'STATUS', 'Only an active setting gets new rates.');
            }
            $start = $v['start_date'];
            if ($start <= (string) ($old['start_date'] ?? '')) {
                throw ValidationException::withMessages(['start_date' => ['Choose a date after '.($old['start_date'] ?? '').', the start of the rates now.']]);
            }
            $posted = $this->db()->table('payroll_runs')->where('status', 'Posted')->where('period', '>=', substr($start, 0, 7))->orderBy('period')->limit(3)->pluck('period')->all();
            if ($posted) {
                throw new HrisStop(409, 'PAID', 'Payroll '.implode(', ', $posted).' is already posted. Choose a start after it, or unpost that payroll first.');
            }
            // a processed month too (findings 11-12-2026)
            $lock = app(\App\Services\Hris\PayrollMonthLock::class);
            if ($why = $lock->message($lock->everyone($start), 'save these rates', true)) {
                throw new HrisStop(409, 'PAYROLL_PROCESSED', $why);
            }
            $hist = json_decode((string) ($old['rate_hist'] ?? ''), true);
            $hist = is_array($hist) ? $hist : [];
            $was = ['start_date' => (string) ($old['start_date'] ?? ''), 'end_date' => date('Y-m-d', strtotime($start.' -1 day'))];
            foreach (self::RATES as $k) {
                $was[$k] = (string) ($old[$k] ?? '0');
            }
            $hist[] = $was;
            $data = ['start_date' => $start, 'effective_date' => $start, 'rate_hist' => json_encode($hist, JSON_UNESCAPED_SLASHES)];
            foreach (self::RATES as $k) {
                $data[$k] = trim((string) $v[$k]);
            }
            $cols = $this->columns($name, $c, $data, $row->record_key, $old);
            $this->saveVersion('master_records', $row->id, $v['version'], $cols + ['data' => $this->sealed($name, $row->record_key, array_merge($old, $data))], $me);
            $new = $this->view($this->row($row->id), $c);
            $this->audit->add(['action' => 'New Rates', 'route' => $name, 'record' => $row->record_key, 'before' => $this->view($row, $c), 'after' => $new], $me);

            return $new;
        }));
    }

    private const RATES = ['jkk', 'jk', 'jpk', 'jht_p', 'jht_tk', 'jp_p', 'jp_tk'];

    /** Saved rates are not edited (the user, 11-12-2026): new rates get their own start date, so the months paid keep theirs. */
    private function ratesKept(array $data, array $old): void
    {
        $errors = [];
        foreach ([...self::RATES, 'start_date', 'effective_date', 'rate_hist'] as $k) {
            if (! array_key_exists($k, $data)) {
                continue;
            }
            $a = (string) ($data[$k] ?? '');
            $b = (string) ($old[$k] ?? '');
            $same = in_array($k, self::RATES, true) && is_numeric($a) && is_numeric($b) ? Q::cmp(Q::n($a), Q::n($b)) === 0 : $a === $b;
            if (! $same) {
                $errors[$k][] = 'Saved rates cannot be changed. Use New Rates with a later start date.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Two active JP Wage Caps never cover the same month. */
    /**
     * UAT 16-12-2026 (the user): a BPJS TK Template is made inactive with its End Date, which may be filled now for a later day
     * (not in a processed month: PayrollMonthLock). It is Active up to that day and Inactive after it; the payroll does not use it
     * from the month after the End Date. Inactive without an End Date is refused. @return string the status to save
     */
    private function templateEnd(array $data, string $status): string
    {
        $end = substr((string) ($data['end_date'] ?? ''), 0, 10);
        if ($end === '') {
            if ($status === 'Inactive') {
                throw ValidationException::withMessages(['end_date' => ['Fill the End Date: the last day this template is used. It may be a later day; the payroll does not use the template from the month after it.']]);
            }

            return $status;
        }

        return $end < HrisTime::today() ? 'Inactive' : 'Active';
    }

    /** Records of a status; a BPJS TK Template after its End Date counts as Inactive (UAT 16-12-2026). */
    private static function byStatus($q, string $name, string $status)
    {
        if ($name !== '/bpjs_tk') {
            return $q->where('status', $status);
        }
        $today = HrisTime::today();

        return $status === 'Active' ? $q->where('status', 'Active')->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            : $q->where(fn ($w) => $w->where('status', $status)->orWhere(fn ($x) => $x->where('status', 'Active')->where('effective_to', '<', $today)));
    }

    private function noOverlap(string $name, array $data, int $id, string $status): void
    {
        if ($name !== '/jp_wage_cap' || $status !== 'Active') {
            return;
        }
        $from = (string) ($data['start_date'] ?? '');
        $to = (string) ($data['end_date'] ?? '') ?: '9999-12-31';
        $hit = $this->db()->table('master_records')->where('collection', $name)->where('status', 'Active')->where('id', '<>', $id)
            ->where('effective_from', '<=', $to)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))->value('record_key');
        if ($hit !== null) {
            throw ValidationException::withMessages(['start_date' => ['This period overlaps the JP Wage Cap from '.$hit.'.']]);
        }
    }

    private function known(string $name): array
    {
        return $this->schema->collection($name) ?? throw new HrisStop(404, 'NOT_FOUND', 'This list is not found.');
    }

    /** @return array{0:string, 1:array} */
    private function openOne(Request $request, int $id, string $button): array
    {
        $name = $this->db()->table('master_records')->where('id', $id)->value('collection');
        if ($name === null) {
            throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
        }
        $c = $this->known($name);
        $this->allow($request, $name, $c['menus']['edit'], $button);

        return [$name, $c];
    }

    private function row(int $id): object
    {
        return $this->db()->table('master_records')->where('id', $id)->lockForUpdate()->first(self::KEEP)
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
    }

    /** @return string[]|null null = no limit */
    private function companies(object $user, array $c): ?array
    {
        if (empty($c['company'])) {
            return null;
        }
        $scope = $this->access->dataScope($user);

        return $scope['all'] ? null : $scope['companies'];
    }

    private function visible(object $user, string $name, array $c)
    {
        // a deleted record is never shown
        $q = $this->db()->table('master_records')->where('collection', $name)->where('status', '!=', 'Deleted');
        $companies = $this->companies($user, $c);
        if ($companies !== null) {
            // a record without a company is for all companies
            $q->where(fn ($w) => $w->whereRaw("COALESCE(JSON_VALUE(data, '$.kode_perusahaan'), '') = ''")
                ->when($companies, fn ($x) => $x->orWhereRaw("JSON_VALUE(data, '$.kode_perusahaan') IN (".implode(',', array_fill(0, count($companies), '?')).')', $companies)));
        }

        return $q;
    }

    /** A user with selected companies cannot change a record of another company, or one that is for all companies. */
    private function inScope(object $user, array $c, array $data): void
    {
        $companies = $this->companies($user, $c);
        if ($companies !== null && ! in_array((string) ($data['kode_perusahaan'] ?? ''), $companies, true)) {
            throw new HrisStop(403, 'NO_ACCESS', 'You have no access to this company.');
        }
    }

    /**
     * Salary Item (the user, 14-12-2026): Calculated by Attendance Penalty is a Deduction; an item calculated by Attendance Penalty
     * or Attendance Payment reads the attendance, so it is not Monthly; a daily item of Attendance Payment cannot be set to Monthly.
     */
    /**
     * Findings A2-23 (16-12-2026): an item calculated by another module (Attendance Penalty, BPJS, Loan ...) has the Method System,
     * as the form shows ("Calculated by ..."); System is only for such an item.
     */
    private function salaryMethod(string $name, array $data): array
    {
        if ($name !== '/komponen_gaji') {
            return $data;
        }
        if ((string) ($data['sistem'] ?? '') !== '') {
            $data['metode'] = 'System';
        } elseif (($data['metode'] ?? '') === 'System') {
            throw ValidationException::withMessages(['metode' => ['System is only for an item calculated by another module: choose the method, or Calculated by another module.']]);
        }

        return $data;
    }

    private function salaryItem(string $name, array $data, string $key): void
    {
        if ($name !== '/komponen_gaji') {
            return;
        }
        $sys = (string) ($data['sistem'] ?? '');
        if ($sys === PayrollData::ATTENDANCE_PENALTY && ($data['iod'] ?? '') !== 'Deduction') {
            throw ValidationException::withMessages(['iod' => ['An item calculated by Attendance Penalty is a Deduction.']]);
        }
        if (($data['value_type'] ?? '') === 'Monthly') {
            if (in_array($sys, [PayrollData::ATTENDANCE_PENALTY, PayrollData::ATTENDANCE_PAYMENT], true)) {
                throw ValidationException::withMessages(['value_type' => ['An item calculated by '.$sys.' reads the attendance: choose Daily.']]);
            }
            if ($this->db()->table('daily_items')->where('item_code', $key)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['value_type' => ['This item is paid per day in Time Management › Attendance Payment: make it inactive there first, or choose Daily.']]);
            }
        }
    }

    /** Loan Type › Sparepart Setting (UAT 09-12-2026): an item needs a whole interval of 1 or more; the length is empty (= tenor) or whole. */
    private function sparepart(string $name, array $data): array
    {
        // BPJS TK Template: JP Wage Cap by Start Month, each part YYYY-MM=amount (the user, 10-12-2026)
        if ($name === '/bpjs_tk' && trim((string) ($data['jp_cap_hist'] ?? '')) !== '') {
            foreach (preg_split('/[;\r\n]+/', (string) $data['jp_cap_hist']) as $part) {
                if (trim($part) !== '' && ! preg_match('/^\s*\d{4}-(0[1-9]|1[0-2])\s*=\s*\d+\s*$/', $part)) {
                    throw ValidationException::withMessages(['jp_cap_hist' => ['Write each cap as start month = amount, e.g. 2025-03=10547400; 2026-03=11086300 ("'.trim($part).'" is not).']]);
                }
            }
        }
        if ($name !== '/tipe_pinjaman' || ($data['kode_komponen_gaji_jadwal'] ?? '') === '') {
            return $data;
        }
        $errors = [];
        if (! preg_match('/^[1-9]\d{0,2}(\.0+)?$/', (string) ($data['interval_jadwal'] ?? ''))) {
            $errors['interval_jadwal'] = ['Give the interval in whole months, 1 or more.'];
        }
        if (($data['bulan_jadwal'] ?? '') !== '' && ! preg_match('/^[1-9]\d{0,2}(\.0+)?$/', (string) $data['bulan_jadwal'])) {
            $errors['bulan_jadwal'] = ['Give the length in whole months, 1 or more, or leave it empty for the tenor of the loan.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }

    private function search($q, string $text)
    {
        $like = '%'.addcslashes($text, '%_\\').'%';

        return $q->where(fn ($w) => $w->where('record_key', 'like', $like)->orWhere('name', 'like', $like)->orWhere('data', 'like', $like));
    }

    private function key(array $c, array $data): string
    {
        $parts = [];
        $errors = [];
        foreach ($c['key'] as $k) {
            $parts[] = $v = (string) ($data[$k] ?? '');
            if (str_contains($v, '|') || ($v === '' && count($c['key']) === 1)) {
                $errors[$k][] = $v === '' ? 'This field is required.' : 'Do not use the character |.';
            }
        }
        $key = implode('|', $parts);
        if (! $errors && (mb_strlen($key) > 191 || trim($key, '|') === '')) {
            $errors[$c['key'][0]][] = 'The key is empty or too long.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $key;
    }

    private function columns(string $name, array $c, array $data, string $key, array $old = []): array
    {
        $all = $data + $old;
        $get = fn (?string $k) => $k !== null && is_scalar($all[$k] ?? null) && (string) $all[$k] !== '' ? (string) $all[$k] : null;
        $from = $get($c['from']);
        $to = $get($c['to']);
        if ($from !== null && $to !== null && $to < $from) {
            throw ValidationException::withMessages([$c['to'] => ['The end date is before the start date.']]);
        }
        $parent = $get($c['parent']);
        if ($parent !== null && ($c['fields'][$c['parent']]['ref'] ?? null) === $name) {
            $this->noCircle($name, $c['parent'], $key, $parent);
        }

        return ['name' => $get($c['name']) === null ? null : mb_substr($get($c['name']), 0, 255), 'parent_key' => $parent, 'effective_from' => $from, 'effective_to' => $to];
    }

    /** An organization cannot be below itself. */
    private function noCircle(string $name, string $field, string $key, string $parent): void
    {
        // one change of the tree at a time, so two changes cannot make a circle together
        $this->db()->table('master_records')->where('collection', $name)->orderBy('id')->lockForUpdate()->pluck('id');
        $up = $this->db()->table('master_records')->where('collection', $name)->pluck('parent_key', 'record_key')->mapWithKeys(fn ($p, $k) => [mb_strtolower($k) => $p]);
        $seen = [];
        for ($at = $parent; $at !== null && ! isset($seen[mb_strtolower($at)]); $at = $up[mb_strtolower($at)] ?? null) {
            if (mb_strtolower($at) === mb_strtolower($key)) {
                throw ValidationException::withMessages([$field => ['A record cannot be below itself.']]);
            }
            $seen[mb_strtolower($at)] = true;
        }
    }

    private function purpose(string $name, string $field): string
    {
        return 'master:'.$name.':'.$field;
    }

    private function seal(string $name, array $c, array $data, array $old): array
    {
        foreach ($c['fields'] as $k => $f) {
            if (! empty($f['secret']) && array_key_exists($k, $data)) {
                $data[$k] = $data[$k] === '' ? null : $this->sensitive->seal($this->purpose($name, $k), $data[$k]);
            } elseif (! empty($f['secret'])) {
                $data[$k] = $old[$k] ?? null;
            }
        }

        return $data;
    }

    /** Protected numbers are only shown as ••••1234. */
    private function view(object $row, array $c): array
    {
        $r = (array) $row;
        $r['data'] = $this->opened($row);
        if ($row->collection === '/bpjs_tk' && $row->status === 'Active' && ($row->effective_to ?? null) !== null && $row->effective_to < HrisTime::today()) {
            $r['status'] = 'Inactive';
        }
        if ($row->collection === JobProfile::POSITION) {
            // the job profile with the values of the old fields that were not saved again (15-12-2026)
            $r['data']['criteria'] = JobProfile::shown($r['data']);
        }
        foreach ($c['fields'] as $k => $f) {
            if (! empty($f['secret'])) {
                $x = $r['data'][$k] ?? null;
                $r['data'][$k] = request()->isMethod('GET') ? (empty($x['encrypted']) ? null : $this->sensitive->open($this->purpose($row->collection, $k), $x['encrypted'])) : SensitiveData::mask($x['last4'] ?? null, ! empty($x['encrypted']));
            }
        }

        return $r;
    }

    private function opened(object $row): array
    {
        return $this->vault->openJson(json_decode($row->data, true), SalaryVault::purpose('master_records.data', $row->collection.'|'.$row->record_key));
    }

    /** The data as JSON; the amounts of a salary master are encrypted. */
    private function sealed(string $name, string $key, array $v): string
    {
        $v = $this->vault->sealJson($v, SalaryVault::purpose('master_records.data', $name.'|'.$key), config('hris.salary_masters')[$name] ?? []);

        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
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
