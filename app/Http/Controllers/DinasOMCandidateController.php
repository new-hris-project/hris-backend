<?php

namespace App\Http\Controllers;

use App\Models\ActivityModel;
use App\Models\Compat\KotaModel;
use App\Models\MstDinasRouteTypeModel;
use App\Models\TrnCandidateModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Services\DinasApprovalService;
use App\Services\DinasBookingService;
use App\Services\DinasCandidateService;
use App\Services\DinasRefusal;
use App\Services\DinasRuleService;
use App\Services\DinasTripFormatter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * OM create and cancel of a candidate relocation trip (docs/superpowers/specs/2026-11-02-dinas-candidate-trip-design.md). The
 * nik and approver_nik stay NULL, including on family-only trips after onboarding. Mobile lookups skip the trip. OM creates it, so both
 * approval steps are done on create. Later changes go through the normal OM edit routes.
 */
class DinasOMCandidateController extends DinasOMCreateController
{
    private const HEADER = ['purpose', 'deskripsi', 'kode_trip_type', 'kode_request_type', 'kode_perusahaan'];

    private const PASSPORT = ['passport_number', 'passport_expiry'];

    private const ROUTE_TYPE = 'SINGLE';

    //### LOOKUPS ####
    // GET dinas_candidates?text=: candidates who can get a new trip (max 50).
    public function dinas_candidates(Request $request): void
    {
        $service = app(DinasCandidateService::class);

        $text = $request->query('text');
        $res['data'] = $service->eligible(is_string($text) ? trim($text) : '')
            ->map(fn (TrnCandidateModel $candidate): array => [
                'kode' => $candidate->kode,
                'nama' => $service->name($candidate),
                'no_hp' => $candidate->no_hp,
                'email' => $candidate->email,
                'can_travel' => (bool) $candidate->can_travel,
            ])->values();

        $this->jsonTrue($res);
    }

    // GET dinas_candidate_family?kode=: existing living spouses/children and their assignment history.
    public function dinas_candidate_family(Request $request): void
    {
        $kode_input = $request->query('kode');
        $kode = is_string($kode_input) ? trim($kode_input) : '';
        if ($kode === '') {
            $this->jsonFalse(['message' => 'Kode candidate is required!']);
            return;
        }
        $candidate = TrnCandidateModel::with(['detail', 'family.hubungan'])->where('kode', $kode)->first();
        if (! $candidate) {
            $this->jsonFalse(['message' => 'Candidate not found']);
            return;
        }
        $service = app(DinasCandidateService::class);
        $refusal = $service->refuse_reason($kode);

        $res['data'] = [
            'candidate' => [
                'kode' => $candidate->kode,
                'nama' => $service->name($candidate),
                'no_hp' => $candidate->no_hp,
                'email' => $candidate->email,
                'jenis_kelamin' => $candidate->detail?->jenis_kelamin,
                'tanggal_lahir' => $candidate->detail?->tanggal_lahir,
                'can_travel' => $refusal === null,
                'travel_refusal_reason' => $refusal,
            ],
            'family' => $service->family_options($candidate),
        ];

        $this->jsonTrue($res);
    }

    //### CREATE ####

