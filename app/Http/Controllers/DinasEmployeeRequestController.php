<?php

namespace App\Http\Controllers;

use App\Services\DinasProviderService;
use App\Services\DinasListQueryService;

use App\Http\Controllers\Concerns\DinasRequestValidation;
use DateTime;

use App\Services\DinasActivitySync;
use App\Services\DinasApproverService;
use App\Services\GoldenTicketService;
use App\Services\DinasSpecialAccessService;

use App\Models\ActivityModel;
use App\Models\Compat\BiodataModel;
use App\Models\HotelModel;
use App\Models\Compat\KotaModel;
use App\Models\MstDinasRequestTypeModel;
use App\Models\MstDinasRoomTypeModel;
use App\Models\MstDinasRouteTypeModel;
use App\Models\MstDinasTripTypeModel;
use App\Models\MstTransportLocationCityModel;
use App\Models\MstTransportLocationModel;
use App\Models\MstTransportOperatorModel;
use App\Models\MstTransportTypeModel;
use App\Models\Compat\PerusahaanModel;
use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasCancellationModel;
use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasNewApprovalModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasRescheduleRequestModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\ApprovalEmailService;
use App\Services\DinasBlockService;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use App\Services\DinasCancellationService;
use App\Services\DinasRefusal;
use App\Services\DinasRuleService;
use App\Services\DinasSuperiorDecisionService;
use App\Services\DinasTripFormatter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Employee dinas flow, HRIS side (docs/superpowers/specs/2026-10-31-dinas-flow-baru-design.md in api-hris): the requester and the
 * employee of a trip. The old DinasController keeps serving the old trn_dinas / trn_transport / trn_akomodasi.
 */
class DinasEmployeeRequestController extends BaseController
{
    protected array $original_row_dates = [];
    use DinasRequestValidation;

    protected const HEADER = [
        'start_date',
        'end_date',
        'end_date_estimated',
        'purpose',
        'deskripsi',
        'kode_trip_type',
        'kode_route_type',
        'kode_request_type',
        'kode_perusahaan',
    ];

    protected const GUEST = ['guest_name', 'guest_ktp', 'guest_phone', 'guest_gender', 'guest_birth_date', 'passport_number', 'passport_expiry'];

    protected const PASSPORT = ['passport_number', 'passport_expiry'];

    protected const LEG = ['origin_city', 'destination_city', 'departure_date', 'return_date'];

    protected const TRANSPORT = [
        'kode_transport_type',
        'kode_operator_requested',
        'operator_requested_text',
        'is_extra',
        'origin_location',
        'destination_location',
        'origin_text',
        'destination_text',
        'departure_at',
        'return_at',
        'deskripsi',
    ];

    protected const HOTEL = ['kode_hotel', 'hotel_lainnya', 'jumlah_kamar', 'breakfast_requested', 'smoking_requested', 'check_in', 'check_out', 'deskripsi'];

    private const DATES = ['start_date', 'end_date', 'guest_birth_date', 'passport_expiry', 'departure_date', 'return_date', 'check_in', 'check_out'];

    private const DATETIMES = ['departure_at', 'return_at'];

    // GET dinas_request/types: active trip / route / request / transport types, with the flags the rules read.
    public function types(Request $request): void
    {
        $res['data'] = [
            'trip_types' => MstDinasTripTypeModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama', 'is_international']),
            'route_types' => MstDinasRouteTypeModel::where('active', 1)->orderBy('nama')
                ->get(['kode', 'nama', 'is_round_trip', 'end_date_estimable', 'min_legs', 'must_return_to_origin']),
            'request_types' => MstDinasRequestTypeModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama', 'allow_hotel', 'allow_ticket']),
            'transport_types' => MstTransportTypeModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama', 'is_intercity', 'kode_location_type']),
            'room_types' => MstDinasRoomTypeModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama']),
        ];
        $this->jsonTrue($res);
    }

