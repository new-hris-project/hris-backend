<?php

// Keep in sync with api-employee-self-service/app/Services/DinasTripFormatter.php

namespace App\Services;

use App\Models\Compat\BiodataModel;
use App\Models\MstDinasMetodePembayaranModel;
use App\Models\TrnDinasBookingCancellationModel;
use App\Models\TrnDinasFileModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasHotelModel;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Response shape of a new dinas trip, the same for the OM web (api-hris) and mobile (ESS). Load the trip with LIST_WITH or
 * DETAIL_WITH first; people's names come from one biodata query per call.
 */
class DinasTripFormatter
{
    public const LIST_WITH = [
        'trip_type', 'route_type', 'request_type', 'origin_kota', 'passengers', 'approvals',
        'destinations.origin_kota', 'destinations.destination_kota', 'pending_cancellation',
    ];

    /** The list rows' transport and hotel summaries read these. Without them the summaries are null, not "nothing requested". */
    public const LIST_BOOKING_WITH = [
        'transports.current_round.pending_cancellation', 'transports.passengers.passenger', 'transports.active_reschedule',
        'hotels.current_round.pending_cancellation', 'hotels.passengers.passenger', 'hotels.active_reschedule',
    ];

    /** Open reschedule status => who holds the next step, as shown in a list summary's reschedule_open. */
    private const RESCHEDULE_HOLDER = ['waiting_superior' => 'waiting_superior', 'waiting_om' => 'waiting_om', 'booking' => 'waiting_om',
        'issuing' => 'waiting_om', 'waiting_confirmation' => 'waiting_acceptance'];

    public const DETAIL_WITH = [
        'destinations.transports.current_round.reschedules.items', 'destinations.hotels.current_round.reschedules.items',
        'destinations.hotels.travel_agent',
        'destinations.transports.active_reschedule.items', 'destinations.hotels.active_reschedule.items',
        'destinations.transports.rejected_reschedule', 'destinations.hotels.rejected_reschedule',
        'destinations.transports.current_round.completed_cancellation', 'destinations.hotels.current_round.completed_cancellation',
        'destinations.transports.current_round.latest_cancellation', 'destinations.hotels.current_round.latest_cancellation',
        'destinations.transports.pending_change', 'destinations.hotels.pending_change',
        'pending_cancellation', 'latest_cancellation',
        'destinations.transports.current_round.pending_cancellation', 'destinations.hotels.current_round.pending_cancellation',
        'trip_type', 'route_type', 'request_type', 'activity', 'perusahaan', 'origin_kota', 'passengers', 'approvals',
        'destinations.origin_kota', 'destinations.destination_kota',
        'destinations.transports.transport_type', 'destinations.transports.operator_requested', 'destinations.transports.operator', 'destinations.transports.travel_agent',
        'destinations.transports.origin_loc', 'destinations.transports.destination_loc', 'destinations.transports.passengers', 'destinations.transports.passengers.media', 'destinations.transports.passengers.metode_pembayaran', 'destinations.transports.passengers.kelas_maskapai',
        'destinations.hotels.hotel', 'destinations.hotels.room_type_requested', 'destinations.hotels.room_type', 'destinations.hotels.rooms.room_type', 'destinations.hotels.passengers', 'destinations.hotels.passengers.media', 'destinations.hotels.passengers.metode_pembayaran',
    ];

    public function __construct(private DinasRuleService $rules = new DinasRuleService())
    {
    }

    /** @param Collection<TrnDinasNewModel> $trips */
    public function list(Collection $trips): array
    {
        $names = $this->names($trips->flatMap(fn ($t) => [$t->nik, $t->created_by, $t->claimed_by]));

        return $trips->map(fn (TrnDinasNewModel $trip) => [
            'id' => $trip->id,
            'nik' => $trip->nik,
            'employee_travels' => (int) ($trip->employee_travels ?? 1),
            'kode_candidate' => $trip->kode_candidate,
            'candidate_travels' => $trip->kode_candidate === null ? null : (int) ($trip->candidate_travels ?? 1),
            'nama_employee' => $names[$trip->nik] ?? null,
            'revision' => $trip->revision,
            'status' => $trip->status,
            'badges' => $this->badges($trip),
            // Which side holds the rejected reschedule behind the "Reschedule Rejected" badge: transport, hotel or both.
            'reschedule_rejected_sides' => $this->rejected_reschedule_sides($trip),
            'is_ongoing' => $this->is_ongoing($trip),
            'ever_approved_final' => $trip->ever_approved_final,
            'start_date' => $trip->start_date,
            'end_date' => $trip->end_date,
            'end_date_estimated' => $trip->end_date_estimated,
            'actual_return_date' => $trip->actual_return_date,
            'purpose' => $trip->purpose,
            'nama_trip_type' => $trip->trip_type?->nama,
            'nama_route_type' => $trip->route_type?->nama,
            'nama_request_type' => $trip->request_type?->nama,
            'origin_city' => $trip->origin_city,
            'nama_origin_city' => $trip->origin_kota?->nama,
            'route' => $this->route_text($trip),
            'guest_count' => $trip->passengers->where('passenger_type', 'guest')->whereNull('canceled_at')->count(),
            'approved_at' => $trip->approved_at,
            'approved_final_at' => $trip->approved_final_at,
            'is_golden_ticket' => $this->approved_automatically($trip),
            'created_at' => $this->datetime($trip->created_at),
            'created_by' => $trip->created_by,
            'nama_requester' => $names[$trip->created_by] ?? null,
            'is_transport' => $this->has_side($trip, 'transport'),
            'is_hotel' => $this->has_side($trip, 'hotel'),
            'cancellation_pending' => $this->cancellation_pending($trip),
            'has_booking' => (int) ($trip->booked_transport_count ?? 0) + (int) ($trip->booked_hotel_count ?? 0) > 0,
            'unseen_changes' => (int) ($trip->unseen_changes ?? 0),
            'claimed_by' => $trip->claimed_by,
            'nama_claimed_by' => $trip->claimed_by ? ($names[$trip->claimed_by] ?? null) : null,
            'rejected_reason' => $trip->rejected_reason,
            'canceled_reason' => $trip->canceled_reason,
            'booking_progress' => $this->booking_progress($trip),
            'transport_summary' => $this->side_summary($trip, 'transports'),
            'hotel_summary' => $this->side_summary($trip, 'hotels'),
        ])->values()->all();
    }