    /**
     * POST dinas_candidate: the whole trip in one transaction. Header columns, kode_candidate, candidate_travels (default 1), candidate {PASSPORT},
     * family [{id_candidate_family, ref, PASSPORT}] and one destination {origin_city, destination_city, transports, hotels}, whose
     * rows are the same as POST trn_dinas. passengers = refs: "candidate" or a relative's ref (default "guest_1", "guest_2", ...).
     */
    public function create_dinas_candidate(Request $request): void
    {
        $user = (string) $this->getNik($request->bearerToken());
        $input = $request->all();
        $kode_input = $input['kode_candidate'] ?? null;
        $kode = is_string($kode_input) ? trim($kode_input) : '';
        if ($kode === '') {
            $this->jsonFalse(['message' => 'Kode candidate is required!']);
            return;
        }
        $travels = $input['candidate_travels'] ?? 1;
        if (! in_array($travels, [0, 1, '0', '1', false, true], true)) {
            $this->jsonFalse(['message' => 'Candidate travels must be 0 or 1']);
            return;
        }
        $candidate_travels = (bool) $travels;
        if (! is_array($input['destination'] ?? null)) {
            $this->jsonFalse(['message' => 'Destination is required!']);
            return;
        }
        $activity = ActivityModel::where('kategori', 'dinas')->where('is_claim_dinas', 1)->value('kode');
        if (! $activity) {
            $this->jsonFalse(['message' => 'Business trip activity not found. Please contact HRIS']);
            return;
        }

        $id = null;
        $this->in_transaction(function () use ($input, $user, $kode, $activity, $candidate_travels, &$id): void {
            $service = app(DinasCandidateService::class);
            if ($reason = $service->refuse_reason($kode, $candidate_travels)) {
                throw new DinasRefusal($reason);
            }
            $start = $this->candidate_departure($input['destination'], $candidate_travels);
            $now = Carbon::now();

            $trip = new TrnDinasNewModel();
            $this->set_fields($trip, $input, self::HEADER);
            $trip->kode_candidate = $kode;
            $trip->candidate_travels = (int) $candidate_travels;
            $trip->employee_travels = 0;
            $trip->revision = 1;
            $trip->start_date = $start;
            $trip->end_date = $start;
            $trip->end_date_estimated = 0;
            $trip->kode_route_type = self::ROUTE_TYPE;
            $trip->kode_activity = $activity;
            $trip->approved_at = $now;
            $trip->approved_by = $user;
            $trip->approved_final_at = $now;
            $trip->approved_final_by = $user;
            $this->check_header($trip);
            if (! MstDinasRouteTypeModel::where('kode', self::ROUTE_TYPE)->where('active', 1)->exists()) {
                throw DinasRefusal::key('single_trip_route_inactive');
            }

            $origin = $input['destination']['origin_city'] ?? null;
            $trip->origin_city = is_string($origin) ? trim($origin) : '';
            $this->must_exist(KotaModel::class, $trip->origin_city ?: null, 'Origin city');
            $this->must_be_active_city($trip->origin_city, 'Origin city');
            $trip->id = $this->new_trip_id();
            $trip->created_at = $now;
            $trip->updated_at = $now;
            $trip->created_by = $user;
            $trip->updated_by = $user;
            $this->save_trip($trip);
            $id = $trip->id;

            $refs = $this->create_candidate_passengers($trip, $input, $user, $service);
            $this->create_leg($trip, 1, ['departure_date' => $start, 'return_date' => null] + $input['destination'], $refs, $user);

            $this->checked_candidate_graph($trip->id, $service);
            // Final approval is stamped above, so the hotels get their empty rooms here (approve_dinas does it for the other trips).
            $booking = new DinasBookingService();
            foreach (TrnDinasHotelModel::whereHas('leg', fn (Builder $query): Builder => $query->where('id_dinas', $trip->id))->get() as $hotel) {
                $booking->ensure_rooms($hotel, $user);
            }
            $approvals = new DinasApprovalService();
            $approvals->log($trip, 'superior', 'approved', $user, null, true);
            $approvals->log($trip, 'om', 'approved', $user, null, true);
            app(\App\Services\DinasNotificationService::class)->approved($trip->id);
        }, 'Failed to create business trip');

        $res['message'] = 'Business trip created';
        $trip = TrnDinasNewModel::with(DinasTripFormatter::DETAIL_WITH)->find($id);
        $res['data'] = (new DinasCandidateService())->with_candidate_detail((new DinasTripFormatter())->detail($trip), $trip);

        $this->jsonTrue($res);
    }

    // PATCH cancel_dinas_candidate {id, reason}. Rows stay as history; live supplier bookings must be canceled first.
    // Cancellation releases the candidate's one-time entitlement. Family assignments remain in history.
    public function cancel_dinas_candidate(Request $request)
    {
        $nik = $this->getNik($request->bearerToken());
        $this->answer_refusal(fn () => (new \App\Services\DinasBookingService())->refuse_unless_om($nik));
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            return $this->jsonFalse(['message' => 'Reason is required!']);
        }