    /**
     * GET dinas_request/locations?kode_kota=&kode_location_type=&kode_transport_type=&text=&limit=: active airports / stations / ...
     * in one city (rule E1: home city, linked cities, and for airports, stations and ports the same province, city and linked matches first),
     * for an autocomplete. The location type is kode_location_type, else the one of kode_transport_type
     * (a type without one uses free text, so the list is empty). limit defaults to 50, max 200; has_more says rows were cut off.
     * With text, an exact short_code comes first, then names that start with it, then the rest, each group by name.
     */
    public function locations(Request $request): void
    {
        $kota = trim((string) $request->query('kode_kota'));
        if ($kota === '') {
            $this->jsonFalse(DinasRefusal::key('city_is_required')->payload());
        }
        $type = trim((string) $request->query('kode_location_type'));
        $transport = trim((string) $request->query('kode_transport_type'));
        $text = trim((string) $request->query('text'));
        $limit = (int) $request->query('limit');
        $limit = $limit < 1 ? 20 : min($limit, 100);
        $page = max((int) $request->query('page'), 1);

        if ($type === '' && $transport !== '') {
            $transport_type = MstTransportTypeModel::where('kode', $transport)->first();
            if ($transport_type === null) {
                $this->jsonFalse(DinasRefusal::key('lookup_not_found', ['arg1' => __('domain.transport_type_77f743')])->payload());
            }
            $type = (string) $transport_type->kode_location_type;
            if ($type === '') {
                $res['data'] = [];
                $res['has_more'] = false;
                $res['current_page'] = 1;
                $res['last_page'] = 1;
                $res['total'] = 0;
                $res['per_page'] = $limit;
                $this->jsonTrue($res);
            }
        }

        // Rule E1: the city's own locations, the ones linked to it, and (airports, stations and ports) those homed in a city of its province.
        // Two small lookups first, so the locations query stays on its own connection.
        $province = (string) KotaModel::where('kode', $kota)->value('kode_provinsi');
        $province_cities = in_array($province, ['', '(none)'], true) ? [] : KotaModel::where('kode_provinsi', $province)->pluck('kode')->all();
        $linked = MstTransportLocationCityModel::where('kode_kota', $kota)->pluck('kode_location')->all();

        $rows = MstTransportLocationModel::with('kota:kode,nama')->where('active', 1)
            ->where(fn (mixed $q): mixed => $q->where('kode_kota', $kota)->orWhereIn('kode', $linked)
                ->orWhere(fn (mixed $q): mixed => $q->whereIn('kode_location_type', ['AIRPORT', 'STATION', 'PORT'])->whereIn('kode_kota', $province_cities)))
            ->orderByRaw('CASE WHEN kode_kota = ? OR kode IN ('.implode(',', array_fill(0, max(count($linked), 1), '?')).') THEN 0 ELSE 1 END', [$kota, ...($linked ?: [null])])
            ->when($type !== '', fn (mixed $q): mixed => $q->where('kode_location_type', $type))
            ->when($text !== '', fn (mixed $q): mixed => $q
                ->where(fn (mixed $q): mixed => $q->where('nama', 'like', "%$text%")->orWhere('short_code', 'like', "%$text%"))
                ->orderByRaw('CASE WHEN short_code = ? THEN 0 WHEN nama LIKE ? THEN 1 ELSE 2 END', [$text, "$text%"]))
            ->orderBy('nama')->orderBy('kode')
            ->paginate($limit, ['kode', 'nama', 'short_code', 'kode_location_type', 'kode_kota'], 'page', $page);

        $res['data'] = $rows->getCollection()->map(fn (mixed $row): array => [
            'kode' => $row->kode,
            'nama' => $row->nama,
            'short_code' => $row->short_code,
            'kode_location_type' => $row->kode_location_type,
            'kode_kota' => $row->kode_kota,
            'nama_kota' => $row->kota?->nama,
        ])->values();
        $res['has_more'] = $rows->hasMorePages();
        $res['current_page'] = $rows->currentPage();
        $res['last_page'] = $rows->lastPage();
        $res['total'] = $rows->total();
        $res['per_page'] = $rows->perPage();
        $this->jsonTrue($res);
    }

    // GET dinas_request/operators?kode_transport_type=: active operators of that type plus the ones serving any type (NULL type).
    public function operators(Request $request): void
    {
        $type = trim((string) $request->query('kode_transport_type'));

        $res['data'] = MstTransportOperatorModel::where('active', 1)
            ->when($type !== '', fn (mixed $q): mixed => $q->where(fn (mixed $q): mixed => $q->where('kode_transport_type', $type)->orWhereNull('kode_transport_type')))
            ->orderBy('nama')->get(['kode', 'nama', 'kode_transport_type']);
        $this->jsonTrue($res);
    }

    /**
     * GET dinas_request/hotels?kode_kota=&nik=: active hotels of a city (mst_hotel.kode_kota holds the city or its province, E4)
     * that fit the employee's job level (E7). nik = the employee of the trip, default the user; a subordinate when the user is
     * their superior.
     */
    public function hotels(Request $request): void
    {
        $this->validated_request($request, ['nik' => 'sometimes|nullable|string|max:10', 'kode_kota' => 'sometimes|nullable|string|max:20']);

        $user = (string) $this->getNik($request->bearerToken());
        $nik = trim((string) $request->query('nik')) ?: $user;
        if (! $this->can_request_for($user, $nik)) {
            $this->jsonFalse(DinasRefusal::key('you_can_only_request_a_business_trip_for_yourself_or_your')->payload(), 403);
        }
        $kota = trim((string) $request->query('kode_kota'));
        if ($kota === '') {
            $this->jsonFalse(DinasRefusal::key('city_is_required')->payload());
        }

        $rules = new DinasRuleService;
        $biodata = BiodataModel::with('riwayat_tingkat_jabatan')->where('nik', $nik)->first();
        $level = $rules->job_level_value($biodata?->riwayat_tingkat_jabatan?->kode_tingkat_jabatan);
        $province = KotaModel::where('kode', $kota)->value('kode_provinsi');

        $res['data'] = $level === null ? [] : HotelModel::where('active', 1)->whereIn('kode_kota', array_filter([$kota, $province]))
            ->orderBy('nama')->get()
            ->filter(function (mixed $hotel) use ($rules, $level): bool {
                $from = $rules->job_level_value($hotel->from_job_level);
                $to = $rules->job_level_value($hotel->to_job_level);

                return $from !== null && $to !== null && $level >= $from && $level <= $to;
            })
            ->map(fn (mixed $hotel): mixed => ['kode' => $hotel->kode, 'nama' => $hotel->nama, 'kode_kota' => $hotel->kode_kota])->values();
        $this->jsonTrue($res);
    }

