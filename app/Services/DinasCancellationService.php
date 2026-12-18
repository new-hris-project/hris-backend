<?php

// Keep in sync with api-employee-self-service/app/Services/DinasCancellationService.php

namespace App\Services;

use App\Models\Compat\BiodataModel;
use App\Models\MstDinasMetodePembayaranModel;
use App\Models\TrnDinasBookingCancellationModel;
use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasCancellationModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasTransportModel;
use Carbon\Carbon;

// Caller locks trip, booking parents, round, then request in that order, on ess_transaction.
class DinasCancellationService
{
    // Starts the reason on supplier requests closed because OM refused another item of the same trip cancellation.
    private const CLOSED_WITH_TRIP = 'The trip cancellation ended: ';

    /**
     * OM's "not available" answer on a whole-trip cancellation: the supplier request OM rejected, not the ones closed with it.
     * Null unless the cancellation ended as om_denied.
     */
    public function om_denial(?TrnDinasCancellationModel $cancellation): ?TrnDinasBookingCancellationModel
    {
        if ($cancellation?->status !== 'om_denied') {
            return null;
        }

        return TrnDinasBookingCancellationModel::where('id_cancellation', $cancellation->id)->where('status', 'rejected')
            ->where('decided_reason', 'not like', self::CLOSED_WITH_TRIP.'%')->first();
    }

    /**
     * $except is the trip cancellation whose own supplier requests may still be worked on while the trip is frozen:
     * OM completes or rejects them after the superior approved the cancellation.
     */
    public function refuse_if_cancellation_pending(TrnDinasNewModel $trip, ?int $except = null): void
    {
        $pending = TrnDinasCancellationModel::where('pending_id_dinas', $trip->id)->first();
        if ($pending && (int) $pending->id !== $except) {
            throw DinasRefusal::key('cancellation_pending', data: ['id_cancellation' => $pending->id]);
        }
    }

    /**
     * The live transport and hotel rows that are booked (Booked or Issued alike).
     *
     * @return array<int, array{type: string, row: TrnDinasTransportModel|TrnDinasHotelModel}>
     */
    private function booked_rows(TrnDinasNewModel $trip): array
    {
        $booked = [];
        foreach ($trip->destinations as $leg) {
            foreach (['transport' => $leg->transports, 'hotel' => $leg->hotels] as $type => $rows) {
                foreach ($rows as $row) {
                    if (! $row->canceled_at && ($row->booking_at || $row->passengers->contains(fn ($p) => $p->issued_at !== null))) {
                        $booked[] = ['type' => $type, 'row' => $row];
                    }
                }
            }
        }

        return $booked;
    }

    public function blockers(TrnDinasNewModel $trip): array
    {
        return array_map(fn (array $item): array => ['type' => $item['type'], 'id' => $item['row']->id, 'id_round' => $item['row']->id_current_booking_round], $this->booked_rows($trip));
    }

    // Candidate trips are canceled by OM directly (DinasOMCandidateController), so there booked items still have to go first.
    public function refuse_if_booked(TrnDinasNewModel $trip): void
    {
        if ($blockers = $this->blockers($trip)) {
            throw DinasRefusal::key('cancel_booked_items_first', data: ['blockers' => $blockers]);
        }
    }

    // A reschedule in progress on a booked item has to be resolved before the trip can be cancelled.
    public function reschedule_blocks_cancellation(TrnDinasNewModel $trip): bool
    {
        foreach ($this->booked_rows($trip) as $item) {
            if ((new DinasRescheduleService())->active($item['row'])) {
                return true;
            }
        }

        return false;
    }

    public function refuse_removal($row, string $by, ?string $reason): void
    {
        if (! $row->canceled_at && ($row->booking_at || $row->passengers()->whereNotNull('issued_at')->exists())) {
            throw DinasRefusal::key('cancel_booking_before_removal', data: ['id' => $row->id, 'id_round' => $row->id_current_booking_round]);
        }
        (new DinasBookingRoundService())->discard_draft($row, $by, $reason);
    }

