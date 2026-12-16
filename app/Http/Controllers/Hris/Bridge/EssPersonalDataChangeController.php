<?php

namespace App\Http\Controllers\Hris\Bridge;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hris\EmployeeRecordController;
use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\AttachmentStore;
use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PdcChange;
use App\Services\Hris\SensitiveData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Profile changes from ESS (the user, 11-12-2026, option A): the ESS app sends what the employee changed, server to server
 * with X-Service-Key, and HRIS keeps it as a Personal Data Change that HR approves and posts. The same request, rules and
 * "one open request per employee" as Personal Data Center; a change is added to an open request. Source menu "ESS".
 * Spec: docs/api/ess-personal-data-changes.md. Errors: {error: {code, message, fields}}.
 */
class EssPersonalDataChangeController extends Controller
{
    /** the personal fields an employee may change in ESS: ESS name => column */
    private const PERSONAL = ['phone_1' => 'phone_1', 'phone_2' => 'phone_2', 'home_phone' => 'home_phone', 'personal_email' => 'personal_email',
        'id_card_address' => 'id_card_address', 'domicile_address' => 'domicile_address', 'postal_code' => 'postal_code',
        'marital_status_code' => 'marital_status_code', 'religion_code' => 'religion_code'];

    /** ESS section => section of HRIS (lists) */
    private const LISTS = ['family' => 'family', 'education' => 'education', 'work_experience' => 'job_experience', 'job_experience' => 'job_experience',
        'emergency_contact' => 'emergency', 'emergency' => 'emergency', 'id_card' => 'id_card'];

    private const BANK = ['bank_account', 'bank'];

    /** the most files with one request */
    private const FILES = 3;

    public function __construct(private PdcChange $pdc, private AuditService $audit, private SensitiveData $sensitive, private AttachmentStore $files)
    {
    }