    // GET dinas_request/companies?text=: active group companies for the company picker (kode_perusahaan of the trip).
    public function companies(Request $request): void
    {
        $text = trim((string) $request->query('text'));

        $res['data'] = PerusahaanModel::where('aktif', 1)
            ->when($text !== '', fn (mixed $q): mixed => $q->where(fn (mixed $q): mixed => $q->where('kode', 'like', "%$text%")->orWhere('nama', 'like', "%$text%")))
            ->orderBy('nama')->get(['kode', 'nama']);
        $this->jsonTrue($res);
    }

    /**
     * POST dinas_request: the whole trip in one payload, one transaction. Header columns (HEADER, nik = the user),
     * employee_travels (1 default: the employee travels and no guests are allowed; 0 = guest
     * trip: nik is the sponsor, always the user, and only guests travel), employee {passport_number, passport_expiry} (employee trip
     * only), guests [{ref, GUEST columns}],
     * destinations [{LEG columns, transports: [{TRANSPORT columns, passengers}], hotels: [{HOTEL columns, passengers}]}].
     * passengers = refs: "employee" (employee trip only) or a guest's ref (default "guest_1", "guest_2", ... in guest order).
     */
    public function create(Request $request): void
    {
        $this->validated_request($request, ['nik' => 'sometimes|nullable|string|max:10', 'employee_travels' => 'sometimes|in:0,1']);
        $user = (string) $this->getNik($request->bearerToken());
        $input = $request->all();
        $employee_travels = $input['employee_travels'] ?? 1;
        if (! in_array((string) $employee_travels, ['0', '1'], true)) {
            $this->jsonFalse(DinasRefusal::key('employee_travels_must_be_0_or_1')->payload());
        }
        $employee_travels = (int) $employee_travels;

        $nik = trim((string) ($input['nik'] ?? '')) ?: $user;
        if (! $this->can_request_for($user, $nik)) {
            $this->jsonFalse(DinasRefusal::key('request_for_employee_not_allowed')->payload(), 403);
        }

        // A1: the employee's superior approves step 1, stored now.
        $employee = $this->request_employee($nik);
        if (! $employee) {
            $this->jsonFalse(DinasRefusal::key('employee_not_found')->payload(), 404);
        }
        $approver = null;
        if (! app(GoldenTicketService::class)->has_ticket($nik, 'dinas')) {
            try {
                $approver = app(DinasApproverService::class)->resolve_for_trip($employee_travels, $nik, $user);
            } catch (DinasRefusal $e) {
                $this->jsonFalse($e->payload());
            }
        }
        $activity = $this->request_activity();
        if (! $activity) {
            $this->jsonFalse(DinasRefusal::key('business_trip_activity_not_found_please_contact_hris')->payload());
        }

        $id = null;
        $this->in_transaction(function () use ($input, $user, $nik, $employee_travels, $employee, $approver, $activity, &$id): void {
            $now = Carbon::now();
            $trip = new TrnDinasNewModel;
            $this->set_fields($trip, $input, self::HEADER);
            $trip->nik = $nik;
            $trip->employee_travels = $employee_travels;
            $trip->revision = 1;
            $trip->end_date_estimated ??= 0;
            $trip->kode_perusahaan ??= $employee->riwayat_detail_perusahaan?->detail_perusahaan?->kode_perusahaan;
            $trip->kode_activity = $activity;
            $trip->approver_nik = $approver;
            $this->check_header($trip);

            $legs = $input['destinations'] ?? null;
            if (! is_array($legs) || ! $legs || ! array_is_list($legs)) {
                throw DinasRefusal::key('at_least_one_destination_is_required');
            }
            $trip->origin_city = is_array($legs[0]) ? trim((string) ($legs[0]['origin_city'] ?? '')) : '';
            $this->must_exist(KotaModel::class, $trip->origin_city ?: null, __('domain.origin_city_b36515'));
            $this->must_be_active_city($trip->origin_city, __('domain.origin_city_b36515'));

            // F1: the employee is free on these dates (skipped on a guest trip).
            if ($error = (new DinasBlockService)->check($trip)) {
                throw $error;
            }

            $trip->id = $this->new_trip_id();
            $trip->created_at = $now;
            $trip->updated_at = $now;
            $trip->created_by = $user;
            $trip->updated_by = $user;
            $trip->save();
            $id = $trip->id;

            $refs = $this->create_passengers($trip, $input, $user);
            foreach ($legs as $index => $leg_input) {
                $this->create_leg($trip, $index + 1, is_array($leg_input) ? $leg_input : [], $refs, $user);
            }

            $trip = $this->checked_graph($trip->id, true);
            if (! app(GoldenTicketService::class)->auto_approve($trip, $user)) {
                // Recheck inside the transaction in case a ticket was revoked during submission.
                $trip->approver_nik = app(DinasApproverService::class)->resolve_for_trip($employee_travels, $nik, $user);
                $trip->save();
            }
            (new DinasActivitySync())->sync($trip, $user);
        }, __('domain.failed_to_create_business_trip_aabd1c'));

        // Send the approval request after commit.
        (new ApprovalEmailService)->send_dinas_superior($id ?? '');

        $res['message'] = __('domain.business_trip_created_2dcea5');
        $res['data'] = (new DinasTripFormatter)->detail(TrnDinasNewModel::with(DinasTripFormatter::DETAIL_WITH)->find($id));
        $this->jsonTrue($res);
    }