    public function request_booking_cancellation(TrnDinasBookingRoundModel $round, string $reason, string $by): TrnDinasBookingCancellationModel
    {
        if (trim($reason) === '') {
            throw DinasRefusal::key('cancellation_reason_required');
        }
        if (! $round->booking_at || $round->canceled_at) {
            throw DinasRefusal::key('booking_not_active');
        }
        $trip = TrnDinasNewModel::findOrFail($round->id_dinas);
        $this->refuse_if_cancellation_pending($trip);
        $booking = $round->id_transport ? $round->transport : $round->hotel;
        if ((new DinasRescheduleService())->active($booking)) {
            throw DinasRefusal::key('reschedule_active');
        }
        if ($trip->created_by !== $by) {
            (new DinasBookingService())->refuse_unless_om($by);
        }
        $pending = TrnDinasBookingCancellationModel::where('pending_id_round', $round->id)->lockForUpdate()->first();
        if ($pending) {
            if ($pending->requested_by === $by && $pending->requested_reason === $reason) {
                return $pending;
            }
            throw DinasRefusal::key('supplier_cancellation_already_requested', data: ['id_cancellation' => $pending->id]);
        }
        $request = new TrnDinasBookingCancellationModel();
        $request->id_round = $round->id;
        $request->pending_id_round = $round->id;
        $request->status = 'requested';
        $request->requested_reason = $reason;
        $request->requested_at = Carbon::now();
        $request->requested_by = $by;
        $request->created_by = $by;
        $request->updated_by = $by;
        $request->save();
        $row = $round->id_transport ? $round->transport : $round->hotel;
        (new DinasBookingRoundService())->event($row, $round, 'cancel_requested', $by, $reason);
        app(DinasNotificationService::class)->supplier_follow_up($round, (int) $request->id);

        return $request;
    }

    /**
     * @param array<int, int>|null $refundAmounts biaya_refund per passenger link id; saved while the request is still open
     */
    public function complete_booking_cancellation(TrnDinasBookingCancellationModel $request, string $details, string $by, ?string $refundOption = null, ?string $filePath = null, ?array $refundAmounts = null, ?string $payment = null): TrnDinasBookingCancellationModel
    {
        $payment = ($payment ?? '') === '' ? null : $payment;
        if ($payment !== null && ! MstDinasMetodePembayaranModel::where('kode', $payment)->where('active', 1)->exists()) {
            throw DinasRefusal::key('finance_master_invalid', ['field' => 'Payment method'], ['field' => 'kode_dinas_metode_pembayaran']);
        }
        if ($refundOption !== null && ! in_array($refundOption, ['money', 'voucher'], true)) {
            throw DinasRefusal::key('refund_option_invalid');
        }
        if ($request->status !== 'requested' && (($refundOption !== null && $refundOption !== $request->refund_option) || ($filePath !== null && $filePath !== $request->cancellation_file_path) || ($payment !== null && $payment !== $request->kode_dinas_metode_pembayaran))) {
            throw DinasRefusal::key('supplier_cancellation_decided_differently');
        }
        $request->refund_option = $refundOption ?? $request->refund_option;
        $request->cancellation_file_path = $filePath ?? $request->cancellation_file_path;
        $request->kode_dinas_metode_pembayaran = $payment ?? $request->kode_dinas_metode_pembayaran;
        // Cancelling a whole trip: an issued item needs the refund option, the payment method and the cancellation file. A booked item with no ticket has nothing to refund.
        if ($request->id_cancellation !== null && ($request->refund_option === null || trim((string) $request->cancellation_file_path) === '' || ($request->kode_dinas_metode_pembayaran ?? '') === '') && $this->has_issued_ticket($request)) {
            throw DinasRefusal::key('refund_option_and_file_required');
        }

        // A repeated call on a decided request skips the amounts, so a later finance correction cannot turn a safe retry into a refusal.
        if ($request->status === 'requested') {
            $this->save_refund_amounts($request, $refundAmounts, $by);
        }

        return $this->decide_booking($request, 'completed', $details, $by);
    }

