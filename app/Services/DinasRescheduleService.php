<?php

// Keep in sync with api-employee-self-service/app/Services/DinasRescheduleService.php

namespace App\Services;

use App\Models\Compat\BiodataModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasRescheduleRequestModel;
use App\Models\TrnDinasRescheduleItemModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasHotelRoomModel;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;
use DateTime;

/** All writes require the caller's trip-first booking lock and transaction. */
class DinasRescheduleService
{
    private function key(TrnDinasTransportModel|TrnDinasHotelModel $row): string
    {
        return ($row instanceof TrnDinasTransportModel ? 'transport:' : 'hotel:').$row->id;
    }

    public function active(TrnDinasTransportModel|TrnDinasHotelModel $row): ?TrnDinasRescheduleRequestModel
    {
        return TrnDinasRescheduleRequestModel::where('pending_key', $this->key($row))->first();
    }

    public function request(TrnDinasTransportModel|TrnDinasHotelModel $row, array $input, string $by): TrnDinasRescheduleRequestModel
    {
        $trip = $row->leg->dinas;
        if ($trip->created_by !== $by || ! $trip->approved_final_at || $trip->canceled_at || $trip->rejected_at || $trip->finished_at || $row->canceled_at || $row->leg->canceled_at) {
            throw DinasRefusal::key('reschedule_requester_only');
        }
        $rounds = new DinasBookingRoundService();
        $round = $rounds->expected($row, $input['id_round'] ?? null);
        $rounds->refuse_if_booking_pending($row);
        (new DinasCancellationService())->refuse_if_cancellation_pending($trip);
        if ($this->active($row)) {
            throw DinasRefusal::key('reschedule_request_already_active');
        }
        $type = $row instanceof TrnDinasTransportModel ? 'transport' : 'hotel';
        if (TrnDinasRescheduleRequestModel::where('item_type', $type)->where('item_id', $row->id)->where('status', 'rejected')->exists()) {
            throw DinasRefusal::key('reschedule_rejected_no_retry');
        }
        $passengers = $row->passengers()->whereHas('passenger', fn (Builder $q): Builder => $q->whereNull('canceled_at'))->get();
        if ($passengers->isEmpty() || $passengers->contains(fn (TrnDinasTransportPassengerModel|TrnDinasHotelPassengerModel $p): bool => ! $p->issued_at) || $round->canceled_at) {
            throw DinasRefusal::key('reschedule_needs_issued_item');
        }
        $values = $this->dates($row, $input);
        $current = array_map(fn (string $field): string => substr((string) $row->getRawOriginal($field), 0, $type === 'transport' ? 16 : 10), array_keys($values));
        if ($current === array_map(fn (string $value): string => substr($value, 0, $type === 'transport' ? 16 : 10), array_values($values))) {
            throw DinasRefusal::key('reschedule_same_schedule');
        }
        if (! is_string($input['reason'] ?? null) || trim($input['reason']) === '') {
            throw DinasRefusal::key('reschedule_reason_required');
        }
        // Guest trips need approval too (the requester's superior); only a candidate trip skips the superior.
        $approval = $trip->kode_candidate === null;
        // A reschedule belongs to the requester, so their superior approves, also on an Employee trip.
        $approver = $approval ? app(DinasApproverService::class)->requester_superior(BiodataModel::where('nik', $by)->first()) : null;
        if ($approval && (! $approver || $approver === $by)) {
            throw DinasRefusal::key('reschedule_superior_must_differ');
        }
        $request = new TrnDinasRescheduleRequestModel();
        $request->forceFill(['id_dinas' => $trip->id, 'item_type' => $type, 'item_id' => $row->id, 'id_round' => $round->id,
            'pending_key' => $this->key($row), 'status' => $approval ? 'waiting_superior' : 'waiting_om',
            'approver_nik' => $approver, 'requested_values' => $values, 'original_values' => $row->getAttributes(),
            'offer_version' => $round->offer_version, 'reason' => trim($input['reason']), 'created_by' => $by, 'updated_by' => $by])->save();
        foreach ($passengers as $passenger) {
            $item = new TrnDinasRescheduleItemModel();
            $item->forceFill(['id_request' => $request->id, 'id_passenger_link' => $passenger->id, 'original_values' => $passenger->getAttributes()])->save();
        }
        $rounds->event($row, $round, 'reschedule_requested', $by, $request->reason);

        return $request;
    }