    /**
     * Whether the current revision was approved automatically (a golden ticket), not by a manager. The approval log holds an
     * automatic approval for this revision; an older revision's automatic approval does not count.
     */
    public function approved_automatically(TrnDinasNewModel $trip): bool
    {
        return $trip->approvals->contains(fn ($a): bool => (int) $a->revision === (int) $trip->revision
            && $a->action === 'approved' && (int) $a->is_auto === 1);
    }

    /**
     * Labels the app shows on a trip, from its status (Excel, 2026-11-06). `status` is unchanged. Canceled replaces Trip Approved;
     * Reschedule Rejected only follows Trip Approved. An unknown status gives no badge.
     *
     * @return array<int, string>
     */
    private function badges(TrnDinasNewModel $trip): array
    {
        return match ($trip->status) {
            TrnDinasNewModel::STATUS_PENDING_SUPERIOR, TrnDinasNewModel::STATUS_PENDING_OM => ['Pending'],
            TrnDinasNewModel::STATUS_APPROVED => $this->rejected_reschedule_sides($trip) !== [] ? ['Trip Approved', 'Reschedule Rejected'] : ['Trip Approved'],
            TrnDinasNewModel::STATUS_FINISHED => ['Finished'],
            TrnDinasNewModel::STATUS_REJECTED => ['Rejected'],
            TrnDinasNewModel::STATUS_CANCELED => ['Canceled'],
            default => [],
        };
    }

    /**
     * Sides (transport, hotel) with an active item whose reschedule the superior rejected. The list reads the counts from
     * DinasListQueryService::with_counts; the detail reads the loaded rows (DETAIL_WITH). With neither loaded it returns [] rather
     * than query per trip.
     *
     * @return array<int, string>
     */
    private function rejected_reschedule_sides(TrnDinasNewModel $trip): array
    {
        if (isset($trip->rejected_reschedule_transport_count) || isset($trip->rejected_reschedule_hotel_count)) {
            return array_keys(array_filter(['transport' => (int) $trip->rejected_reschedule_transport_count > 0,
                'hotel' => (int) $trip->rejected_reschedule_hotel_count > 0]));
        }
        if (! $trip->relationLoaded('destinations')) {
            return [];
        }
        $legs = $trip->destinations->whereNull('canceled_at');
        $has = fn (string $relation): bool => $legs->contains(fn ($leg): bool => $leg->{$relation}->whereNull('canceled_at')->contains(
            fn ($row): bool => $row->relationLoaded('rejected_reschedule') && $row->rejected_reschedule !== null));

        return array_keys(array_filter(['transport' => $has('transports'), 'hotel' => $has('hotels')]));
    }

    /**
     * Booking progress of one side (transport or hotel) of a trip, from its active rows and current booking rounds. State is the
     * row that needs the most attention: needs_new_offer, not_booked, accepted_awaiting_issue, waiting_acceptance, then issued.
     * "not_requested" = no active row; null = the rows were not loaded, so nothing is known.
     */
    private function side_summary(TrnDinasNewModel $trip, string $relation): ?array
    {
        if (! $trip->relationLoaded($relation)) {
            return null;
        }
        $rows = $trip->{$relation};
        $counts = array_fill_keys(['not_booked', 'waiting_acceptance', 'needs_new_offer', 'accepted_awaiting_issue', 'issued'], 0);
        foreach ($rows->whereNull('canceled_at') as $row) {
            $counts[$this->row_state($row)]++;
        }
        $active = array_sum($counts);
        $state = 'not_requested';
        foreach (['needs_new_offer', 'not_booked', 'accepted_awaiting_issue', 'waiting_acceptance', 'issued'] as $candidate) {
            if ($counts[$candidate] > 0) {
                $state = $candidate;
                break;
            }
        }

        return ['state' => $state, 'active' => $active, 'counts' => $counts,
            // Any row, canceled ones too: a canceled trip can still owe the supplier a cancellation.
            'supplier_follow_up' => $rows->contains(fn ($row) => $row->current_round?->pending_cancellation !== null),
            'reschedule_open' => $this->reschedule_open($rows)];
    }

