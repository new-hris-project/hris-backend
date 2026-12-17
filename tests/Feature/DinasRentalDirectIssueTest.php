<?php

namespace Tests\Feature;

use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasRescheduleRequestModel;
use App\Models\TrnDinasTransportModel;
use App\Services\DinasBookingRoundService;
use App\Services\DinasBookingService;
use App\Services\DinasListQueryService;
use App\Services\DinasRefusal;
use App\Services\DinasRescheduleService;
use Illuminate\Support\Facades\DB;
use Tests\Support\DinasDatabaseTestCase;

// UAT OM 15-12-2026: a rental car has no Book step. Office Management issues it at once, file and number are optional.
class DinasRentalDirectIssueTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOm();
        $this->table('trn_dinas_hotel', ['id_destination', 'id_current_booking_round', 'booking_at', 'canceled_at']);
        $this->table('trn_dinas_hotel_passenger', ['id_hotel', 'id_passenger', 'issued_at']);
    }

    /** An approved trip with one transport nobody booked yet. */
    private function unbooked(string $type): array
    {
        [$row, $link, $round] = $this->bookedTransport();
        $round->delete();
        $row->forceFill(['kode_transport_type' => $type, 'operator_requested_text' => 'TRAC', 'booking_at' => null, 'id_current_booking_round' => null,
            'departure_at' => '2027-01-01 09:00:00'])->save();

        return [$row->fresh(), $link->fresh()];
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

    public function test_an_unbooked_rental_is_issued_at_once_without_file_or_number(): void
    {
        [$row, $link] = $this->unbooked('RENTAL');
        (new DinasBookingService())->refuse_unless_issuable($row->leg->dinas, $row, $link);
        (new DinasBookingRoundService())->refuse_unless_confirmed($row, null, null, $link, 450000);

        (new DinasBookingService())->issue($link, 'nomor_tiket', '', 450000, null, 'OM');

        $link->refresh();
        $row->refresh();
        $round = TrnDinasBookingRoundModel::find($row->id_current_booking_round);
        $this->assertNotNull($link->issued_at);
        $this->assertNull($link->nomor_tiket);
        $this->assertNull($link->file_path);
        $this->assertNotNull($row->booking_at);
        $this->assertSame('TRAC', $row->operator_text);
        $this->assertNull($row->kode_travel_agent);
        $this->assertSame('legacy_exempt', $round->confirmation_status);
        $this->assertSame('OM', $round->booking_by);
    }

    public function test_the_provider_picked_at_issue_replaces_the_requested_one(): void
    {
        [$row, $link] = $this->unbooked('RENTAL');
        DB::table('mst_transport_operator')->insert(['kode' => 'BLUE', 'nama' => 'Bluebird', 'active' => 1, 'kode_transport_type' => 'RENTAL']);

        (new DinasBookingService())->issue($link, 'nomor_tiket', 'R-1', 1, null, 'OM', [], null, null, null, 'BLUE');

        $this->assertSame('BLUE', $row->fresh()->kode_operator);
        $this->assertNull($row->fresh()->operator_text);
        $this->assertSame('R-1', $link->fresh()->nomor_tiket);
    }

    public function test_other_transport_still_has_to_be_booked_first(): void
    {
        foreach (['AIRPLANE', 'TAXI'] as $type) {
            [$row, $link] = $this->unbooked($type);
            $this->assertSame('book_item_first', $this->refusal_code(fn () => (new DinasBookingService())->refuse_unless_issuable($row->leg->dinas, $row, $link)));
            DB::connection('ess_transaction')->table((new TrnDinasNewModel())->getTable())->delete();
        }
    }

    public function test_an_unbooked_rental_is_in_the_ready_to_issue_queue(): void
    {
        [$row] = $this->unbooked('RENTAL');
        $in = fn (string $queue): int => (new DinasListQueryService())->queue(TrnDinasNewModel::query(), $queue)->count();
        $this->assertSame([0, 1], [$in('needs_booking'), $in('ready_to_issue')]);
        $this->assertSame(1, (new DinasListQueryService())->not_arranged(TrnDinasNewModel::query())->count());

        $row->forceFill(['kode_transport_type' => 'TAXI'])->save();
        $this->assertSame([1, 0], [$in('needs_booking'), $in('ready_to_issue')]);
    }

    public function test_a_reschedule_of_a_rental_goes_straight_to_issue(): void
    {
        [$row, $link] = $this->unbooked('RENTAL');
        (new DinasBookingService())->issue($link, 'nomor_tiket', '', 450000, null, 'OM');
        $round = TrnDinasBookingRoundModel::find($row->fresh()->id_current_booking_round);
        $request = new TrnDinasRescheduleRequestModel();
        $request->forceFill(['id_dinas' => 'TEST-TRIP', 'item_type' => 'transport', 'item_id' => $row->id, 'id_round' => $round->id, 'offer_version' => $round->offer_version,
            'pending_key' => 'transport:'.$row->id, 'status' => 'waiting_om', 'requested_values' => ['departure_at' => '2027-01-03 09:00:00', 'return_at' => null],
            'reason' => 'Moved', 'created_by' => 'EMP'])->save();
        DB::table('trn_dinas_reschedule_item')->insert(['id_request' => $request->id, 'id_passenger_link' => $link->id, 'original_values' => '{}']);

        (new DinasRescheduleService())->process_available($request->fresh(), true, '', 0, 'OM');
        $this->assertSame('issuing', $request->fresh()->status);
        $round->refresh();
        (new DinasBookingRoundService())->refuse_unless_confirmed($row->fresh(), (int) $round->id, (int) $round->offer_version, $link->fresh(), 500000);

        (new DinasBookingService())->issue($link->fresh(), 'nomor_tiket', '', 500000, null, 'OM');

        $this->assertSame('issued', $request->fresh()->status);
        $this->assertSame('2027-01-03 09:00:00', $row->fresh()->departure_at);
        $this->assertSame(500000, (int) $link->fresh()->harga);
    }

    // The user, 16-12-2026: car and driver are required at Issue, the notes and the price are not; the realisation asks for the price.
    public function test_issue_needs_the_car_and_driver_but_no_price(): void
    {
        $this->table('mst_biodata', ['nik', 'email_kantor', 'email_pribadi']);
        $this->table('mst_dinas_metode_pembayaran', ['kode', 'nama', 'active']);
        $this->table('trn_dinas_file', ['id_dinas', 'id_round', 'owner_type', 'owner_id', 'seq', 'file_path', 'file_name', 'created_by']);
        DB::table('mst_dinas_metode_pembayaran')->insert(['kode' => 'TRANSFER', 'active' => 1]);
        \Illuminate\Support\Facades\Mail::fake();
        [$row, $link] = $this->unbooked('RENTAL');
        require_once __DIR__.'/DinasOmBookingAdjustmentTest.php';
        $controller = new DinasOmBookingAdjustmentHarness();
        $issue = fn (array $input) => $controller->issued_dinas_transport_passenger(new \Illuminate\Http\Request($input));
        $body = ['id' => $link->id, 'id_round' => null, 'offer_version' => null, 'nomor_tiket' => '', 'harga' => '', 'kode_dinas_metode_pembayaran' => 'TRANSFER',
            'rental_tipe_mobil' => ' Avanza ', 'rental_plat_nomor' => 'BK 1 A', 'rental_nama_driver' => 'Budi', 'rental_hp_driver' => '081200001717', 'rental_email' => 'rental@example.test'];

        foreach (['rental_tipe_mobil', 'rental_plat_nomor', 'rental_nama_driver', 'rental_hp_driver', 'rental_email'] as $field) {
            try {
                $issue([$field => '  '] + $body);
                $this->fail($field.' must be required');
            } catch (DinasRefusal $e) {
                $this->assertStringContainsString('is required', $e->getMessage());
            }
        }
        foreach (['rental_email' => ['x', 'Invalid email address'], 'rental_hp_driver' => ['0812', 'Invalid phone number']] as $field => [$bad, $text]) {
            try {
                $issue([$field => $bad] + $body);
                $this->fail($field.' must be refused');
            } catch (DinasRefusal $e) {
                $this->assertStringContainsString($text, $e->getMessage());
            }
        }
        $this->assertNull($link->fresh()->issued_at);

        try {
            $issue($body);
        } catch (\RuntimeException $e) {
            $this->assertSame('Response captured', $e->getMessage());
        }
        $link->refresh();
        $this->assertNotNull($link->issued_at);
        $this->assertNull($link->harga);
        $this->assertSame(['Avanza', 'BK 1 A', 'Budi', '081200001717', 'rental@example.test', null, null], array_values($link->only(DinasBookingRoundService::RENTAL_FIELDS)));

        // the additional price: a whole number on an issued rental car, '' clears it, the price stays
        $round = (int) $row->fresh()->id_current_booking_round;
        foreach (['75000' => 75000, '' => null] as $sent => $saved) {
            try {
                $controller->fee_dinas_transport_passenger(new \Illuminate\Http\Request(['id' => $link->id, 'id_round' => $round, 'harga_tambahan' => (string) $sent]));
            } catch (\RuntimeException $e) {
                $this->assertSame('Response captured', $e->getMessage());
            }
            $this->assertSame($saved, $link->fresh()->harga_tambahan);
            $this->assertNull($link->fresh()->harga);
        }
        $row->forceFill(['kode_transport_type' => 'TAXI'])->save();
        $this->expectException(DinasRefusal::class);
        $controller->fee_dinas_transport_passenger(new \Illuminate\Http\Request(['id' => $link->id, 'id_round' => $round, 'harga_tambahan' => '1']));
    }
}
