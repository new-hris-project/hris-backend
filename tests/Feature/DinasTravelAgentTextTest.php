<?php

namespace Tests\Feature;

use App\Services\DinasBookingService;
use App\Services\DinasRefusal;
use App\Services\DinasTripFormatter;
use Illuminate\Support\Facades\DB;
use Tests\Support\DinasDatabaseTestCase;

// In-memory: a travel agent OM types instead of picking from the master list (handover 2026-11-11, travel agent typed).
class DinasTravelAgentTextTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOm();
        DB::table('mst_transport_operator')->insert(['kode' => 'AGENT', 'nama' => 'Travel Agent', 'active' => 1]);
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

    public function test_a_typed_name_clears_the_code_and_a_master_pick_clears_the_text(): void
    {
        [$row] = $this->bookedTransport();
        $service = new DinasBookingService();

        $this->assertSame([null, 'Bali Tours'], $service->agent_pair($row, '', 'Bali Tours'));
        $this->assertSame(['AGENT', null], $service->agent_pair($row, 'AGENT', ''));
    }

    public function test_nothing_sent_keeps_the_current_pair(): void
    {
        [$row] = $this->bookedTransport();
        $row->forceFill(['kode_travel_agent' => null, 'travel_agent_text' => 'Bali Tours'])->save();
        $service = new DinasBookingService();

        $this->assertSame([null, 'Bali Tours'], $service->agent_pair($row->fresh(), null, null));
        $this->assertSame([null, 'Bali Tours'], $service->agent_pair($row->fresh(), '', '   '));
    }

    public function test_code_and_text_together_or_a_long_text_are_refused(): void
    {
        [$row] = $this->bookedTransport();
        $service = new DinasBookingService();

        $this->assertSame('travel_agent_conflict', $this->refusal_code(fn () => $service->agent_pair($row, 'AGENT', 'Bali Tours')));
        $this->assertSame('travel_agent_text_too_long', $this->refusal_code(fn () => $service->agent_pair($row, '', str_repeat('a', 151))));
        $this->assertSame('travel_agent_not_found', $this->refusal_code(fn () => $service->agent_pair($row, 'NOPE', '')));
    }

    public function test_book_saves_the_typed_agent_on_the_round_and_the_row(): void
    {
        [$row, , $round] = $this->bookedTransport();
        $round->forceFill(['booking_at' => null])->save();
        $row->forceFill(['booking_at' => null, 'kode_transport_type' => 'BUS'])->save();
        $service = new DinasBookingService();

        $service->book($row->fresh(), 'book.pdf', 'OM', null, null, null, null, null, null, 'Bali Tours');

        $this->assertSame('Bali Tours', $row->fresh()->travel_agent_text);
        $this->assertNull($row->fresh()->kode_travel_agent);
        $this->assertSame('Bali Tours', $row->fresh()->current_round->travel_agent_text);
    }

    public function test_issue_with_a_typed_agent_replaces_the_booked_code(): void
    {
        [$row, $link, $round] = $this->bookedTransport();
        $row->forceFill(['kode_travel_agent' => 'AGENT'])->save();
        $round->forceFill(['confirmation_status' => 'confirmed', 'kode_travel_agent' => 'AGENT'])->save();
        $service = new DinasBookingService();

        $service->issue($link, 'nomor_tiket', 'T-1', 100, 'ticket.pdf', 'OM', [], '', 'Bali Tours');

        $this->assertNull($row->fresh()->kode_travel_agent);
        $this->assertSame('Bali Tours', $row->fresh()->travel_agent_text);
        $this->assertSame('Bali Tours', $round->fresh()->travel_agent_text);
    }

    public function test_issue_without_an_agent_keeps_the_typed_one(): void
    {
        [$row, $link, $round] = $this->bookedTransport();
        $row->forceFill(['travel_agent_text' => 'Bali Tours'])->save();
        $round->forceFill(['confirmation_status' => 'confirmed', 'travel_agent_text' => 'Bali Tours'])->save();

        (new DinasBookingService())->issue($link, 'nomor_tiket', 'T-1', 100, 'ticket.pdf', 'OM', [], '', '');

        $this->assertSame('Bali Tours', $row->fresh()->travel_agent_text);
    }

    public function test_the_row_shows_the_typed_agent(): void
    {
        [$row] = $this->bookedTransport();
        $row->forceFill(['travel_agent_text' => 'Bali Tours'])->save();
        $this->person([['nik' => 'EMP', 'nama' => 'Employee B']]);
        $this->table('trn_dinas_cancellation', ['id_dinas', 'pending_id_dinas', 'status', 'decided_reason', 'approver_nik', 'requested_by']);
        $this->table('trn_dinas_hotel', ['id_destination', 'id_current_booking_round', 'canceled_at']);
        $trip = $row->leg->dinas;

        $detail = (new DinasTripFormatter())->detail($trip->fresh(), 'EMP');
        $transport = $detail['destinations'][0]['transports'][0];

        $this->assertSame('Bali Tours', $transport['travel_agent_text']);
        $this->assertNull($transport['nama_travel_agent']);
    }

    public function test_issue_without_an_agent_still_works_when_the_booked_agent_was_deactivated(): void
    {
        [$row, $link, $round] = $this->bookedTransport();
        $row->forceFill(['kode_travel_agent' => 'AGENT'])->save();
        $round->forceFill(['confirmation_status' => 'confirmed', 'kode_travel_agent' => 'AGENT'])->save();
        DB::table('mst_transport_operator')->where('kode', 'AGENT')->update(['active' => 0]);

        (new DinasBookingService())->issue($link, 'nomor_tiket', 'T-1', 100, 'ticket.pdf', 'OM', [], '', '');

        $this->assertSame('AGENT', $row->fresh()->kode_travel_agent);
        $this->assertNotNull($link->fresh()->issued_at);
    }
}