    /**
     * Active rows with an open reschedule, by who holds the next step. Null when the rows' active_reschedule was not loaded.
     *
     * @return array{waiting_superior: int, waiting_om: int, waiting_acceptance: int}|null
     */
    private function reschedule_open(Collection $rows): ?array
    {
        $open = $rows->whereNull('canceled_at');
        if ($open->contains(fn ($row): bool => ! $row->relationLoaded('active_reschedule'))) {
            return null;
        }
        $counts = ['waiting_superior' => 0, 'waiting_om' => 0, 'waiting_acceptance' => 0];
        foreach ($open as $row) {
            $holder = self::RESCHEDULE_HOLDER[$row->active_reschedule?->status ?? ''] ?? null;
            if ($holder !== null) {
                $counts[$holder]++;
            }
        }

        return $counts;
    }

    /**
     * A trip cancellation is waiting for the superior or for OM. pending_id_dinas stays set through both steps, so the relation covers
     * both. False when the relation was not loaded, rather than a query per trip.
     */
    private function cancellation_pending(TrnDinasNewModel $trip): bool
    {
        return $trip->relationLoaded('pending_cancellation') && $trip->pending_cancellation !== null;
    }

    /**
     * Whether the trip has a transport or hotel (side = transport|hotel) for the list chips. A canceled trip keeps the chip for rows that
     * were booked, because OM cancelling a row sets its canceled_at before the trip itself is canceled.
     */
    private function has_side(TrnDinasNewModel $trip, string $side): bool
    {
        $count = ($trip->status === TrnDinasNewModel::STATUS_CANCELED ? 'kept_' : 'active_').$side.'_count';

        return (int) ($trip->{$count} ?? 0) > 0;
    }

    /** Same states as DinasListQueryService::row_state(); a booked row with no round is an old booking, already accepted. */
    private function row_state(TrnDinasTransportModel|TrnDinasHotelModel $row): string
    {
        if (! $row->booking_at) {
            // a rental car has no Book step
            return DinasBookingService::direct_issue($row) ? 'accepted_awaiting_issue' : 'not_booked';
        }
        $status = $row->current_round?->confirmation_status ?? 'legacy_exempt';
        if ($status === 'pending') {
            return 'waiting_acceptance';
        }
        if (in_array($status, ['rejected', 'needs_offer'], true)) {
            return 'needs_new_offer';
        }
        $links = $row->passengers->filter(fn ($link) => $link->passenger && ! $link->passenger->canceled_at);

        return $links->isNotEmpty() && $links->every(fn ($link) => $link->issued_at) ? 'issued' : 'accepted_awaiting_issue';
    }

    private ?string $actor = null;

    private function booking_progress(TrnDinasNewModel $trip): string
    {
        $total = (int) $trip->active_transport_count + (int) $trip->active_hotel_count;
        $issued = (int) $trip->issued_transport_count + (int) $trip->issued_hotel_count;
        $booked = (int) $trip->booked_transport_count + (int) $trip->booked_hotel_count;

        return $total > 0 && $issued === $total ? 'Issued' : ($booked > 0 ? 'Booking' : 'Not booked');
    }

    private bool $actor_is_om = false;

