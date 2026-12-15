<?php

namespace App\Http\Controllers\Hris\Bridge;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hris\HrisStop;
use App\Http\Controllers\Hris\NewEmployeeController;
use App\Services\Hris\AccessService;
use App\Services\Hris\Bridge\RecruitmentNewEmployee;
use App\Services\Hris\NewEmployeeService;
use App\Services\Hris\Recruitment\PlacementCheck;
use App\Services\Hris\SchemaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The calls the recruitment portal made to the old api-hris, answered by HRIS New Employee (the user, 04-12-2026):
 * POST new_employee_form_validation_stage_1 / _2 check the candidate, POST new_employee_form saves the draft (Open, then HR
 * approves and posts it in HRIS as any new employee), GET new_employee/{id} gives its state. The answers keep the old shape:
 * {success, message, errors|data}, 400 when the data is refused. New Employee itself is not changed.
 */
class RecruitmentBridgeController extends Controller
{
    public function __construct(private RecruitmentNewEmployee $map, private NewEmployeeService $service, private AccessService $access, private SchemaService $schema)
    {
    }

    public function stage(Request $request, string $stage)
    {
        $type = config('hris_new_employee.type');
        if (! $this->access->canUse($request->attributes->get('hris_user'), $this->schema->menus($type)['edit'], 'Add')) {
            return $this->refused('You have no access to New Employee in HRIS.', null, 403);
        }
        try {
            $this->service->check($this->map->map($request->all()), [], $request->attributes->get('hris_user'), null);
        } catch (ValidationException $e) {
            return $this->refused("Stage $stage data is not valid", self::portalErrors($e->errors()));
        }

        return response()->json(['success' => true, 'message' => "Stage $stage data is valid"]);
    }

    /** The HRIS settings a C&B proposal's placement still misses ({problems: []} = HRIS takes it); nothing is saved. */
    public function placement(Request $request, PlacementCheck $check)
    {
        $v = $request->validate(['kode_perusahaan' => ['required', 'string', 'max:30'], 'kode_lokasi_payroll' => ['required', 'string', 'max:30'],
            'kode_tingkat_jabatan' => ['required', 'string', 'max:30'], 'kode_template_gaji' => ['required', 'string', 'max:30'],
            'tanggal_berlaku' => ['required', 'date_format:Y-m-d'], 'kode_lokasi' => ['nullable', 'string', 'max:30'], 'kode_department' => ['nullable', 'string', 'max:50'],
            'kode_posisi' => ['nullable', 'string', 'max:50'], 'kode_tipe_karyawan' => ['nullable', 'array', 'max:5'], 'kode_tipe_karyawan.*' => ['string', 'max:30']]);

        return response()->json(['success' => true, 'data' => ['problems' => $check->problems(['company' => $v['kode_perusahaan'],
            'payroll_location' => $v['kode_lokasi_payroll'], 'location' => (string) ($v['kode_lokasi'] ?? ''), 'department' => (string) ($v['kode_department'] ?? ''),
            'job_title' => (string) ($v['kode_posisi'] ?? ''), 'level' => $v['kode_tingkat_jabatan'], 'types' => array_values($v['kode_tipe_karyawan'] ?? []),
            'template' => $v['kode_template_gaji'], 'date' => $v['tanggal_berlaku']], $request->attributes->get('hris_user'))]]);
    }

    public function store(Request $request)
    {
        $data = $this->map->map($request->all());
        // the same transfer sent again (a time-out on the portal side) gives the same draft
        $hash = md5(json_encode([$request->attributes->get('hris_user')->id, $request->all()]));
        $id = substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-a'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
        $answer = $this->call($request, 'store', ['request_id' => $id, 'data' => $data]);
        if ($answer instanceof JsonResponse) {
            return $answer;
        }

        return response()->json(['success' => true, 'message' => 'Save new employee successful', 'data' => ['id' => $answer['id'], 'number' => $answer['number'] ?? null]]);
    }