    private function has_issued_ticket(TrnDinasBookingCancellationModel $request): bool
    {
        $round = $request->round;
        $row = $round->id_transport ? $round->transport : $round->hotel;

        return $row->passengers()->whereNotNull('issued_at')->exists();
    }

    /**
     * Whole-trip cancel: every issued passenger of the item needs a biaya_refund (0 is valid). A single-item cancel needs none,
     * but amounts that are sent are checked and saved. Goes through adjust_fees so harga_refund and the fee event stay in one place.
     *
     * @param array<int, int>|null $amounts biaya_refund per passenger link id
     */
    private function save_refund_amounts(TrnDinasBookingCancellationModel $request, ?array $amounts, string $by): void
    {
        $round = $request->round;
        $row = $round->id_transport ? $round->transport : $round->hotel;
        $issued = $row->passengers()->whereNotNull('issued_at')->get()->keyBy('id');
        $amounts ??= [];
        $unknown = array_diff(array_keys($amounts), $issued->keys()->all());
        if ($unknown) {
            throw DinasRefusal::key('refund_amount_not_issued', data: ['id' => array_values($unknown)]);
        }
        $missing = $request->id_cancellation === null ? [] : array_diff($issued->keys()->all(), array_keys($amounts));
        if ($missing) {
            throw DinasRefusal::key('refund_amount_required', data: ['id' => array_values($missing)]);
        }
        foreach ($amounts as $id => $amount) {
            (new DinasBookingRoundService())->adjust_fees($row, $issued[$id], $round->id, ['biaya_refund' => $amount], null, $by);
        }
    }

    public function reject_booking_cancellation(TrnDinasBookingCancellationModel $request, string $reason, string $by): TrnDinasBookingCancellationModel
    {
        return $this->decide_booking($request, 'rejected', $reason, $by);
    }

    private function decide_booking(TrnDinasBookingCancellationModel $request, string $status, string $reason, string $by): TrnDinasBookingCancellationModel
    {
        (new DinasBookingService())->refuse_unless_om($by);
        if (trim($reason) === '') {
            throw DinasRefusal::key('supplier_decision_details_required');
        }
        if ($request->status !== 'requested') {
            if ($request->status === $status && $request->decided_reason === $reason && $request->decided_by === $by) {
                return $request;
            }
            throw DinasRefusal::key('supplier_cancellation_decided_differently');
        }
        $round = $request->round;
        $row = $round->id_transport ? $round->transport : $round->hotel;
        $service = new DinasBookingRoundService();
        $service->expected($row, $round->id);
        $this->refuse_if_cancellation_pending(TrnDinasNewModel::findOrFail($round->id_dinas), $request->id_cancellation === null ? null : (int) $request->id_cancellation);
        if ($status === 'completed') {
            (new DinasRowChangeRequestService())->cancel_round($row, $by);
            $round->canceled_at = Carbon::now();
            $round->canceled_by = $by;
            $round->canceled_reason = $reason;
            $round->updated_by = $by;
            $round->save();
            $service->project($row, $round);
        }
        $request->status = $status;
        $request->pending_id_round = null;
        $request->decided_at = Carbon::now();
        $request->decided_by = $by;
        $request->decided_reason = $reason;
        $request->updated_by = $by;
        $request->save();
        $service->event($row, $round, $status === 'completed' ? 'cancel_completed' : 'cancel_rejected', $by, $reason);
        if ($request->id_cancellation !== null) {
            $this->continue_trip_cancellation($request, $status, $reason, $by);
        } elseif ((string) $request->requested_by !== $by) {
            app(DinasNotificationService::class)->supplier_answered($round, (int) $request->id, (string) $request->requested_by, $status === 'completed', $reason);
        }

        return $request;
    }