    public function detail(TrnDinasNewModel $trip, ?string $actor = null): array
    {
        $this->actor = $actor;
        $this->actor_is_om = $actor !== null && (new DinasBookingService())->is_om($actor);
        $legs = $trip->destinations->sortBy('seq')->values();
        $passengers = $trip->passengers->keyBy('id');
        foreach ($legs as $leg) {
            foreach ($leg->hotels->concat($leg->transports) as $row) {
                $row->setRelation('leg', $leg);
            }
        }
        $names = $this->names(collect([
            $trip->nik, $trip->created_by, $trip->updated_by, $trip->approver_nik, $trip->approved_by, $trip->approved_final_by,
            $trip->rejected_by, $trip->canceled_by, $trip->finished_by, $trip->claimed_by, $trip->latest_cancellation?->approver_nik,
        ])->concat($trip->approvals->pluck('created_by'))->concat($trip->passengers->pluck('canceled_by'))
            ->concat($legs->pluck('canceled_by'))
            ->concat($legs->flatMap(fn ($l) => $l->transports->concat($l->hotels)->flatMap(fn ($r) => [$r->booking_by, $r->canceled_by])))
            ->concat($legs->flatMap(fn ($l) => $l->transports->concat($l->hotels)->flatMap(fn ($r) => $r->passengers->pluck('issued_by')))));
        $name = fn ($nik) => $nik ? ($names[$nik] ?? null) : null;
        $emails = $this->emails(collect([$trip->nik, $trip->created_by, $trip->approver_nik]));

        return [
            'id' => $trip->id,
            'cancellation' => $this->cancellation($trip, $name),
            'cancellation_pending' => $trip->pending_cancellation !== null,
            'cancel_blockers' => (new DinasCancellationService())->blockers($trip),
            'can_decide_cancellation' => $trip->pending_cancellation !== null && $trip->pending_cancellation->status === 'pending' && $trip->pending_cancellation->approver_nik === $actor
                && $trip->pending_cancellation->requested_by !== $actor,
            'cancellation_denial_reason' => $trip->pending_cancellation ? 'Dinas cancellation is pending' : null,
            'nik' => $trip->nik,
            'employee_travels' => (int) ($trip->employee_travels ?? 1),
            'kode_candidate' => $trip->kode_candidate,
            'candidate_travels' => $trip->kode_candidate === null ? null : (int) ($trip->candidate_travels ?? 1),
            'nama_employee' => $name($trip->nik),
            'email_employee' => $emails[$trip->nik] ?? null,
            'revision' => $trip->revision,
            'status' => $trip->status,
            'badges' => $this->badges($trip),
            // Which side holds the rejected reschedule behind the "Reschedule Rejected" badge: transport, hotel or both.
            'reschedule_rejected_sides' => $this->rejected_reschedule_sides($trip),
            'is_ongoing' => $this->is_ongoing($trip),
            'is_finished' => $trip->is_finished,
            'ever_approved_final' => $trip->ever_approved_final,
            'start_date' => $trip->start_date,
            'end_date' => $trip->end_date,
            'end_date_estimated' => $trip->end_date_estimated,
            'purpose' => $trip->purpose,
            'deskripsi' => $trip->deskripsi,
            'kode_activity' => $trip->kode_activity,
            'nama_activity' => $trip->activity?->nama,
            'kode_trip_type' => $trip->kode_trip_type,
            'nama_trip_type' => $trip->trip_type?->nama,
            'is_international' => $trip->trip_type?->is_international,
            'kode_route_type' => $trip->kode_route_type,
            'nama_route_type' => $trip->route_type?->nama,
            'is_round_trip' => $trip->route_type?->is_round_trip,
            'end_date_estimable' => $trip->route_type?->end_date_estimable,
            'kode_request_type' => $trip->kode_request_type,
            'nama_request_type' => $trip->request_type?->nama,
            'allow_hotel' => $trip->request_type?->allow_hotel,
            'allow_ticket' => $trip->request_type?->allow_ticket,
            'kode_perusahaan' => $trip->kode_perusahaan,
            'nama_perusahaan' => $trip->perusahaan?->nama,
            'origin_city' => $trip->origin_city,
            'nama_origin_city' => $trip->origin_kota?->nama,
            'approver_nik' => $trip->approver_nik,
            'nama_approver' => $name($trip->approver_nik),
            'email_approver' => $emails[$trip->approver_nik] ?? null,
            'approved_at' => $trip->approved_at,
            'approved_by' => $trip->approved_by,
            'nama_approved_by' => $name($trip->approved_by),
            'approved_final_at' => $trip->approved_final_at,
            'approved_final_by' => $trip->approved_final_by,
            'nama_approved_final_by' => $name($trip->approved_final_by),
            'rejected_at' => $trip->rejected_at,
            'rejected_by' => $trip->rejected_by,
            'nama_rejected_by' => $name($trip->rejected_by),
            'rejected_reason' => $trip->rejected_reason,
            'canceled_at' => $trip->canceled_at,
            'canceled_by' => $trip->canceled_by,
            'nama_canceled_by' => $name($trip->canceled_by),
            'canceled_reason' => $trip->canceled_reason,
            'finished_at' => $trip->finished_at,
            'finished_by' => $trip->finished_by,
            'nama_finished_by' => $name($trip->finished_by),
            'actual_return_date' => $trip->actual_return_date,
            'attendance_end' => $trip->attendance_end,
            'late_return_days' => $trip->late_return_days,
            'created_at' => $this->datetime($trip->created_at),
            'created_by' => $trip->created_by,
            'nama_requester' => $name($trip->created_by),
            'email_requester' => $emails[$trip->created_by] ?? null,
            'updated_at' => $this->datetime($trip->updated_at),
            'updated_by' => $trip->updated_by,
            'claimed_by' => $trip->claimed_by,
            'nama_claimed_by' => $name($trip->claimed_by),
            'approvals' => $trip->approvals->map(fn ($a) => [
                'id' => $a->id,
                'revision' => $a->revision,
                'step' => $a->step,
                'action' => $a->action,
                'reason' => $a->reason,
                'is_auto' => $a->is_auto,
                'created_at' => $this->datetime($a->created_at),
                'created_by' => $a->created_by,
                'nama_created_by' => $name($a->created_by),
            ])->values()->all(),
            'passengers' => $trip->passengers->map(fn ($p) => [
                'id' => $p->id,
                'passenger_type' => $p->passenger_type,
                'is_candidate' => (int) $p->is_candidate,
                'id_candidate_family' => $p->id_candidate_family,
                'nik' => $p->nik,
                'nama' => $this->passenger_name($p, $names),
                'guest_name' => $p->guest_name,
                'guest_ktp' => $p->guest_ktp,
                'guest_phone' => $p->guest_phone,
                'guest_gender' => $p->guest_gender,
                'guest_birth_date' => $p->guest_birth_date,
                'passport_number' => $p->passport_number,
                'passport_expiry' => $p->passport_expiry,
                'canceled_at' => $p->canceled_at,
                'canceled_by' => $p->canceled_by,
                'nama_canceled_by' => $name($p->canceled_by),
            ])->values()->all(),
            'destinations' => $legs->map(fn ($leg) => [
                'id' => $leg->id,
                'seq' => $leg->seq,
                'origin_city' => $leg->origin_city,
                'nama_origin_city' => $leg->origin_kota?->nama,
                'destination_city' => $leg->destination_city,
                'nama_destination_city' => $leg->destination_kota?->nama,
                'departure_date' => $leg->departure_date,
                'return_date' => $leg->return_date,
                'canceled_at' => $leg->canceled_at,
                'canceled_by' => $leg->canceled_by,
                'nama_canceled_by' => $name($leg->canceled_by),
                'canceled_reason' => $leg->canceled_reason,
                'transports' => $leg->transports->map(fn ($row) => [
                    'id' => $row->id,
                    'kode_transport_type' => $row->kode_transport_type,
                    'nama_transport_type' => $row->transport_type?->nama,
                    'is_intercity' => $row->transport_type?->is_intercity,
                    'kode_operator_requested' => $row->kode_operator_requested,
                    'operator_requested_text' => $row->operator_requested_text,
                    'is_extra' => (int) ($row->is_extra ?? 0),
                    'nama_operator_requested' => $row->operator_requested?->nama ?? $row->operator_requested_text,
                    'kode_operator' => $row->kode_operator,
                    'operator_text' => $row->operator_text,
                    'nama_operator' => $row->operator?->nama ?? $row->operator_text,
                    'kode_travel_agent' => $row->kode_travel_agent,
                    'nama_travel_agent' => $row->travel_agent?->nama,
                    'travel_agent_text' => $row->travel_agent_text,
                    'origin_location' => $row->origin_location,
                    'nama_origin_location' => $row->origin_loc?->nama,
                    'short_code_origin_location' => $row->origin_loc?->short_code,
                    'destination_location' => $row->destination_location,
                    'nama_destination_location' => $row->destination_loc?->nama,
                    'short_code_destination_location' => $row->destination_loc?->short_code,
                    'origin_text' => $row->origin_text,
                    'destination_text' => $row->destination_text,
                    'departure_at' => $row->departure_at,
                    'arrival_at' => $row->arrival_at,
                    'return_at' => $row->return_at,
                    'deskripsi' => $row->deskripsi,
                    'tanggal_pesan' => $row->tanggal_pesan,
                    'flight_number' => $row->flight_number,
                ] + $this->row_common($row, $trip, $passengers, $names, 'nomor_tiket'))->values()->all(),
                'hotels' => $leg->hotels->map(fn ($row) => [
                    'kode_travel_agent' => $row->kode_travel_agent,
                    'nama_travel_agent' => $row->travel_agent?->nama,
                    'travel_agent_text' => $row->travel_agent_text,
                    'id' => $row->id,
                    'kode_hotel' => $row->kode_hotel,
                    'nama_hotel' => $row->hotel?->nama ?? $row->hotel_lainnya,
                    'hotel_lainnya' => $row->hotel_lainnya,
                    'hotel_kerja_sama' => DinasBookingService::partner_hotel($row), // booked by Guarantee Letter, else by voucher
                    'kode_room_type_requested' => $row->kode_room_type_requested,
                    'nama_room_type_requested' => $row->room_type_requested?->nama,
                    'breakfast_requested' => $row->breakfast_requested === null ? null : (int) $row->breakfast_requested,
                    'smoking_requested' => $row->smoking_requested === null ? null : (int) $row->smoking_requested,
                    'kode_dinas_media' => $row->kode_dinas_media,
                    'kode_room_type' => $row->kode_room_type,
                    'nama_room_type' => $row->room_type?->nama,
                    'breakfast_included' => $row->breakfast_included === null ? null : (int) $row->breakfast_included,
                    'jumlah_kamar' => $row->jumlah_kamar,
                    'tanggal_pesan' => $row->tanggal_pesan,
                    'no_gl' => $row->no_gl,
                    'rooms' => $row->rooms->sortBy('id')->map(fn ($room) => [
                        'id' => $room->id,
                        'kode_room_type' => $room->kode_room_type,
                        'nama_room_type' => $room->room_type?->nama,
                        'smoking_room' => (int) $room->smoking_room,
                        'breakfast_included' => $room->breakfast_included === null ? null : (int) $room->breakfast_included,
                    ])->values()->all(),
                    'check_in' => $row->check_in,
                    'check_out' => $row->check_out,
                    'deskripsi' => $row->deskripsi,
                ] + $this->row_common($row, $trip, $passengers, $names, 'nomor_booking'))->values()->all(),
            ])->all(),
        ];
    }