        $this->in_transaction(function () use ($request, $nik, $reason) {
            $trip = $this->lock_trip($request->input('id', ''));
            $this->refuse_if_closed($trip);
            if ($trip->kode_candidate === null) {
                throw DinasRefusal::key('candidate_dinas_only');
            }
            if ($trip->finished_at) {
                throw DinasRefusal::key('trip_already_finished');
            }

            (new \App\Services\DinasCancellationService())->refuse_if_booked($trip);
            $trip->canceled_at = Carbon::now();
            $trip->canceled_by = $nik;
            $trip->canceled_reason = $reason;
            $trip->updated_at = Carbon::now();
            $trip->updated_by = $nik;
            $trip->save();
            (new \App\Services\DinasActivitySync())->sync($trip, $nik);
        }, 'Failed to cancel dinas');

        $res['message'] = 'Dinas canceled successfully';

        return $this->jsonTrue($res);
    }

    // Starting dates until sync_dates runs: candidate transport, or family transport when the candidate does not travel.
    private function candidate_departure(array $destination, bool $candidate_travels = true): string
    {
        $rows = is_array($destination['transports'] ?? null) ? $destination['transports'] : [];
        $dates = collect($rows)
            ->filter(fn (mixed $row): bool => is_array($row) && is_array($row['passengers'] ?? null)
                && ($candidate_travels ? in_array('candidate', $row['passengers'], true) : $row['passengers'] !== []))
            ->map(fn (array $row): int|false => strtotime(is_string($row['departure_at'] ?? null) ? $row['departure_at'] : ''))->filter();
        if ($dates->isEmpty()) {
            throw DinasRefusal::key($candidate_travels ? 'candidate_transport_departure_required' : 'family_transport_departure_required');
        }

        return date('Y-m-d', $dates->min());
    }

    // The candidate and the chosen relatives; returns ref => passenger id.
    private function create_candidate_passengers(TrnDinasNewModel $trip, array $input, string $user, DinasCandidateService $service): array
    {
        $refs = [];
        if (($trip->candidate_travels ?? 1) === 1) {
            $candidate = new TrnDinasPassengerModel();
            $candidate->id_dinas = $trip->id;
            $service->fill_candidate($candidate, TrnCandidateModel::with('detail')->where('kode', $trip->kode_candidate)->first());
            $this->set_fields($candidate, is_array($input['candidate'] ?? null) ? $input['candidate'] : [], self::PASSPORT);
            $this->save_new($candidate, $user);
            $refs['candidate'] = $candidate->id;
        }

        $family = $input['family'] ?? [];
        if (! is_array($family) || ! array_is_list($family)) {
            throw DinasRefusal::key('family_must_be_list');
        }
        foreach ($family as $index => $relative_input) {
            $relative_input = is_array($relative_input) ? $relative_input : [];
            $ref_input = $relative_input['ref'] ?? '';
            if (! is_string($ref_input)) {
                throw DinasRefusal::key('family_ref_must_be_string');
            }
            $ref = trim($ref_input) ?: 'guest_'.($index + 1);
            if ($ref === 'candidate' || isset($refs[$ref])) {
                throw DinasRefusal::key('family_ref_duplicated', ['arg1' => $ref]);
            }
            $relative = new TrnDinasPassengerModel();
            $relative->id_dinas = $trip->id;
            $service->fill_relative($relative, $trip, $relative_input['id_candidate_family'] ?? null);
            $this->set_fields($relative, $relative_input, self::PASSPORT);
            $this->save_new($relative, $user);
            $refs[$ref] = $relative->id;
        }
        if ($refs === []) {
            throw DinasRefusal::key('family_dinas_needs_member');
        }

        return $refs;
    }

    // Two OMs creating at once: the second hits the unique key on live_candidate_key.
    private function save_trip(TrnDinasNewModel $trip): void
    {
        try {
            $trip->save();
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'UQ_trn_dinas_new_live_candidate')) {
                throw DinasRefusal::key('candidate_already_has_dinas');
            }
            throw $e;
        }
    }

    // Reloads the saved trip, applies the derived dates and checks rules B-E (failure = refusal).
    private function checked_candidate_graph(string $id, DinasCandidateService $service): void
    {
        $trip = TrnDinasNewModel::with(array_merge(DinasTripFormatter::DETAIL_WITH, [
            'destinations.transports.passengers.passenger', 'destinations.hotels.passengers.passenger',
        ]))->find($id);
        $service->sync_dates($trip);
        $trip->save();
        if ($error = (new DinasRuleService())->check($trip, true)) {
            throw $error;
        }
    }
}