    private function dates(TrnDinasTransportModel|TrnDinasHotelModel $row, array $input): array
    {
        $transport = $row instanceof TrnDinasTransportModel;
        $fields = $transport ? ($row->return_at ? ['departure_at', 'return_at'] : ['departure_at']) : ['check_in', 'check_out'];
        if ($transport && ! $row->return_at && ! empty($input['return_at'])) {
            throw DinasRefusal::key('reschedule_one_way_no_return');
        }
        $values = [];
        foreach ($fields as $field) {
            $value = $input[$field] ?? null;
            $format = $transport ? 'Y-m-d H:i:s' : 'Y-m-d';
            $date = is_string($value) ? DateTime::createFromFormat('!'.$format, $value) : false;
            if (! $date || $date->format($format) !== $value || substr($value, 0, 10) < $row->leg->dinas->start_date || substr($value, 0, 10) > $row->leg->dinas->end_date) {
                throw DinasRefusal::key('reschedule_dates_invalid');
            }
            $values[$field] = $value;
        }
        if (count($values) === 2 && array_values($values)[1] <= array_values($values)[0]) {
            throw DinasRefusal::key('reschedule_end_before_start');
        }

        return $values;
    }

    public function decide_superior(TrnDinasRescheduleRequestModel $request, bool $approve, string $reason, string $by): TrnDinasRescheduleRequestModel
    {
        if ($request->status !== 'waiting_superior' || $request->approver_nik !== $by || $request->created_by === $by || (! $approve && trim($reason) === '')) {
            throw DinasRefusal::key('reschedule_superior_only');
        }
        $request->status = $approve ? 'waiting_om' : 'rejected';
        if (! $approve) {
            $request->pending_key = null;
        }
        // the requester's reason is kept; the superior's note goes to the round's history (F-E)
        $request->decided_at = Carbon::now();
        $request->decided_by = $by;
        $request->updated_by = $by;
        $request->save();
        if (! $approve) {
            $this->decision_event($request, 'reschedule_superior_rejected', $reason, $by);
            app(DinasNotificationService::class)->reschedule_rejected((string) $request->id_dinas, (int) $request->id, $reason);
        }

        return $request;
    }

    // Logs the superior's / OM's note on the booking round, so the request keeps the requester's reason.
    private function decision_event(TrnDinasRescheduleRequestModel $request, string $type, string $reason, string $by): void
    {
        $round = TrnDinasBookingRoundModel::find($request->id_round);
        if ($round) {
            (new DinasBookingRoundService())->event($request->booking(), $round, $type, $by, trim($reason) !== '' ? trim($reason) : null);
        }
    }

    public function process_available(TrnDinasRescheduleRequestModel $request, bool $available, string $reason, int $fee, string $by): TrnDinasRescheduleRequestModel
    {
        (new DinasBookingService())->refuse_unless_om($by);
        if ($request->status !== 'waiting_om' || $fee < 0 || (! $available && trim($reason) === '')) {
            throw DinasRefusal::key('reschedule_not_waiting_for_om');
        }
        $request->status = $available ? 'booking' : 'unavailable';
        if (! $available) {
            $request->pending_key = null;
        }
        $request->biaya_reschedule = $fee;
        $request->updated_by = $by;
        $request->save();
        if (! $available) {
            $this->decision_event($request, 'reschedule_unavailable', $reason, $by);
            app(DinasNotificationService::class)->reschedule_unavailable((string) $request->id_dinas, (int) $request->id, $reason);
        } elseif (DinasBookingService::direct_issue($row = $request->booking())) {
            $this->open_direct($row, $request, $by);
        }

        return $request;
    }

    // A rental car has no Book step: once OM says the new schedule is available, the replacement is issued at once.
    private function open_direct(TrnDinasTransportModel $row, TrnDinasRescheduleRequestModel $request, string $by): void
    {
        (new DinasBookingService())->refuse_unless_bookable($row->leg->dinas, $row);
        $this->dates($row, $request->requested_values);
        $rounds = new DinasBookingRoundService();
        $round = $rounds->expected($row, $request->id_round, $request->offer_version);
        $rounds->refuse_if_booking_pending($row);
        $rounds->event($row, $round, 'reschedule_offer_archived', $by);
        $offer = $request->requested_values + ['booking_at' => Carbon::now()->toDateTimeString(), 'booking_by' => $by,
            'kode_operator' => $row->kode_operator, 'operator_text' => $row->operator_text];
        $round->forceFill(['offer_version' => $round->offer_version + 1, 'confirmation_status' => 'legacy_exempt', 'confirmed_at' => null,
            'confirmed_by' => null, 'confirmation_note' => null, 'updated_by' => $by])->save();
        $request->forceFill(['offer' => $offer, 'offer_version' => $round->offer_version, 'status' => 'issuing'])->save();
    }

