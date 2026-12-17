<?php

namespace Tests\Feature;

use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\DinasCancellationService;
use App\Services\DinasTripFormatter;
use App\Services\DinasRefusal;
use App\Services\DinasRowChangeRequestService;
use Tests\Support\DinasDatabaseTestCase;

class DinasRefundTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->table('mst_dinas_metode_pembayaran', ['kode', 'nama', 'active']);
        \Illuminate\Support\Facades\DB::table('mst_dinas_metode_pembayaran')->insert(['kode' => 'CASH', 'nama' => 'Cash', 'active' => 1]);
    }

    public function test_completed_issued_refund_retains_option_evidence_and_computed_amount(): void
    {
        $this->seedOm();
        [$row, $passenger, $round] = $this->bookedTransport();
        $passenger->forceFill(['issued_at' => '2026-11-05 10:00:00', 'harga' => 500, 'biaya_refund' => 50, 'harga_refund' => 450])->save();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel meeting', 'OM');
        $service->complete_booking_cancellation($request, 'Supplier confirmed', 'OM', 'voucher', 'cancel.pdf');
        $this->assertSame('voucher', $request->fresh()->refund_option);
        $this->assertSame('cancel.pdf', $request->fresh()->cancellation_file_path);
        $this->assertSame(450, (int) $passenger->fresh()->harga_refund);
        $this->assertSame('Refund', (new DinasTripFormatter())->row_status($row->fresh(), $row->leg->dinas->passengers->keyBy('id')));
    }

    public function test_a_refund_rejected_by_om_is_shown_on_the_row(): void
    {
        $this->seedOm();
        [$row, $passenger, $round] = $this->bookedTransport();
        $passenger->forceFill(['issued_at' => '2026-11-05 10:00:00', 'harga' => 500])->save();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel meeting', 'OM');
        $service->reject_booking_cancellation($request, 'Ticket cannot be refunded', 'OM');
        $fresh = $row->fresh();
        $fresh->load('current_round.latest_cancellation');
        $shown = (new \ReflectionMethod(DinasTripFormatter::class, 'rejected_refund'))->invoke(new DinasTripFormatter(), $fresh);
        $this->assertSame(['Ticket cannot be refunded', 'Cancel meeting'], [$shown['reason'], $shown['request_reason']]);
    }

    public function test_refund_rejects_unknown_options_without_canceling_ticket(): void
    {
        $this->seedOm();
        [$row, , $round] = $this->bookedTransport();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel meeting', 'OM');
        $this->expectException(DinasRefusal::class);
        $service->complete_booking_cancellation($request, 'Supplier confirmed', 'OM', 'unknown', 'cancel.pdf');
    }

    public function test_trip_cancel_of_a_booked_item_without_a_ticket_needs_no_refund_details(): void
    {
        $this->seedOm();
        [$row, , $round] = $this->bookedTransport();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel trip', 'OM');
        $request->forceFill(['id_cancellation' => 99])->save();

        $service->complete_booking_cancellation($request, 'Supplier confirmed', 'OM');

        $this->assertSame('completed', $request->fresh()->status);
        $this->assertNotNull($round->fresh()->canceled_at);
    }

    public function test_trip_cancel_of_an_issued_item_needs_the_refund_option_and_file(): void
    {
        $this->seedOm();
        [, $passenger, $round] = $this->bookedTransport();
        $passenger->forceFill(['issued_at' => '2026-11-05 10:00:00', 'harga' => 500])->save();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel trip', 'OM');
        $request->forceFill(['id_cancellation' => 99])->save();

        try {
            $service->complete_booking_cancellation($request, 'Supplier confirmed', 'OM');
            $this->fail('An issued item must not be cancelled without refund details');
        } catch (DinasRefusal $e) {
            $this->assertSame('refund_option_and_file_required', $e->refusal_code);
        }
        $this->assertNull($round->fresh()->canceled_at);

        $service->complete_booking_cancellation($request->fresh(), 'Supplier confirmed', 'OM', 'money', 'cancel.pdf', [$passenger->id => 50], 'CASH');
        $this->assertNotNull($round->fresh()->canceled_at);
    }

    public function test_trip_cancel_of_an_issued_item_refuses_a_missing_amount_and_cancels_nothing(): void
    {
        $this->seedOm();
        [$row, $first, $round] = $this->bookedTransport();
        $second = $this->secondIssuedPassenger($row);
        $first->forceFill(['issued_at' => '2026-11-05 10:00:00', 'harga' => 500])->save();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel trip', 'OM');
        $request->forceFill(['id_cancellation' => 99])->save();

        try {
            $service->complete_booking_cancellation($request, 'Supplier confirmed', 'OM', 'money', 'cancel.pdf', [$first->id => 50], 'CASH');
            $this->fail('Every issued passenger needs an amount');
        } catch (DinasRefusal $e) {
            $this->assertSame('refund_amount_required', $e->refusal_code);
        }
        $this->assertNull($round->fresh()->canceled_at);
        $this->assertNull($first->fresh()->biaya_refund);
        $this->assertNotNull($second->id);
    }

    public function test_trip_cancel_saves_an_amount_per_issued_passenger_and_zero_is_valid(): void
    {
        $this->seedOm();
        [$row, $first, $round] = $this->bookedTransport();
        $second = $this->secondIssuedPassenger($row);
        $first->forceFill(['issued_at' => '2026-11-05 10:00:00', 'harga' => 500])->save();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel trip', 'OM');
        $request->forceFill(['id_cancellation' => 99])->save();

        $service->complete_booking_cancellation($request, 'Supplier confirmed', 'OM', 'money', 'cancel.pdf', [$first->id => 50, $second->id => 0], 'CASH');

        $this->assertSame(50, (int) $first->fresh()->biaya_refund);
        $this->assertSame(450, (int) $first->fresh()->harga_refund);
        $this->assertSame(0, (int) $second->fresh()->biaya_refund);
        $this->assertSame(300, (int) $second->fresh()->harga_refund);
        $this->assertNotNull($round->fresh()->canceled_at);
    }

    public function test_refund_amount_for_a_passenger_without_an_issued_ticket_is_refused(): void
    {
        $this->seedOm();
        [, $passenger, $round] = $this->bookedTransport();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel trip', 'OM');
        $request->forceFill(['id_cancellation' => 99])->save();

        $this->expectException(DinasRefusal::class);
        $this->expectExceptionMessage(__('domain.dinas_refund_amount_not_issued'));
        $service->complete_booking_cancellation($request, 'Supplier confirmed', 'OM', null, null, [$passenger->id => 10]);
    }

    public function test_a_repeated_completion_ignores_amounts_and_keeps_the_first_ones(): void
    {
        $this->seedOm();
        [, $passenger, $round] = $this->bookedTransport();
        $passenger->forceFill(['issued_at' => '2026-11-05 10:00:00', 'harga' => 500])->save();
        $service = new DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel trip', 'OM');
        $request->forceFill(['id_cancellation' => 99])->save();
        $service->complete_booking_cancellation($request, 'Supplier confirmed', 'OM', 'money', 'cancel.pdf', [$passenger->id => 50], 'CASH');

        $service->complete_booking_cancellation($request->fresh(), 'Supplier confirmed', 'OM', 'money', 'cancel.pdf', [$passenger->id => 999], 'CASH');

        $this->assertSame(50, (int) $passenger->fresh()->biaya_refund);
    }

    private function secondIssuedPassenger($row): TrnDinasTransportPassengerModel
    {
        $person = new TrnDinasPassengerModel();
        $person->forceFill(['id_dinas' => 'TEST-TRIP', 'nik' => 'EMP2', 'passenger_type' => 'employee'])->save();
        $link = new TrnDinasTransportPassengerModel();
        $link->forceFill(['id_transport' => $row->id, 'id_passenger' => $person->id, 'issued_at' => '2026-11-05 10:00:00', 'harga' => 300])->save();

        return $link;
    }

    public function test_supplier_completion_closes_pending_edit_from_the_canceled_round(): void
    {
        $this->seedOm();
        $this->table('trn_dinas_change_log', ['id_dinas', 'item_type', 'item_id', 'action', 'changes', 'reason', 'reapproval', 'created_by', 'notification_pending']);
        [$row, , $round] = $this->bookedTransport();
        $changes = new DinasRowChangeRequestService();
        $change = $changes->request($row, ['deskripsi' => 'Old round request'], 'EMP');
        $service = new DinasCancellationService();
        $cancellation = $service->request_booking_cancellation($round, 'Cancel booking', 'OM');
        $service->complete_booking_cancellation($cancellation, 'Canceled', 'OM');
        $this->assertNull($changes->pending($row));
        $this->assertSame('canceled', $change->fresh()->status);
    }
}
