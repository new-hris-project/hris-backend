<?php

namespace App\Http\Controllers;

use App\Services\ApprovalEmailService;
use App\Services\DinasProviderService;
use App\Models\TrnCandidateModel;

use DateTime;

use App\Http\Controllers\Concerns\DinasRequestValidation;

use App\Services\DinasActivitySync;
use App\Services\AccessKeyService;
use App\Services\DinasApproverService;
use App\Services\DinasSpecialAccessService;
use App\Services\GoldenTicketService;

use App\Models\ActivityModel;
use App\Models\Compat\BiodataModel;
use App\Models\HotelModel;
use App\Models\Compat\KotaModel;
use App\Models\MstDinasRequestTypeModel;
use App\Models\MstDinasKelasMaskapaiModel;
use App\Models\MstDinasMediaModel;
use App\Models\MstDinasMetodePembayaranModel;
use App\Models\MstDinasRoomTypeModel;
use App\Models\MstDinasRouteTypeModel;
use App\Models\MstDinasTripTypeModel;
use App\Models\MstTransportLocationCityModel;
use App\Models\MstTransportLocationModel;
use App\Models\MstTransportOperatorModel;
use App\Models\MstTransportTypeModel;
use App\Models\Compat\PerusahaanModel;
use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\DinasBlockService;
use App\Services\DinasRefusal;
use App\Services\DinasRuleService;
use App\Services\DinasTripFormatter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * OM create of a new dinas trip on behalf of an employee (docs/superpowers/specs/2026-11-01-dinas-om-create-design.md): the same
 * payload and rules as the mobile POST dinas_request (api-employee-self-service) with a required nik. nik = the employee who
 * travels (the sponsor on a guest trip), any active employee. The approver is the superior of nik, created_by is the OM user, and
 * step 1 is never auto-approved (A3 is for a requester who is the approver). Step 2 (OM approval) stays required. The lookups
 * dinas_* mirror the mobile dinas_request lookups for the create form.
 */
class DinasOMCreateController extends DinasOMController
{
    use DinasRequestValidation;

    // domestic_area (NATIONAL / REGIONAL, Domestic only) like the mobile POST dinas_request; DinasRuleService checks the cities.
    private const HEADER = ['start_date', 'end_date', 'end_date_estimated', 'purpose', 'deskripsi', 'kode_trip_type', 'domestic_area',
        'kode_route_type', 'kode_request_type', 'kode_perusahaan'];
    private const GUEST = ['guest_name', 'guest_ktp', 'guest_phone', 'guest_gender', 'guest_birth_date', 'passport_number', 'passport_expiry'];
    private const PASSPORT = ['passport_number', 'passport_expiry'];
    private const LEG = ['origin_city', 'destination_city', 'departure_date', 'return_date'];
    private const TRANSPORT = ['kode_transport_type', 'kode_operator_requested', 'operator_requested_text', 'is_extra', 'origin_location', 'destination_location', 'origin_text',
        'destination_text', 'departure_at', 'return_at', 'deskripsi'];
    private const HOTEL = ['kode_hotel', 'hotel_lainnya', 'jumlah_kamar', 'breakfast_requested', 'smoking_requested', 'check_in', 'check_out', 'deskripsi'];
    private const DATES = ['start_date', 'end_date', 'guest_birth_date', 'passport_expiry', 'departure_date', 'return_date', 'check_in', 'check_out'];
    private const DATETIMES = ['departure_at', 'return_at'];
    private const EMPLOYEE_LIMIT = 50;
    // Business Trip Request for any active employee. Without it, `create` = yourself and the people set for you in Dinas Special Access.
    public const CREATE_FOR_ALL_KEY = 'hris_web.ess.ess_dinas_reservation.create_for_all';
    public const CREATE_KEY = 'hris_web.ess.ess_dinas_reservation.create';
    // Guest trip (employee_travels 0): its own action, so it can be given to other people than the employee trip.
    public const CREATE_GUEST_KEY = 'hris_web.ess.ess_dinas_reservation.create_guest';

