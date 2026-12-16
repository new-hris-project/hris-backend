<?php

namespace Tests\Feature;

use App\Models\TrnDinasRescheduleRequestModel;
use App\Services\DinasRescheduleService;
use App\Services\DinasRefusal;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasTransportPassengerModel;
use Illuminate\Support\Facades\DB;
use Tests\Support\DinasDatabaseTestCase;

class DinasRescheduleTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOm();
    }

    private function issuedTransport(): array
    {
        [$row, $passenger, $round] = $this->bookedTransport();
        $row->forceFill(['departure_at' => '2027-01-01 09:00:00'])->save();
        $row->leg->dinas->forceFill(['employee_travels' => 1, 'approver_nik' => 'SUPERIOR'])->save();
        $passenger->forceFill(['issued_at' => '2026-11-05 10:00:00', 'nomor_tiket' => 'ORIGINAL', 'harga' => 100, 'file_path' => 'original.pdf'])->save();
        $round->confirmation_status = 'confirmed';
        $round->save();

        return [$row->fresh(), $passenger, $round];
    }

    /** The kind and the recipient of the inbox event stored under $key, or [] when nobody was told. */
    private function told(string $key): array
    {
        $row = DB::connection('ess_transaction')->table('trn_dinas_notification')->where('event_key', $key)->first();

        return $row ? [$row->kind, $row->recipient_nik] : [];
    }

    public function test_reschedule_preserves_original_ticket_while_waiting_for_superior(): void
    {
        [$row, $passenger, $round] = $this->issuedTransport();
        $request = (new DinasRescheduleService())->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Meeting moved'], 'EMP');
        $this->assertSame('waiting_superior', $request->status);
        $this->assertSame('SUPERIOR', $request->approver_nik);
        $this->assertSame('ORIGINAL', $passenger->fresh()->nomor_tiket);
        $this->assertSame('2027-01-01 09:00:00', $row->fresh()->departure_at);
    }

    public function test_candidate_trip_skips_superior_and_unavailability_allows_retry(): void
    {
        [$row, , $round] = $this->issuedTransport();
        $row->leg->dinas->kode_candidate = 'CANDIDATE';
        $row->leg->dinas->save();
        $service = new DinasRescheduleService();
        $request = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Meeting moved'], 'EMP');
        $this->assertSame('waiting_om', $request->status);
        $this->assertNull($request->approver_nik);
        $service->process_available($request, false, 'Unavailable', 0, 'OM');
        $this->assertSame(['reschedule_unavailable', 'EMP'], $this->told('reschedule_unavailable:'.$request->id));
        $retry = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-03 09:00:00', 'reason' => 'Try another date'], 'EMP');
        $this->assertNotSame($request->id, $retry->id);
    }

    public function test_superior_rejection_blocks_retry_only_for_the_rejected_row(): void
    {
        [$row, , $round] = $this->issuedTransport();
        $service = new DinasRescheduleService();
        $input = ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Meeting moved'];
        $request = $service->request($row, $input, 'EMP');
        $service->decide_superior($request, false, 'Not approved', 'SUPERIOR');
        $this->assertSame(['reschedule_rejected', 'EMP'], $this->told('reschedule_rejected:'.$request->id));
        $this->assertNull($row->leg->dinas->fresh()->rejected_at);
        $this->expectException(DinasRefusal::class);
        app()->setLocale('en');
        $this->expectExceptionMessage('rejected');
        $service->request($row, $input, 'EMP');
    }

    public function test_reschedule_dates_cannot_leave_the_approved_trip_window(): void
    {
        [$row, , $round] = $this->issuedTransport();
        $this->expectException(DinasRefusal::class);
        (new DinasRescheduleService())->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-11 09:00:00', 'reason' => 'Outside'], 'EMP');
    }

    public function test_only_designated_superior_can_decide_and_cannot_self_approve(): void
    {
        [$row, , $round] = $this->issuedTransport();
        $service = new DinasRescheduleService();
        $request = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Meeting moved'], 'EMP');
        $this->expectException(DinasRefusal::class);
        $service->decide_superior($request, true, '', 'EMP');
    }

    public function test_replacement_ticket_is_staged_until_issue_and_keeps_the_same_round(): void
    {
        [$row, $passenger, $round] = $this->issuedTransport();
        $service = new DinasRescheduleService();
        $request = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Meeting moved'], 'EMP');
        $service->decide_superior($request, true, '', 'SUPERIOR');
        $service->process_available($request, true, 'Available', 25, 'OM');
        $service->book($row, 'replacement-booking.pdf', [], 'OM');
        $this->assertSame('ORIGINAL', $passenger->fresh()->nomor_tiket);
        (new DinasBookingRoundService())->confirm($row, $round->id, 2, true, null, 'EMP');
        (new DinasBookingRoundService())->confirm($row, $round->id, 2, true, null, 'EMP');
        (new DinasBookingRoundService())->refuse_unless_confirmed($row, $round->id, 2, $passenger, 250);
        (new DinasBookingService())->issue($passenger, 'nomor_tiket', 'REPLACEMENT', 250, 'replacement.pdf', 'OM');
        $this->assertSame('REPLACEMENT', $passenger->fresh()->nomor_tiket);
        $this->assertSame(250, $passenger->fresh()->harga);
        $this->assertSame('2027-01-02 09:00:00', $row->fresh()->departure_at);
        $this->assertSame((string) $round->id, (string) $row->fresh()->id_current_booking_round);
        $this->assertSame('issued', $request->fresh()->status);
        $this->assertSame(25, $request->fresh()->biaya_reschedule);
    }

    public function test_issued_replacement_waits_for_its_own_realisation(): void
    {
        [$row, $passenger, $round] = $this->issuedTransport();
        $passenger->forceFill(['tanggal_realisasi' => '2026-11-06'])->save();
        $service = new DinasRescheduleService();
        $request = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Meeting moved'], 'EMP');
        $service->decide_superior($request, true, '', 'SUPERIOR');
        $service->process_available($request, true, 'Available', 0, 'OM');
        $service->book($row, 'replacement-booking.pdf', [], 'OM');
        $this->assertSame('2026-11-06', (string) $passenger->fresh()->tanggal_realisasi);
        (new DinasBookingRoundService())->confirm($row, $round->id, 2, true, null, 'EMP');
        (new DinasBookingService())->issue($passenger, 'nomor_tiket', 'REPLACEMENT', 250, 'replacement.pdf', 'OM');
        $this->assertSame('REPLACEMENT', $passenger->fresh()->nomor_tiket);
        $this->assertNull($passenger->fresh()->tanggal_realisasi);
    }

    public function test_requester_rejection_returns_reschedule_to_om_without_replacing_original_ticket(): void
    {
        [$row, $passenger, $round] = $this->issuedTransport();
        $service = new DinasRescheduleService();
        $request = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Meeting moved'], 'EMP');
        $service->decide_superior($request, true, '', 'SUPERIOR');
        $service->process_available($request, true, 'Available', 25, 'OM');
        $service->book($row, 'replacement-booking.pdf', [], 'OM');
        (new DinasBookingRoundService())->confirm($row, $round->id, 2, false, 'Wrong departure', 'EMP');
        $this->assertSame('waiting_om', $request->fresh()->status);
        $this->assertSame('ORIGINAL', $passenger->fresh()->nomor_tiket);
    }

    public function test_staged_offer_file_is_available_only_through_its_own_round(): void
    {
        [$row, , $round] = $this->issuedTransport();
        $service = new DinasRescheduleService();
        $request = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Moved'], 'EMP');
        $service->decide_superior($request, true, '', 'SUPERIOR');
        $service->process_available($request, true, '', 0, 'OM');
        $service->book($row, 'replacement-booking.pdf', [], 'OM');
        $files = (new DinasBookingRoundService())->round_files($round->fresh());
        $this->assertContains('replacement-booking.pdf', $files);
    }

    public function test_partial_replacement_never_overwrites_either_original_ticket(): void
    {
        [$row, $first, $round] = $this->issuedTransport();
        $guest = new TrnDinasPassengerModel();
        $guest->forceFill(['id_dinas' => 'TEST-TRIP', 'passenger_type' => 'guest', 'guest_name' => 'Guest'])->save();
        $second = new TrnDinasTransportPassengerModel();
        $second->forceFill(['id_transport' => $row->id, 'id_passenger' => $guest->id, 'issued_at' => '2026-11-05 10:00:00', 'nomor_tiket' => 'ORIGINAL-GUEST'])->save();
        $service = new DinasRescheduleService();
        $request = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Moved'], 'EMP');
        $service->decide_superior($request, true, '', 'SUPERIOR');
        $service->process_available($request, true, '', 40, 'OM');
        $service->book($row, 'replacement-booking.pdf', [], 'OM');
        (new DinasBookingRoundService())->confirm($row, $round->id, 2, true, null, 'EMP');
        $booking = new DinasBookingService();
        $booking->issue($first, 'nomor_tiket', 'NEW-EMP', 100, 'employee.pdf', 'OM');
        $this->assertSame('ORIGINAL', $first->fresh()->nomor_tiket);
        $this->assertSame('ORIGINAL-GUEST', $second->fresh()->nomor_tiket);
        $this->assertNull($first->fresh()->biaya_reschedule);
        $booking->issue($second, 'nomor_tiket', 'NEW-GUEST', 200, 'guest.pdf', 'OM');
        $this->assertSame('NEW-EMP', $first->fresh()->nomor_tiket);
        $this->assertSame('NEW-GUEST', $second->fresh()->nomor_tiket);
        // The reschedule fee reaches every passenger only when the last replacement is issued.
        $this->assertEquals(40, $first->fresh()->biaya_reschedule);
        $this->assertEquals(40, $second->fresh()->biaya_reschedule);
    }

    /** A second reschedule adds its fee to the first one; a fee of 0 leaves the total as it is. */
    public function test_reschedule_fees_of_one_ticket_add_up(): void
    {
        [$row, $passenger, $round] = $this->issuedTransport();
        $row->leg->dinas->forceFill(['kode_candidate' => 'CANDIDATE'])->save(); // no superior step: straight to OM
        $service = new DinasRescheduleService();
        foreach ([[50, '2027-01-02 09:00:00', 50], [100, '2027-01-03 09:00:00', 150], [0, '2027-01-04 09:00:00', 150]] as [$fee, $date, $total]) {
            $request = $service->request($row->fresh(), ['id_round' => $round->id, 'departure_at' => $date, 'reason' => 'Meeting moved'], 'EMP');
            $service->process_available($request, true, 'Available', $fee, 'OM');
            $service->book($row->fresh(), 'replacement-booking.pdf', [], 'OM');
            (new DinasBookingRoundService())->confirm($row->fresh(), $round->id, $round->fresh()->offer_version, true, null, 'EMP');
            (new DinasBookingService())->issue($passenger->fresh(), 'nomor_tiket', 'NEW', 100, 'new.pdf', 'OM');
            $this->assertEquals($total, $passenger->fresh()->biaya_reschedule);
            $this->assertSame($fee, $request->fresh()->biaya_reschedule);
        }
    }
}