    public function show(Request $request, string $id)
    {
        if (! ctype_digit($id)) {
            return $this->refused('New employee not found');
        }
        $answer = $this->call($request, 'show', [], $id);
        if ($answer instanceof JsonResponse) {
            return $answer;
        }
        $status = match ($answer['status']) { 'Approved', 'Posted' => 'approved', 'Canceled' => 'canceled', default => 'open' };

        return response()->json(['success' => true, 'data' => ['id' => $answer['id'], 'status' => $status, 'hris_status' => $answer['status'],
            'number' => $answer['number'] ?? null, 'employee_no' => $answer['employee_no'] ?? null]]);
    }

    /** New Employee as HR would use it, with the rights of the HRIS user of the token. */
    private function call(Request $request, string $method, array $body, ?string $id = null): array|JsonResponse
    {
        $inner = Request::create('/hris-api/new-employees'.($id ? "/$id" : ''), $method === 'store' ? 'POST' : 'GET', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
        $inner->attributes->add($request->attributes->all());
        $inner->setJson(new \Symfony\Component\HttpFoundation\InputBag($body));
        try {
            $response = $id === null ? app(NewEmployeeController::class)->store($inner) : app(NewEmployeeController::class)->show($inner, $id);
        } catch (ValidationException $e) {
            return $this->refused('New employee data is not valid', self::portalErrors($e->errors()));
        } catch (HrisStop $e) {
            return $this->refused($e->status === 404 ? 'New employee not found' : $e->getMessage(), null, $e->status === 403 ? 403 : 400);
        }

        return $response->getData(true)['data'];
    }

    /** HRIS's part of the mapped data => the portal's section (the keys of the old api-hris answer) */
    private const SECTIONS = ['profile' => 'employee_profile', 'lists.family' => 'family', 'lists.education' => 'formal_education',
        'lists.id_card' => 'identity_card', 'lists.emergency' => 'emergency_contact', 'lists.job_experience' => 'job_experience',
        'salary' => 'salary', 'bank' => 'bank_account', 'tax' => 'pph_status', 'last_spt' => 'last_spt',
        'bpjs_employment' => 'bpjs_tk', 'bpjs_health' => 'bpjs_kes'];

    /**
     * The errors of New Employee (keys of HRIS's own data: profile.employee_type_code, lists.family.0.nama) in the shape the portal reads
     * (HrisPreview::sectionErrors): employee_profile and the one-row sections a list of messages, the list sections [row => messages].
     * The field stays in each message, so the reader sees what to fix. Keys of no known part go under employee_profile.
     */
    public static function portalErrors(array $errors): array
    {
        $out = [];
        foreach ($errors as $key => $messages) {
            $key = (string) $key;
            $part = collect(array_keys(self::SECTIONS))->sortByDesc('strlen')->first(fn ($p) => $key === $p || str_starts_with($key, $p.'.'));
            $section = $part ? self::SECTIONS[$part] : 'employee_profile';
            $rest = $part ? ltrim(substr($key, strlen($part)), '.') : $key;
            $row = null;
            if ($part && str_starts_with($part, 'lists.') && preg_match('/^(\d+)(?:\.(.*))?$/', $rest, $m)) {
                $row = (int) $m[1];
                $rest = $m[2] ?? '';
            }
            $text = array_map(fn ($msg) => ($rest !== '' ? $rest.': ' : '').$msg, (array) $messages);
            if ($row === null) {
                $out[$section] = array_merge(array_is_list($out[$section] ?? []) ? ($out[$section] ?? []) : [], $text);
            } else {
                $out[$section][$row] = array_merge($out[$section][$row] ?? [], $text);
            }
        }

        return $out;
    }

    /** the old answer: 400 with the message and the errors per field */
    private function refused(string $message, ?array $errors = null, int $status = 400): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message] + ($errors ? ['errors' => $errors] : []), $status);
    }
}