    /**
     * GET dinas_request?status=&text=&from=&to=&limit=: trips where the user is the requester or the employee (rule I), newest
     * first. Each row adds is_requester (only the requester edits or cancels).
     */
    public function list(Request $request): void
    {
        $rules = [
            'limit' => 'sometimes|integer|min:1|max:100', 'page' => 'sometimes|integer|min:1',
            'text' => 'sometimes|nullable|string|max:100', 'status' => 'sometimes|nullable|string|max:50',
            'from' => 'sometimes|nullable|date_format:Y-m-d', 'to' => 'sometimes|nullable|date_format:Y-m-d',
        ];
        if ($request->filled('from') && $request->filled('to')) {
            $rules['to'] .= '|after_or_equal:from';
        }
        $this->validated_request($request, $rules);

        $user = (string) $this->getNik($request->bearerToken());
        $input = $request->all();
        $statuses = [
            TrnDinasNewModel::STATUS_PENDING_SUPERIOR,
            TrnDinasNewModel::STATUS_PENDING_OM,
            TrnDinasNewModel::STATUS_APPROVED,
            TrnDinasNewModel::STATUS_FINISHED,
            TrnDinasNewModel::STATUS_REJECTED,
            TrnDinasNewModel::STATUS_CANCELED,
        ];
        if (! empty($input['status']) && ! in_array($input['status'], $statuses, true)) {
            $this->jsonFalse(DinasRefusal::key('status_must_be_one_of_value', ['arg1' => (implode(', ', $statuses))])->payload());
        }

        // Candidate trips are managed on the OM web only; created_by would otherwise show them to the OM who made them.
        $data = (new DinasListQueryService())->with_counts(TrnDinasNewModel::query())->with(array_merge(DinasTripFormatter::LIST_WITH, DinasTripFormatter::LIST_BOOKING_WITH))
            ->whereNull('kode_candidate')
            ->where(fn (mixed $q): mixed => $q->where('nik', $user)->orWhere('created_by', $user))
            ->when(! empty($input['status']), fn (mixed $q): mixed => $q->whereStatus($input['status']))
            ->when(! empty($input['text']), function (mixed $q) use ($input): void {
                $text = '%'.$input['text'].'%';
                $q->where(fn (mixed $q): mixed => $q->where('id', 'like', $text)->orWhere('purpose', 'like', $text)
                    ->orWhereHrisHas('employee', fn (mixed $e): mixed => $e->where('nama', 'like', $text)));
            })
            // Trips overlapping from..to.
            ->when(! empty($input['from']), fn (mixed $q): mixed => $q->where('end_date', '>=', $input['from']))
            ->when(! empty($input['to']), fn (mixed $q): mixed => $q->where('start_date', '<=', $input['to']))
            ->orderBy('created_at', 'desc')
            ->paginate((int) ($input['limit'] ?? 10));

        $rows = (new DinasTripFormatter)->list($data->getCollection());
        $res['total_page'] = $data->lastPage();
        $res['current_page'] = $data->currentPage();
        $res['is_office_management'] = (new DinasBookingService())->is_om($user);
        $res['data'] = array_map(fn (mixed $row): mixed => $row + ['is_requester' => $row['created_by'] === $user], $rows);
        $this->jsonTrue($res);
    }

    // GET dinas_request/detail?id=: for the requester, the employee and the step-1 approver; adds what the user may do now.
    public function detail(Request $request): void
    {
        $user = (string) $this->getNik($request->bearerToken());
        $trip = $this->visible_trip($request->query('id', ''), $user);

        $res['data'] = (new DinasTripFormatter)->detail($trip, $user) + $this->permissions($trip, $user);
        $this->jsonTrue($res);
    }

    // GET dinas_request/file?id=&file_path=: a booking / ticket file of this trip, for the same people who can open the detail.
    // Only paths stored on the trip's own rows are served, so it cannot be used to read other files.
    public function file(Request $request): void
    {
        $user = (string) $this->getNik($request->bearerToken());
        $id = $request->query('id', '');
        $file_path = $request->query('file_path', '');
        if (! is_scalar($id) || ! is_string($file_path)) {
            $this->jsonFalse(['message' => 'Trip id and file path must be scalar values']);
        }
        $trip = $this->visible_trip($id, $user);

        $file_path = trim($file_path);
        $allowed = collect((new DinasBookingRoundService())->trip_files($trip));
        $input = $request->all();
        if (isset($input['id_round'])) {
            if (! is_scalar($input['id_round'])) {
                $this->jsonFalse(['message' => 'Booking round must be a scalar value']);
            }
            $round = TrnDinasBookingRoundModel::with('events')->where('id_dinas', $trip->id)->find($input['id_round']);
            if (! $round) {
                $this->jsonFalse(['message' => 'Booking round not found']);
            }
            $allowed = collect((new DinasBookingRoundService)->round_files($round));
        }
        if ($file_path === '' || ! $allowed->contains($file_path)) {
            $this->jsonFalse(DinasRefusal::key('file_not_found')->payload());
        }

        $path = $this->resolve_storage_file($file_path);
        if (! $path) {
            $this->jsonFalse(DinasRefusal::key('file_not_found')->payload());
        }

        $res['data'] = [
            'file_name' => basename($path),
            'mime_type' => mime_content_type($path) ?: 'application/octet-stream',
            'file' => $this->base64Image($path),
        ];
        $this->jsonTrue($res);
    }

