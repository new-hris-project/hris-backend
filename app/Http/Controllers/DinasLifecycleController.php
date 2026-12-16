<?php

namespace App\Http\Controllers;

use App\Models\TrnDinasBookingCancellationModel;
use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasFileModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasNewModel;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use App\Services\DinasCancellationService;
use App\Services\DinasFileService;
use App\Services\DinasRefusal;
use App\Services\DinasProviderService;
use App\Services\DinasRowChangeRequestService;
use App\Services\DinasRuleService;
use App\Services\DinasTripFormatter;
use Illuminate\Http\Request;

class DinasLifecycleController extends DinasOMController
{
    public function rebook_transport(Request $request)
    {
        return $this->rebook($request, TrnDinasTransportModel::class);
    }

    public function rebook_hotel(Request $request)
    {
        return $this->rebook($request, TrnDinasHotelModel::class);
    }

    private function rebook(Request $request, string $class)
    {
        return $this->mutate_booking($request, $class, function ($row, $trip, $input, $by) {
            if ($trip->canceled_at || $trip->rejected_at || ! $trip->approved_final_at || $row->leg->canceled_at) {
                throw DinasRefusal::key('trip_cannot_be_rebooked');
            }

            return (new DinasBookingRoundService())->rebook($row, $input['id_round'] ?? '', $this->required_reason($input), $by);
        }, 'New booking round opened');
    }

    public function replace_transport_offer(Request $request)
    {
        return $this->replace_offer($request, TrnDinasTransportModel::class);
    }

    public function replace_hotel_offer(Request $request)
    {
        return $this->replace_offer($request, TrnDinasHotelModel::class);
    }

    private function replace_offer(Request $request, string $class): void
    {
        $input = $request->all();
        $by = (string) $this->getNik($request->bearerToken());
        $booking = new DinasBookingService();
        $this->answer_refusal(fn () => $booking->refuse_unless_om($by));
        // The rebook date is checked before the upload, so a refused request stores no file. Not sent keeps the current date.
        $order_date = $this->answer_refusal(fn () => $booking->order_date($input['tanggal_pesan'] ?? null));
        // Unique upload names retain both same-extension replacements and the files referenced by archived rounds.
        // `files` ([{file, file_name}]) or the old single `file`, recorded on the current round like Book; the first stays booking_file_path.
        // Nothing sent keeps the current files. Unlike Book, the new files are added to the round, the earlier ones stay listed.
        $path = null;
        $stored = [];
        if (($input['files'] ?? null) !== null || (isset($input['file']) && $input['file'] !== '')) {
            $files = $this->upload_list($request);
            [, $current_trip] = $this->answer_refusal(fn () => $this->find_row($class, $input['id'] ?? '', false));
            $stored = $this->store_upload_list($files, $current_trip->id, TrnDinasFileModel::OWNER_ROUND,
                $class === TrnDinasTransportModel::class ? 'booked_dinas_transport_file' : 'booked_dinas_hotel_file');
            $path = $stored[0]['path'];
        }

        $this->mutate_booking($request, $class, function (TrnDinasTransportModel|TrnDinasHotelModel $row, TrnDinasNewModel $trip, array $input, string $by) use ($path, $stored, $booking, $order_date): TrnDinasBookingRoundModel {
            $booking->refuse_unless_bookable($trip, $row);
            if (DinasBookingService::partner_hotel($row)) {
                throw DinasRefusal::key('partner_hotel_uses_gl');
            }
            $rounds = new DinasBookingRoundService();
            $round = $rounds->expected($row, $input['id_round'] ?? '', $input['offer_version'] ?? '');
            $rounds->refuse_offer_change($row);
            if (! $round->booking_at) {
                throw DinasRefusal::key('booked_offer_required');
            }
            if (array_key_exists('prices', $input) && ! is_array($input['prices'])) {
                throw DinasRefusal::key('prices_must_be_list');
            }
            // Archive BEFORE changing anything so replacement never loses the original file or offer.
            $rounds->event($row, $round, 'offer_archived', $by, 'Before replacement');
            (new DinasRowChangeRequestService())->apply_to_offer($row, $input, $by);
            if ($path !== null) {
                $row->booking_file_path = $path;
                $this->record_upload_list($trip->id, $row, $stored, $by);
            }
            if ($order_date !== null) {
                $row->tanggal_pesan = $order_date;
            }
            if ($row instanceof TrnDinasTransportModel) {
                $booking->fill_booking_locations($row, $input);
                if (array_key_exists('flight_number', $input)) {
                    $row->flight_number = $booking->flight_number_for($row, $input['flight_number']);
                }
                (new DinasProviderService())->final_values($row, $input);
                $row->kode_operator = $booking->operator_for($row, $input['kode_operator'] ?? null);
                [$row->kode_travel_agent, $row->travel_agent_text] = $booking->agent_pair($row, $input['kode_travel_agent'] ?? null, $input['travel_agent_text'] ?? null);
            } else {
                [$row->kode_travel_agent, $row->travel_agent_text] = $booking->agent_pair($row, $input['kode_travel_agent'] ?? null, $input['travel_agent_text'] ?? null);
                $row->kode_dinas_media = $booking->media_for($row, array_key_exists('kode_dinas_media', $input), $input['kode_dinas_media'] ?? null);
                if (isset($input['rooms'])) {
                    if (! is_array($input['rooms'])) {
                        throw DinasRefusal::key('rooms_must_be_list');
                    }
                    $booking->assign_rooms($row, $input['rooms'], $by);
                }
                $booking->refuse_unless_rooms_typed($row);
            }
            if (array_key_exists('prices', $input)) {
                $rounds->quote_prices($row, $input['prices'], $by);
            }
            $row->save();
            $graph = $trip->fresh()->load(array_merge(DinasTripFormatter::DETAIL_WITH, ['destinations.transports.passengers.passenger', 'destinations.hotels.passengers.passenger']));
            if ($error = (new DinasRuleService())->check($graph, om: true)) {
                throw $error;
            }
            $rounds->publish_offer($row, $by, $this->replace_reason($input), notify: true);

            return $round->fresh();
        }, 'Replacement offer published');
    }