    /** Keep pending requests separate from completed issue/refund outcomes. */
    public function row_status(TrnDinasTransportModel|TrnDinasHotelModel $row, Collection $passengers): string
    {
        if ($row->active_reschedule) {
            return 'Reschedule';
        }
        $active = $row->passengers->filter(fn ($rp) => ! ($passengers[$rp->id_passenger]->canceled_at ?? null));
        if ($row->current_round?->canceled_at && $row->current_round?->completed_cancellation && $active->contains(fn ($rp) => $rp->issued_at !== null)) {
            return 'Refund';
        }
        if ($row->canceled_at) {
            return 'Canceled';
        }
        if (! $row->booking_at) {
            return 'Pending';
        }
        if ($active->isEmpty() || $active->contains(fn ($rp) => $rp->issued_at === null)) {
            return 'Book';
        }

        return $this->was_rescheduled($row) ? 'Rescheduled' : 'Issued';
    }

    /** A reschedule of the current round was finished (its replacement ticket is issued). An open reschedule is not finished. */
    public function was_rescheduled(TrnDinasTransportModel|TrnDinasHotelModel $row): bool
    {
        return ! $row->active_reschedule
            && ($row->current_round?->reschedules->contains(fn ($reschedule): bool => $reschedule->status === 'issued') ?? false);
    }