    public function book(TrnDinasTransportModel|TrnDinasHotelModel $row, string $path, array $input, string $by): void
    {
        $booking = new DinasBookingService();
        $booking->refuse_unless_om($by);
        $booking->refuse_unless_bookable($row->leg->dinas, $row);
        $request = $this->active($row);
        if (! $request || $request->status !== 'booking') {
            throw DinasRefusal::key('reschedule_not_ready_for_booking');
        }
        $this->dates($row, $request->requested_values);
        $rounds = new DinasBookingRoundService();
        $round = $rounds->expected($row, $request->id_round, $request->offer_version);
        $rounds->refuse_if_booking_pending($row);
        $rounds->event($row, $round, 'reschedule_offer_archived', $by);
        $offer = $request->requested_values + ['booking_file_path' => $path, 'booking_at' => Carbon::now()->toDateTimeString(), 'booking_by' => $by];
        $proposal = clone $row;
        if ($row instanceof TrnDinasTransportModel) {
            $offer += (new DinasProviderService())->final_values($proposal, $input);
            $offer['kode_operator'] = $booking->operator_for($proposal, $offer['kode_operator']);
            // Order date and flight number of the new ticket; a key that is not sent keeps the current value.
            if (($input['tanggal_pesan'] ?? '') !== '') {
                $offer['tanggal_pesan'] = $booking->order_date($input['tanggal_pesan']);
            }
            if (array_key_exists('flight_number', $input)) {
                $offer['flight_number'] = $booking->flight_number_for($row, $input['flight_number']);
            }
        } else {
            $date = $input['tanggal_pesan'] ?? null;
            $parsed = is_string($date) ? DateTime::createFromFormat('!Y-m-d', $date) : false;
            if (! $parsed || $parsed->format('Y-m-d') !== $date) {
                throw DinasRefusal::key('tanggal_pesan_required');
            }
            $rooms = $input['rooms'] ?? [];
            if (! is_array($rooms)) {
                throw DinasRefusal::key('rooms_must_be_list');
            }
            $offer['tanggal_pesan'] = $date;
            $media = $input['kode_dinas_media'] ?? null;
            if ($media !== null && ! is_string($media)) {
                throw DinasRefusal::key('booking_medium_must_be_code');
            }
            $offer['kode_dinas_media'] = $booking->media_for($row, array_key_exists('kode_dinas_media', $input), $media);
            $changedRooms = $booking->room_changes($row, $rooms);
            $booking->refuse_unless_rooms_typed($row, $rooms);
            $offer['rooms'] = array_map(fn (TrnDinasHotelRoomModel $room): array => array_intersect_key($room->getAttributes(), array_flip(['id', 'kode_room_type', 'smoking_room', 'breakfast_included'])), $changedRooms);
        }
        if (array_key_exists('kode_travel_agent', $input) || array_key_exists('travel_agent_text', $input)) {
            foreach (['kode_travel_agent', 'travel_agent_text'] as $key) {
                if (($input[$key] ?? null) !== null && ! is_string($input[$key])) {
                    throw DinasRefusal::key('travel_agent_must_be_code');
                }
            }
            if (($input['kode_travel_agent'] ?? '') !== '' || trim($input['travel_agent_text'] ?? '') !== '') {
                [$offer['kode_travel_agent'], $offer['travel_agent_text']] = $booking->agent_pair($row, $input['kode_travel_agent'] ?? null, $input['travel_agent_text'] ?? null);
            }
        }
        $round->offer_version++;
        $round->confirmation_status = 'pending';
        $round->confirmed_at = null;
        $round->confirmed_by = null;
        $round->confirmation_note = null;
        $round->updated_by = $by;
        $round->save();
        $request->forceFill(['offer' => $offer, 'offer_version' => $round->offer_version, 'status' => 'waiting_confirmation', 'updated_by' => $by])->save();
        $rounds->event($row, $round, 'reschedule_offer', $by, snapshot: ['offer' => $offer, 'id_request' => $request->id, 'biaya_reschedule' => $request->biaya_reschedule]);
    }