    public function request_transport_cancellation(Request $request)
    {
        return $this->request_booking_cancellation($request, TrnDinasTransportModel::class);
    }

    public function request_hotel_cancellation(Request $request)
    {
        return $this->request_booking_cancellation($request, TrnDinasHotelModel::class);
    }

    private function request_booking_cancellation(Request $request, string $class)
    {
        return $this->mutate_booking($request, $class, function ($row, $trip, $input, $by) {
            $round = (new DinasBookingRoundService())->expected($row, $input['id_round'] ?? '');

            return (new DinasCancellationService())->request_booking_cancellation($round, $this->required_reason($input), $by);
        }, 'Supplier cancellation requested');
    }

    public function complete_booking_cancellation(Request $request)
    {
        return $this->decide_booking_cancellation($request, true);
    }

    public function reject_booking_cancellation(Request $request)
    {
        return $this->decide_booking_cancellation($request, false);
    }

    private function decide_booking_cancellation(Request $request, bool $complete): void
    {
        $input = $request->all();
        $by = (string) $this->getNik($request->bearerToken());
        $this->answer_refusal(fn () => (new DinasBookingService())->refuse_unless_om($by));
        $result = null;
        $card = null;
        $filePath = null;
        $stored = [];
        $payment = $input['kode_dinas_metode_pembayaran'] ?? null;
        if ($payment !== null && ! is_string($payment)) {
            $this->jsonFalse(['message' => 'kode_dinas_metode_pembayaran must be text']);
        }
        // `files` ([{file, file_name}]) or the old single `file`; the first one stays in cancellation_file_path.
        if ($complete && (($input['files'] ?? null) !== null || (isset($input['file']) && $input['file'] !== ''))) {
            $files = $this->upload_list($request);
            $reference = TrnDinasBookingCancellationModel::with('round')->find($input['id'] ?? '');
            if ($reference) {
                $stored = $this->store_upload_list($files, $reference->round->id_dinas, TrnDinasFileModel::OWNER_CANCELLATION, 'dinas_cancellation_file');
                $filePath = $stored[0]['path'];
            }
        }
        $this->in_transaction(function () use ($input, $by, $complete, $filePath, $stored, $payment, &$result, &$card): void {
            $reference = TrnDinasBookingCancellationModel::with('round')->find($input['id'] ?? '');
            if (! $reference) {
                throw DinasRefusal::key('supplier_cancellation_request_not_found');
            }
            $r = $reference->round;
            [$row, $trip] = (new DinasBookingRoundService())->lock_booking($r->id_transport ? TrnDinasTransportModel::class : TrnDinasHotelModel::class, $r->id_transport ?: $r->id_hotel);
            if (! is_scalar($input['id_round'] ?? null) || (string) $r->id !== (string) $input['id_round']) {
                throw DinasRefusal::key('cancellation_round_stale');
            }
            TrnDinasBookingRoundModel::where('id', $r->id)->lockForUpdate()->firstOrFail();
            $locked = TrnDinasBookingCancellationModel::where('id', $reference->id)->lockForUpdate()->firstOrFail();
            $service = new DinasCancellationService();
            $option = $input['refund_option'] ?? null;
            if ($option !== null && ! is_string($option)) {
                throw DinasRefusal::key('refund_option_invalid');
            }
            $result = $complete ? $service->complete_booking_cancellation($locked, $this->required_reason($input), $by, $option === null ? null : strtolower(trim($option)), $filePath, $this->refund_amounts($input['refund_amounts'] ?? null), $payment)
                : $service->reject_booking_cancellation($locked, $this->required_reason($input), $by);
            $files = new DinasFileService();
            foreach ($stored as $file) {
                $files->record($trip->id, (int) $r->id, TrnDinasFileModel::OWNER_CANCELLATION, (int) $locked->id, $file['seq'], $file['path'], $file['name'], $by);
            }
            $card = (new DinasTripFormatter())->cancellation_card($trip, $result);
        }, 'Failed to decide supplier cancellation');

        $this->jsonTrue(['message' => 'Supplier cancellation decided', 'data' => $card]);
    }