    // A supplier cancellation with what the form collected: the payment method name and every cancellation file (cancellation_file_path
    // stays the first one). Cancellations made before several files existed fall back to that single path.
    public function cancellation_card(TrnDinasNewModel $trip, ?TrnDinasBookingCancellationModel $cancellation): ?array
    {
        if (! $cancellation) {
            return null;
        }

        return $cancellation->toArray() + [
            'nama_dinas_metode_pembayaran' => $cancellation->kode_dinas_metode_pembayaran ? MstDinasMetodePembayaranModel::where('kode', $cancellation->kode_dinas_metode_pembayaran)->value('nama') : null,
            'files' => $this->files_of($trip, TrnDinasFileModel::OWNER_CANCELLATION, $cancellation->id, $cancellation->cancellation_file_path, $cancellation->id_round),
        ];
    }

    private function unavailable_reschedule($row): ?array
    {
        if ($row->active_reschedule || ! $row->current_round || ! $row->current_round->relationLoaded('reschedules')) {
            return null;
        }
        $latest = $row->current_round->reschedules->sortByDesc('id')->first();
        if (! $latest || $latest->status !== 'unavailable') {
            return null;
        }

        return ['id' => $latest->id, 'reason' => $latest->decision_note() ?? $latest->reason, 'request_reason' => $latest->reason,
            'requested' => $latest->requested_values, 'at' => $latest->updated_at];
    }

    // A refund that belongs to a whole-trip cancellation is answered on the trip (om_denied), not on the row.
    private function rejected_refund($row): ?array
    {
        $latest = $row->current_round?->relationLoaded('latest_cancellation') ? $row->current_round->latest_cancellation : null;
        if (! $latest || $latest->status !== 'rejected' || $latest->id_cancellation !== null) {
            return null;
        }

        return ['id' => $latest->id, 'reason' => $latest->decided_reason, 'request_reason' => $latest->requested_reason, 'at' => $latest->decided_at];
    }

    // Shared booking / issue part of a transport or hotel row.
    private function row_common($row, TrnDinasNewModel $trip, Collection $passengers, Collection $names, string $number): array
    {
        return [
            'id_current_booking_round' => $row->id_current_booking_round,
            'current_round' => $row->current_round,
            'confirmation_status' => $row->current_round?->confirmation_status,
            'offer_version' => $row->current_round?->offer_version,
            'booking_cancellation' => $this->cancellation_card($trip, $row->current_round?->pending_cancellation),
            'completed_booking_cancellation' => $this->cancellation_card($trip, $row->current_round?->completed_cancellation),
            'after_issue_request' => $row->active_reschedule ? ['id' => $row->active_reschedule->id, 'type' => 'reschedule',
                'status' => $row->active_reschedule->status, 'reason' => $row->active_reschedule->reason,
                'old_dates' => array_intersect_key($row->active_reschedule->original_values, $row->active_reschedule->requested_values),
                'new_dates' => $row->active_reschedule->requested_values, 'offer' => $row->active_reschedule->offer,
                'biaya_reschedule' => $row->active_reschedule->biaya_reschedule,
                // Passenger link ids that already have a replacement ticket staged; web must not read issued_values for this.
                'replaced_passengers' => $row->active_reschedule->items->whereNotNull('issued_values')->pluck('id_passenger_link')->map(fn ($id): int => (int) $id)->values()->all()] : null,
            // The superior rejected a reschedule of this row: it keeps its booking and cannot be rescheduled again.
            // reason = the superior's note (rows rejected before 12-12-2026 kept it in the request), request_reason = the requester's
            'reschedule_rejected' => $row->relationLoaded('rejected_reschedule') && $row->rejected_reschedule
                ? ['id' => $row->rejected_reschedule->id, 'reason' => $row->rejected_reschedule->decision_note() ?? $row->rejected_reschedule->reason,
                    'request_reason' => $row->rejected_reschedule->reason] : null,
            // OM answered the latest reschedule request of this booking with "not available" (F-F); null once a new request is made
            'reschedule_unavailable' => $this->unavailable_reschedule($row),
            // OM answered the last refund request of this booking with "rejected": the booking stays; null once a new request is made
            'refund_rejected' => $this->rejected_refund($row),
            'capabilities' => $this->booking_capabilities($row, $trip),
            'pending_change' => $row->pending_change,
            'booking_file_path' => $row->booking_file_path,
            'booking_files' => $this->files_of($trip, TrnDinasFileModel::OWNER_ROUND, $row->id_current_booking_round, $row->booking_file_path),
            'booking_at' => $row->booking_at,
            'booking_by' => $row->booking_by,
            'nama_booking_by' => $row->booking_by ? ($names[$row->booking_by] ?? null) : null,
            'canceled_at' => $row->canceled_at,
            'canceled_by' => $row->canceled_by,
            'nama_canceled_by' => $row->canceled_by ? ($names[$row->canceled_by] ?? null) : null,
            'canceled_reason' => $row->canceled_reason,
            'status' => $this->row_status($row, $passengers),
            'rescheduled' => $this->was_rescheduled($row),
            'out_of_range' => ! $row->canceled_at && $this->rules->out_of_range($row, $trip),
            'passengers' => $row->passengers->map(function ($rp) use ($row, $trip, $passengers, $names, $number) {
                $passenger = $passengers[$rp->id_passenger] ?? null;

                return [
                    'id' => $rp->id,
                    'id_passenger' => $rp->id_passenger,
                    'passenger_type' => $passenger?->passenger_type,
                    'nama' => $passenger ? $this->passenger_name($passenger, $names) : null,
                    'passenger_removed' => (bool) $passenger?->canceled_at,
                    $number => $rp->{$number},
                    'harga' => $rp->harga,
                    'biaya_reschedule' => $rp->biaya_reschedule,
                    'biaya_refund' => $rp->biaya_refund,
                    'catatan_biaya' => $rp->catatan_biaya,
                    'kode_dinas_media' => $rp->kode_dinas_media,
                    'nama_dinas_media' => $rp->media?->nama,
                    'kode_dinas_kelas_maskapai' => $rp->kode_dinas_kelas_maskapai,
                    'nama_dinas_kelas_maskapai' => $rp->relationLoaded('kelas_maskapai') ? $rp->kelas_maskapai?->nama : null,
                    'kode_dinas_metode_pembayaran' => $rp->kode_dinas_metode_pembayaran,
                    'nama_dinas_metode_pembayaran' => $rp->metode_pembayaran?->nama,
                    'tanggal_realisasi' => $rp->tanggal_realisasi,
                    'harga_refund' => $rp->harga_refund,
                    'file_path' => $rp->file_path,
                    'ticket_files' => $this->files_of($trip, $row instanceof TrnDinasTransportModel ? TrnDinasFileModel::OWNER_TRANSPORT_PASSENGER : TrnDinasFileModel::OWNER_HOTEL_PASSENGER,
                        $rp->id, $rp->file_path, $row->id_current_booking_round),
                    'issued_at' => $rp->issued_at,
                    'issued_by' => $rp->issued_by,
                    'nama_issued_by' => $rp->issued_by ? ($names[$rp->issued_by] ?? null) : null,
                ] + ($row instanceof TrnDinasTransportModel && DinasBookingService::direct_issue($row) ? $rp->only(DinasBookingRoundService::RENTAL_FIELDS) : []);
            })->values()->all(),
        ];
    }

