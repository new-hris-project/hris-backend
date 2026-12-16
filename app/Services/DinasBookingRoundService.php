<?php

// Keep in sync with api-employee-self-service/app/Services/DinasBookingRoundService.php

namespace App\Services;

use App\Models\TrnDinasBookingCancellationModel;
use App\Models\TrnDinasBookingEventModel;
use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Models\TrnDinasDestinationModel;
use Illuminate\Support\Collection;
use Carbon\Carbon;

// All mutations run inside the caller's trip-first transaction. Never mutate historical snapshots.
class DinasBookingRoundService
{
    // The preliminary read only discovers the trip ID. Return fresh models after acquiring the trip and parent locks.
    public function lock_booking(string $class, $id): array
    {
        if (! is_scalar($id) || (string) $id === '') {
            throw DinasRefusal::key('booking_id_required');
        }
        $reference = $class::with('leg')->find($id);
        if (! $reference || ! $reference->leg) {
            throw DinasRefusal::key('booking_not_found');
        }
        $trip = \App\Models\TrnDinasNewModel::where('id', $reference->leg->id_dinas)->lockForUpdate()->firstOrFail();
        $row = $class::where('id', $id)->lockForUpdate()->firstOrFail()->load('leg');

        return [$row, $trip];
    }

    public function lock_parents($trip): void
    {
        foreach ([TrnDinasHotelModel::class, TrnDinasTransportModel::class] as $class) {
            $class::whereHas('leg', fn ($q) => $q->where('id_dinas', $trip->id))->orderBy('id')->lockForUpdate()->get();
        }
    }

    public function offer_inventory($trip): array
    {
        $offers = [];
        foreach ($trip->destinations as $leg) {
            foreach ($leg->hotels->concat($leg->transports) as $row) {
                if ($row->booking_at && ! $row->canceled_at) {
                    $offers[get_class($row).':'.$row->id] = $this->offer_signature($row, $trip);
                }
            }
        }

        return $offers;
    }

    private function offer_signature($row, $trip): array
    {
        $snapshot = $this->snapshot($row);
        $snapshot['trip'] = array_intersect_key($trip->getAttributes(), array_flip(['start_date', 'end_date', 'end_date_estimated',
            'purpose', 'deskripsi', 'kode_activity', 'kode_trip_type', 'kode_route_type', 'kode_request_type', 'kode_perusahaan', 'origin_city']));
        $strip = function (array $data) use (&$strip): array {
            foreach ($data as $key => $value) {
                if (in_array($key, ['created_at', 'created_by', 'updated_at', 'updated_by'], true)) {
                    unset($data[$key]);
                } elseif (is_array($value)) {
                    $data[$key] = $strip($value);
                }
            }

            return $data;
        };

        return $strip($snapshot);
    }

    public function reconcile_offers($trip, array $before, string $by): void
    {
        foreach ($trip->destinations as $leg) {
            foreach ($leg->hotels->concat($leg->transports) as $row) {
                $key = get_class($row).':'.$row->id;
                $after = isset($before[$key]) ? $this->offer_signature($row, $trip) : null;
                if ($after !== null && $before[$key] !== $after) {
                    // A new city makes the old offer wrong: OM has to publish a new one before anyone can accept or issue it.
                    $this->city_changed($before[$key], $after)
                        ? $this->require_new_offer($row, $by, 'A city of this booking changed')
                        : $this->publish_offer($row, $by, 'Trip or booking details changed');
                }
            }
        }
    }

