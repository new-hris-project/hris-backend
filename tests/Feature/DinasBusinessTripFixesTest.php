<?php

namespace Tests\Feature;

use App\Models\TrnDinasNewApprovalModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use App\Services\DinasRefusal;
use App\Services\DinasRescheduleService;
use App\Services\DinasTripFormatter;
use Illuminate\Support\Facades\DB;
use Tests\Support\DinasDatabaseTestCase;

// In-memory: the backend needs of 2026-11-10 that live in the shared services (order date, flight number, travel agent at Issue,
// Rescheduled status, golden ticket flag). Keep in sync with the same test in the other repo.
class DinasBusinessTripFixesTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOm();
        DB::table('mst_transport_operator')->insert(['kode' => 'AGENT', 'nama' => 'Travel Agent', 'active' => 1]);
    }

    private function transport(string $type): TrnDinasTransportModel
    {
        $row = new TrnDinasTransportModel();
        $row->kode_transport_type = $type;

        return $row;
    }

    private function refusal_code(callable $work): ?string
    {
        try {
            $work();
        } catch (DinasRefusal $refusal) {
            return $refusal->refusal_code;
        }

        return null;
    }

    public function test_order_date_is_empty_or_a_real_date(): void
    {
        $service = new DinasBookingService();
        $this->assertNull($service->order_date(null));
        $this->assertNull($service->order_date(''));
        $this->assertSame('2026-11-10', $service->order_date(' 2026-11-10 '));
        foreach (['2026-02-30', '10-11-2026', '2026-11-10 10:00:00', 'soon', ['2026-11-10'], 20261110] as $bad) {
            $this->assertSame('tanggal_pesan_invalid', $this->refusal_code(fn () => $service->order_date($bad)), json_encode($bad));
        }
    }

    public function test_flight_number_is_for_an_airplane_and_at_most_20_characters(): void
    {
        $service = new DinasBookingService();
        $plane = $this->transport('AIRPLANE');
        $this->assertSame('GA 123', $service->flight_number_for($plane, ' GA 123 '));
        $this->assertSame(str_repeat('A', 20), $service->flight_number_for($plane, str_repeat('A', 20)));
        $this->assertNull($service->flight_number_for($plane, ''));
        $this->assertNull($service->flight_number_for($plane, null));
        $this->assertNull($service->flight_number_for($plane, '   '));
        $this->assertSame('flight_number_invalid', $this->refusal_code(fn () => $service->flight_number_for($plane, str_repeat('A', 21))));
        $this->assertSame('flight_number_invalid', $this->refusal_code(fn () => $service->flight_number_for($plane, ['GA123'])));
        // A train has no flight number: whatever is sent is ignored, not refused.
        $this->assertNull($service->flight_number_for($this->transport('TRAIN'), 'GA123'));
    }

    public function test_book_transport_saves_order_date_and_flight_number_on_the_row_and_its_round(): void
    {
        [$booked, $link] = $this->bookedTransport();
        $row = new TrnDinasTransportModel();
        $row->forceFill(['id_destination' => $booked->id_destination, 'kode_transport_type' => 'AIRPLANE'])->save();
        (new TrnDinasTransportPassengerModel())->forceFill(['id_transport' => $row->id, 'id_passenger' => $link->id_passenger])->save();

        (new DinasBookingService())->book($row, 'booking.pdf', 'OM', tanggal_pesan: '2026-11-08', flight_number: 'GA 123');

        $this->assertSame('2026-11-08', $row->fresh()->tanggal_pesan);
        $this->assertSame('GA 123', $row->fresh()->flight_number);
        $this->assertSame('2026-11-08', $row->fresh()->current_round->tanggal_pesan);
        $this->assertSame('GA 123', $row->fresh()->current_round->flight_number);
    }

    public function test_issue_saves_the_travel_agent_on_the_row_and_its_round(): void
    {
        [$row, $link, $round] = $this->bookedTransport();
        $round->forceFill(['confirmation_status' => 'confirmed'])->save();

        (new DinasBookingService())->issue($link, 'nomor_tiket', 'T-1', 100, 'ticket.pdf', 'OM', [], 'AGENT');

        $this->assertSame('AGENT', $row->fresh()->kode_travel_agent);
        $this->assertSame('AGENT', $round->fresh()->kode_travel_agent);
    }

    public function test_issue_without_a_travel_agent_keeps_the_one_from_book_and_an_unknown_one_is_refused(): void
    {
        [$row, $link, $round] = $this->bookedTransport();
        $row->forceFill(['kode_travel_agent' => 'AGENT'])->save();
        $round->forceFill(['confirmation_status' => 'confirmed', 'kode_travel_agent' => 'AGENT'])->save();
        $service = new DinasBookingService();

        $this->assertSame('travel_agent_not_found', $this->refusal_code(fn () => $service->issue($link, 'nomor_tiket', 'T-1', 100, 'ticket.pdf', 'OM', [], 'NOPE')));
        $service->issue($link, 'nomor_tiket', 'T-1', 100, 'ticket.pdf', 'OM', [], '');

        $this->assertSame('AGENT', $row->fresh()->kode_travel_agent);
    }

    public function test_a_finished_reschedule_shows_rescheduled_and_its_flight_number_and_agent_replace_the_old_ones(): void
    {
        [$row, $link, $round] = $this->bookedTransport();
        $row->forceFill(['kode_transport_type' => 'AIRPLANE', 'departure_at' => '2027-01-01 09:00:00', 'flight_number' => 'OLD-1'])->save();
        $row->leg->dinas->forceFill(['employee_travels' => 1, 'approver_nik' => 'SUPERIOR'])->save();
        $link->forceFill(['issued_at' => '2026-11-05 10:00:00', 'nomor_tiket' => 'ORIGINAL', 'harga' => 100, 'file_path' => 'original.pdf'])->save();
        $round->forceFill(['confirmation_status' => 'confirmed'])->save();
        $row = $row->fresh();
        $formatter = new DinasTripFormatter();
        $people = TrnDinasPassengerModel::all()->keyBy('id');
        $this->assertSame('Issued', $formatter->row_status($row, $people));
        $this->assertFalse($formatter->was_rescheduled($row));

        $service = new DinasRescheduleService();
        $request = $service->request($row, ['id_round' => $round->id, 'departure_at' => '2027-01-02 09:00:00', 'reason' => 'Meeting moved'], 'EMP');
        $service->decide_superior($request, true, '', 'SUPERIOR');
        $service->process_available($request, true, 'Available', 0, 'OM');
        $service->book($row, 'new-booking.pdf', ['flight_number' => 'GA 999', 'tanggal_pesan' => '2026-11-12'], 'OM');
        (new DinasBookingRoundService())->confirm($row, $round->id, 2, true, null, 'EMP');
        $this->assertSame('Reschedule', $formatter->row_status($row->fresh(), $people));
        (new DinasBookingService())->issue($link, 'nomor_tiket', 'NEW', 120, 'new.pdf', 'OM', [], 'AGENT');

        $done = $row->fresh();
        $this->assertSame('GA 999', $done->flight_number);
        $this->assertSame('2026-11-12', $done->tanggal_pesan);
        $this->assertSame('AGENT', $done->kode_travel_agent);
        $this->assertSame('GA 999', $done->current_round->flight_number);
        $this->assertSame('AGENT', $done->current_round->kode_travel_agent);
        $this->assertTrue($formatter->was_rescheduled($done));
        $this->assertSame('Rescheduled', $formatter->row_status($done, $people));
    }

    public function test_cancellation_detail_names_the_cancellation_approver_not_the_trip_approver(): void
    {
        [$row] = $this->bookedTransport();
        $this->person([
            ['nik' => 'EMP', 'nama' => 'Employee B'],
            ['nik' => 'TRIP-APPROVER', 'nama' => 'Budi Trip'],
            ['nik' => 'CANCEL-APPROVER', 'nama' => 'Sari Cancel'],
        ]);
        $this->table('trn_dinas_cancellation', ['id_dinas', 'pending_id_dinas', 'status', 'decided_reason', 'approver_nik', 'requested_by']);
        // detail() reads the hotel graph too; an empty hotel table is enough for a trip that only has a transport.
        $this->table('trn_dinas_hotel', ['id_destination', 'id_current_booking_round', 'canceled_at']);
        $trip = $row->leg->dinas;
        $trip->forceFill(['approver_nik' => 'TRIP-APPROVER'])->save();
        $formatter = new DinasTripFormatter();

        $this->assertNull($formatter->detail($trip->fresh(), 'EMP')['cancellation']);

        DB::table('trn_dinas_cancellation')->insert(['id_dinas' => $trip->id, 'pending_id_dinas' => $trip->id, 'status' => 'pending', 'approver_nik' => 'CANCEL-APPROVER', 'requested_by' => 'EMP']);
        $detail = $formatter->detail(TrnDinasNewModel::find($trip->id), 'EMP');

        $this->assertSame('CANCEL-APPROVER', $detail['cancellation']['approver_nik']);
        $this->assertSame('Sari Cancel', $detail['cancellation']['nama_approver']);
        $this->assertSame('Budi Trip', $detail['nama_approver']);
    }

    public function test_golden_ticket_flag_counts_only_an_automatic_approval_of_the_current_revision(): void
    {
        $formatter = new DinasTripFormatter();
        $approval = fn (int $revision, int $auto, string $action = 'approved'): TrnDinasNewApprovalModel => (new TrnDinasNewApprovalModel())
            ->forceFill(['revision' => $revision, 'step' => 'superior', 'action' => $action, 'is_auto' => $auto]);
        $trip = fn (int $revision, array $approvals): TrnDinasNewModel => (new TrnDinasNewModel())->forceFill(['revision' => $revision])->setRelation('approvals', collect($approvals));

        $this->assertTrue($formatter->approved_automatically($trip(1, [$approval(1, 1)])));
        $this->assertFalse($formatter->approved_automatically($trip(1, [$approval(1, 0)])));
        // Revision 2 was approved by the manager, so the automatic approval of revision 1 does not count.
        $this->assertFalse($formatter->approved_automatically($trip(2, [$approval(1, 1), $approval(2, 0)])));
        $this->assertTrue($formatter->approved_automatically($trip(2, [$approval(1, 0), $approval(2, 1)])));
        $this->assertFalse($formatter->approved_automatically($trip(1, [])));
        $this->assertFalse($formatter->approved_automatically($trip(1, [$approval(1, 1, 'rejected')])));
    }
}