    /**
     * [{"id": <passenger link id>, "biaya_refund": <whole number>}, ...] into [id => amount]. Null when the field is not sent.
     *
     * @return array<int, int>|null
     */
    private function refund_amounts(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || ! array_is_list($value)) {
            throw DinasRefusal::key('refund_amounts_must_be_list');
        }
        $amounts = [];
        foreach ($value as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            $amount = is_array($item) ? ($item['biaya_refund'] ?? null) : null;
            if (! (is_int($id) || is_string($id)) || ! preg_match('/^\d+$/', (string) $id) || ! (is_int($amount) || is_string($amount)) || ! preg_match('/^\d+$/', (string) $amount)) {
                throw DinasRefusal::key('refund_amount_entry_invalid');
            }
            if (isset($amounts[(int) $id])) {
                throw DinasRefusal::key('refund_amount_duplicated', [], data: ['id' => (int) $id]);
            }
            $amounts[(int) $id] = (int) $amount;
        }

        return $amounts;
    }

    public function confirm_candidate_offer(Request $request)
    {
        // Since 09-12-2026 the requester of a candidate trip answers OM's offer (dinas_request/<type>/confirm), as on an employee trip:
        // OM no longer records the answer for the candidate.
        return $this->jsonFalse(['message' => __('domain.dinas_candidate_confirmation_by_requester')]);
    }

    public function history(Request $request): void
    {
        $input = $request->all();
        $trip = $this->find_trip($input['id_dinas'] ?? '');
        $data = TrnDinasBookingRoundModel::where('id_dinas', $trip->id)->with(['events' => fn ($q) => $q->orderBy('id'), 'cancellations', 'reschedules.items'])->orderBy('id')->paginate(20);

        $this->jsonTrue(['message' => 'Booking history', 'data' => $data]);
    }

    private function mutate_booking(Request $request, string $class, callable $work, string $message)
    {
        $input = $request->all();
        $by = (string) $this->getNik($request->bearerToken());
        $this->answer_refusal(fn () => (new DinasBookingService())->refuse_unless_om($by));
        $result = null;
        $this->in_transaction(function () use ($input, $class, $work, $by, &$result) {
            [$row, $trip] = (new DinasBookingRoundService())->lock_booking($class, $input['id'] ?? '');
            (new DinasCancellationService())->refuse_if_cancellation_pending($trip);
            $result = $work($row, $trip, $input, $by);
        }, 'Failed to update booking lifecycle');

        return $this->jsonTrue(['message' => $message, 'data' => $result]);
    }

    // A hotel or transport re-book needs no reason from OM (hotel 2026-11-10, transport 2026-11-11): an empty one becomes a default text in the caller's language.
    private function replace_reason(array $input): string
    {
        if (! is_string($input['reason'] ?? null) || trim($input['reason']) === '') {
            return __('domain.dinas_default_rebook_reason');
        }

        return trim($input['reason']);
    }

    private function required_reason(array $input): string
    {
        if (! is_string($input['reason'] ?? null) || trim($input['reason']) === '') {
            throw DinasRefusal::key('reason_is_required_2');
        }

        return trim($input['reason']);
    }
}