    /**
     * Called after OM answered one supplier request that belongs to a whole-trip cancellation.
     * - rejected ("not available"): the whole trip request ends as om_denied, the trip is unfrozen and the ticket stays.
     *   Items OM already cancelled stay cancelled; the other open requests of this trip request are closed.
     * - completed: when it was the last open one, the trip is cancelled.
     */
    private function continue_trip_cancellation(TrnDinasBookingCancellationModel $answered, string $status, string $reason, string $by): void
    {
        $cancellation = TrnDinasCancellationModel::where('id', $answered->id_cancellation)->lockForUpdate()->first();
        if (! $cancellation || $cancellation->pending_id_dinas === null) {
            return;
        }
        $open = TrnDinasBookingCancellationModel::where('id_cancellation', $cancellation->id)->where('status', 'requested')->lockForUpdate()->get();
        if ($status === 'rejected') {
            $rounds = new DinasBookingRoundService();
            foreach ($open as $other) {
                $round = $other->round;
                $row = $round->id_transport ? $round->transport : $round->hotel;
                $other->status = 'rejected';
                $other->pending_id_round = null;
                $other->decided_at = Carbon::now();
                $other->decided_by = $by;
                $other->decided_reason = self::CLOSED_WITH_TRIP.$reason;
                $other->updated_by = $by;
                $other->save();
                $rounds->event($row, $round, 'cancel_rejected', $by, $other->decided_reason);
            }
            $cancellation->status = 'om_denied';
            $cancellation->pending_id_dinas = null;
            $cancellation->updated_by = $by;
            $cancellation->save();
            app(DinasNotificationService::class)->trip_cancellation_denied((string) $cancellation->id_dinas, (int) $cancellation->id, $reason);

            return;
        }
        if ($open->isNotEmpty()) {
            return;
        }
        $trip = TrnDinasNewModel::findOrFail($cancellation->id_dinas);
        $this->cancel_trip($trip, (string) $cancellation->requested_reason, (string) $cancellation->requested_by, $by);
        $cancellation->pending_id_dinas = null;
        $cancellation->updated_by = $by;
        $cancellation->save();
        app(DinasNotificationService::class)->trip_canceled((string) $trip->id, (int) $cancellation->id);
    }

    private function cancel_trip(TrnDinasNewModel $trip, string $reason, string $canceled_by, string $by): void
    {
        $trip->canceled_at = Carbon::now();
        $trip->canceled_by = $canceled_by;
        $trip->canceled_reason = $reason;
        $trip->updated_by = $by;
        $trip->save();
        (new DinasActivitySync())->sync($trip, $by);
    }

    // One supplier request per booked item, linked to the trip cancellation. An item that already has an open request keeps it.
    private function open_supplier_requests(TrnDinasCancellationModel $cancellation, array $booked, string $by): void
    {
        $rounds = new DinasBookingRoundService();
        foreach ($booked as $item) {
            $row = $item['row'];
            $round = $rounds->current_round($row);
            if (! $round) {
                throw DinasRefusal::key('booking_history_not_backfilled');
            }
            $existing = TrnDinasBookingCancellationModel::where('pending_id_round', $round->id)->lockForUpdate()->first();
            if ($existing) {
                $existing->id_cancellation = $cancellation->id;
                $existing->updated_by = $by;
                $existing->save();

                continue;
            }
            $request = new TrnDinasBookingCancellationModel();
            $request->id_round = $round->id;
            $request->pending_id_round = $round->id;
            $request->id_cancellation = $cancellation->id;
            $request->status = 'requested';
            $request->requested_reason = $cancellation->requested_reason;
            $request->requested_at = Carbon::now();
            $request->requested_by = $cancellation->requested_by;
            $request->created_by = $by;
            $request->updated_by = $by;
            $request->save();
            $rounds->event($row, $round, 'cancel_requested', $by, $cancellation->requested_reason);
            app(DinasNotificationService::class)->supplier_follow_up($round, (int) $request->id);
        }
    }

    /**
     * Who decides a whole-trip cancellation: the requester's superior, also on an Employee trip whose first approval was
     * by the traveller's superior. Null means nobody can be found.
     */
    public function cancellation_approver(?BiodataModel $requester): ?string
    {
        return (new DinasApproverService())->requester_superior($requester);
    }

