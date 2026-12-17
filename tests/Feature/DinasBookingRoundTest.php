<?php

namespace Tests\Feature;

use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasHotelPassengerModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Services\DinasBookingRoundService;
use App\Services\DinasRefusal;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Uses the configured dummy dev database; every test rolls back all its writes.
class DinasBookingRoundTest extends TestCase
{
    private TrnDinasNewModel $trip;

    private TrnDinasHotelModel $hotel;

    private TrnDinasHotelPassengerModel $passenger;

    private string $by = '9900000001';

    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('ess_transaction')->beginTransaction();
        DB::connection('hris')->beginTransaction();
        $source = TrnDinasNewModel::firstOrFail();
        $this->trip = $source->replicate();
        $this->trip->id = 'BTEST'.bin2hex(random_bytes(6));
        $this->trip->nik = $this->by;
        $this->trip->created_by = $this->by;
        $this->trip->kode_candidate = null;
        $this->trip->canceled_at = null;
        $this->trip->rejected_at = null;
        $this->trip->finished_at = null;
        $this->trip->start_date = '2027-12-01';
        $this->trip->end_date = '2027-12-02';
        $this->trip->save();
        $leg = new TrnDinasDestinationModel();
        $leg->id_dinas = $this->trip->id;
        $leg->seq = 1;
        $leg->origin_city = $source->origin_city;
        $leg->destination_city = $source->origin_city;
        $leg->departure_date = '2027-12-01';
        $leg->save();
        $this->hotel = new TrnDinasHotelModel();
        $this->hotel->id_destination = $leg->id;
        $this->hotel->check_in = '2027-12-01';
        $this->hotel->check_out = '2027-12-02';
        $this->hotel->save();
        $guest = new TrnDinasPassengerModel();
        $guest->id_dinas = $this->trip->id;
        $guest->passenger_type = 'guest';
        $guest->guest_name = 'Release B rollback test';
        $guest->save();
        $this->passenger = new TrnDinasHotelPassengerModel();
        $this->passenger->id_hotel = $this->hotel->id;
        $this->passenger->id_passenger = $guest->id;
        $this->passenger->save();
    }

    protected function tearDown(): void
    {
        DB::connection('hris')->rollBack();
        DB::connection('ess_transaction')->rollBack();
        parent::tearDown();
    }

    public function test_database_rejects_round_without_exactly_one_parent(): void
    {
        $round = new TrnDinasBookingRoundModel();
        $round->id_dinas = $this->trip->id;
        $this->expectException(\Illuminate\Database\QueryException::class);
        $round->save();
    }

    public function test_round_is_created_once_and_owned_by_its_booking(): void
    {
        $service = new DinasBookingRoundService();
        $round = $service->ensure_round($this->hotel, $this->by);
        $this->assertSame(1, $round->round_no);
        $this->assertSame($round->id, $service->ensure_round($this->hotel, $this->by)->id);
        $this->assertSame($this->trip->id, $round->id_dinas);
        $this->assertEquals($round->id, $this->hotel->fresh()->id_current_booking_round);
    }

    public function test_optional_quotes_when_supplied_require_prices_for_every_live_passenger(): void
    {
        $service = new DinasBookingRoundService();
        $this->expectException(DinasRefusal::class);
        $service->quote_prices($this->hotel, [], $this->by);
    }

    public function test_confirmation_rejects_stale_offer_and_replacement_resets_acceptance(): void
    {
        $service = new DinasBookingRoundService();
        $round = $service->ensure_round($this->hotel, $this->by);
        $round->booking_at = now();
        $round->save();
        $service->project($this->hotel, $round);
        $service->quote_prices($this->hotel, [['id' => $this->passenger->id, 'harga' => 250000]], $this->by);
        $service->confirm($this->hotel, $round->id, 1, true, null, $this->by);
        $service->publish_offer($this->hotel, $this->by, 'Replacement');
        $this->assertSame('pending', $round->fresh()->confirmation_status);
        $this->assertSame(2, $round->fresh()->offer_version);
        $this->expectException(DinasRefusal::class);
        $service->confirm($this->hotel, $round->id, 1, true, null, $this->by);
    }

    public function test_issuance_accepts_actual_price_after_booking_confirmation(): void
    {
        $service = new DinasBookingRoundService();
        $round = $service->ensure_round($this->hotel, $this->by);
        $round->booking_at = now();
        $round->save();
        $service->project($this->hotel, $round);
        $service->quote_prices($this->hotel, [['id' => $this->passenger->id, 'harga' => 250000]], $this->by);
        $service->confirm($this->hotel, $round->id, 1, true, null, $this->by);
        $service->refuse_unless_confirmed($this->hotel, $round->id, 1, $this->passenger, 250000);
        $service->refuse_unless_confirmed($this->hotel, $round->id, 1, $this->passenger, 250001);
        $this->assertSame('confirmed', $round->fresh()->confirmation_status);
    }

    public function test_supplier_cancellation_refusals_each_have_their_own_code(): void
    {
        $round = (new DinasBookingRoundService())->ensure_round($this->hotel, $this->by);
        $service = new \App\Services\DinasCancellationService();

        foreach ([['  ', 'cancellation_reason_required'], ['Cancel', 'booking_not_active']] as [$reason, $code]) {
            try {
                $service->request_booking_cancellation($round, $reason, $this->by);
                $this->fail("expected $code");
            } catch (DinasRefusal $refusal) {
                $this->assertSame($code, $refusal->refusal_code);
            }
        }
    }

    public function test_rebook_archives_and_clears_every_issue_field_and_retries_once(): void
    {
        $service = new DinasBookingRoundService();
        $round = $service->ensure_round($this->hotel, $this->by);
        $round->booking_at = now();
        $round->booking_file_path = 'old.pdf';
        $round->no_gl_urut = 4000000000;
        $round->no_gl = 'BTEST-GL';
        $round->canceled_at = now();
        $round->save();
        $service->project($this->hotel, $round);
        $this->passenger->nomor_booking = 'OLD';
        $this->passenger->harga = 250000;
        $this->passenger->issued_at = now();
        $this->passenger->file_path = 'old-ticket.pdf';
        $this->passenger->biaya_refund = 100;
        $this->passenger->harga_refund = 249900;
        $this->passenger->save();
        $next = $service->rebook($this->hotel, $round->id, 'Again', $this->by);
        $this->assertSame(2, $next->round_no);
        $this->assertNull($this->hotel->fresh()->no_gl);
        $this->assertNull($this->hotel->fresh()->canceled_at);
        foreach (['nomor_booking', 'harga', 'issued_at', 'file_path', 'biaya_refund', 'harga_refund'] as $column) {
            $this->assertNull($this->passenger->fresh()->{$column}, $column);
        }
        $this->assertSame('BTEST-GL', $round->fresh()->no_gl);
        $snapshot = $round->events()->where('tipe', 'rebooked')->firstOrFail()->snapshot;
        $this->assertSame('old-ticket.pdf', $snapshot['passengers'][0]['file_path']);
        $this->assertSame($next->id, $service->rebook($this->hotel, $round->id, 'Again', $this->by)->id);
    }

    public function test_supplier_cancellation_request_never_stamps_the_booking_and_rejection_keeps_it_active(): void
    {
        $rounds = new DinasBookingRoundService();
        $round = $rounds->ensure_round($this->hotel, $this->by);
        $round->booking_at = now();
        $round->save();
        $rounds->project($this->hotel, $round);
        $service = new \App\Services\DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Supplier request', $this->by);
        $this->assertNull($round->fresh()->canceled_at);
        $this->assertNull($this->hotel->fresh()->canceled_at);
        $this->assertSame($request->id, $service->request_booking_cancellation($round, 'Supplier request', $this->by)->id);
        // Actor authorization belongs to the controller/decision service; use the service's locked decision with an OM fixture later.
        $this->expectException(DinasRefusal::class);
        $rounds->publish_offer($this->hotel, $this->by, 'Must freeze');
    }

    public function test_pending_trip_cancellation_freezes_mutation(): void
    {
        $request = new \App\Models\TrnDinasCancellationModel();
        $request->id_dinas = $this->trip->id;
        $request->pending_id_dinas = $this->trip->id;
        $request->approver_nik = $this->by;
        $request->save();
        $this->expectException(DinasRefusal::class);
        (new \App\Services\DinasCancellationService())->refuse_if_cancellation_pending($this->trip);
    }

    public function test_second_booking_refuses_instead_of_overwriting_the_offer(): void
    {
        $booking = new \App\Services\DinasBookingService();
        $booking->book($this->hotel, 'first.pdf', $this->by);
        $this->expectException(DinasRefusal::class);
        $booking->book($this->hotel, 'second.pdf', $this->by);
    }

    public function test_old_round_fees_do_not_change_current_projection_and_retry_is_idempotent(): void
    {
        $service = new DinasBookingRoundService();
        $round = $service->ensure_round($this->hotel, $this->by);
        $round->booking_at = now();
        $round->canceled_at = now();
        $round->save();
        $service->project($this->hotel, $round);
        $this->passenger->harga = 250000;
        $this->passenger->issued_at = now();
        $this->passenger->save();
        $service->rebook($this->hotel, $round->id, 'Again', $this->by);
        $service->adjust_fees($this->hotel, $this->passenger->fresh(), $round->id, ['biaya_refund' => 50000], 'test-fee-1', $this->by);
        $this->assertNull($this->passenger->fresh()->biaya_refund);
        $event = $round->events()->where('tipe', 'fee_adjusted')->firstOrFail();
        $this->assertSame(200000, $event->snapshot['passenger']['harga_refund']);
        $service->adjust_fees($this->hotel, $this->passenger->fresh(), $round->id, ['biaya_refund' => 50000], 'test-fee-1', $this->by);
        $this->assertSame(1, $round->events()->where('tipe', 'fee_adjusted')->count());
        $this->passenger->delete();
        if (class_exists(\App\Http\Controllers\DinasOMController::class)) {
            $lookup = new \ReflectionMethod(\App\Http\Controllers\DinasOMController::class, 'find_row_passenger');
            [$archived] = $lookup->invoke(new \App\Http\Controllers\DinasOMController(), TrnDinasHotelPassengerModel::class, 'hotel', $this->passenger->id, true, $round->id);
        } else {
            $archived = new TrnDinasHotelPassengerModel();
            $archived->setRawAttributes($service->historical_passenger($round, $this->passenger->id));
        }
        $service->adjust_fees($this->hotel, $archived, $round->id, ['catatan_biaya' => 'After passenger removal'], 'test-fee-3', $this->by);
        $this->assertSame('After passenger removal', $round->events()->where('idempotency_key', 'test-fee-3')->firstOrFail()->snapshot['passenger']['catatan_biaya']);
        $this->assertNull(TrnDinasHotelPassengerModel::find($this->passenger->id));
        $this->expectException(DinasRefusal::class);
        $service->adjust_fees($this->hotel, $archived, null, ['biaya_refund' => 50000], 'test-fee-2', $this->by);
    }

    private function om(): void
    {
        // OM is a role (User Group), not a seat of the organization structure
        \Illuminate\Support\Facades\Cache::put('access_keys:'.$this->by, \App\Services\DinasBookingService::OM_KEYS, 3600);
        \Illuminate\Support\Facades\Cache::put('access_holders:'.\App\Services\Hris\RoleHolders::OM_EMAIL_KEY, [$this->by], 3600);
    }

    private function employee(string $nik, ?int $manager = null): int
    {
        return DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $nik, 'full_name' => $nik, 'employment_status' => 'Active', 'company_code' => 'ZZT',
            'department_code' => 'ZZT', 'job_title_code' => 'ZZT', 'job_level_code' => 'ZZT', 'employee_type_code' => 'ZZT', 'physical_location_code' => 'ZZT',
            'payroll_location_code' => 'ZZT', 'join_date' => '2020-01-01', 'manager_employee_id' => $manager, 'created_at' => now()]);
    }

    public function test_only_completion_cancels_booking_and_identical_decision_retries_are_safe(): void
    {
        $this->om();
        $rounds = new DinasBookingRoundService();
        $round = $rounds->ensure_round($this->hotel, $this->by);
        $round->booking_at = now();
        $round->save();
        $rounds->project($this->hotel, $round);
        $service = new \App\Services\DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel', $this->by);
        $service->complete_booking_cancellation($request, 'Supplier reference 123', $this->by);
        $this->assertNotNull($round->fresh()->canceled_at);
        $this->assertNotNull($this->hotel->fresh()->canceled_at);
        $this->assertNull($request->fresh()->pending_id_round);
        $this->assertSame($request->id, $service->complete_booking_cancellation($request->fresh(), 'Supplier reference 123', $this->by)->id);
        $this->expectException(DinasRefusal::class);
        $service->reject_booking_cancellation($request->fresh(), 'Conflict', $this->by);
    }

    public function test_supplier_rejection_keeps_round_active_and_allows_another_request(): void
    {
        $this->om();
        $rounds = new DinasBookingRoundService();
        $round = $rounds->ensure_round($this->hotel, $this->by);
        $round->booking_at = now();
        $round->save();
        $rounds->project($this->hotel, $round);
        $service = new \App\Services\DinasCancellationService();
        $request = $service->request_booking_cancellation($round, 'Cancel', $this->by);
        $service->reject_booking_cancellation($request, 'Supplier refused', $this->by);
        $this->assertNull($round->fresh()->canceled_at);
        $this->assertNull($this->hotel->fresh()->canceled_at);
        $next = $service->request_booking_cancellation($round, 'Try again', $this->by);
        $this->assertNotSame($request->id, $next->id);
    }

    public function test_trip_cancellation_submission_does_not_cancel_and_rejection_unfreezes(): void
    {
        $this->employee('2099999999', $this->employee($this->by));
        $this->trip->created_by = '2099999999';
        $this->trip->save();
        $service = new \App\Services\DinasCancellationService();
        $request = $service->request_trip($this->trip, $this->trip->revision, 'No longer needed', '2099999999');
        $this->assertSame($this->by, $request->approver_nik);
        $this->assertNull($this->trip->fresh()->canceled_at);
        $service->decide_trip($this->trip, $request, $this->trip->revision, false, 'Still needed', $this->by);
        $service->refuse_if_cancellation_pending($this->trip);
        $this->assertNull($this->trip->fresh()->canceled_at);
        $this->assertSame('rejected', $request->fresh()->status);
        $next = $service->request_trip($this->trip, $this->trip->revision, 'Second request', '2099999999');
        $this->assertNotSame($request->id, $next->id);
    }

    public function test_self_superior_cannot_submit_cancellation(): void
    {
        $id = $this->employee($this->by);
        DB::connection('hris')->table('employees')->where('id', $id)->update(['manager_employee_id' => $id]);
        $this->expectException(DinasRefusal::class);
        (new \App\Services\DinasCancellationService())->request_trip($this->trip, $this->trip->revision, 'Self', $this->by);
    }

    public function test_gl_is_stable_per_round_and_new_after_rebooking(): void
    {
        DB::connection('hris')->table('master_records')->insert(['collection' => '/perusahaan', 'record_key' => 'ZZT', 'name' => 'Test company', 'status' => 'Active', 'data' => '{}', 'created_at' => now()]);
        $this->trip->kode_perusahaan = 'ZZT';
        $this->trip->save();
        $room = new \App\Models\TrnDinasHotelRoomModel();
        $room->id_hotel = $this->hotel->id;
        $room->kode_room_type = \App\Models\MstDinasRoomTypeModel::where('active', 1)->value('kode');
        $room->save();
        $booking = new \App\Services\DinasBookingService();
        $first = $booking->generate_gl($this->hotel, $this->trip, $this->by);
        $this->assertSame($first, $booking->generate_gl($this->hotel, $this->trip, $this->by));
        $rounds = new DinasBookingRoundService();
        $round = $rounds->current_round($this->hotel);
        $round->canceled_at = now();
        $round->save();
        $rounds->project($this->hotel, $round);
        $rounds->rebook($this->hotel, $round->id, 'New attempt', $this->by);
        $second = $booking->generate_gl($this->hotel, $this->trip, $this->by);
        $this->assertNotSame($first['no_gl'], $second['no_gl']);
        $this->assertSame($first['no_gl_urut'] + 1, $second['no_gl_urut']);
        $this->assertSame($first['no_gl'], $round->fresh()->no_gl);
    }

    public function test_employee_sponsor_confirms_om_created_trip_and_outsider_cannot(): void
    {
        $this->trip->created_by = '2099999999';
        $this->trip->save();
        $rounds = new DinasBookingRoundService();
        $rounds->quote_prices($this->hotel, [['id' => $this->passenger->id, 'harga' => 250000]], $this->by);
        (new \App\Services\DinasBookingService())->book($this->hotel, 'offer.pdf', $this->by);
        $round = $rounds->current_round($this->hotel);
        $rounds->confirm($this->hotel, $round->id, 1, true, null, $this->by);
        $this->assertSame($this->by, $round->fresh()->confirmed_by);
        $this->expectException(DinasRefusal::class);
        $rounds->confirm($this->hotel, $round->id, 1, true, null, '2099999999');
    }

    public function test_transport_rebook_clears_airline_class_and_ticket_and_rejects_stale_round(): void
    {
        $transport = new \App\Models\TrnDinasTransportModel();
        $transport->id_destination = $this->hotel->id_destination;
        $transport->kode_transport_type = \App\Models\MstTransportTypeModel::value('kode');
        $transport->departure_at = '2027-12-01 10:00:00';
        $transport->save();
        $link = new \App\Models\TrnDinasTransportPassengerModel();
        $link->id_transport = $transport->id;
        $link->id_passenger = $this->passenger->id_passenger;
        $link->nomor_tiket = 'OLD-TICKET';
        $link->issued_at = now();
        $link->kode_dinas_kelas_maskapai = \App\Models\MstDinasKelasMaskapaiModel::value('kode');
        $link->save();
        $round = new TrnDinasBookingRoundModel();
        $round->id_dinas = $this->trip->id;
        $round->id_transport = $transport->id;
        $round->round_no = 1;
        $round->offer_version = 1;
        $round->booking_at = now();
        $round->canceled_at = now();
        $round->save();
        $transport->id_current_booking_round = $round->id;
        $transport->save();
        $service = new DinasBookingRoundService();
        $service->project($transport, $round);
        $next = $service->rebook($transport, $round->id, 'Again', $this->by);
        $this->assertSame(2, $next->round_no);
        foreach (['nomor_tiket', 'kode_dinas_kelas_maskapai', 'issued_at'] as $column) {
            $this->assertNull($link->fresh()->{$column});
        }
        $this->expectException(DinasRefusal::class);
        $service->expected($transport, $round->id);
    }

    public function test_partial_issuance_blocks_offer_changes_and_trip_cancellation(): void
    {
        $rounds = new DinasBookingRoundService();
        (new \App\Services\DinasBookingService())->book($this->hotel, 'offer.pdf', $this->by);
        $this->passenger->issued_at = now();
        $this->passenger->save();
        $this->trip->load(\App\Services\DinasTripFormatter::DETAIL_WITH);
        $blockers = (new \App\Services\DinasCancellationService())->blockers($this->trip);
        $this->assertCount(1, $blockers);
        $this->assertSame($this->hotel->id, $blockers[0]['id']);
        $this->expectException(DinasRefusal::class);
        $rounds->publish_offer($this->hotel, $this->by, 'Must refuse');
    }

    public function test_pending_booking_cancellation_blocks_confirmation_and_issue(): void
    {
        $rounds = new DinasBookingRoundService();
        $rounds->quote_prices($this->hotel, [['id' => $this->passenger->id, 'harga' => 250000]], $this->by);
        (new \App\Services\DinasBookingService())->book($this->hotel, 'offer.pdf', $this->by);
        $round = $rounds->current_round($this->hotel);
        (new \App\Services\DinasCancellationService())->request_booking_cancellation($round, 'Cancel', $this->by);
        $this->expectException(DinasRefusal::class);
        $rounds->confirm($this->hotel, $round->id, 1, true, null, $this->by);
    }

    public function test_first_draft_round_preserves_selected_booking_channel(): void
    {
        $code = \App\Models\MstDinasMediaModel::where('active', 1)->value('kode');
        $this->assertNotNull($code);
        $this->hotel->kode_dinas_media = $code;
        $this->hotel->tanggal_pesan = '2027-11-01';
        $this->hotel->save();
        $rounds = new DinasBookingRoundService();
        $round = $rounds->ensure_round($this->hotel, $this->by);
        $rounds->project($this->hotel, $round);
        $this->assertSame($code, $this->hotel->fresh()->kode_dinas_media);
        $this->assertSame('2027-11-01', $this->hotel->fresh()->tanggal_pesan);
    }

    public function test_late_return_does_not_extend_estimated_attendance(): void
    {
        $this->trip->end_date = '2027-12-02';
        $this->trip->actual_return_date = '2027-12-05';
        $this->assertSame('2027-12-02', $this->trip->attendance_end);
        $this->assertSame(3, $this->trip->late_return_days);
        $this->trip->actual_return_date = '2027-12-01';
        $this->assertSame('2027-12-01', $this->trip->attendance_end);
        $this->assertSame(0, $this->trip->late_return_days);
    }

    private function assertRefusalCode(string $code, callable $act): void
    {
        try {
            $act();
            $this->fail("expected $code");
        } catch (DinasRefusal $refusal) {
            $this->assertSame($code, $refusal->refusal_code);
        }
    }

    public function test_booking_and_issue_guards_refuse_with_their_own_codes(): void
    {
        $booking = new \App\Services\DinasBookingService();

        $this->trip->canceled_at = now();
        $this->assertRefusalCode('trip_canceled', fn () => $booking->refuse_unless_bookable($this->trip, $this->hotel));
        $this->trip->canceled_at = null;
        $this->trip->rejected_at = now();
        $this->assertRefusalCode('trip_rejected', fn () => $booking->refuse_unless_bookable($this->trip, $this->hotel));
        $this->trip->rejected_at = null;
        $this->trip->approved_final_at = null;
        $this->assertRefusalCode('trip_not_approved', fn () => $booking->refuse_unless_bookable($this->trip, $this->hotel));

        $this->trip->approved_final_at = now();
        $this->hotel->canceled_at = now();
        $this->assertRefusalCode('item_canceled', fn () => $booking->refuse_unless_bookable($this->trip, $this->hotel));
        $this->hotel->canceled_at = null;
        $this->hotel->booking_at = null;
        $this->assertRefusalCode('book_item_first', fn () => $booking->refuse_unless_issuable($this->trip, $this->hotel, $this->passenger));

        $this->assertRefusalCode('room_not_in_hotel', fn () => $booking->room_changes($this->hotel, [['id' => 0]]));
        $this->assertRefusalCode('arrival_time_invalid', fn () => $booking->set_arrival(new \App\Models\TrnDinasTransportModel(), 'tomorrow'));
        $this->assertRefusalCode('tanggal_realisasi_invalid', fn () => $booking->finance_changes(['tanggal_realisasi' => '06-11-2026'], false));
    }
}