    /** @var array<string, Collection> trn_dinas_file rows per trip id, read once per trip */
    private array $trip_file_rows = [];

    /**
     * The files of one owner in the current round, in upload order. $legacy_path is the old single path column: it stands in as one
     * file for rows saved before trn_dinas_file existed. A booking file belongs to the round itself, so its $owner_id is the round id.
     *
     * @return array<int, array{id: ?int, file_path: string, file_name: string, seq: int, mime_type: string, available: bool}>
     */
    private function files_of(TrnDinasNewModel $trip, string $owner_type, mixed $owner_id, ?string $legacy_path, mixed $id_round = null): array
    {
        $this->trip_file_rows[$trip->id] ??= TrnDinasFileModel::where('id_dinas', $trip->id)->orderBy('seq')->get();
        $id_round ??= $owner_id;
        $files = $this->trip_file_rows[$trip->id]
            ->filter(fn (TrnDinasFileModel $file): bool => $file->owner_type === $owner_type && (int) $file->owner_id === (int) $owner_id && (int) $file->id_round === (int) $id_round)
            ->map(fn (TrnDinasFileModel $file): array => $this->file_item((int) $file->id, $file->file_path, $file->file_name ?? basename($file->file_path), $file->seq))
            ->values()->all();
        if ($files === [] && $legacy_path) {
            $files[] = $this->file_item(null, $legacy_path, basename($legacy_path), 1);
        }

        return $files;
    }

    // available = the file is really on disk now (same rule as GET dinas_request/file); mime_type comes from the name.
    private function file_item(?int $id, string $file_path, string $file_name, mixed $seq): array
    {
        $disk = new DinasFileAvailability;

        return ['id' => $id, 'file_path' => $file_path, 'file_name' => $file_name, 'seq' => $seq, 'mime_type' => $disk->mime_type(pathinfo($file_name, PATHINFO_EXTENSION) !== '' ? $file_name : $file_path), 'available' => $disk->exists($file_path)];
    }