    #### LOOKUPS ####
    // GET dinas_types: active trip / route / request / transport types, with the flags the rules read.
    public function dinas_types(Request $request)
    {
        $res['data'] = [
            'trip_types' => MstDinasTripTypeModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama', 'is_international']),
            'route_types' => MstDinasRouteTypeModel::where('active', 1)->orderBy('nama')
                ->get(['kode', 'nama', 'is_round_trip', 'end_date_estimable', 'min_legs', 'must_return_to_origin']),
            'request_types' => MstDinasRequestTypeModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama', 'allow_hotel', 'allow_ticket']),
            'transport_types' => MstTransportTypeModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama', 'is_intercity', 'kode_location_type']),
            'room_types' => MstDinasRoomTypeModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama']),
            'airline_classes' => MstDinasKelasMaskapaiModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama']),
            'media' => MstDinasMediaModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama']),
            'payment_methods' => MstDinasMetodePembayaranModel::where('active', 1)->orderBy('nama')->get(['kode', 'nama']),
        ];
        return $this->jsonTrue($res);
    }

    // GET dinas_locations?kode_kota=&kode_location_type=&text=: active airports / stations / ... in one city (rule E1: home city,
    // linked cities, and for airports the same province; city and linked matches first).
    public function dinas_locations(Request $request)
    {
        $kota = trim((string)$request->query('kode_kota'));
        if ($kota === '') {
            return $this->jsonFalse(['message' => 'City is required']);
        }
        $type = trim((string)$request->query('kode_location_type'));
        $text = trim((string)$request->query('text'));
        $limit = (int)$request->query('limit');
        $limit = $limit < 1 ? 20 : min($limit, 100);
        $page = max((int)$request->query('page'), 1);

        // Two small lookups first, so the locations query stays on its own connection.
        $province = (string)KotaModel::where('kode', $kota)->value('kode_provinsi');
        $province_cities = in_array($province, ['', '(none)'], true) ? [] : KotaModel::where('kode_provinsi', $province)->pluck('kode')->all();
        $linked = MstTransportLocationCityModel::where('kode_kota', $kota)->pluck('kode_location')->all();

        $rows = MstTransportLocationModel::where('active', 1)
            ->where(fn($q) => $q->where('kode_kota', $kota)->orWhereIn('kode', $linked)
                ->orWhere(fn($q) => $q->where('kode_location_type', 'AIRPORT')->whereIn('kode_kota', $province_cities)))
            ->when($type !== '', fn($q) => $q->where('kode_location_type', $type))
            ->when($text !== '', fn($q) => $q->where(fn($q) => $q->where('nama', 'like', "%$text%")->orWhere('short_code', 'like', "%$text%")))
            ->orderByRaw('CASE WHEN kode_kota = ? OR kode IN ('.implode(',', array_fill(0, max(count($linked), 1), '?')).') THEN 0 ELSE 1 END', [$kota, ...($linked ?: [null])])
            ->orderBy('nama')->orderBy('kode')
            ->paginate($limit, ['kode', 'nama', 'short_code', 'kode_location_type', 'kode_kota'], 'page', $page);

        $res['data'] = $rows->items();
        $res['has_more'] = $rows->hasMorePages();
        $res['current_page'] = $rows->currentPage();
        $res['last_page'] = $rows->lastPage();
        $res['total'] = $rows->total();
        $res['per_page'] = $rows->perPage();
        return $this->jsonTrue($res);
    }

    // GET dinas_operators?kode_transport_type=: active operators of that type plus the ones serving any type (NULL type).
    public function dinas_operators(Request $request)
    {
        $type = trim((string)$request->query('kode_transport_type'));

        $res['data'] = MstTransportOperatorModel::where('active', 1)
            ->when($type !== '', fn($q) => $q->where(fn($q) => $q->where('kode_transport_type', $type)->orWhereNull('kode_transport_type')))
            ->orderBy('nama')->get(['kode', 'nama', 'kode_transport_type']);
        return $this->jsonTrue($res);
    }