    // Employee row (passport only, identity from biodata; none on a guest trip) and guests; returns ref => passenger id for the
    // rows' passengers.
    private function create_passengers(TrnDinasNewModel $trip, array $input, string $user): array
    {
        $refs = [];
        if ($trip->employee_travels !== 0) {
            $employee = new TrnDinasPassengerModel;
            $employee->id_dinas = $trip->id;
            $employee->passenger_type = 'employee';
            $employee->nik = $trip->nik;
            $this->set_fields($employee, is_array($input['employee'] ?? null) ? $input['employee'] : [], self::PASSPORT);
            $this->save_new($employee, $user);
            $refs['employee'] = $employee->id;
        }

        $guests = $input['guests'] ?? [];
        if (! is_array($guests) || ! array_is_list($guests)) {
            throw DinasRefusal::key('guests_must_be_a_list');
        }
        foreach ($guests as $index => $guest_input) {
            $guest_input = is_array($guest_input) ? $guest_input : [];
            $ref = trim((string) ($guest_input['ref'] ?? '')) ?: 'guest_'.($index + 1);
            if (isset($refs[$ref])) {
                throw DinasRefusal::key('guest_ref_duplicated', ['arg1' => ($ref)]);
            }
            $guest = new TrnDinasPassengerModel;
            $guest->id_dinas = $trip->id;
            $guest->passenger_type = 'guest';
            $this->set_guest($guest, $guest_input);
            $this->save_new($guest, $user);
            $refs[$ref] = $guest->id;
        }

        return $refs;
    }

