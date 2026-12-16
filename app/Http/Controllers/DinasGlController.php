<?php

namespace App\Http\Controllers;

use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasFileModel;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use App\Services\DinasFileService;
use App\Services\DinasGlService;
use App\Services\DinasNotificationService;
use App\Services\DinasRefusal;
use App\Services\DinasRescheduleService;
use App\Support\FileStorage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Partner hotels (picked from the Hotel master; the user, 15-12-2026): Office Management previews the Guarantee Letter and sends it to
 * the hotel, which books the hotel at once. The price follows from the hotel's invoice and stays editable until the realisation.
 */
class DinasGlController extends DinasOMController
{
    /** GET /dinas_hotel_gl?id=: the starting values of the form. */
    public function form(Request $request)
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $gl = new DinasGlService();

        return $this->jsonTrue(['data' => $this->answer_refusal(function () use ($request, $nik, $gl) {
            (new DinasBookingService())->refuse_unless_om($nik);
            [$row, $trip] = $this->find_row(TrnDinasHotelModel::class, $request->input('id'), false);
            $gl->refuse_unless_partner($row);

            return $gl->form($row, $trip, $nik);
        })]);
    }

    /** POST /dinas_hotel_gl_preview: the letter as it will be sent, nothing is saved (the room input runs in a rolled back transaction). */
    public function preview(Request $request)
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $gl = new DinasGlService();
        $pdf = $this->answer_refusal(function () use ($request, $nik, $gl): string {
            (new DinasBookingService())->refuse_unless_om($nik);
            $input = $gl->input($request->all(), false);
            $signature = $gl->uploaded_signature($request->input('tanda_tangan')) ?? $gl->signature($nik);
            $db = DB::connection('ess_transaction');
            $db->beginTransaction();
            try {
                [$row, $trip] = $this->find_row(TrnDinasHotelModel::class, $request->input('id'), true);
                $gl->refuse_unless_partner($row);
                $this->prepare($gl, $row, $trip, $request, $nik);

                return $gl->pdf($gl->letter($row, $trip, $nik, $input, $row->no_gl, count($gl->sent($row)), $signature), true);
            } finally {
                $db->rollBack();
            }
        });

        return $this->jsonTrue(['data' => ['pdf' => base64_encode($pdf), 'file_name' => 'guarantee-letter-preview.pdf']]);
    }

    /**
     * POST /dinas_hotel_gl_send {id, sent_count, email, no_telp, no_hp, laundry, catatan, rooms?, tanda_tangan?}: emails the letter and books
     * the hotel (or its new schedule), all or nothing. sent_count comes from the form, so a second click does not send twice.
     */
    public function send(Request $request)
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $gl = new DinasGlService();
        [$input, $uploaded, $signature] = $this->answer_refusal(function () use ($request, $nik, $gl): array {
            (new DinasBookingService())->refuse_unless_om($nik);
            $uploaded = $gl->uploaded_signature($request->input('tanda_tangan'));
            $signature = $uploaded ?? $gl->signature($nik);
            if ($signature === null) {
                throw DinasRefusal::key('gl_signature_missing', [], ['field' => 'tanda_tangan']);
            }

            return [$gl->input($request->all(), true), $uploaded, $signature];
        });

        $path = null;
        $done = false;
        $result = [];
        try {
            $this->in_transaction(function () use ($request, $nik, $gl, $input, $signature, &$path, &$result): void {
                [$row, $trip] = $this->find_row(TrnDinasHotelModel::class, $request->input('id'), true);
                $gl->refuse_unless_partner($row);
                $sent = count($gl->sent($row));
                if ((string) $request->input('sent_count', '') !== (string) $sent) {
                    throw DinasRefusal::key('booking_round_stale');
                }
                $mode = $this->prepare($gl, $row, $trip, $request, $nik);
                $no_gl = $row->no_gl ?: (new DinasBookingService())->generate_gl($row, $trip, $nik)['no_gl'];
                $letter = $gl->letter($row, $trip, $nik, $input, $no_gl, $sent, $signature);
                $files = new DinasFileService();
                $seq = $files->next_seq($trip->id, TrnDinasFileModel::OWNER_ROUND);
                $path = $this->replace_trn_file(base64_encode($gl->pdf($letter, false)), $files->file_id($trip->id, $seq), 'booked_dinas_hotel_file', null);
                $round = match ($mode) {
                    'reschedule' => (new DinasRescheduleService())->complete_by_gl($row, $path, $nik),
                    'resend' => (new DinasBookingService())->resend_gl($row, $path, $nik),
                    default => (new DinasBookingService())->book_by_gl($row, $path, $nik),
                };
                $files->record($trip->id, (int) $round->id, TrnDinasFileModel::OWNER_ROUND, (int) $round->id, $seq, $path,
                    'Guarantee Letter '.str_replace('/', '-', $no_gl).($sent > 0 ? ' Revisi '.$sent : '').'.pdf', $nik);
                $gl->record($row, $round, $input, $path, $mode, $nik);
                if ($mode !== 'resend') {
                    app(DinasNotificationService::class)->issued($trip->id, 'hotel', (int) $row->id);
                }
                $gl->send($letter, $path, $nik); // last: a failed email rolls everything back
                $result = ['no_gl' => $no_gl, 'email' => $input['email'], 'mode' => $mode];
            }, 'Failed to send the Guarantee Letter');
            $done = true;
        } finally {
            if (! $done && $path !== null) {
                FileStorage::delete($path);
            }
        }
        if ($uploaded !== null) {
            $gl->keep_signature($nik, $uploaded);
        }

        return $this->jsonTrue(['message' => 'Guarantee Letter sent to '.$input['email'], 'data' => $result]);
    }

    /** The checks and the room input both preview and send need. Returns the mode. */
    private function prepare(DinasGlService $gl, TrnDinasHotelModel $row, $trip, Request $request, string $nik): string
    {
        $service = new DinasBookingService();
        $service->refuse_unless_bookable($trip, $row);
        (new DinasBookingRoundService())->refuse_if_booking_pending($row);
        $mode = $gl->mode($row);
        $rooms = $request->input('rooms');
        if ($mode === 'book') {
            if ($rooms !== null && ! is_array($rooms)) {
                throw DinasRefusal::key('rooms_must_be_list');
            }
            $service->assign_rooms($row, $rooms ?? [], $nik);
        }
        $service->refuse_unless_rooms_typed($row);

        return $mode;
    }

    /**
     * PATCH /dinas_hotel_price {id, id_round, kode_dinas_metode_pembayaran, nomor_booking?, prices: [{id, harga}]}: the price of a partner
     * hotel from its invoice, for every guest. It can be saved again until the hotel is realised (then Realization changes it).
     */
    public function price(Request $request)
    {
        $nik = (string) $this->getNik($request->bearerToken());
        $prices = $request->input('prices');
        $number = $request->input('nomor_booking');
        if (! is_array($prices) || $prices === [] || ($number !== null && (! is_string($number) || mb_strlen($number) > 50))) {
            return $this->jsonFalse(['message' => 'Prices must be a list and the invoice number at most 50 characters']);
        }
        $change = $this->answer_refusal(function () use ($request, $nik): array {
            $service = new DinasBookingService();
            $service->refuse_unless_om($nik);
            $change = $service->finance_changes(['kode_dinas_metode_pembayaran' => $request->input('kode_dinas_metode_pembayaran')], false);
            if (! $change['kode_dinas_metode_pembayaran']) {
                throw DinasRefusal::key('payment_method_required', [], ['field' => 'kode_dinas_metode_pembayaran']);
            }

            return $change;
        });
        if ($request->has('nomor_booking')) {
            $change['nomor_booking'] = trim((string) $number) === '' ? null : trim($number);
        }
        $this->in_transaction(function () use ($request, $prices, $change, $nik): void {
            [$row] = $this->find_row(TrnDinasHotelModel::class, $request->input('id'), true);
            (new DinasGlService())->refuse_unless_partner($row);
            $rounds = new DinasBookingRoundService();
            $round = $rounds->expected($row, $request->input('id_round'));
            $guests = TrnDinasHotelPassengerModel::where('id_hotel', $row->id)->whereNotNull('issued_at')->lockForUpdate()->get()->keyBy('id');
            if ($guests->isEmpty()) {
                throw DinasRefusal::key('price_needs_gl');
            }
            $seen = [];
            foreach ($prices as $item) {
                $id = is_array($item) && is_scalar($item['id'] ?? null) ? (string) $item['id'] : '';
                $value = is_array($item) && is_scalar($item['harga'] ?? null) ? (string) $item['harga'] : '';
                if (! $guests->has($id) || isset($seen[$id]) || ! preg_match('/^\d+$/', $value) || (float) $value > 2147483647) {
                    throw DinasRefusal::key('offer_prices_invalid');
                }
                $seen[$id] = true;
                if ($guests[$id]->tanggal_realisasi !== null) {
                    throw DinasRefusal::key('price_already_realised');
                }
                $rounds->adjust_fees($row, $guests[$id], $round->id, ['harga' => (int) $value] + $change, null, $nik);
            }
        }, 'Failed to save the price');

        return $this->jsonTrue(['message' => 'Price saved']);
    }
}