    // The origin or destination city of the leg differs between two offer signatures.
    private function city_changed(array $before, array $after): bool
    {
        foreach (['origin_city', 'destination_city'] as $column) {
            if (($before['leg'][$column] ?? null) !== ($after['leg'][$column] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Marks the current offer as outdated: confirmation_status becomes needs_offer, so can_confirm and can_issue are false
     * until OM publishes a replacement (publish_offer sets it back to pending). The offer version stays the same.
     */
    public function require_new_offer(TrnDinasTransportModel|TrnDinasHotelModel $row, string $by, string $reason): void
    {
        $this->refuse_offer_change($row);
        $round = $this->current_round($row);
        if (! $round || ! $round->booking_at || $round->canceled_at) {
            throw DinasRefusal::key('replacement_offer_needs_active_round');
        }
        $round->confirmation_status = 'needs_offer';
        $round->confirmed_at = null;
        $round->confirmed_by = null;
        $round->confirmation_note = null;
        $round->updated_by = $by;
        $round->save();
        $this->event($row, $round, 'needs_offer', $by, $reason);
        app(DinasNotificationService::class)->new_offer_needed($round);
    }

    public const PASSENGER_FIELDS = ['harga', 'file_path', 'issued_at', 'issued_by', 'biaya_reschedule', 'biaya_refund',
        'catatan_biaya', 'kode_dinas_media', 'kode_dinas_metode_pembayaran', 'tanggal_realisasi', 'harga_refund'];

    /** Car and driver of a rental car per passenger, typed at Issue (the user, 16-12-2026). rental_catatan is optional; harga_tambahan is the additional price, entered after the issue. */
    public const RENTAL_FIELDS = ['rental_tipe_mobil', 'rental_plat_nomor', 'rental_nama_driver', 'rental_hp_driver', 'rental_email', 'rental_catatan', 'harga_tambahan'];

    public function row_fields($row): array
    {
        return array_merge(['booking_file_path', 'booking_at', 'booking_by', 'canceled_at', 'canceled_by', 'canceled_reason'],
            $row instanceof TrnDinasTransportModel ? ['kode_operator', 'operator_text', 'kode_travel_agent', 'travel_agent_text', 'tanggal_pesan', 'flight_number'] : ['tanggal_pesan', 'kode_dinas_media', 'kode_travel_agent', 'travel_agent_text', 'no_gl_urut', 'no_gl']);
    }

    public function passenger_fields($row): array
    {
        return array_merge(self::PASSENGER_FIELDS, $row instanceof TrnDinasTransportModel ? [...self::RENTAL_FIELDS, 'nomor_tiket', 'kode_dinas_kelas_maskapai', 'coa'] : ['nomor_booking', 'biaya_laundry']);
    }

    public function current_round($row): ?TrnDinasBookingRoundModel
    {
        if (! $row->id_current_booking_round) {
            return null;
        }
        $round = TrnDinasBookingRoundModel::where('id', $row->id_current_booking_round)->lockForUpdate()->first();
        $foreign = $row instanceof TrnDinasTransportModel ? 'id_transport' : 'id_hotel';
        if (! $round || (int) $round->{$foreign} !== (int) $row->id || $round->id_dinas !== $row->leg->id_dinas) {
            throw DinasRefusal::key('round_not_in_booking');
        }

        return $round;
    }

    public function ensure_round($row, string $by): TrnDinasBookingRoundModel
    {
        if ($round = $this->current_round($row)) {
            return $round;
        }
        if ($row->booking_at || ($row instanceof TrnDinasHotelModel && ($row->no_gl || $row->no_gl_urut !== null)) || $row->passengers()->whereNotNull('issued_at')->exists()) {
            throw DinasRefusal::key('booking_history_not_backfilled');
        }

        return $this->new_round($row, 1, $by);
    }

    private function new_round($row, int $number, string $by): TrnDinasBookingRoundModel
    {
        $round = new TrnDinasBookingRoundModel();
        foreach ($this->row_fields($row) as $column) {
            $round->{$column} = $row->{$column};
        }
        $round->id_dinas = $row->leg->id_dinas;
        $foreign = $row instanceof TrnDinasTransportModel ? 'id_transport' : 'id_hotel';
        $round->{$foreign} = $row->id;
        $round->round_no = $number;
        $round->offer_version = 1;
        $round->confirmation_status = 'pending';
        $round->created_by = $by;
        $round->updated_by = $by;
        $round->save();
        $row->id_current_booking_round = $round->id;
        $row->updated_by = $by;
        $row->save();
        $row->unsetRelation('current_round');

        return $round;
    }

    public function project($row, TrnDinasBookingRoundModel $round): void
    {
        foreach ($this->row_fields($row) as $column) {
            $row->{$column} = $round->{$column};
        }
        $row->updated_by = $round->updated_by;
        $row->save();
    }

    public function expected($row, $id, $version = null): TrnDinasBookingRoundModel
    {
        $round = $this->current_round($row);
        if (! $round || ! is_scalar($id) || (string) $round->id !== (string) $id
            || ($version !== null && (! is_scalar($version) || (string) $round->offer_version !== (string) $version))) {
            throw DinasRefusal::key('booking_round_stale');
        }

        return $round;
    }

    public function refuse_if_booking_pending($row): void
    {
        if ($row->id_current_booking_round && TrnDinasBookingCancellationModel::where('pending_id_round', $row->id_current_booking_round)->exists()) {
            throw DinasRefusal::key('booking_cancellation_pending', [], ['id_round' => $row->id_current_booking_round]);
        }
    }

    public function refuse_offer_change($row): void
    {
        $this->refuse_if_booking_pending($row);
        if ($row->passengers()->whereNotNull('issued_at')->exists()) {
            throw DinasRefusal::key('offer_has_issued_passengers');
        }
    }

    public function snapshot($row): array
    {
        $row->load(['passengers.passenger', 'leg']);
        $snapshot = ['row' => $row->getAttributes(), 'leg' => $row->leg->getAttributes(), 'trip' => $row->leg->dinas->getAttributes(),
            'passengers' => $row->passengers->map(fn ($p) => $p->getAttributes() + ['passenger' => $p->passenger?->getAttributes()])->all()];
        if ($row instanceof TrnDinasHotelModel) {
            $snapshot['rooms'] = $row->rooms()->orderBy('id')->get()->map->getAttributes()->all();
            // These legacy hotel-wide columns were never written by the new flow; actual configuration lives in rooms.
            foreach (['kode_room_type_requested', 'kode_room_type', 'breakfast_included'] as $column) {
                unset($snapshot['row'][$column]);
            }
        }

        return $snapshot;
    }

    public function event($row, TrnDinasBookingRoundModel $round, string $type, string $by, ?string $reason = null, ?array $snapshot = null, ?string $key = null): TrnDinasBookingEventModel
    {
        $event = new TrnDinasBookingEventModel();
        $event->id_round = $round->id;
        $event->tipe = $type;
        $event->offer_version = $round->offer_version;
        $event->alasan = $reason;
        $event->snapshot = $snapshot ?? $this->snapshot($row);
        $event->idempotency_key = $key;
        $event->created_at = Carbon::now();
        $event->created_by = $by;
        $event->save();

        return $event;
    }

    // prices: [{id: passenger-link ID, harga: whole Rupiah}], exactly the active passenger set.
    public function quote_prices($row, array $prices, string $by): void
    {
        $this->refuse_offer_change($row);
        $passengers = $row->passengers()->whereHas('passenger', fn ($q) => $q->whereNull('canceled_at'))->get()->keyBy('id');
        $given = [];
        foreach ($prices as $price) {
            if (! is_array($price) || ! is_scalar($price['id'] ?? null) || ! is_scalar($price['harga'] ?? null)
                || ! preg_match('/^\d+$/', (string) $price['harga']) || (float) $price['harga'] > 2147483647
                || ! $passengers->has($price['id']) || isset($given[$price['id']])) {
                throw DinasRefusal::key('offer_prices_invalid');
            }
            $given[$price['id']] = (int) $price['harga'];
        }
        if (! $passengers->count() || count($given) !== $passengers->count()) {
            throw DinasRefusal::key('offer_price_required');
        }
        foreach ($passengers as $passenger) {
            $passenger->harga = $given[$passenger->id];
            $passenger->updated_by = $by;
            $passenger->save();
        }
    }

    public function publish_offer(TrnDinasTransportModel|TrnDinasHotelModel $row, string $by, string $reason, bool $notify = false): void
    {
        $this->refuse_offer_change($row);
        $round = $this->current_round($row);
        if (! $round || ! $round->booking_at || $round->canceled_at) {
            throw DinasRefusal::key('replacement_offer_needs_active_round');
        }
        $round->offer_version++;
        $round->confirmation_status = 'pending';
        $round->confirmed_at = null;
        $round->confirmed_by = null;
        $round->confirmation_note = null;
        foreach ($this->row_fields($row) as $column) {
            $round->{$column} = $row->{$column};
        }
        $round->updated_by = $by;
        $round->save();
        $this->project($row, $round);
        $this->event($row, $round, 'offer', $by, $reason);
        if ($notify) {
            app(DinasNotificationService::class)->booked($round->id_dinas, (string) $round->offer_version);
        }
    }

    /**
     * Who may accept or reject OM's booking offer: the requester, and also the traveller on an employee trip.
     * A guest trip (employee_travels = 0) has the sponsor in nik, but only the requester answers.
     * A candidate trip has no nik, so the list is only the requester: the HRIS user who made the trip answers OM's offer (09-12-2026).
     *
     * @return array<int, string>
     */
    public function confirmers(TrnDinasNewModel $trip): array
    {
        $niks = $trip->employee_travels === 0 ? [$trip->created_by] : [$trip->created_by, $trip->nik];

        return array_values(array_unique(array_filter($niks, fn ($nik) => $nik !== null && $nik !== '')));
    }

    // Every trip, a candidate trip too, waits for its requester (and the employee on an employee trip) to accept OM's offer before
    // OM issues. Until 09-12-2026 a candidate trip was confirmed by OM's own booking (api-hris eeb1d64f); the user asked for the
    // employee-trip process instead.
    public function may_confirm(TrnDinasNewModel $trip, string $by): bool
    {
        return in_array($by, $this->confirmers($trip), true);
    }

    public function confirm(TrnDinasTransportModel|TrnDinasHotelModel $row, mixed $id, mixed $version, bool $accept, ?string $reason, string $by): TrnDinasBookingRoundModel
    {
        if ((! is_int($version) && ! is_string($version)) || ! preg_match('/^[1-9]\d*$/', (string) $version)) {
            throw DinasRefusal::key('offer_version_required');
        }
        (new DinasRowChangeRequestService())->refuse_if_pending($row);
        $this->refuse_if_booking_pending($row);
        $round = $this->expected($row, $id, $version);
        $trip = $row->leg->dinas;
        if (! $trip) {
            $trip = TrnDinasNewModel::findOrFail($round->id_dinas);
        }
        (new DinasCancellationService())->refuse_if_cancellation_pending($trip);
        if ((new DinasRescheduleService())->active($row)) {
            return (new DinasRescheduleService())->confirm($row, $round, $accept, $reason, $by);
        }
        if (! $round->booking_at || $round->canceled_at || $trip->canceled_at || $trip->rejected_at) {
            throw DinasRefusal::key('booking_cannot_be_confirmed');
        }
        if (! $this->may_confirm($trip, $by)) {
            throw DinasRefusal::key('offer_confirm_requester_or_employee_only');
        }
        if (! $accept && trim($reason ?? '') === '') {
            throw DinasRefusal::key('rejection_reason_required');
        }
        $status = $accept ? 'confirmed' : 'rejected';
        if ($round->confirmation_status !== 'pending') {
            if ($round->confirmation_status === $status && $round->confirmed_by === $by && $round->confirmation_note === $reason) {
                return $round;
            }
            throw DinasRefusal::key('offer_already_decided');
        }
        $round->confirmation_status = $status;
        $round->confirmed_at = Carbon::now();
        $round->confirmed_by = $by;
        $round->confirmation_note = $reason;
        $round->updated_by = $by;
        $round->save();
        $this->event($row, $round, $status, $by, $reason);
        app(DinasNotificationService::class)->offer_decided($round, $accept);

        return $round;
    }

    public function refuse_unless_confirmed(TrnDinasTransportModel|TrnDinasHotelModel $row, mixed $id, mixed $version, TrnDinasTransportPassengerModel|TrnDinasHotelPassengerModel $passenger, ?int $price): void
    {
        (new DinasRescheduleService())->refuse_unless_issuable($row);
        (new DinasRowChangeRequestService())->refuse_if_pending($row);
        $passenger->refresh();
        $this->refuse_if_booking_pending($row);
        // a rental car is issued without a Book step: there is no offer yet to compare with (a second OM then finds the round booked)
        if (! $row->booking_at && ! $row->canceled_at && DinasBookingService::direct_issue($row)) {
            return;
        }
        $round = $this->expected($row, $id, $version);
        if (! $round->booking_at || $round->canceled_at || ! in_array($round->confirmation_status, ['confirmed', 'legacy_exempt'], true)) {
            throw DinasRefusal::key('offer_unconfirmed');
        }
    }

    public function rebook(TrnDinasTransportModel|TrnDinasHotelModel $row, mixed $expected, string $reason, string $by): TrnDinasBookingRoundModel
    {
        if (trim($reason) === '') {
            throw DinasRefusal::key('reason_required');
        }
        $round = $this->current_round($row);
        if ($round && (string) $round->id !== (string) $expected) {
            $previous = $row->rounds()->where('id', $expected)->first();
            if ($previous && $previous->canceled_at && (int) $round->round_no === (int) $previous->round_no + 1) {
                $event = $previous->events()->where('tipe', 'rebooked')->first();
                if ($event && $event->created_by === $by && $event->alasan === $reason) {
                    return $round;
                }
            }
            throw DinasRefusal::key('canceled_round_stale');
        }
        if (! $round || ! $round->canceled_at) {
            throw DinasRefusal::key('complete_cancellation_before_rebook');
        }
        $this->refuse_if_booking_pending($row);
        (new DinasRowChangeRequestService())->cancel_round($row, $by);
        $this->event($row, $round, 'rebooked', $by, $reason);
        foreach ($this->row_fields($row) as $column) {
            $row->{$column} = null;
        }
        $row->save();
        foreach ($row->passengers()->orderBy('id')->get() as $passenger) {
            foreach ($this->passenger_fields($row) as $column) {
                $passenger->{$column} = null;
            }
            $passenger->updated_by = $by;
            $passenger->save();
        }

        return $this->new_round($row, $round->round_no + 1, $by);
    }

    public function discard_draft($row, string $by, ?string $reason): void
    {
        $round = $this->current_round($row);
        if (! $round) {
            return;
        }
        if ($round->booking_at) {
            throw DinasRefusal::key('cancel_booking_before_removal', [], ['id_round' => $round->id]);
        }
        $round->canceled_at = Carbon::now();
        $round->canceled_by = $by;
        $round->canceled_reason = 'no supplier booking';
        $round->updated_by = $by;
        $round->save();
        $this->event($row, $round, 'discarded', $by, $reason);
    }

    public function adjust_fees($row, $passenger, $id, array $changes, ?string $key, string $by): void
    {
        if ($id === null || $id === '') {
            if ($row->rounds()->count() !== 1) {
                throw DinasRefusal::key('round_id_required');
            }
            $id = $row->id_current_booking_round;
        }
        $round = $row->rounds()->where('id', $id)->lockForUpdate()->first();
        if (! $round) {
            throw DinasRefusal::key('round_not_in_booking');
        }
        $current = (int) $row->id_current_booking_round === (int) $round->id;
        if (! $current && (! $key || strlen($key) > 64)) {
            throw DinasRefusal::key('fee_idempotency_key_invalid');
        }
        if ($key && ($prior = $round->events()->where('idempotency_key', $key)->first())) {
            $data = $prior->snapshot;
            if ($prior->tipe === 'fee_adjusted' && (int) ($data['passenger']['id'] ?? 0) === (int) $passenger->id
                && ($data['changes'] ?? null) === $changes && $prior->created_by === $by) {
                return;
            }
            throw DinasRefusal::key('fee_idempotency_key_reused');
        }
        if ($current) {
            $passenger->refresh();
            $effective = $passenger->getAttributes();
        } else {
            $effective = $this->historical_passenger($round, $passenger->id);
        }
        if (! ($effective['issued_at'] ?? null)) {
            throw DinasRefusal::key('fee_needs_issued_item');
        }
        $effective = array_replace($effective, $changes);
        $effective['harga_refund'] = ($effective['harga'] ?? null) === null || ($effective['biaya_refund'] ?? null) === null
            ? null : max((int) $effective['harga'] - (int) $effective['biaya_refund'], 0);
        if ($current) {
            foreach (array_merge(array_keys($changes), ['harga_refund']) as $column) {
                $passenger->{$column} = $effective[$column];
            }
            $passenger->updated_by = $by;
            $passenger->save();
        }
        $this->event($row, $round, 'fee_adjusted', $by, null, ['changes' => $changes, 'passenger' => $effective], $key);
    }

    public function historical_passenger(TrnDinasBookingRoundModel $round, $id): array
    {
        foreach ($round->events()->orderByDesc('id')->get() as $event) {
            $snapshot = $event->snapshot ?? [];
            if (isset($snapshot['passenger']) && (int) $snapshot['passenger']['id'] === (int) $id) {
                return $snapshot['passenger'];
            }
            foreach ($snapshot['passengers'] ?? [] as $passenger) {
                if ((int) $passenger['id'] === (int) $id) {
                    return $passenger;
                }
            }
        }
        throw DinasRefusal::key('passenger_not_in_round');
    }

    public function round_files(TrnDinasBookingRoundModel $round): array
    {
        $paths = array_merge([$round->booking_file_path], (new DinasFileService())->round_paths((int) $round->id));
        foreach ($round->cancellations as $cancellation) {
            $paths[] = $cancellation->cancellation_file_path;
        }
        foreach ($round->reschedules as $reschedule) {
            $paths[] = $reschedule->offer['booking_file_path'] ?? null;
            foreach ($reschedule->items as $item) {
                $paths[] = $item->issued_values['file_path'] ?? null;
            }
        }
        foreach ($round->events as $event) {
            $data = $event->snapshot ?? [];
            $paths[] = $data['row']['booking_file_path'] ?? null;
            $paths[] = $data['offer']['booking_file_path'] ?? null;
            foreach ($data['passengers'] ?? [] as $passenger) {
                $paths[] = $passenger['file_path'] ?? null;
            }
            $paths[] = $data['passenger']['file_path'] ?? null;
        }

        return array_values(array_unique(array_filter($paths)));
    }

    public function trip_files(TrnDinasNewModel $trip): array
    {
        $rows = $trip->destinations->flatMap(fn (TrnDinasDestinationModel $leg): Collection => $leg->transports->concat($leg->hotels));
        $paths = $rows->pluck('booking_file_path')->concat($rows->flatMap(fn (TrnDinasTransportModel|TrnDinasHotelModel $row): Collection => $row->passengers->pluck('file_path')))->filter()->all();
        foreach (TrnDinasBookingRoundModel::where('id_dinas', $trip->id)->with(['events', 'cancellations', 'reschedules.items'])->get() as $round) {
            $paths = array_merge($paths, $this->round_files($round));
        }

        return array_values(array_unique($paths));
    }
}