    protected function create_leg(TrnDinasNewModel $trip, int $seq, array $input, array $refs, string $user): void
    {
        $leg = new TrnDinasDestinationModel;
        $leg->id_dinas = $trip->id;
        $leg->seq = $seq;
        $this->set_fields($leg, $input, self::LEG);
        $this->check_leg($leg);
        $this->save_new($leg, $user);

        foreach (
            [
                'transports' => [TrnDinasTransportModel::class, TrnDinasTransportPassengerModel::class, 'id_transport'],
                'hotels' => [TrnDinasHotelModel::class, TrnDinasHotelPassengerModel::class, 'id_hotel'],
            ] as $key => [$class, $link_class, $foreign_key]
        ) {
            $rows = $input[$key] ?? [];
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw DinasRefusal::key('destination_field_must_be_list', ['arg1' => ($seq), 'arg2' => ($key)]);
            }
            foreach ($rows as $row_input) {
                $row_input = is_array($row_input) ? $row_input : [];
                $row = new $class;
                $row->id_destination = $leg->id;
                $key === 'transports' ? $this->set_transport($row, $row_input) : $this->set_hotel($row, $row_input);
                $this->save_new($row, $user);
                $this->link_passengers($row, $link_class, $foreign_key, $this->passenger_ids($row_input['passengers'] ?? null, $refs, $seq), $user);
            }
        }
    }

    // Row passenger refs -> trip passenger ids.
    protected function passenger_ids(mixed $passengers, array $refs, int $seq): array
    {
        if (! is_array($passengers) || ! $passengers) {
            throw DinasRefusal::key('destination_passengers_required', ['arg1' => ($seq)]);
        }

        return array_map(function (mixed $ref) use ($refs, $seq): mixed {
            if (! is_scalar($ref) || ! isset($refs[(string) $ref])) {
                throw DinasRefusal::key('destination_unknown_passenger', ['arg1' => ($seq), 'arg2' => ((is_scalar($ref) ? $ref : '?'))]);
            }

            return $refs[(string) $ref];
        }, array_values($passengers));
    }

    // generate_id_dinas_new(): DNS/YYYY/MM/NNNNN, above both the old and the new header.
    private function new_trip_id(): string
    {
        $id = DB::selectOne('SELECT '.resolve('db_prefix').resolve('db_ess_transaction').'generate_id_dinas_new() AS id')?->id;
        if (! $id) {
            throw DinasRefusal::key('trip_id_generation_failed');
        }

        return $id;
    }

    // ### HELPERS (shared with the edit and approval endpoints) ####

    protected function can_request_for(string $requester_nik, string $target_nik): bool
    {
        return app(DinasSpecialAccessService::class)->can_request_for($requester_nik, $target_nik);
    }

    protected function request_employee(string $nik): ?BiodataModel
    {
        return BiodataModel::with('riwayat_detail_perusahaan.detail_perusahaan')->where('nik', $nik)->first();
    }

    protected function request_activity(): ?string
    {
        return ActivityModel::where('kategori', 'dinas')->where('is_claim_dinas', 1)->value('kode');
    }
    // Trip row locked for the transaction, with the detail graph.
    protected function lock_trip(mixed $id): TrnDinasNewModel
    {
        if ($id === '' || $id === null) {
            throw DinasRefusal::key('id_business_trip_is_required');
        }
        $trip = TrnDinasNewModel::where('id', $id)->whereNull('kode_candidate')->lockForUpdate()->first();
        if (! $trip) {
            throw DinasRefusal::key('business_trip_not_found');
        }
        (new DinasBookingRoundService)->lock_parents($trip);

        return $trip->load(DinasTripFormatter::DETAIL_WITH);
    }

    // Answers $message with the trip detail and what the user may do now.
    protected function answer(string $id, string $user, string $message): void
    {
        $trip = TrnDinasNewModel::with(DinasTripFormatter::DETAIL_WITH)->find($id);
        $res['message'] = $message;
        $res['data'] = (new DinasTripFormatter)->detail($trip, $user) + $this->permissions($trip, $user);
        $this->jsonTrue($res);
    }

    // Trip with the detail graph when the user is its requester, employee or step-1 approver, or holds/decided a request on it, else a jsonFalse exit.
    protected function visible_trip(mixed $id, string $user): TrnDinasNewModel
    {
        if ($id === '' || $id === null) {
            $this->jsonFalse(DinasRefusal::key('id_is_required')->payload());
        }
        $trip = $this->employee_trip($id);
        if (! $trip || (! in_array($user, [$trip->nik, $trip->created_by, $trip->approver_nik], true) && ! $this->holds_request_on_trip($trip->id, $user))) {
            $this->jsonFalse(DinasRefusal::key('business_trip_not_found')->payload(), 404);
        }

        return $trip;
    }

    // The trip's approver_nik can differ from who decides a later request, so also admit the cancellation or reschedule approver and anyone in the approval log.
    protected function holds_request_on_trip(string $id, string $user): bool
    {
        return TrnDinasCancellationModel::where('id_dinas', $id)->where('approver_nik', $user)->exists()
            || TrnDinasRescheduleRequestModel::where('id_dinas', $id)->where('approver_nik', $user)->exists()
            || TrnDinasNewApprovalModel::where('id_dinas', $id)->where('created_by', $user)->exists();
    }

    protected function employee_trip(mixed $id): ?TrnDinasNewModel
    {
        return TrnDinasNewModel::with(DinasTripFormatter::DETAIL_WITH)->where('id', $id)->whereNull('kode_candidate')->first();
    }

    protected function permissions(TrnDinasNewModel $trip, string $user): array
    {
        return [
            'is_requester' => $trip->created_by === $user,
            'can_edit' => $this->edit_refusal($trip, $user) === null,
        ];
    }

    // G1: only the requester edits, while the trip is open (not canceled, rejected or finished). Booked rows are checked per row.
    protected function edit_refusal(TrnDinasNewModel $trip, string $user): ?DinasRefusal
    {
        if ($trip->created_by !== $user) {
            return DinasRefusal::key('only_requester_can_change');
        }

        return $this->open_refusal($trip);
    }

    // The trip is neither frozen by a pending cancellation nor closed.
    protected function open_refusal(TrnDinasNewModel $trip): ?DinasRefusal
    {
        try {
            (new DinasCancellationService)->refuse_if_cancellation_pending($trip);
        } catch (DinasRefusal $e) {
            return $e;
        }

        return $this->closed_refusal($trip);
    }

    // H: the whole trip only while no live row is booked.
    protected function cancel_refusal(TrnDinasNewModel $trip, string $user): ?DinasRefusal
    {
        if ($trip->created_by !== $user) {
            return DinasRefusal::key('only_requester_can_cancel');
        }
        if ($error = $this->open_refusal($trip)) {
            return $error;
        }
        // Booked or issued items do not block the request any more: OM cancels them after the superior approves.
        if ((new DinasCancellationService)->reschedule_blocks_cancellation($trip)) {
            return DinasRefusal::key('reschedule_active');
        }
        $requester = BiodataModel::where('nik', $user)->first();
        $superior = (new DinasCancellationService)->cancellation_approver($requester);
        if (! $superior || $superior === $user) {
            return DinasRefusal::key('requester_superior_missing');
        }

        return null;
    }

    // The live rows that are booked (Booked or Issued alike, booking_at is what counts), so the client can point the user at them.
    protected function cancel_blockers(TrnDinasNewModel $trip): array
    {
        return (new DinasCancellationService)->blockers($trip);
    }

    // F4: the requester or the employee, once the trip reached final approval in some revision and has started (also before the
    // estimated end date: an early return trims the attendance).
    protected function finish_refusal(TrnDinasNewModel $trip, string $user): ?DinasRefusal
    {
        if ($trip->pending_cancellation) {
            return DinasRefusal::key('cancellation_pending');
        }
        if (! in_array($user, [$trip->created_by, $trip->nik], true)) {
            return DinasRefusal::key('finish_requester_or_employee_only');
        }
        if ($error = $this->closed_refusal($trip)) {
            return $error;
        }
        if (! $trip->ever_approved_final) {
            return DinasRefusal::key('trip_never_approved');
        }
        if (Carbon::today()->format('Y-m-d') < Carbon::parse($trip->start_date)->format('Y-m-d')) {
            return DinasRefusal::key('trip_not_started');
        }

        return null;
    }

    // A2: step 1 by approver_nik only, while the current revision waits for it.
    protected function approval_refusal(TrnDinasNewModel $trip, string $user): ?DinasRefusal
    {
        return (new DinasSuperiorDecisionService)->refusal($trip, $user);
    }

    protected function closed_refusal(TrnDinasNewModel $trip): ?DinasRefusal
    {
        if ($trip->canceled_at || $trip->rejected_at) {
            return DinasRefusal::key($trip->canceled_at ? 'trip_canceled' : 'trip_rejected');
        }

        return $trip->status === TrnDinasNewModel::STATUS_FINISHED ? DinasRefusal::key('trip_finished') : null;
    }

    // Runs $work in one transaction (jsonFalse exits the process, so never call it inside $work: throw DinasRefusal). A refusal
    // answers with its message, any other error is logged and answered with $failure.
    protected function in_transaction(callable $work, string $failure): void
    {
        $db = DB::connection('ess_transaction');
        $db->beginTransaction();
        try {
            $work();
            $db->commit();
        } catch (DinasRefusal $e) {
            $db->rollBack();
            $this->jsonFalse($e->payload());
        } catch (Throwable $e) {
            $db->rollBack();
            Log::error($e);
            $this->jsonFalse($failure);
        }
    }

    // Reloads the saved trip graph, makes origin_city follow the first live leg and checks rules B-E (failure = refusal).
    protected function checked_graph(string $id, bool $is_create = false): TrnDinasNewModel
    {
        $trip = TrnDinasNewModel::with(array_merge(DinasTripFormatter::DETAIL_WITH, [
            'destinations.transports.passengers.passenger',
            'destinations.hotels.passengers.passenger',
        ]))->find($id);
        $rules = new DinasRuleService;
        $first = $rules->legs($trip)->first();
        if ($first && $trip->origin_city !== $first->origin_city) {
            $trip->origin_city = $first->origin_city;
            $trip->save();
        }
        if ($error = $rules->check($trip, $is_create, existing_dates: $this->original_row_dates)) {
            throw $error;
        }

        return $trip;
    }

    // Header input checks (codes exist, required fields); the rules check the rest on the saved graph.
    protected function check_header(TrnDinasNewModel $trip): void
    {
        if (! $trip->start_date || ! $trip->end_date) {
            throw DinasRefusal::key('start_date_and_end_date_are_required');
        }
        if ($trip->start_date > $trip->end_date) {
            throw DinasRefusal::key('end_date_must_not_be_before_the_start_date');
        }
        if (trim((string) $trip->purpose) === '') {
            throw DinasRefusal::key('purpose_is_required');
        }
        if (! in_array((string) $trip->end_date_estimated, ['0', '1'], true)) {
            throw DinasRefusal::key('end_date_estimated_must_be_0_or_1');
        }
        $this->must_exist(MstDinasTripTypeModel::class, $trip->kode_trip_type, __('domain.trip_type_afe82b'));
        $this->must_exist(MstDinasRouteTypeModel::class, $trip->kode_route_type, __('domain.route_type_31c9d1'));
        $this->must_exist(MstDinasRequestTypeModel::class, $trip->kode_request_type, __('domain.request_type_6db8df'));
        $this->must_exist(PerusahaanModel::class, $trip->kode_perusahaan, __('domain.company_de4743'));
    }

    protected function set_guest(TrnDinasPassengerModel $guest, array $input): void
    {
        $this->set_fields($guest, $input, self::GUEST);
        if ($guest->guest_gender !== null && ! in_array($guest->guest_gender, ['P', 'L'], true)) {
            throw DinasRefusal::key('guest_gender_must_be_p_or_l');
        }
    }

    protected function set_transport(TrnDinasTransportModel $row, array $input): void
    {
        $this->set_fields($row, $input, self::TRANSPORT);
        (new DinasProviderService())->validate($row);
        $this->must_exist(MstTransportTypeModel::class, $row->kode_transport_type, __('domain.transport_type_77f743'));
        $this->must_exist(MstTransportOperatorModel::class, $row->kode_operator_requested, __('domain.operator_291101'), true);
        $this->must_exist(MstTransportLocationModel::class, $row->origin_location, __('domain.origin_location_6aa031'), true);
        $this->must_exist(MstTransportLocationModel::class, $row->destination_location, __('domain.destination_location_ff3b9d'), true);
        if (! $row->departure_at) {
            throw DinasRefusal::key('departure_time_is_required');
        }
    }

    protected function set_hotel(TrnDinasHotelModel $row, array $input): void
    {
        $this->set_fields($row, $input, self::HOTEL);
        $this->must_exist(HotelModel::class, $row->kode_hotel, __('domain.hotel_509b3c'), true);
        $this->check_room_types($row);
        if (! $row->exists && $row->smoking_requested === null) {
            $row->smoking_requested = 0;
        }
        if (! $row->check_in || ! $row->check_out) {
            throw DinasRefusal::key('check_in_and_check_out_are_required');
        }
    }

    // Room count is a whole number 1..50 and is frozen after final approval or once OM's rooms exist; breakfast and smoking flags are 0 or 1 (booleans
    // accepted); a new hotel without a smoking preference gets 0, an update that omits it keeps the old value.
    // The requester never sends a room type, OM assigns it per room.
    protected function check_room_types(TrnDinasHotelModel $row): void
    {
        $rooms = filter_var($row->jumlah_kamar, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
        if ($rooms === false) {
            throw DinasRefusal::key('jumlah_kamar_invalid');
        }
        if ($row->exists && $row->isDirty('jumlah_kamar') && ($row->leg?->dinas?->approved_final_at || $row->leg?->dinas?->ever_approved_final || $row->rooms()->exists())) {
            throw DinasRefusal::key('jumlah_kamar_can_no_longer_be_changed_please_ask_office');
        }
        $row->jumlah_kamar = $rooms;
        foreach (['breakfast_requested', 'smoking_requested'] as $column) {
            $value = is_bool($row->{$column}) ? (int) $row->{$column} : $row->{$column};
            if ($value !== null && ! in_array((string) $value, ['0', '1'], true)) {
                throw DinasRefusal::key('field_must_be_0_or_1', ['arg1' => (ucfirst(str_replace('_', ' ', $column)))]);
            }
            $row->{$column} = $value === null ? null : (int) $value;
        }
    }

    protected function check_leg(TrnDinasDestinationModel $leg): void
    {
        $this->must_exist(KotaModel::class, $leg->origin_city, __('domain.origin_city_b36515'));
        $this->must_exist(KotaModel::class, $leg->destination_city, __('domain.destination_city_251423'));
        // Only a city the record is newly given: an old trip that still holds an inactive city (Jakarta Utara) stays editable.
        if (! $leg->exists || $leg->isDirty('origin_city')) {
            $this->must_be_active_city($leg->origin_city, __('domain.origin_city_b36515'));
        }
        if (! $leg->exists || $leg->isDirty('destination_city')) {
            $this->must_be_active_city($leg->destination_city, __('domain.destination_city_251423'));
        }
        if (! $leg->departure_date) {
            throw DinasRefusal::key('departure_date_is_required');
        }
    }

    // Links $passenger_ids (trip passenger ids, not removed) to a transport / hotel row; existing links not listed are dropped.
    protected function link_passengers(mixed $row, string $class, string $foreign_key, array $passenger_ids, string $user): void
    {
        $passenger_ids = array_values(array_unique(array_map('intval', $passenger_ids)));
        $current = $class::where($foreign_key, $row->id)->get()->keyBy('id_passenger');
        foreach ($current as $id_passenger => $link) {
            if (! in_array($id_passenger, $passenger_ids, true)) {
                $link->delete();
            }
        }
        foreach ($passenger_ids as $id_passenger) {
            if (! isset($current[$id_passenger])) {
                $link = new $class;
                $link->{$foreign_key} = $row->id;
                $link->id_passenger = $id_passenger;
                $this->save_new($link, $user);
            }
        }
    }

    protected function save_new(mixed $model, string $user): void
    {
        $model->created_at = Carbon::now();
        $model->updated_at = Carbon::now();
        $model->created_by = $user;
        $model->updated_by = $user;
        $model->save();
    }

    // Copies the sent $columns ('' = NULL); dates must be Y-m-d, datetimes Y-m-d H:i[:s].
    protected function set_fields(mixed $model, array $input, array $columns): void
    {
        foreach ($columns as $column) {
            if (! array_key_exists($column, $input)) {
                continue;
            }
            $value = is_string($input[$column]) ? trim($input[$column]) : $input[$column];
            $value = $value === '' ? null : $value;
            if ($value !== null && ! is_scalar($value)) {
                throw DinasRefusal::key('field_not_valid', ['arg1' => (ucfirst(str_replace('_', ' ', $column)))]);
            }

            if ($value !== null && in_array($column, self::DATES, true)) {
                $date = DateTime::createFromFormat('!Y-m-d', (string) $value);
                if (! $date || $date->format('Y-m-d') !== $value) {
                    throw DinasRefusal::key('field_must_be_date', ['arg1' => (ucfirst(str_replace('_', ' ', $column)))]);
                }
            }
            if ($value !== null && in_array($column, self::DATETIMES, true)) {
                if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', (string) $value) || ! strtotime((string) $value)) {
                    throw DinasRefusal::key('field_must_be_datetime', ['arg1' => (ucfirst(str_replace('_', ' ', $column)))]);
                }
                $value = Carbon::parse($value)->format('Y-m-d H:i:s');
            }
            $model->{$column} = $value;
        }
    }

    protected function must_exist(string $class, mixed $kode, string $label, bool $nullable = false): void
    {
        if ($kode === null && $nullable) {
            return;
        }
        if ($kode === null || ! $class::where('kode', $kode)->exists()) {
            throw DinasRefusal::key('lookup_not_found', ['arg1' => ($label)]);
        }
    }

    // Refuses a city that is no longer on offer (mst_kota.aktif = 0, such as the merged Jakarta sub-cities). Call after must_exist.
    protected function must_be_active_city(?string $kode, string $label): void
    {
        if ($kode !== null && KotaModel::where('kode', $kode)->where('aktif', 0)->exists()) {
            throw DinasRefusal::key('city_no_longer_available', ['arg1' => $label]);
        }
    }
}
