<?php

namespace Tests\Feature;

use App\Models\TrnDinasBookingCancellationModel;
use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Models\TrnDinasTransportModel;
use App\Models\TrnDinasTransportPassengerModel;
use App\Services\DinasListQueryService;
use App\Services\DinasRefusal;
use App\Services\DinasTripFormatter;
use Illuminate\Support\Facades\DB;
use Tests\Support\DinasDatabaseTestCase;

class DinasOmQueueTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->table('trn_dinas_hotel', ['id_destination', 'id_current_booking_round', 'booking_at', 'canceled_at']);
        $this->table('trn_dinas_hotel_passenger', ['id_hotel', 'id_passenger', 'issued_at']);
    }

    /**
     * One approved trip with one transport row. $round is the confirmation status, null = booked without a round (old booking),
     * 'none' = not booked. $issued lists each active passenger's issued_at (null = not issued).
     */
    private function trip(string $id, string $round, array $issued = [null], array $trip = []): TrnDinasNewModel
    {
        $model = new TrnDinasNewModel();
        $model->forceFill(array_merge(['id' => $id, 'nik' => 'EMP', 'created_by' => 'EMP', 'start_date' => '2027-01-01', 'end_date' => '2027-01-10',
            'approved_final_at' => '2026-11-05 10:00:00'], $trip))->save();
        $leg = new TrnDinasDestinationModel();
        $leg->forceFill(['id_dinas' => $id, 'seq' => 1])->save();
        $row = new TrnDinasTransportModel();
        $row->forceFill(['id_destination' => $leg->id, 'booking_at' => $round === 'none' ? null : '2026-11-05 10:00:00'])->save();
        foreach ($issued as $at) {
            $passenger = new TrnDinasPassengerModel();
            $passenger->forceFill(['id_dinas' => $id, 'nik' => 'EMP', 'passenger_type' => 'employee'])->save();
            $link = new TrnDinasTransportPassengerModel();
            $link->forceFill(['id_transport' => $row->id, 'id_passenger' => $passenger->id, 'issued_at' => $at])->save();
        }
        if ($round !== 'none') {
            $made = new TrnDinasBookingRoundModel();
            $made->forceFill(['id_dinas' => $id, 'id_transport' => $row->id, 'round_no' => 1, 'offer_version' => 1,
                'confirmation_status' => $round, 'booking_at' => $row->booking_at])->save();
            $row->id_current_booking_round = $made->id;
            $row->save();
        }

        return $model;
    }

    private function ids(string $queue): array
    {
        return (new DinasListQueryService())->apply(TrnDinasNewModel::query(), ['queue' => $queue])->orderBy('id')->pluck('id')->all();
    }

    private function state(string $id): ?array
    {
        $trip = TrnDinasNewModel::with(array_merge(DinasTripFormatter::LIST_WITH, DinasTripFormatter::LIST_BOOKING_WITH))->findOrFail($id);

        return (new DinasTripFormatter())->list(collect([$trip]))[0]['transport_summary'];
    }

    public function test_each_transport_state_lands_in_its_own_queue_and_its_summary(): void
    {
        $this->trip('T-NEW', 'none');
        $this->trip('T-WAIT', 'pending');
        $this->trip('T-REJ', 'rejected');
        $this->trip('T-ACC', 'confirmed');
        $this->trip('T-PART', 'confirmed', ['2026-11-06 10:00:00', null]);
        $this->trip('T-ISS', 'confirmed', ['2026-11-06 10:00:00']);
        $this->trip('T-OLD', 'legacy_exempt');

        $this->assertSame(['T-NEW'], $this->ids('needs_booking'));
        $this->assertSame(['T-WAIT'], $this->ids('waiting_acceptance'));
        $this->assertSame(['T-REJ'], $this->ids('needs_new_offer'));
        $this->assertSame(['T-ACC', 'T-OLD', 'T-PART'], $this->ids('ready_to_issue'));
        $this->assertSame('not_booked', $this->state('T-NEW')['state']);
        $this->assertSame('waiting_acceptance', $this->state('T-WAIT')['state']);
        $this->assertSame('needs_new_offer', $this->state('T-REJ')['state']);
        $this->assertSame('accepted_awaiting_issue', $this->state('T-ACC')['state']);
        $this->assertSame('accepted_awaiting_issue', $this->state('T-PART')['state']);
        $this->assertSame('issued', $this->state('T-ISS')['state']);
        $this->assertSame('accepted_awaiting_issue', $this->state('T-OLD')['state']);
    }

    public function test_canceled_passenger_does_not_hold_back_issue_and_a_trip_without_a_row_is_not_requested(): void
    {
        $this->trip('T-ISS', 'confirmed', ['2026-11-06 10:00:00', null]);
        DB::table('trn_dinas_passenger')->where('id', DB::table('trn_dinas_passenger')->where('id_dinas', 'T-ISS')->max('id'))->update(['canceled_at' => '2026-11-06 11:00:00']);
        $bare = new TrnDinasNewModel();
        $bare->forceFill(['id' => 'T-NONE', 'nik' => 'EMP', 'start_date' => '2027-01-01', 'approved_final_at' => '2026-11-05 10:00:00'])->save();

        $this->assertSame([], $this->ids('ready_to_issue'));
        $this->assertSame('issued', $this->state('T-ISS')['state']);
        $this->assertSame('not_requested', $this->state('T-NONE')['state']);
    }

    public function test_queues_only_hold_approved_open_trips_and_a_trip_can_sit_in_two_queues(): void
    {
        $this->trip('T-PEND', 'none', [null], ['approved_final_at' => null]);
        $this->trip('T-CANC', 'none', [null], ['canceled_at' => '2026-11-06 10:00:00']);
        $this->trip('T-REJT', 'none', [null], ['rejected_at' => '2026-11-06 10:00:00']);
        $this->trip('T-DONE', 'none', [null], ['finished_at' => '2026-11-06 10:00:00']);
        $this->trip('T-OPEN', 'none');
        // A second row on T-OPEN that is accepted: needs booking and ready to issue at once.
        $leg = TrnDinasDestinationModel::where('id_dinas', 'T-OPEN')->first();
        $second = new TrnDinasTransportModel();
        $second->forceFill(['id_destination' => $leg->id, 'booking_at' => '2026-11-05 10:00:00'])->save();
        $round = new TrnDinasBookingRoundModel();
        $round->forceFill(['id_dinas' => 'T-OPEN', 'id_transport' => $second->id, 'round_no' => 1, 'offer_version' => 1, 'confirmation_status' => 'confirmed', 'booking_at' => '2026-11-05 10:00:00'])->save();
        $second->id_current_booking_round = $round->id;
        $second->save();

        $this->assertSame(['T-OPEN'], $this->ids('needs_booking'));
        $this->assertSame(['T-OPEN'], $this->ids('ready_to_issue'));
    }

    public function test_supplier_follow_up_includes_canceled_trips_and_summary_counts_ignore_paging(): void
    {
        $this->trip('T-CANC', 'confirmed', [null], ['canceled_at' => '2026-11-06 10:00:00']);
        $this->trip('T-FINE', 'confirmed');
        $round = TrnDinasBookingRoundModel::where('id_dinas', 'T-CANC')->first();
        $pending = new TrnDinasBookingCancellationModel();
        $pending->forceFill(['id_round' => $round->id, 'pending_id_round' => $round->id, 'status' => 'pending'])->save();

        $this->assertSame(['T-CANC'], $this->ids('supplier_follow_up'));
        $queues = (new DinasListQueryService())->summary(TrnDinasNewModel::query())['queues'];
        $this->assertSame(['needs_booking' => 0, 'waiting_acceptance' => 0, 'ready_to_issue' => 1, 'needs_new_offer' => 0, 'supplier_follow_up' => 1, 'reschedule_to_process' => 0], $queues);
        $this->assertTrue($this->state('T-CANC')['supplier_follow_up']);
        $this->assertFalse($this->state('T-FINE')['supplier_follow_up']);
    }

    public function test_unloaded_rows_give_null_not_not_requested(): void
    {
        $this->trip('T-NEW', 'none');

        $row = (new DinasTripFormatter())->list(collect([TrnDinasNewModel::findOrFail('T-NEW')]))[0];

        $this->assertNull($row['transport_summary']);
        $this->assertNull($row['hotel_summary']);
    }

    public function test_unknown_queue_is_refused(): void
    {
        $this->expectException(DinasRefusal::class);

        (new DinasListQueryService())->apply(TrnDinasNewModel::query(), ['queue' => 'everything']);
    }
}