    /**
     * The new schedule of a partner hotel: OM sent the Guarantee Letter with the new dates, so the replacement is done at once, without
     * the requester's answer. The new stay is a new purchase: price and invoice start empty again.
     */
    public function complete_by_gl(TrnDinasHotelModel $row, string $path, string $by): TrnDinasBookingRoundModel
    {
        $booking = new DinasBookingService();
        $booking->refuse_unless_om($by);
        $booking->refuse_unless_bookable($row->leg->dinas, $row);
        $request = $this->active($row);
        if (! $request || $request->status !== 'booking') {
            throw DinasRefusal::key('reschedule_not_ready_for_booking');
        }
        $this->dates($row, $request->requested_values);
        $rounds = new DinasBookingRoundService();
        $round = $rounds->expected($row, $request->id_round, $request->offer_version);
        $rounds->refuse_if_booking_pending($row);
        $rounds->event($row, $round, 'reschedule_offer_archived', $by);
        $round->forceFill(['offer_version' => $round->offer_version + 1, 'confirmation_status' => 'legacy_exempt', 'confirmed_at' => null,
            'confirmed_by' => null, 'confirmation_note' => null, 'updated_by' => $by])->save();
        $offer = $request->requested_values + ['booking_file_path' => $path, 'booking_at' => Carbon::now()->toDateTimeString(), 'booking_by' => $by,
            'tanggal_pesan' => Carbon::today()->toDateString(), 'kode_travel_agent' => null, 'travel_agent_text' => null, 'kode_dinas_media' => null];
        $request->forceFill(['offer' => $offer, 'offer_version' => $round->offer_version, 'status' => 'issuing', 'updated_by' => $by])->save();
        foreach ($request->items as $item) {
            $item->issued_values = ['nomor_booking' => null, 'harga' => null, 'kode_dinas_metode_pembayaran' => null,
                'issued_at' => Carbon::now()->toDateTimeString(), 'issued_by' => $by, 'updated_by' => $by];
            $item->save();
        }

        return $this->apply_replacement($row, $request, $by);
    }

    public function confirm(TrnDinasTransportModel|TrnDinasHotelModel $row, TrnDinasBookingRoundModel $round, bool $accept, ?string $reason, string $by): TrnDinasBookingRoundModel
    {
        $trip = $row->leg->dinas;
        $request = $this->active($row);
        if (! $request || $trip->canceled_at || $trip->rejected_at
            || ! (new DinasBookingRoundService())->may_confirm($trip, $by)
            || (! $accept && trim($reason ?? '') === '')) {
            throw DinasRefusal::key('reschedule_offer_traveller_or_sponsor_only');
        }
        $status = $accept ? 'confirmed' : 'rejected';
        if ($round->confirmation_status === $status && $round->confirmed_by === $by && $round->confirmation_note === $reason
            && in_array($request->status, ['issuing', 'waiting_om'], true)) {
            return $round;
        }
        if ($request->status !== 'waiting_confirmation') {
            throw DinasRefusal::key('reschedule_not_waiting_for_requester');
        }
        $round->forceFill(['confirmation_status' => $accept ? 'confirmed' : 'rejected', 'confirmed_at' => Carbon::now(),
            'confirmed_by' => $by, 'confirmation_note' => $reason, 'updated_by' => $by])->save();
        $request->forceFill(['status' => $accept ? 'issuing' : 'waiting_om', 'updated_by' => $by])->save();
        (new DinasBookingRoundService())->event($row, $round, $accept ? 'reschedule_confirmed' : 'reschedule_rejected', $by, $reason);
        app(DinasNotificationService::class)->offer_decided($round, $accept);

        return $round;
    }

    public function refuse_unless_issuable(TrnDinasTransportModel|TrnDinasHotelModel $row): void
    {
        $request = $this->active($row);
        if ($request && $request->status !== 'issuing') {
            throw DinasRefusal::key('reschedule_confirm_offer_before_issue');
        }
    }

