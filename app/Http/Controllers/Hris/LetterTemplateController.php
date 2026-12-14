<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\LetterDetect;
use App\Services\Hris\LetterHtml;
use App\Services\Hris\LetterMerge;
use App\Services\Hris\SalaryService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Letter Templates (the user, 05-12-2026). HR uploads a Word format and names it; a process that needs a letter (a PCN, a
 * termination, a warning letter, a salary change) picks one of the Active formats of its kind and gets the letter filled
 * with the data of HRIS. The format is only the format. A format that printed a letter can no longer be deleted.
 * The menu is /letter_template; printing needs the rights to open the transaction, as the transaction itself.
 */
class LetterTemplateController extends HrisController
{
    private const MENU = '/letter_template';

    private const EMPLOYEE_MENU = '/personal_data_center';

    /** a process whose letters differ by a kind (the user, 05-12-2026): the master of the kinds and the field of the transaction */
    private const KINDS = ['PCN' => ['/pcn_type', 'tipe_pcn']];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private SensitiveData $sensitive, private SalaryVault $vault, private LetterMerge $merge)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $this->allow($request, self::MENU, $this->menus()['open']);
        $used = $this->db()->table('letter_prints')->selectRaw('template_id, count(*) as n')->groupBy('template_id')->pluck('n', 'template_id');

        return $this->ok($this->db()->table('letter_templates')->where('status', '<>', 'Deleted')->orderBy('process')->orderBy('name')->get()
            ->map(fn ($t) => $this->view($t) + ['printed' => (int) ($used[$t->id] ?? 0)]));
    }

    /**
     * The blanks of a format without merge fields, with the field suggested for each (the user, 05-12-2026: the system reads
     * the format and shows what it will fill before the format is saved). Nothing is saved here.
     */
    public function detect(Request $request)
    {
        $this->allow($request, self::MENU, $this->menus()['edit']);
        $v = $request->validate(['process' => $this->rules(true)['process'], 'content' => ['required', 'string']]);
        $content = $this->content($v['content']);

        $blanks = app(LetterDetect::class)->detect($content, $v['process']);
        $fields = LetterMerge::fields($v['process']);
        // the letter as it looks, with a place for every blank and the fields typed in the format (the user, 05-12-2026)
        $marked = $blanks ? app(LetterDetect::class)->place($content, array_combine(array_column($blanks, 'id'), array_map(fn ($b) => 'blank_'.$b['id'], $blanks))) : $content;
        $names = array_merge(array_keys($fields), array_map(fn ($b) => 'blank_'.$b['id'], $blanks));

        return $this->ok(['blanks' => $blanks, 'fields' => $fields,
            'html' => app(LetterHtml::class)->render($this->merge->fill($marked, LetterHtml::marks($names)), $fields)]);
    }

    /**
     * Preview (the user, 05-12-2026): the letter as it would be printed, with the fields chosen for the blanks, filled with the
     * data of a transaction or an employee the user may open, or with the names of the fields. Nothing is saved or printed.
     * A saved format is shown by its id; a new one by its file.
     */
    public function preview(Request $request)
    {
        $this->allow($request, self::MENU, $this->menus()['open']);
        $v = $request->validate(['process' => $this->rules(true)['process'], 'content' => ['nullable', 'required_without:template_id', 'string'],
            'template_id' => ['nullable', 'integer', 'min:1'], 'blanks' => ['nullable', 'array'], 'transaction_id' => ['nullable', 'integer', 'min:1'], 'employee_no' => ['nullable', 'string', 'max:30']]);
        $docx = ($v['content'] ?? '') !== '' ? $this->withBlanks($this->content($v['content']), $v) : $this->read($this->find((int) $v['template_id']));
        $fields = LetterMerge::fields($v['process']);
        $this->merge->check($docx, $v['process']);
        if (! empty($v['transaction_id']) || ! empty($v['employee_no'])) {
            $row = $this->source($request, $v);
            if (! in_array($v['process'], $this->processesOf($row->type), true)) {
                throw new HrisStop(422, 'TEMPLATE', 'This data is not of the process '.$v['process'].'.');
            }
            $values = $this->values($row, $this->user($request));
        } else {
            $values = array_map(fn ($l) => '«'.$l.'»', $fields);
        }

        return $this->ok(['html' => app(LetterHtml::class)->render($this->merge->fill($docx, LetterHtml::marked($values)), $fields),
            'content' => base64_encode($this->merge->fill($docx, $values)), 'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
    }

    /** the format with the fields the user chose for its blanks written in */
    private function withBlanks(string $content, array $v): string
    {
        $choice = array_filter((array) ($v['blanks'] ?? []), fn ($f) => (string) $f !== '');
        if (! $choice) {
            return $content;
        }
        $known = LetterMerge::fields($v['process']);
        foreach ($choice as $f) {
            if (! isset($known[$f])) {
                throw new HrisStop(422, 'FIELDS', 'The merge field '.$f.' is not known for '.$v['process'].'.');
            }
        }

        return app(LetterDetect::class)->place($content, $choice);
    }

    /** The merge fields of every process, to be shown on the screen. */
    public function fields(Request $request)
    {
        // the kinds of a process (PCN types) to choose for a format
        return $this->ok(array_map(fn ($c) => $c + ['kinds' => isset(self::KINDS[$c['process']]) ? $this->db()->table('master_records')->where('collection', self::KINDS[$c['process']][0])
            ->where('status', 'Active')->whereNotNull('name')->orderBy('name')->get(['record_key as code', 'name'])->all() : []], LetterMerge::catalog()));
    }

    public function store(Request $request)
    {
        $this->allow($request, self::MENU, $this->menus()['edit'], 'Add');
        $v = $request->validate($this->rules(true));
        $me = $this->user($request);
        $content = $this->withBlanks($this->content($v['content']), $v);
        $fields = $this->merge->check($content, $v['process']);
        $key = (string) Str::uuid();
        $disk = $this->disk();
        $disk->put($key, $this->sensitive->seal('letter:'.$key, base64_encode($content))['encrypted']);
        try {
            return $this->ok($this->atomic(function () use ($v, $me, $key, $content, $fields) {
                $this->sameName(trim($v['name']), $v['process'], $this->kind($v), null);
                $id = $this->db()->table('letter_templates')->insertGetId(['name' => trim($v['name']), 'process' => $v['process'], 'kind_code' => $this->kind($v), 'file_name' => $this->fileName($v['file_name']),
                    'size' => strlen($content), 'storage_key' => $key, 'content_hash' => $this->hash($content), 'note' => $v['note'] ?? null, 'status' => 'Draft',
                    'created_at' => HrisTime::now(), 'created_by' => $me->id]);
                $this->audit->add(['action' => 'Add', 'route' => self::MENU, 'record' => trim($v['name']), 'after' => ['process' => $v['process'], 'kind' => $this->kind($v), 'fields' => $fields]], $me);

                return $this->view($this->find($id)) + ['fields' => $fields];
            }), 201);
        } catch (\Throwable $e) {
            $disk->delete($key);
            throw $e;
        }
    }

    /** Name, process and note; a new file replaces the format. */
    public function update(Request $request, string $id)
    {
        $this->allow($request, self::MENU, $this->menus()['edit'], 'Edit');
        $v = $request->validate($this->rules(false) + ['version' => ['required', 'integer', 'min:1']]);
        $me = $this->user($request);
        $old = $this->find((int) $id);
        if ($old->status !== 'Draft') {
            throw new HrisStop(409, 'POSTED', 'Only a Draft format can be changed. Unpost it first (a format that printed letters cannot be unposted; add a new format instead).');
        }
        $values = ['name' => trim($v['name']), 'process' => $v['process'], 'kind_code' => $this->kind($v), 'note' => $v['note'] ?? null];
        $key = null;
        if (($v['content'] ?? '') !== '') {
            $content = $this->withBlanks($this->content($v['content']), $v);
            $fields = $this->merge->check($content, $v['process']);
            $key = (string) Str::uuid();
            $this->disk()->put($key, $this->sensitive->seal('letter:'.$key, base64_encode($content))['encrypted']);
            $values += ['file_name' => $this->fileName($v['file_name'] ?? $old->file_name), 'size' => strlen($content), 'storage_key' => $key, 'content_hash' => $this->hash($content)];
        } else {
            // the format that is kept must still fit the process
            $fields = $this->merge->check($this->read($old), $v['process']);
        }
        try {
            return $this->ok($this->atomic(function () use ($old, $v, $values, $me, $fields) {
                $this->sameName($values['name'], $values['process'], $values['kind_code'], (int) $old->id);
                $this->saveVersion('letter_templates', $old->id, $v['version'], $values, $me);
                $this->audit->add(['action' => 'Edit', 'route' => self::MENU, 'record' => $values['name'],
                    'before' => ['name' => $old->name, 'process' => $old->process, 'kind' => $old->kind_code, 'file_name' => $old->file_name], 'after' => ['process' => $values['process'], 'kind' => $values['kind_code'], 'fields' => $fields] + (isset($values['file_name']) ? ['file_name' => $values['file_name']] : [])], $me);

                return $this->view($this->find($old->id)) + ['fields' => $fields];
            }));
        } catch (\Throwable $e) {
            if ($key) {
                $this->disk()->delete($key);
            }
            throw $e;
        }
    }

    /** Active or Inactive; an Inactive format is not offered when printing. */
    public function status(Request $request, string $id)
    {
        $v = $request->validate(['status' => ['required', 'in:Active,Inactive'], 'version' => ['required', 'integer', 'min:1']]);
        $this->allow($request, self::MENU, $this->menus()['edit'], $v['status'] === 'Inactive' ? 'Delete' : 'Edit');
        $me = $this->user($request);
        $t = $this->find((int) $id);
        if ($t->status === 'Draft') {
            throw new HrisStop(409, 'DRAFT', 'A Draft format is made Active by Post.');
        }

        return $this->ok($this->atomic(function () use ($t, $v, $me) {
            if ($v['status'] === 'Active') {
                $this->sameName((string) $t->name, (string) $t->process, $t->kind_code, (int) $t->id);
            }
            $this->saveVersion('letter_templates', $t->id, $v['version'], ['status' => $v['status']], $me);
            $this->audit->add(['action' => 'Edit', 'route' => self::MENU, 'record' => $t->name, 'before' => ['status' => $t->status], 'after' => ['status' => $v['status']]], $me);

            return $this->view($this->find($t->id));
        }));
    }

    /**
     * Post (the user, 05-12-2026): a saved format is a Draft until it is checked and posted; only then it is offered by
     * Print Letter. Unpost brings it back to Draft to change it, only while it never printed a letter.
     */
    public function post(Request $request, string $id)
    {
        return $this->step($request, (int) $id, 'Post', 'Draft', 'Active');
    }

    public function unpost(Request $request, string $id)
    {
        return $this->step($request, (int) $id, 'Unpost', 'Active', 'Draft');
    }

    private function step(Request $request, int $id, string $button, string $from, string $to)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->allow($request, self::MENU, $this->menus()['edit'], $button);
        $me = $this->user($request);
        $t = $this->find($id);

        return $this->ok($this->atomic(function () use ($t, $v, $me, $button, $from, $to) {
            $this->db()->table('letter_templates')->where('id', $t->id)->lockForUpdate()->first(['id']);
            $now = $this->find($t->id);
            if ($now->status !== $from) {
                throw new HrisStop(409, 'STATUS', 'Only '.($from === 'Draft' ? 'a Draft' : 'an Active').' format can be '.strtolower($button).'ed.');
            }
            if ($button === 'Unpost' && $this->db()->table('letter_prints')->where('template_id', $t->id)->exists()) {
                throw new HrisStop(409, 'IN_USE', 'This format already printed letters, so it cannot be unposted. Set it Inactive and add a new format instead.');
            }
            // the format must still fit its process when it is posted
            $fields = $button === 'Post' ? $this->merge->check($this->read($now), $now->process) : null;
            $this->saveVersion('letter_templates', $t->id, $v['version'], ['status' => $to], $me);
            $this->audit->add(['action' => $button, 'route' => self::MENU, 'record' => $t->name, 'before' => ['status' => $from], 'after' => ['status' => $to] + ($fields !== null ? ['fields' => $fields] : [])], $me);

            return $this->view($this->find($t->id));
        }));
    }

    /** Only a format that never printed a letter; it is marked Deleted and its file stays stored. */
    public function destroy(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->allow($request, self::MENU, $this->menus()['edit'], 'Delete');
        $me = $this->user($request);
        $t = $this->find((int) $id);

        // any format may be deleted (the user, 05-12-2026: old formats should not pile up). The row stays as Deleted, so the
        // letters printed from it keep their record; the stored Word file is removed once the delete is saved.
        $out = $this->atomic(function () use ($t, $v, $me) {
            $this->db()->table('letter_templates')->where('id', $t->id)->lockForUpdate()->first(['id']);
            $printed = $this->db()->table('letter_prints')->where('template_id', $t->id)->count();
            $this->saveVersion('letter_templates', $t->id, $v['version'], ['status' => 'Deleted'], $me);
            $this->audit->add(['action' => 'Delete', 'route' => self::MENU, 'record' => $t->name, 'before' => ['process' => $t->process, 'status' => $t->status, 'file_name' => $t->file_name, 'letters_printed' => $printed]], $me);

            return ['id' => $t->id, 'printed' => $printed];
        });
        $this->disk()->delete($t->storage_key);

        return $this->ok($out);
    }

    /** The uploaded format as it is, as base64. */
    public function download(Request $request, string $id)
    {
        $this->allow($request, self::MENU, $this->menus()['open']);
        $t = $this->find((int) $id);

        return $this->ok($this->view($t) + ['content' => base64_encode($this->read($t))]);
    }

    /** The Active formats a transaction can print: those of its process. */
    public function choices(Request $request)
    {
        $row = $this->source($request, $request->validate($this->from()));

        $kind = $this->kindOf($row);

        return $this->ok($this->db()->table('letter_templates')->where('status', 'Active')->whereIn('process', $this->processesOf($row->type))
            ->where(fn ($q) => $q->whereNull('kind_code')->orWhere('kind_code', $kind ?? ''))
            ->orderBy('process')->orderBy('name')->get()->map(fn ($t) => $this->view($t)));
    }

    /** The letter of a transaction, filled with its data, as a .docx in base64. */
    public function print(Request $request)
    {
        $v = $request->validate($this->from() + ['template_id' => ['required', 'integer', 'min:1']]);
        $row = $this->source($request, $v);
        $t = $this->find((int) $v['template_id']);
        if ($t->status !== 'Active' || ! in_array($t->process, $this->processesOf($row->type), true) || ($t->kind_code !== null && $t->kind_code !== $this->kindOf($row))) {
            throw new HrisStop(422, 'TEMPLATE', 'This format is not an Active format of this kind of letter.');
        }
        $me = $this->user($request);
        $values = $this->values($row, $me);
        $out = $this->merge->fill($this->read($t), $values);
        $own = $row->type === LetterMerge::EMPLOYEE;
        $name = $this->fileName($t->name.' - '.($row->employee_no ?: $values['full_name']).($own ? '' : ' - '.($row->number ?? $row->id))).'.docx';
        $this->atomic(function () use ($t, $row, $me, $own) {
            $this->db()->table('letter_prints')->insert(['template_id' => $t->id, 'transaction_id' => $own ? null : $row->id, 'employee_id' => $row->employee_id, 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            $this->audit->add(['action' => 'Print', 'route' => $own ? self::EMPLOYEE_MENU : $row->type, 'record' => (string) ($own ? $row->employee_no : ($row->number ?? $row->id)), 'detail' => 'Letter: '.$t->name], $me);
        });

        return $this->ok(['file_name' => $name, 'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'content' => base64_encode($out)]);
    }

    /** @return array<string, string> the values of the merge fields */
    private function values(object $row, object $me): array
    {
        $own = $row->type === LetterMerge::EMPLOYEE;
        $data = $own ? [] : $this->vault->openJson(json_decode($row->data ?? '{}', true) ?: [], SalaryVault::purpose('transactions.data', $row->employee_id ?? ''));
        $e = $row->employee_id ? $this->db()->table('employees')->where('id', $row->employee_id)->first() : null;
        // a new employee that is not posted yet: the data of the form
        $e ??= (object) (array_intersect_key($data['profile'] ?? [], array_flip(['employee_no', 'full_name', 'company_code', 'department_code', 'job_title_code',
            'job_level_code', 'employee_type_code', 'physical_location_code', 'join_date'])) + ['employee_no' => '', 'full_name' => '', 'join_date' => null]);
        // the employee before a posted change, as it was saved when it was posted
        $before = $row->snapshot ? ($this->vault->openJson(json_decode($row->snapshot, true) ?: [], SalaryVault::purpose('transactions.snapshot', (int) $row->employee_id))['employee'] ?? []) : [];
        $was = (object) ($before + (array) $e);
        $name = function (string $collection, ?string $code) {
            if ($code === null || $code === '') {
                return '';
            }

            return (string) ($this->db()->table('master_records')->where('collection', $collection)->where('record_key', $code)->value('name') ?? $code);
        };
        $org = fn (object $x) => ['company' => $name('/perusahaan', $x->company_code ?? null), 'organization' => $name('/department', $x->department_code ?? null),
            'job_title' => $name('/posisi', $x->job_title_code ?? null), 'job_level' => $name('/tingkat_jabatan', $x->job_level_code ?? null),
            'employee_type' => $name('/tipe_karyawan', $x->employee_type_code ?? null), 'location' => $name('/lokasi', $x->physical_location_code ?? null)];
        $d = fn (string $k) => LetterMerge::date($data[$k] ?? null);
        $out = ['employee_no' => (string) $e->employee_no, 'full_name' => (string) $e->full_name] + $org($e) + [
            'join_date' => LetterMerge::date($e->join_date), 'transaction_no' => (string) ($row->number ?? ''), 'effective_date' => LetterMerge::date($row->effective_date ?? $row->transaction_date),
            'description' => (string) ($data['deskripsi'] ?? $data['catatan'] ?? $row->description ?? ''), 'letter_date' => LetterMerge::date(HrisTime::today()), 'printed_by' => (string) ($me->name ?? ''),
        ];
        if ($row->type === '/employee_movement') {
            $after = ['company_code' => $data['after_company'] ?? null, 'department_code' => $data['after_department'] ?? null, 'job_title_code' => $data['after'] ?? null,
                'job_level_code' => $data['after_level'] ?? null, 'employee_type_code' => $data['after_type'] ?? null, 'physical_location_code' => $data['after_location'] ?? null,
                'payroll_location_code' => $data['after_payroll_location'] ?? null];
            // a part that the PCN does not change stays as it was
            $new = $org((object) (array_filter($after, fn ($x) => $x !== null && $x !== '') + (array) $was));
            foreach ($org($was) as $k => $x) {
                $out['old_'.$k] = $x;
                $out['new_'.$k] = $new[$k];
            }
            $out += ['pcn_type' => $name('/pcn_type', $data['tipe_pcn'] ?? null), 'location_start_date' => $d('tanggal_awal_lokasi_fisik'), 'contract_start' => $d('kontrak_mulai'),
                'contract_end' => $d('kontrak_selesai'), 'contract_months' => (string) ($data['kontrak_bulan'] ?? ''), 'acting_months' => (string) ($data['acting_bulan'] ?? ''), 'acting_end' => $d('acting_selesai')];
            $out += $this->pcnSalary($row, $me);
        } elseif ($row->type === '/employee_termination') {
            $out += ['termination_reason' => $name('/__terminasi', $data['kode_terminasi'] ?? null), 'submission_date' => $d('tanggal_pengajuan'), 'last_working_date' => $d('tanggal_kerja_terakhir')];
        } elseif ($row->type === '/trn_pelanggaran') {
            $out += ['warning_level' => $name('/tingkat_peringatan', $data['kode_peringatan'] ?? null), 'violation' => $name('/pelanggaran', $data['kode_pelanggaran'] ?? null),
                'warning_date' => $d('tanggal_peringatan'), 'valid_from' => $d('tanggal_mulai'), 'valid_to' => $d('tanggal_akhir')];
        } elseif ($row->type === '/trn_personal_salary') {
            $out += ['new_salary' => LetterMerge::money(isset($data['upah_baru']) ? (string) $data['upah_baru'] : null)];
        } elseif ($row->type === config('hris_new_employee.type')) {
            $p = $data['profile'] ?? [];
            $out += ['start_date' => LetterMerge::date($p['start_date'] ?? null), 'contract_start' => LetterMerge::date($p['contract_start'] ?? null),
                'contract_end' => LetterMerge::date($p['contract_end'] ?? null), 'point_of_hire' => $name('/provinsi', $p['point_of_hire_code'] ?? null)];
        } elseif (! $own) {
            // any other transaction: the fields of its form, a code as the name of its master
            foreach ((($this->schema->transaction($row->type) ?? [])['fields'] ?? []) as $k => $f) {
                $x = $data[$k] ?? null;
                if (($f['type'] ?? '') === 'items' || is_array($x)) {
                    continue;
                }
                $out[$k] = match ($f['type'] ?? '') {
                    'ref' => $name((string) ($f['ref'] ?? ''), $x === null ? null : (string) $x),
                    'date' => LetterMerge::date($x === null ? null : (string) $x),
                    'money' => LetterMerge::money($x === null ? null : (string) $x),
                    'bool' => $x ? 'Yes' : 'No',
                    default => (string) ($x ?? ''),
                };
            }
        } else {
            $end = $e->resign_date ?? null;
            $out += ['birth_place' => (string) ($e->birth_place ?? ''), 'birth_date' => LetterMerge::date($e->birth_date ?? null), 'resign_date' => LetterMerge::date($end),
                'years_of_service' => $this->service($e->join_date ?? null, $end ?? HrisTime::today()), 'employment_status' => (string) ($e->employment_status ?? '')];
        }

        return $out;
    }

    /**
     * The basic salary before and after a PCN (the user, 05-12-2026: Remunerasi of the SK Mutasi from HRIS): from the Salary Change
     * of the same employee and transaction date, which is approved and posted with the PCN. Without one, the salary stays as it is.
     * Only for a user who may open Salary Changes; for others the fields stay empty.
     */
    private function pcnSalary(object $row, object $me): array
    {
        $sk = $this->schema->transaction('/trn_personal_salary');
        if (! $sk || ! $this->access->canOpen($me, $sk['menus']['open']) || ! $row->employee_id) {
            return ['old_salary' => '', 'new_salary' => ''];
        }
        $id = $this->db()->table('transactions')->where('type', '/trn_personal_salary')->where('employee_id', $row->employee_id)->where('transaction_date', $row->transaction_date)
            ->whereNotIn('status', ['Canceled', 'Rejected', 'Deleted'])->orderByDesc('id')->value('id');
        $line = $id ? $this->db()->table('transaction_lines')->where('transaction_id', $id)->where('item_code', config('hris.basic_items')[0])->orderBy('line_no')->first() : null;
        if ($line) {
            $open = fn (string $c) => $this->vault->open(SalaryVault::purpose('transaction_lines.'.$c, (int) $row->employee_id), $line->{$c.'_encrypted'});

            return ['old_salary' => LetterMerge::money($open('previous_amount')), 'new_salary' => LetterMerge::money($open('amount'))];
        }
        $now = LetterMerge::money(app(SalaryService::class)->at((int) $row->employee_id, (string) ($row->effective_date ?? $row->transaction_date))['basic']);

        return ['old_salary' => $now, 'new_salary' => $now];
    }

    /** The transaction, if the user may open it. */
    private function transaction(Request $request, int $id): object
    {
        $missing = new HrisStop(404, 'NOT_FOUND', 'This transaction is not found.');
        $type = $this->db()->table('transactions')->where('id', $id)->value('type') ?? throw $missing;
        // a kind without a Letter Process yet simply offers no format
        // a new employee has its own menu, not a transaction schema
        $menus = $type === config('hris_new_employee.type') ? $this->schema->menus($type) : (($this->schema->transaction($type) ?? throw $missing)['menus']);
        $this->allow($request, $type, $menus['open']);

        return $this->scope->transactions($this->user($request))->where('transactions.id', $id)->first(['transactions.*', 'employees.employee_no']) ?? throw $missing;
    }

    /**
     * Mass Salary Changes (the user, 11-12-2026): one letter per employee of the SK, with the formats of Salary Change. The
     * employee must be in the SK and in the data scope; New basic salary is the basic salary of that employee in the SK.
     */
    private function massLetter(Request $request, int $id, string $no): object
    {
        $this->allow($request, SalaryService::MASS, $this->schema->transaction(SalaryService::TYPE)['menus']['open']);
        $missing = new HrisStop(404, 'NOT_FOUND', 'This employee is not in this Mass Salary Changes.');
        $t = $this->db()->table('transactions')->where('id', $id)->first() ?? throw $missing;
        $e = $this->scope->employees($this->user($request))->join('transaction_employees as m', 'm.employee_id', '=', 'employees.id')->where('m.transaction_id', $id)
            ->where('employees.employee_no', $no)->first(['employees.id', 'employees.employee_no']) ?? throw $missing;
        $line = $this->db()->table('transaction_lines')->where('transaction_id', $id)->where('employee_id', $e->id)->where('item_code', config('hris.basic_items')[0])->first();
        $basic = $line ? $this->vault->open(SalaryVault::purpose('transaction_lines.amount', (int) $e->id), $line->amount_encrypted) : null;

        return (object) ['type' => SalaryService::TYPE, 'id' => $t->id, 'employee_id' => $e->id, 'employee_no' => $e->employee_no, 'number' => $t->number,
            'data' => json_encode(['upah_baru' => $basic, 'deskripsi' => $t->description]), 'snapshot' => null, 'effective_date' => $t->effective_date,
            'transaction_date' => $t->transaction_date, 'description' => $t->description];
    }

    /** a transaction, or an employee for the letters of Employee Data (Surat Keterangan Kerja and the like) */
    private function from(): array
    {
        return ['transaction_id' => ['nullable', 'required_without:employee_no', 'integer', 'min:1'], 'employee_no' => ['nullable', 'required_without:transaction_id', 'string', 'max:30']];
    }

    private function source(Request $request, array $v): object
    {
        if (! empty($v['transaction_id']) && $this->db()->table('transactions')->where('id', (int) $v['transaction_id'])->value('type') === SalaryService::MASS) {
            return $this->massLetter($request, (int) $v['transaction_id'], (string) ($v['employee_no'] ?? ''));
        }
        if (! empty($v['transaction_id'])) {
            return $this->transaction($request, (int) $v['transaction_id']);
        }
        $this->allow($request, self::EMPLOYEE_MENU, $this->schema->menus(self::EMPLOYEE_MENU)['open']);
        $e = $this->scope->employees($this->user($request))->where('employees.employee_no', $v['employee_no'])->first(['employees.id', 'employees.employee_no'])
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');

        return (object) ['type' => LetterMerge::EMPLOYEE, 'id' => null, 'employee_id' => $e->id, 'employee_no' => $e->employee_no, 'number' => null, 'data' => null,
            'snapshot' => null, 'effective_date' => null, 'transaction_date' => null, 'description' => null];
    }

    /** "5 years 3 months" from the join date to the date */
    private function service(?string $from, string $to): string
    {
        if (! $from || $from > $to) {
            return '';
        }
        $i = (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to));

        return trim(($i->y ? $i->y.' years ' : '').$i->m.' months');
    }

    /** @return string[] */
    private function processesOf(string $type): array
    {
        return array_keys(array_filter(LetterMerge::processes(), fn ($t) => $t === $type));
    }

    private function rules(bool $new): array
    {
        return [
            'name' => ['required', 'string', 'max:150', 'regex:/\S/'],
            'process' => ['required', 'string', Rule::in(array_keys(LetterMerge::processes()))],
            'file_name' => [$new ? 'required' : 'nullable', 'string', 'max:200'],
            'content' => [$new ? 'required' : 'nullable', 'string'],
            'note' => ['nullable', 'string', 'max:500'],
            // id of a blank => the merge field chosen for it (see detect)
            'kind_code' => ['nullable', 'string', 'max:50'],
            'blanks' => ['nullable', 'array', 'max:500'],
            'blanks.*' => ['nullable', 'string', 'max:60'],
        ];
    }

    private function content(string $base64): string
    {
        $c = base64_decode($base64, true);
        if ($c === false || $c === '') {
            throw new HrisStop(422, 'FILE', 'Choose a Word file (.docx).');
        }

        return $c;
    }

    private function read(object $t): string
    {
        $c = base64_decode((string) $this->sensitive->open('letter:'.$t->storage_key, $this->disk()->get($t->storage_key)), true);
        if ($c === false || ! hash_equals($t->content_hash, $this->hash($c))) {
            throw new HrisStop(500, 'DAMAGED', 'The file of this format was changed or is damaged.');
        }

        return $c;
    }

    private function find(int $id): object
    {
        return $this->db()->table('letter_templates')->where('id', $id)->where('status', '<>', 'Deleted')->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This format is not found.');
    }

    private function view(object $t): array
    {
        return ['id' => $t->id, 'version' => $t->version, 'name' => $t->name, 'process' => $t->process, 'kind_code' => $t->kind_code ?? null,
            'kind' => ($t->kind_code ?? null) !== null && isset(self::KINDS[$t->process]) ? ($this->db()->table('master_records')->where('collection', self::KINDS[$t->process][0])->where('record_key', $t->kind_code)->value('name') ?? $t->kind_code) : null,
            'file_name' => $t->file_name, 'size' => $t->size,
            'note' => $t->note, 'status' => $t->status, 'created_at' => $t->created_at, 'updated_at' => $t->updated_at];
    }

    /** the kind chosen for a format: a code of the master of its process, or null for every kind */
    /**
     * The same format twice (the user, 14-12-2026): one Draft or Active format per name, process and kind (the name without
     * case and spaces). Inactive and deleted formats do not count; a format never conflicts with itself.
     */
    private function sameName(string $name, string $process, ?string $kind, ?int $self): void
    {
        $norm = fn (?string $x) => mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $x)) ?? '');
        $other = $this->db()->table('letter_templates')->whereIn('status', ['Draft', 'Active'])->where('process', $process)
            ->when($kind === null || $kind === '', fn ($q) => $q->where(fn ($w) => $w->whereNull('kind_code')->orWhere('kind_code', '')), fn ($q) => $q->where('kind_code', $kind))
            ->when($self, fn ($q) => $q->where('id', '<>', $self))->lockForUpdate()->get(['id', 'name', 'status'])
            ->first(fn ($t) => $norm($t->name) === $norm($name));
        if ($other) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => ['The same record already exists (name, process and kind: format #'.$other->id.', '.$other->status.'). Change that format instead.']]);
        }
    }

    private function kind(array $v): ?string
    {
        $k = trim((string) ($v['kind_code'] ?? ''));
        if ($k === '' || ! isset(self::KINDS[$v['process']])) {
            return null;
        }
        $code = $this->kindCode(self::KINDS[$v['process']][0], $k);

        return $code ?? throw new HrisStop(422, 'KIND', 'This type is not an Active record of the master '.self::KINDS[$v['process']][0].'.');
    }

    /** the code of a master record, by its code or its name (a transaction keeps the name) */
    private function kindCode(string $collection, string $v): ?string
    {
        $rows = $this->db()->table('master_records')->where('collection', $collection)->where('status', 'Active')
            ->where(fn ($q) => $q->where('record_key', $v)->orWhere('name', $v))->get(['record_key', 'name']);

        return ($rows->firstWhere('record_key', $v) ?? $rows->first(fn ($r) => mb_strtolower((string) $r->name) === mb_strtolower($v)) ?? $rows->first())?->record_key;
    }

    /** the kind of a transaction (its PCN type), as a code; null when its process has no kinds */
    private function kindOf(object $row): ?string
    {
        foreach (self::KINDS as $process => [$collection, $field]) {
            if (LetterMerge::processes()[$process] === $row->type) {
                $data = $this->vault->openJson(json_decode($row->data ?? '{}', true) ?: [], SalaryVault::purpose('transactions.data', $row->employee_id ?? ''));
                $v = trim((string) ($data[$field] ?? ''));

                return $v === '' ? null : $this->kindCode($collection, $v);
            }
        }

        return null;
    }

    private function menus(): array
    {
        return $this->schema->menus(self::MENU);
    }

    private function hash(string $c): string
    {
        return hash_hmac('sha256', $c, 'letter|'.config('hris.hash_key'));
    }

    /** no folders or control characters in a name that is shown or saved */
    private function fileName(string $n): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]+/u', ' ', $n)) ?: 'letter', 0, 180);
    }

    private function disk()
    {
        return Storage::build(['driver' => 'local', 'root' => storage_path('hris-files'), 'throw' => true]);
    }
}