    public function store(Request $request)
    {
        $v = validator($request->all(), [
            'employee_no' => ['required', 'string', 'max:30'],
            'requested_by' => ['required', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:500'],
            'changes' => ['required', 'array', 'min:1', 'max:50'],
            'changes.*.section' => ['required', 'string', 'max:50'],
            'changes.*.action' => ['required', 'in:add,edit,delete'],
            'changes.*.row_id' => ['nullable', 'integer', 'min:1'],
            'changes.*.field' => ['nullable', 'string', 'max:50'],
            'changes.*.new_value' => ['nullable'],
            'changes.*.row' => ['nullable', 'array', 'max:30'],
            // the proof of the change (a family card, a marriage certificate): PDF, JPG or PNG, kept as files of the employee (team Evan, 16-12-2026)
            'attachments' => ['nullable', 'array', 'max:'.self::FILES],
            'attachments.*.name' => ['required', 'string', 'max:200'],
            'attachments.*.content' => ['required', 'string'],
        ]);
        if ($v->fails()) {
            return $this->error(422, 'INVALID', 'Check the fields.', $v->errors()->toArray());
        }
        $in = $v->validated();
        $app = (string) config('hris_bridge.service_app', 'api-employee-self-service');
        $kept = [];
        try {
            $out = DB::connection('hris')->transaction(function () use ($in, $app, &$kept) {
                $db = DB::connection('hris');
                $e = $db->table('employees')->where('employee_no', $in['employee_no'])->lockForUpdate()->first();
                if (! $e || $e->employment_status !== 'Active') {
                    throw new HrisStop(404, 'EMPLOYEE', 'This employee is not found or not active.');
                }
                // self-service: an employee sends the changes of the own profile
                if ($in['requested_by'] !== $in['employee_no']) {
                    throw new HrisStop(403, 'NOT_OWN', 'An employee can only change the own profile in ESS.');
                }
                $items = [];
                $errors = [];
                $personal = [];
                $at = [];
                foreach ($in['changes'] as $i => $c) {
                    try {
                        $section = $c['section'];
                        // a PTKP change requested by the employee (the user, 15-12-2026): HR approves it and it counts from 1 January of the next year
                        if ($section === 'ptkp' || ($section === 'personal' && ($c['field'] ?? '') === 'ptkp')) {
                            if ($c['action'] !== ($section === 'ptkp' ? 'add' : 'edit')) {
                                $errors["changes.$i.action"] = ['A PTKP change is sent as a new PTKP (section ptkp, action add).'];

                                continue;
                            }
                            $code = $section === 'ptkp' ? ($c['row']['code'] ?? '') : ($c['new_value'] ?? '');
                            $items[] = ['menu' => 'ESS'] + app(EmployeeRecordController::class)->pdcItem($e, 'PTKP', 'add', null, null,
                                ['code' => is_scalar($code) ? (string) $code : '', 'effective_from' => ((int) substr(HrisTime::today(), 0, 4) + 1).'-01-01']);

                            continue;
                        }
                        if ($section === 'personal') {
                            $field = (string) ($c['field'] ?? '');
                            if ($c['action'] !== 'edit') {
                                $errors["changes.$i.action"] = ['A personal field can only be edited.'];
                            } elseif (! isset(self::PERSONAL[$field])) {
                                $errors["changes.$i.field"] = [array_key_exists($field, config('hris_employee.fields')) || in_array($field, ['company_code', 'department_code', 'job_title_code', 'job_level_code',
                                    'employee_type_code', 'physical_location_code', 'payroll_location_code', 'join_date', 'resign_date', 'base_salary', 'salary', 'ptkp', 'tax_number', 'bpjs'], true)
                                    ? 'This field is changed by HR in HRIS (PCN, salary, termination, tax or BPJS), not in ESS.' : 'This field is not known.'];
                            } elseif (array_key_exists(self::PERSONAL[$field], $personal)) {
                                $errors["changes.$i.field"] = ['This field is sent twice.'];
                            } else {
                                $personal[self::PERSONAL[$field]] = is_scalar($c['new_value'] ?? null) || ($c['new_value'] ?? null) === null ? (string) ($c['new_value'] ?? '') : [];
                                $at[self::PERSONAL[$field]] = $i;
                            }

                            continue;
                        }
                        $op = ['add' => 'add', 'edit' => 'edit', 'delete' => 'remove'][$c['action']];
                        $row = $op === 'remove' ? [] : (array) ($c['row'] ?? []);
                        if ($op !== 'add' && empty($c['row_id'])) {
                            $errors["changes.$i.row_id"] = ['Give the row to '.$c['action'].'.'];

                            continue;
                        }
                        if (isset(self::LISTS[$section])) {
                            $s = self::LISTS[$section];
                            $d = $op === 'add' ? null : $db->table('employee_details')->where('employee_id', $e->id)->where('section', $s)->where('id', $c['row_id'])->where('is_active', true)->lockForUpdate()->first();
                            if ($op !== 'add' && ! $d) {
                                $errors["changes.$i.row_id"] = ['This row is not found.'];

                                continue;
                            }
                            $items[] = ['menu' => 'ESS'] + $this->pdc->detailItem($e, $op, $s, $d, $row);
                        } elseif (in_array($section, self::BANK, true)) {
                            $r = $op === 'add' ? null : $db->table('employee_bank_accounts')->where('employee_id', $e->id)->where('id', $c['row_id'])->whereNull('deleted_at')->first();
                            if ($op !== 'add' && ! $r) {
                                $errors["changes.$i.row_id"] = ['This bank account is not found.'];

                                continue;
                            }
                            $items[] = ['menu' => 'ESS'] + app(EmployeeRecordController::class)->pdcItem($e, 'BANK', $op, $r?->id, $r?->version, $row);
                        } else {
                            $errors["changes.$i.section"] = ['This part of the profile is changed by HR in HRIS, not in ESS.'];
                        }
                    } catch (ValidationException $x) {
                        foreach ($x->errors() as $k => $m) {
                            $errors["changes.$i.$k"] = $m;
                        }
                    } catch (HrisStop $x) {
                        $errors["changes.$i"] = [$x->getMessage()];
                    }
                }
                if ($personal) {
                    try {
                        foreach ($this->pdc->employeeItems($e, $personal) as $it) {
                            $items[] = ['menu' => 'ESS'] + $it;
                        }
                    } catch (ValidationException $x) {
                        foreach ($x->errors() as $k => $m) {
                            $errors[isset($at[$k]) ? 'changes.'.$at[$k].'.new_value' : "changes.$k"] = $m;
                        }
                    }
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                if (! $items) {
                    throw ValidationException::withMessages(['changes' => ['Nothing is different from the data in HRIS.']]);
                }
                $user = $db->table('users')->where('employee_no', $in['requested_by'])->where('status', 'Active')->value('id');
                $actor = (object) ['id' => $user, 'user_id' => 'ESS:'.$in['requested_by'], 'name' => 'ESS ('.$app.')'];
                $note = trim((string) ($in['note'] ?? ''));
                $document = null;
                foreach ($in['attachments'] ?? [] as $f) {
                    [$content, $type] = $this->files->checked($f['content']);
                    $a = $this->files->save('employee', (int) $e->id, (int) $e->id, AttachmentStore::PDC, $f['name'], $content, $type, $user);
                    $kept[] = $a->storage_key;
                    $document = PdcChange::documents($document, self::document($f['name'], strlen($content), (int) $a->id));
                }
                $r = $this->pdc->request($e, $items, $actor, 'Changed in ESS by '.$in['requested_by'].' (app '.$app.')'.($note === '' ? '.' : ': '.$note), HrisTime::today(), $document);
                $this->audit->add(['action' => 'Add', 'route' => PdcChange::MENU, 'record' => $r->number.' '.$e->employee_no,
                    'detail' => 'ESS '.$in['requested_by'].' via '.$app.': '.implode(', ', array_map(fn ($c) => $c['field'] === '__employee' ? $c['column'] : ($c['section'] ?? $c['kind']).' '.$c['op'], $items))], $actor);

                return ['number' => $r->number, 'status' => $db->table('personal_data_changes')->where('id', $r->id)->value('status')];
            });
        } catch (Throwable $x) {
            // nothing is kept of a refused request, its files neither
            array_map(AttachmentStore::forget(...), $kept);
            if ($x instanceof ValidationException) {
                return $this->error(422, 'INVALID', 'Check the fields.', $x->errors());
            }
            if ($x instanceof HrisStop) {
                return $this->error($x->status, $x->errorCode, $x->getMessage());
            }
            throw $x;
        }

        return response()->json($out, 201, ['Cache-Control' => 'no-store']);
    }

    /** The requests of one employee with their status and changes; card and account numbers masked. */
    public function index(Request $request)
    {
        $v = validator($request->query(), ['employee_no' => ['required', 'string', 'max:30']]);
        if ($v->fails()) {
            return $this->error(422, 'INVALID', 'Check the fields.', $v->errors()->toArray());
        }
        $e = DB::connection('hris')->table('employees')->where('employee_no', $request->query('employee_no'))->first(['id', 'employee_no']);
        if (! $e) {
            return $this->error(404, 'EMPLOYEE', 'This employee is not found.');
        }
        $rows = DB::connection('hris')->table('personal_data_changes')->where('employee_id', $e->id)->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(function ($r) use ($e) {
            $items = json_decode((string) $this->sensitive->open('personal_data_change:'.$e->id, $r->changes_encrypted), true) ?: [];

            return ['number' => $r->number, 'status' => $r->status, 'request_date' => $r->request_date, 'effective_date' => $r->effective_date, 'reason' => $r->reason,
                'documents' => self::documentNames($r->document),
                'changes' => array_map(fn ($c) => in_array($c['field'], ['__employee', '__detail', '__row'], true) ? $this->pdc->shown($c)
                    : ($c['field'] === '__idcard' ? ['field' => '__idcard', 'type' => $c['type'] ?? '', 'from' => SensitiveData::mask(substr((string) $c['from'], -4), true), 'to' => SensitiveData::mask(substr((string) $c['to'], -4), true)]
                        : ['field' => $c['field'], 'from' => $c['from'], 'to' => $c['to']]), $items)];
        })->all()], 200, ['Cache-Control' => 'no-store']);
    }

    /** "name · size · #id", as the upload fields of the screens keep a file; a short name, so three files fit the column */
    private static function document(string $name, int $size, int $id): string
    {
        $name = trim(preg_replace('/[\s·#]+/u', ' ', AttachmentStore::name($name)));
        $ext = mb_strlen((string) pathinfo($name, PATHINFO_EXTENSION)) <= 4 ? '.'.pathinfo($name, PATHINFO_EXTENSION) : '';
        $name = mb_strlen($name) > 45 ? mb_substr($name, 0, 45 - mb_strlen($ext)).$ext : $name;

        return $name.' · '.($size >= 1048576 ? round($size / 1048576, 1).' MB' : max(1, (int) round($size / 1024)).' KB').' · #'.$id;
    }

    /** @return list<string> the names of the files of a request, without their ids */
    private static function documentNames(?string $document): array
    {
        return array_values(array_filter(array_map(fn ($d) => trim(explode(' · ', $d)[0]), explode(' | ', (string) $document)), fn ($n) => $n !== ''));
    }

    private function error(int $status, string $code, string $message, array $fields = [])
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message, 'fields' => (object) $fields]], $status, ['Cache-Control' => 'no-store']);
    }
}