    public function stage_issue(TrnDinasTransportPassengerModel|TrnDinasHotelPassengerModel $passenger, string $column, string $number, ?int $price, ?string $path, string $by, array $finance, ?string $kode_travel_agent = null, ?string $travel_agent_text = null, ?string $operator_text = null, ?string $kode_operator = null): void
    {
        (new DinasBookingService())->refuse_unless_om($by);
        $row = $passenger instanceof TrnDinasTransportPassengerModel ? $passenger->transport : $passenger->hotel;
        $this->refuse_unless_issuable($row);
        $request = $this->active($row);
        // a rental car: file and number are optional; without a new file the passenger keeps the current one
        $direct = DinasBookingService::direct_issue($row);
        // a hotel: no file, the voucher came with the new offer
        $file_missing = ! $path && $row instanceof TrnDinasTransportModel;
        if (! $request || $price < 0 || (! $direct && ($price === null || $file_missing || trim($number) === ''))) {
            throw DinasRefusal::key('reschedule_issue_needs_ticket_file_price');
        }
        $item = $request->items()->where('id_passenger_link', $passenger->id)->firstOrFail();
        $item->issued_values = $finance + [$column => $number === '' ? null : $number, 'harga' => $price] + ($path ? ['file_path' => $path] : []) + [
            'issued_at' => Carbon::now()->toDateTimeString(), 'issued_by' => $by, 'updated_by' => $by];
        $item->save();
        if (($kode_travel_agent ?? '') !== '' || trim($travel_agent_text ?? '') !== '') {
            // The travel agent joins the staged offer, so it replaces the row's agent together with the rest of the replacement.
            [$agent_code, $agent_text] = (new DinasBookingService())->agent_pair($row, $kode_travel_agent, $travel_agent_text, false);
            $request->forceFill(['offer' => ['kode_travel_agent' => $agent_code, 'travel_agent_text' => $agent_text] + ($request->offer ?? [])])->save();
        }
        $provider = $row instanceof TrnDinasTransportModel ? (new DinasBookingService())->provider_for_issue($row, $operator_text, $kode_operator) : null;
        if ($provider !== null) {
            $request->forceFill(['offer' => ['kode_operator' => $provider[0], 'operator_text' => $provider[1]] + ($request->offer ?? [])])->save();
        }
        if ($request->items()->whereNull('issued_values')->exists()) {
            return;
        }
        $this->apply_replacement($row, $request, $by);
    }

    // Commit all replacement values together; the original ticket remains live until now.
    private function apply_replacement(TrnDinasTransportModel|TrnDinasHotelModel $row, TrnDinasRescheduleRequestModel $request, string $by): TrnDinasBookingRoundModel
    {
        $offer = $request->offer;
        $rooms = $offer['rooms'] ?? [];
        unset($offer['rooms']);
        $row->forceFill($offer);
        $row->updated_by = $by;
        $row->save();
        if ($row instanceof TrnDinasHotelModel) {
            foreach ($rooms as $room) {
                $model = $row->rooms()->where('id', $room['id'])->firstOrFail();
                unset($room['id']);
                $model->forceFill($room + ['updated_by' => $by])->save();
            }
        }
        foreach ($request->items as $replacement) {
            $link = $row->passengers()->where('id', $replacement->id_passenger_link)->firstOrFail();
            $link->forceFill($replacement->issued_values);
            // The replacement is a new purchase: it waits for its own realisation (the old date belonged to the old ticket).
            if ($link->tanggal_realisasi !== null && ! array_key_exists('tanggal_realisasi', $replacement->issued_values)) {
                $link->tanggal_realisasi = null;
            }
            // the fee OM set at process applies to every passenger on this ticket; a second reschedule adds to the first
            $link->biaya_reschedule = (int) $link->biaya_reschedule + (int) $request->biaya_reschedule;
            (new DinasBookingService())->recompute_harga_refund($link);
            $link->save();
        }
        $rounds = new DinasBookingRoundService();
        $round = $rounds->expected($row, $request->id_round, $request->offer_version);
        foreach ($rounds->row_fields($row) as $field) {
            $round->{$field} = $row->{$field};
        }
        $round->updated_by = $by;
        $round->save();
        $request->forceFill(['status' => 'issued', 'pending_key' => null, 'updated_by' => $by])->save();
        $rounds->event($row, $round, 'reschedule_issued', $by);

        return $round;
    }
}