    /**
     * GET dinas_hotels?kode_kota=&nik=: active hotels of a city (mst_hotel.kode_kota holds the city or its province, E4) that fit the
     * job level of nik (E7), the employee of the trip (the sponsor on a guest trip). Any active employee.
     */
    public function dinas_hotels(Request $request): void
    {
        $nik = $request->query('nik', '');
        $candidate = false;
        $tripId = $request->query('id_dinas');
        $candidateCode = $request->query('kode_candidate');
        if ($tripId !== null) {
            $trip = is_string($tripId) ? TrnDinasNewModel::find($tripId) : null;
            if (! $trip) {
                $this->jsonFalse(['message' => 'Dinas not found']);
            }
            $candidate = $trip->kode_candidate !== null;
            if (! $candidate) {
                $nik = $trip->nik;
            }
        } elseif ($candidateCode !== null) {
            if (! is_string($candidateCode) || ! TrnCandidateModel::where('kode', $candidateCode)->exists()) {
                $this->jsonFalse(['message' => 'Candidate not found']);
            }
            $candidate = true;
        }
        if (! $candidate && (! is_string($nik) || trim($nik) === '')) {
            $this->jsonFalse(['message' => 'Nik is required unless a valid candidate context is supplied']);
        }
        $kota = $request->query('kode_kota');
        if (! is_string($kota) || trim($kota) === '') {
            $this->jsonFalse(['message' => 'City is required']);
        }
        $kota = trim($kota);

        $rules = new DinasRuleService();
        $biodata = $candidate ? null : BiodataModel::with('riwayat_tingkat_jabatan')->where('nik', trim($nik))->first();
        $level = $rules->job_level_value($biodata?->riwayat_tingkat_jabatan?->kode_tingkat_jabatan);
        $province = KotaModel::where('kode', $kota)->value('kode_provinsi');

        $res['data'] = ! $candidate && $level === null ? collect() : HotelModel::with(['stars', 'room_types.room_type'])
            ->where('active', 1)->whereIn('kode_kota', array_filter([$kota, $province]))
            ->orderBy('nama')->get()
            ->filter(fn (HotelModel $hotel): bool => $candidate || $rules->hotel_fits_level($hotel, $level))
            ->map(fn($hotel) => [
                'kode' => $hotel->kode,
                'nama' => $hotel->nama,
                'kode_kota' => $hotel->kode_kota,
                'bintang' => $hotel->stars?->bintang,
                'nama_hotel_stars' => $hotel->stars?->nama,
                'room_types' => $hotel->room_types->map(fn($link) => ['kode' => $link->kode_room_type, 'nama' => $link->room_type?->nama])->values(),
            ])->values();
        $this->jsonTrue($res);
    }

    // GET dinas_companies?text=: active group companies for the company picker (kode_perusahaan of the trip).
    public function dinas_companies(Request $request)
    {
        $text = trim((string)$request->query('text'));

        $res['data'] = PerusahaanModel::where('aktif', 1)
            ->when($text !== '', fn($q) => $q->where(fn($q) => $q->where('kode', 'like', "%$text%")->orWhere('nama', 'like', "%$text%")))
            ->orderBy('nama')->get(['kode', 'nama']);
        return $this->jsonTrue($res);
    }

    // GET dinas_employees?text=: active employees the user may create a trip for (nik, nama; max 50): everyone with create_for_all,
    // else themselves and their Dinas Special Access people. has_superior = superior 01 or 02 is set, else the create is refused.
    public function dinas_employees(Request $request)
    {
        $text = trim((string)$request->query('text'));
        $allowed = $this->creatable_niks((string)$this->getNik($request->bearerToken()));

        $res['data'] = $this->active_employees(BiodataModel::query())
            ->when($allowed !== null, fn($q) => $q->whereIn('nik', $allowed))
            ->when($text !== '', fn($q) => $q->where(fn($q) => $q->where('nik', 'like', "%$text%")->orWhere('nama', 'like', "%$text%")))
            ->orderBy('nama')->limit(self::EMPLOYEE_LIMIT)->get()
            ->map(fn($b) => [
                'nik' => $b->nik,
                'nama' => trim((string)$b->nama),
                'has_superior' => (bool)($b->nik_superior_01 ?: $b->nik_superior_02),
            ])->values();
        return $this->jsonTrue($res);
    }