    public function request_trip(TrnDinasNewModel $trip, $revision, string $reason, string $by): TrnDinasCancellationModel
    {
        if ($trip->created_by !== $by || $trip->kode_candidate !== null) {
            throw DinasRefusal::key('cancellation_requester_only');
        }
        $this->revision($trip, $revision);
        if ($trip->canceled_at || $trip->rejected_at || $trip->is_finished) {
            throw DinasRefusal::key('trip_cannot_be_canceled');
        }
        if (trim($reason) === '') {
            throw DinasRefusal::key('cancellation_reason_required');
        }
        // Booked or issued items no longer block the request: after the superior approves, OM cancels them with the supplier.
        if ($this->reschedule_blocks_cancellation($trip)) {
            throw DinasRefusal::key('reschedule_active');
        }
        $pending = TrnDinasCancellationModel::where('pending_id_dinas', $trip->id)->lockForUpdate()->first();
        if ($pending) {
            if ($pending->requested_by === $by && $pending->requested_reason === $reason) {
                return $pending;
            }
            throw DinasRefusal::key('trip_cancellation_already_requested');
        }
        $requester = BiodataModel::where('nik', $by)->first();
        $superior = $this->cancellation_approver($requester);
        if (! $superior || $superior === $by) {
            throw DinasRefusal::key('requester_superior_missing');
        }
        $request = new TrnDinasCancellationModel();
        $request->id_dinas = $trip->id;
        $request->pending_id_dinas = $trip->id;
        $request->revision = $trip->revision;
        $request->approver_nik = $superior;
        $request->status = 'pending';
        $request->requested_reason = $reason;
        $request->requested_at = Carbon::now();
        $request->requested_by = $by;
        $request->created_by = $by;
        $request->updated_by = $by;
        $request->save();

        return $request;
    }

    public function decide_trip(TrnDinasNewModel $trip, TrnDinasCancellationModel $request, $revision, bool $approve, ?string $reason, string $by): TrnDinasCancellationModel
    {
        $this->revision($trip, $revision);
        if ($request->id_dinas !== $trip->id || $request->approver_nik !== $by || $request->requested_by === $by || (int) $request->revision !== (int) $trip->revision) {
            throw DinasRefusal::key('cancellation_superior_only');
        }
        if (! $approve && trim($reason ?? '') === '') {
            throw DinasRefusal::key('rejection_reason_required');
        }
        $status = $approve ? 'approved' : 'rejected';
        if ($request->status !== 'pending') {
            if ($request->status === $status && $request->decided_by === $by && $request->decided_reason === $reason) {
                return $request;
            }
            throw DinasRefusal::key('trip_cancellation_decided_differently');
        }
        $booked = [];
        if ($approve) {
            if ($trip->canceled_at || $trip->rejected_at || $trip->is_finished) {
                throw DinasRefusal::key('trip_cannot_be_canceled');
            }
            $booked = $this->booked_rows($trip);
            if ($booked && $this->reschedule_blocks_cancellation($trip)) {
                throw DinasRefusal::key('reschedule_active');
            }
            if (! $booked) {
                $this->cancel_trip($trip, (string) $request->requested_reason, (string) $request->requested_by, $by);
            }
        }
        $request->status = $status;
        // With booked items the request stays open (and the trip frozen) until OM has answered every supplier request.
        $request->pending_id_dinas = $booked ? $request->pending_id_dinas : null;
        $request->decided_at = Carbon::now();
        $request->decided_by = $by;
        $request->decided_reason = $reason;
        $request->updated_by = $by;
        $request->save();
        if ($booked) {
            $this->open_supplier_requests($request, $booked, $by);
        } elseif ($approve) {
            app(DinasNotificationService::class)->trip_canceled_unbooked((string) $trip->id, (int) $request->id);
        }
        if (! $approve) {
            app(DinasNotificationService::class)->trip_cancellation_rejected((string) $trip->id, (int) $request->id, (string) $reason);
        }

        return $request;
    }

    private function revision(TrnDinasNewModel $trip, $revision): void
    {
        if (! is_scalar($revision) || (string) $trip->revision !== (string) $revision) {
            throw DinasRefusal::key('trip_revision_stale');
        }
    }
}