    private function booking_capabilities(TrnDinasTransportModel|TrnDinasHotelModel $row, TrnDinasNewModel $trip): array
    {
        $round = $row->current_round;
        $frozen = $trip->pending_cancellation !== null;
        $supplier_pending = $round?->pending_cancellation !== null;
        $open = ! $trip->canceled_at && ! $trip->rejected_at && ! $row->leg->canceled_at;
        $booked = $round && $round->booking_at && ! $round->canceled_at && ! $row->canceled_at;
        $live_passengers = $row->passengers->filter(fn ($p) => ! ($trip->passengers->firstWhere('id', $p->id_passenger)?->canceled_at));
        $pending_change = $row->pending_change !== null;
        $issued = $live_passengers->contains(fn ($p) => $p->issued_at !== null);
        $reschedule = $row->active_reschedule;
        // Book: a plain unbooked row, or a reschedule the OM has accepted and not booked yet (same rules as DinasOMController::book).
        $bookable = $open && ! $frozen && $this->actor_is_om && $trip->approved_final_at !== null
            && ($reschedule ? $reschedule->status === 'booking' : ! $row->booking_at && ! $row->canceled_at);
        // a partner hotel is booked by its Guarantee Letter: no Book, no answer of the requester, no Issue
        $partner = DinasBookingService::partner_hotel($row);
        $letter = $partner && $open && ! $row->canceled_at && ! $frozen && ! $supplier_pending && ! $round?->canceled_at && $this->actor_is_om && $trip->approved_final_at !== null;
        // a rental car skips Book: an unbooked one is issued at once
        $direct = $bookable && ! $reschedule && DinasBookingService::direct_issue($row);

        return [
            'can_book' => $bookable && ! $direct && ! $partner,
            'can_request_reschedule' => $open && $booked && ! $frozen && ! $supplier_pending && ! $reschedule
                && ! $row->rejected_reschedule && $live_passengers->isNotEmpty() && $live_passengers->every(fn ($p) => $p->issued_at !== null)
                && $trip->created_by === $this->actor && $trip->approved_final_at !== null && ! $trip->finished_at,
            'can_edit' => $open && ! $row->canceled_at && ! $frozen && ! $supplier_pending && ! $issued
                && ($trip->created_by === $this->actor || $this->actor_is_om),
            'can_request_booking_cancellation' => $open && $booked && ! $frozen && ! $supplier_pending && ! $reschedule
                && ($this->actor_is_om || $this->actor === $trip->created_by),
            // While a trip cancellation is waiting for OM, OM may still answer the supplier requests that belong to it.
            'can_complete_booking_cancellation' => $this->actor_is_om && $supplier_pending
                && (! $frozen || (int) $round->pending_cancellation->id_cancellation === (int) $trip->pending_cancellation->id),
            'can_confirm' => ! $partner && $open && $booked && ! $frozen && ! $supplier_pending && ! $pending_change && (! $reschedule || $reschedule->status === 'waiting_confirmation') && $round->confirmation_status === 'pending'
                && $live_passengers->isNotEmpty()
                && (new DinasBookingRoundService())->may_confirm($trip, (string) $this->actor),
            'can_issue' => ! $partner && ($direct || ($open && $booked && ! $frozen && ! $supplier_pending && ! $pending_change && (! $reschedule || $reschedule->status === 'issuing') && $this->actor_is_om && $trip->approved_final_at !== null
                && in_array($round->confirmation_status, ['confirmed', 'legacy_exempt'], true))),
            // send = the first letter (or the one with the new dates of a reschedule), resend = again for a booked hotel
            'can_send_gl' => $letter && ($reschedule ? $reschedule->status === 'booking' : ! $issued),
            'can_resend_gl' => $letter && $issued && ! $reschedule,
            // the price comes from the hotel's invoice; after the realisation it changes there
            'can_set_price' => $partner && $this->actor_is_om && $issued && ! $reschedule && $row->passengers->contains(fn ($p) => $p->issued_at !== null && $p->tanggal_realisasi === null),
            'can_rebook' => $open && $round && $round->canceled_at !== null && ! $frozen && ! $supplier_pending
                && $this->actor_is_om && $trip->approved_final_at !== null,
            'denial_reason' => $frozen ? 'Dinas cancellation is pending' : ($supplier_pending ? 'Supplier cancellation is pending'
                : (! $open ? 'Trip or destination is closed' : null)),
        ];
    }

    // The latest cancellation, plus OM's answer: decided_reason stays the manager's note.
    // nama_approver is the cancellation's own approver, which can differ from the trip's approver.
    private function cancellation(TrnDinasNewModel $trip, callable $name): ?array
    {
        $cancellation = $trip->latest_cancellation;
        if (! $cancellation) {
            return null;
        }
        $denial = (new DinasCancellationService())->om_denial($cancellation);

        return $cancellation->toArray() + [
            'nama_approver' => $name($cancellation->approver_nik),
            'om_denied_reason' => $denial?->decided_reason,
            'om_denied_by' => $denial?->decided_by,
            'om_denied_at' => $denial?->decided_at,
        ];
    }

    // Approved and today inside the trip dates (display only).
    private function is_ongoing(TrnDinasNewModel $trip): bool
    {
        $today = Carbon::today()->format('Y-m-d');

        return $trip->status === TrnDinasNewModel::STATUS_APPROVED && $trip->start_date <= $today && $trip->end_date >= $today;
    }

    // "Surabaya - Jakarta - Surabaya" over the non-canceled legs.
    private function route_text(TrnDinasNewModel $trip): string
    {
        $legs = $trip->destinations->whereNull('canceled_at')->sortBy('seq')->values();
        if ($legs->isEmpty()) {
            return '';
        }

        return $legs->map(fn ($l) => $l->destination_kota?->nama ?? $l->destination_city)
            ->prepend($legs->first()->origin_kota?->nama ?? $legs->first()->origin_city)->implode(' - ');
    }

    private function passenger_name($passenger, Collection $names): ?string
    {
        return $passenger->passenger_type === 'employee' ? ($names[$passenger->nik] ?? null) : $passenger->guest_name;
    }

    // nik => nama.
    private function names(Collection $niks): Collection
    {
        $niks = $niks->filter()->unique()->values();

        return $niks->isEmpty() ? collect() : BiodataModel::whereIn('nik', $niks)->pluck('nama', 'nik');
    }

    // nik => office email, else personal email, else null.
    private function emails(Collection $niks): Collection
    {
        $niks = $niks->filter()->unique()->values();

        return $niks->isEmpty() ? collect() : BiodataModel::whereIn('nik', $niks)->get(['nik', 'email_kantor', 'email_pribadi'])
            ->mapWithKeys(fn ($b) => [$b->nik => trim((string) $b->email_kantor) ?: (trim((string) $b->email_pribadi) ?: null)]);
    }

    private function datetime($value): ?string
    {
        return $value ? Carbon::parse($value)->format('Y-m-d H:i:s') : null;
    }
}