    /**
     * NIKs the user may create a trip for, or null for anyone (create_for_all). Never read from the organization structure.
     *
     * @return array<int, string>|null
     */
    private function creatable_niks(string $user): ?array
    {
        if (app(AccessKeyService::class)->holds_any($user, [self::CREATE_FOR_ALL_KEY])) {
            return null;
        }

        return app(DinasSpecialAccessService::class)->allowed_niks($user);
    }

    #### CREATE ####
    /**
     * POST trn_dinas: the whole trip in one payload, one transaction. nik (required) = the employee who travels, or the sponsor on a
     * guest trip (employee_travels 0). Header columns (HEADER), employee {passport_number, passport_expiry} (employee trip only),
     * guests [{ref, GUEST columns}], destinations [{LEG columns, transports: [{TRANSPORT columns, passengers}], hotels: [{HOTEL
     * columns, passengers}]}]. passengers = refs: "employee" (employee trip only) or a guest's ref (default "guest_1", "guest_2", ...).
     */
    public function create_dinas(Request $request): mixed
    {
        $user = (string)$this->getNik($request->bearerToken());
        $input = $request->all();
        $this->validated_request($request, ['nik' => 'required|string|max:10', 'employee_travels' => 'sometimes|in:0,1']);
        $employee_travels = $input['employee_travels'] ?? 1;
        if (!in_array((string)$employee_travels, ['0', '1'], true)) {
            return $this->jsonFalse(['message' => 'Employee travels must be 0 or 1']);
        }
        $employee_travels = (int)$employee_travels;
        $kind_keys = $employee_travels === 0 ? [self::CREATE_GUEST_KEY] : [self::CREATE_KEY, self::CREATE_FOR_ALL_KEY];
        if (!app(AccessKeyService::class)->holds_any($user, $kind_keys)) {
            return $this->jsonFalse(['message' => $employee_travels === 0
                ? 'You are not allowed to create a guest trip'
                : 'You are not allowed to create an employee trip'], 403);
        }
        $nik = trim((string)($input['nik'] ?? ''));
        if ($nik === '') {
            return $this->jsonFalse(['message' => 'Nik is required!']);
        }
        // hris-backend has no data scope (DataScopeGate): HRIS limits the employees by its own User Group rights.

        // By role: create_for_all = any active employee; create alone = yourself and your Dinas Special Access people.
        $allowed = $this->creatable_niks($user);
        if ($allowed !== null && !in_array($nik, $allowed, true)) {
            return $this->jsonFalse(['message' => 'You can only create a business trip for yourself and the people set for you in Dinas Special Access'], 403);
        }
        $employee = $this->request_employee($nik);
        if (!$employee) {
            return $this->jsonFalse(['message' => 'Employee not found or no longer active']);
        }
        // A1: the superior of nik approves step 1, stored now.
        $approver = $employee->nik_superior_01 ?: $employee->nik_superior_02;
        if (!$approver && !app(GoldenTicketService::class)->has_ticket($nik, 'dinas')) {
            return $this->jsonFalse(['message' => 'The employee\'s superior is not set. Please contact HRIS']);
        }
        $activity = $this->request_activity();
        if (!$activity) {
            return $this->jsonFalse(['message' => 'Business trip activity not found. Please contact HRIS']);
        }

        $id = null;
        $this->in_transaction(function () use ($input, $user, $nik, $employee_travels, $employee, $approver, $activity, &$id): void {
            $now = Carbon::now();
            $trip = new TrnDinasNewModel();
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
            if (!is_array($legs) || !$legs || !array_is_list($legs)) {
                throw DinasRefusal::key('at_least_one_destination_is_required');
            }
            $trip->origin_city = is_array($legs[0]) ? trim((string)($legs[0]['origin_city'] ?? '')) : '';
            $this->must_exist(KotaModel::class, $trip->origin_city ?: null, 'Origin city');
            $this->must_be_active_city($trip->origin_city, 'Origin city');

            // F1: the employee is free on these dates (skipped on a guest trip).
            if ($error = (new DinasBlockService())->check($trip)) {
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

            $trip = $this->checked_graph($trip->id);
            if (!app(GoldenTicketService::class)->auto_approve($trip, $user)) {
                $trip->approver_nik = app(DinasApproverService::class)->resolve($nik, $user);
                $trip->save();
            }
            (new DinasActivitySync())->sync($trip, $user);
        }, 'Failed to create business trip');

        // after commit: the superior gets the same request as for a trip the employee submits (16-12-2026: nobody told them before)
        (new ApprovalEmailService())->send_dinas_superior($id ?? '');

        $res['message'] = 'Business trip created';
        $res['data'] = (new DinasTripFormatter())->detail(TrnDinasNewModel::with(DinasTripFormatter::DETAIL_WITH)->find($id));
        return $this->jsonTrue($res);
    }

    protected function request_employee(string $nik): ?BiodataModel
    {
        return $this->active_employees(BiodataModel::with('riwayat_detail_perusahaan.detail_perusahaan'))->where('nik', $nik)->first();
    }

    protected function request_activity(): ?string
    {
        return ActivityModel::where('kategori', 'dinas')->where('is_claim_dinas', 1)->value('kode');
    }

    // Employee row (passport only, identity from biodata, none on a guest trip) and guests; returns ref => passenger id.
    private function create_passengers(TrnDinasNewModel $trip, array $input, string $user): array
    {
        $refs = [];
        if ($trip->employee_travels !== 0) {
            $employee = new TrnDinasPassengerModel();
            $employee->id_dinas = $trip->id;
            $employee->passenger_type = 'employee';
            $employee->nik = $trip->nik;
            $this->set_fields($employee, is_array($input['employee'] ?? null) ? $input['employee'] : [], self::PASSPORT);
            $this->save_new($employee, $user);
            $refs['employee'] = $employee->id;
        }

        $guests = $input['guests'] ?? [];
        if (!is_array($guests) || !array_is_list($guests)) {
            throw DinasRefusal::key('guests_must_be_a_list');
        }
        foreach ($guests as $index => $guest_input) {
            $guest_input = is_array($guest_input) ? $guest_input : [];
            $ref = trim((string)($guest_input['ref'] ?? '')) ?: 'guest_' . ($index + 1);
            if (isset($refs[$ref])) {
                throw DinasRefusal::key('guest_ref_duplicated', ['arg1' => $ref]);
            }
            $guest = new TrnDinasPassengerModel();
            $guest->id_dinas = $trip->id;
            $guest->passenger_type = 'guest';
            $this->set_fields($guest, $guest_input, self::GUEST);
            if ($guest->guest_gender !== null && !in_array($guest->guest_gender, ['P', 'L'], true)) {
                throw DinasRefusal::key('guest_gender_must_be_p_or_l');
            }
            $this->save_new($guest, $user);
            $refs[$ref] = $guest->id;
        }
        return $refs;
    }

    protected function create_leg(TrnDinasNewModel $trip, int $seq, array $input, array $refs, string $user): void
    {
        $leg = new TrnDinasDestinationModel();
        $leg->id_dinas = $trip->id;
        $leg->seq = $seq;
        $this->set_fields($leg, $input, self::LEG);
        $this->check_leg($leg);
        $this->save_new($leg, $user);

        foreach (['transports' => [TrnDinasTransportPassengerModel::class, 'id_transport'],
                     'hotels' => [TrnDinasHotelPassengerModel::class, 'id_hotel']] as $key => [$link_class, $foreign_key]) {
            $rows = $input[$key] ?? [];
            if (!is_array($rows) || !array_is_list($rows)) {
                throw DinasRefusal::key('destination_field_must_be_list', ['arg1' => $seq, 'arg2' => $key]);
            }
            foreach ($rows as $row_input) {
                $row_input = is_array($row_input) ? $row_input : [];
                $row = $key === 'transports' ? new TrnDinasTransportModel() : new TrnDinasHotelModel();
                $row->id_destination = $leg->id;
                $key === 'transports' ? $this->set_transport($row, $row_input) : $this->set_hotel($row, $row_input);
                $this->save_new($row, $user);
                $this->link_passengers($row, $link_class, $foreign_key, $this->passenger_ids($row_input['passengers'] ?? null, $refs, $seq), $user);
            }
        }
    }

    // Row passenger refs -> trip passenger ids.
    private function passenger_ids($passengers, array $refs, int $seq): array
    {
        if (!is_array($passengers) || !$passengers) {
            throw DinasRefusal::key('destination_passengers_required', ['arg1' => $seq]);
        }
        return array_map(function ($ref) use ($refs, $seq) {
            if (!is_scalar($ref) || !isset($refs[(string)$ref])) {
                throw DinasRefusal::key('destination_unknown_passenger', ['arg1' => $seq, 'arg2' => is_scalar($ref) ? $ref : '?']);
            }
            return $refs[(string)$ref];
        }, array_values($passengers));
    }

    // generate_id_dinas_new(): DNS/YYYY/MM/NNNNN, above both the old and the new header.
    protected function new_trip_id(): string
    {
        $id = DB::connection('ess_transaction')->selectOne('SELECT generate_id_dinas_new() AS id')?->id;
        if (!$id) {
            throw DinasRefusal::key('trip_id_generation_failed');
        }
        return $id;
    }

    // Employees who have not resigned and have no approved termination (same as ESSTransaksiController::get_employees).
    private function active_employees($query)
    {
        return $query->where(fn($q) => $q->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00'))
            ->whereDoesntHave('trn_terminasi', fn($q) => $q->whereNotNull('approved_at'));
    }

    // Reloads the saved trip graph, makes origin_city follow the first live leg and checks rules B-E (failure = refusal).
    private function checked_graph(string $id): TrnDinasNewModel
    {
        $trip = TrnDinasNewModel::with(array_merge(DinasTripFormatter::DETAIL_WITH, [
            'destinations.transports.passengers.passenger', 'destinations.hotels.passengers.passenger',
        ]))->find($id);
        $rules = new DinasRuleService();
        $first = $rules->legs($trip)->first();
        if ($first && $trip->origin_city !== $first->origin_city) {
            $trip->origin_city = $first->origin_city;
            $trip->save();
        }
        if ($error = $rules->check($trip, true)) {
            throw $error;
        }
        return $trip;
    }

    // Header input checks (codes exist, required fields); the rules check the rest on the saved graph.
    protected function check_header(TrnDinasNewModel $trip): void
    {
        if (!$trip->start_date || !$trip->end_date) {
            throw DinasRefusal::key('start_date_and_end_date_are_required');
        }
        if ($trip->start_date > $trip->end_date) {
            throw DinasRefusal::key('end_date_must_not_be_before_the_start_date');
        }
        if (trim((string)$trip->purpose) === '') {
            throw DinasRefusal::key('purpose_is_required');
        }
        if (!in_array((string)$trip->end_date_estimated, ['0', '1'], true)) {
            throw DinasRefusal::key('end_date_estimated_must_be_0_or_1');
        }
        $this->must_exist(MstDinasTripTypeModel::class, $trip->kode_trip_type, 'Trip type');
        $this->must_exist(MstDinasRouteTypeModel::class, $trip->kode_route_type, 'Route type');
        $this->must_exist(MstDinasRequestTypeModel::class, $trip->kode_request_type, 'Request type');
        $this->must_exist(PerusahaanModel::class, $trip->kode_perusahaan, 'Company');
    }

    private function set_transport(TrnDinasTransportModel $row, array $input): void
    {
        $this->set_fields($row, $input, self::TRANSPORT);
        (new DinasProviderService())->validate($row);
        $this->must_exist(MstTransportTypeModel::class, $row->kode_transport_type, 'Transport type');
        $this->must_exist(MstTransportOperatorModel::class, $row->kode_operator_requested, 'Operator', true);
        $this->must_exist(MstTransportLocationModel::class, $row->origin_location, 'Origin location', true);
        $this->must_exist(MstTransportLocationModel::class, $row->destination_location, 'Destination location', true);
        if (!$row->departure_at) {
            throw DinasRefusal::key('departure_time_is_required');
        }
    }

    private function set_hotel(TrnDinasHotelModel $row, array $input): void
    {
        $this->set_fields($row, $input, self::HOTEL);
        $this->must_exist(HotelModel::class, $row->kode_hotel, 'Hotel', true);
        $this->check_room_types($row);
        if (!$row->exists && $row->smoking_requested === null) {
            $row->smoking_requested = 0;
        }
        if (!$row->check_in || !$row->check_out) {
            throw DinasRefusal::key('check_in_and_check_out_are_required');
        }
    }

    // Room count is a whole number 1..50 and is frozen once OM's rooms exist; breakfast and smoking flags are 0 or 1 (booleans
    // accepted); a new hotel without a smoking preference gets 0.
    // The room type is not asked here, OM assigns it per room.
    private function check_room_types(TrnDinasHotelModel $row): void
    {
        $rooms = filter_var($row->jumlah_kamar, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
        if ($rooms === false) {
            throw DinasRefusal::key('jumlah_kamar_invalid');
        }
        if ($row->exists && $row->isDirty('jumlah_kamar') && $row->rooms()->exists()) {
            throw DinasRefusal::key('jumlah_kamar_locked_rooms_exist');
        }
        $row->jumlah_kamar = $rooms;
        foreach (['breakfast_requested', 'smoking_requested'] as $column) {
            $value = is_bool($row->{$column}) ? (int)$row->{$column} : $row->{$column};
            if ($value !== null && !in_array((string)$value, ['0', '1'], true)) {
                throw DinasRefusal::key('field_must_be_0_or_1', ['arg1' => ucfirst(str_replace('_', ' ', $column))]);
            }
            $row->{$column} = $value === null ? null : (int)$value;
        }
    }

    private function check_leg(TrnDinasDestinationModel $leg): void
    {
        $this->must_exist(KotaModel::class, $leg->origin_city, 'Origin city');
        $this->must_exist(KotaModel::class, $leg->destination_city, 'Destination city');
        // A leg made here is always new, so both cities are newly chosen.
        $this->must_be_active_city($leg->origin_city, 'Origin city');
        $this->must_be_active_city($leg->destination_city, 'Destination city');
        if (!$leg->departure_date) {
            throw DinasRefusal::key('departure_date_is_required');
        }
    }

    // Links $passenger_ids (trip passenger ids) to a new transport / hotel row.
    private function link_passengers($row, string $class, string $foreign_key, array $passenger_ids, string $user): void
    {
        foreach (array_values(array_unique(array_map('intval', $passenger_ids))) as $id_passenger) {
            $link = new $class();
            $link->{$foreign_key} = $row->id;
            $link->id_passenger = $id_passenger;
            $this->save_new($link, $user);
        }
    }

    protected function save_new($model, string $user): void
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
            if (!array_key_exists($column, $input)) {
                continue;
            }
            $value = is_string($input[$column]) ? trim($input[$column]) : $input[$column];
            $value = $value === '' ? null : $value;
            if ($value !== null && !is_scalar($value)) {
                throw DinasRefusal::key('field_not_valid', ['arg1' => ucfirst(str_replace('_', ' ', $column))]);
            }

            if ($value !== null && in_array($column, self::DATES, true)) {
                $date = DateTime::createFromFormat('!Y-m-d', (string)$value);
                if (!$date || $date->format('Y-m-d') !== $value) {
                    throw DinasRefusal::key('field_must_be_date', ['arg1' => ucfirst(str_replace('_', ' ', $column))]);
                }
            }
            if ($value !== null && in_array($column, self::DATETIMES, true)) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', (string)$value) || !strtotime((string)$value)) {
                    throw DinasRefusal::key('field_must_be_datetime', ['arg1' => ucfirst(str_replace('_', ' ', $column))]);
                }
                $value = Carbon::parse($value)->format('Y-m-d H:i:s');
            }
            $model->{$column} = $value;
        }
    }

    protected function must_exist(string $class, $kode, string $label, bool $nullable = false): void
    {
        if ($kode === null && $nullable) {
            return;
        }
        if ($kode === null || !$class::where('kode', $kode)->exists()) {
            throw DinasRefusal::key('lookup_not_found', ['arg1' => $label]);
        }
    }
}
