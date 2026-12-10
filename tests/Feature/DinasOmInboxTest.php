<?php

namespace Tests\Feature;

use App\Mail\HRISEmail;
use App\Models\TrnDinasNewModel;
use App\Services\DinasInboxService;
use App\Services\DinasListQueryService;
use App\Services\DinasNotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\DinasDatabaseTestCase;

class DinasOmInboxTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOm();
        $this->table('mst_biodata', ['nik', 'nama', 'email_kantor', 'email_pribadi']);
        $this->table('trn_dinas_hotel', ['id_destination', 'id_current_booking_round', 'booking_at', 'canceled_at']);
        $this->table('trn_dinas_hotel_passenger', ['id_hotel', 'id_passenger', 'issued_at']);
        $this->table('trn_dinas_change_log', ['id_dinas', 'notification_pending', 'seen_by_om_at']);
        $this->seedOm('OM', 'OM2');
    }

    private function events(string $kind): int
    {
        return DB::table('trn_dinas_notification')->where('kind', $kind)->count();
    }

    public function test_approval_is_one_om_event_even_when_called_twice_and_only_an_om_sees_it(): void
    {
        $this->bookedTransport();
        $service = new DinasNotificationService();
        $service->approved('TEST-TRIP');
        $service->approved('TEST-TRIP');

        $this->assertSame(1, $this->events('approved'));
        $inbox = new DinasInboxService();
        $this->assertSame(1, $inbox->visible('OM', true)->count());
        $this->assertSame(0, $inbox->visible('EMP', false)->count());
        $this->assertSame(0, $inbox->visible('OM', false)->count(), 'A user who lost the OM seat no longer sees OM events');
    }

    public function test_an_unapproved_or_canceled_trip_is_not_announced(): void
    {
        $this->bookedTransport();
        DB::table('trn_dinas_new')->update(['approved_final_at' => null]);
        (new DinasNotificationService())->approved('TEST-TRIP');
        DB::table('trn_dinas_new')->update(['approved_final_at' => '2026-11-05 10:00:00', 'canceled_at' => '2026-11-06 10:00:00']);
        (new DinasNotificationService())->approved('TEST-TRIP');

        $this->assertSame(0, $this->events('approved'));
    }

    public function test_reading_changes_only_the_readers_own_state(): void
    {
        $this->bookedTransport();
        (new DinasNotificationService())->approved('TEST-TRIP');
        $inbox = new DinasInboxService();

        $this->assertSame(1, $inbox->mark_read($inbox->visible('OM', true), 'OM', null));
        $this->assertSame(0, $inbox->mark_read($inbox->visible('OM', true), 'OM', null), 'Reading twice marks nothing new');
        $this->assertSame(0, $inbox->unread($inbox->visible('OM', true), 'OM')->count());
        $this->assertSame(1, $inbox->unread($inbox->visible('OM2', true), 'OM2')->count());
        $this->assertSame('approved', $inbox->present($inbox->visible('OM', true)->get(), 'OM')[0]['kind']);
        $this->assertTrue($inbox->present($inbox->visible('OM', true)->get(), 'OM')[0]['read']);
        $this->assertFalse($inbox->present($inbox->visible('OM2', true)->get(), 'OM2')[0]['read']);
        $this->assertSame('TEST-TRIP', DB::table('trn_dinas_new')->value('id'));
        $this->assertNull(DB::table('trn_dinas_transport')->value('canceled_at'), 'Reading does not touch the booking');
    }

    public function test_offer_answers_and_supplier_cancellation_name_the_row_and_the_next_action(): void
    {
        [$row, , $round] = $this->bookedTransport();
        $service = new DinasNotificationService();
        $service->offer_decided($round, true);
        $service->offer_decided($round, true);
        $service->offer_decided($round, false);
        $service->supplier_follow_up($round, 7);
        $service->supplier_follow_up($round, 7);

        $this->assertSame(1, $this->events('offer_accepted'));
        $this->assertSame(1, $this->events('offer_rejected'));
        $this->assertSame(1, $this->events('supplier_follow_up'));
        $note = DB::table('trn_dinas_notification')->where('kind', 'offer_rejected')->first();
        $this->assertSame('transport', $note->item_type);
        $this->assertSame((int) $row->id, (int) $note->item_id);
        $this->assertSame('Publish a new offer', $note->next_action);
    }

    public function test_one_submission_with_several_changes_is_one_event(): void
    {
        $this->bookedTransport();
        DB::table('mst_biodata')->insert(['nik' => 'OM', 'email_kantor' => 'om@example.test']);
        DB::table('trn_dinas_change_log')->insert([['id_dinas' => 'TEST-TRIP', 'notification_pending' => 1], ['id_dinas' => 'TEST-TRIP', 'notification_pending' => 1]]);
        Mail::fake();
        $service = new DinasNotificationService();
        $service->changed('TEST-TRIP');
        DB::table('trn_dinas_change_log')->update(['notification_pending' => 1]);
        $service->changed('TEST-TRIP');

        $this->assertSame(1, $this->events('changed'), 'A retry of the same submission adds no second event');
        Mail::assertSent(HRISEmail::class);
    }

    public function test_booking_and_issue_events_go_to_the_requester_only(): void
    {
        $this->bookedTransport();
        $service = new DinasNotificationService();
        $service->booked('TEST-TRIP', '1');
        $service->booked('TEST-TRIP', '1');
        $service->issued('TEST-TRIP', 'transport', 1);
        $inbox = new DinasInboxService();

        $this->assertSame(2, $inbox->visible('EMP', false)->count());
        $this->assertSame(0, $inbox->visible('OM', true)->count());
        $this->assertSame(0, $inbox->visible('OTHER', false)->count());
    }

    public function test_reminders_cover_unbooked_trips_leaving_soon_once_a_day_and_stop_when_booked(): void
    {
        $soon = Carbon::today()->addDays(2)->toDateString();
        DB::table('mst_biodata')->insert(['nik' => 'OM', 'email_kantor' => 'om@example.test']);
        foreach (['T-SOON' => $soon, 'T-FAR' => Carbon::today()->addDays(30)->toDateString(), 'T-CLAIMED' => $soon] as $id => $start) {
            $trip = new TrnDinasNewModel();
            $trip->forceFill(['id' => $id, 'nik' => 'EMP', 'start_date' => $start, 'end_date' => $start, 'approved_final_at' => '2026-11-05 10:00:00'])->save();
            $leg = new \App\Models\TrnDinasDestinationModel();
            $leg->forceFill(['id_dinas' => $id, 'seq' => 1])->save();
            $row = new \App\Models\TrnDinasTransportModel();
            $row->forceFill(['id_destination' => $leg->id])->save();
        }
        DB::table('trn_dinas_new')->where('id', 'T-CLAIMED')->update(['claimed_by' => 'OM2']);
        Mail::fake();
        $service = new DinasNotificationService();

        $this->assertSame(2, $service->remind_unbooked(3));
        $this->assertSame(0, $service->remind_unbooked(3), 'One reminder per trip per day');
        $this->assertSame('om', DB::table('trn_dinas_notification')->where('id_dinas', 'T-SOON')->value('audience'));
        $this->assertSame('OM2', DB::table('trn_dinas_notification')->where('id_dinas', 'T-CLAIMED')->value('recipient_nik'));

        DB::table('trn_dinas_transport')->update(['booking_at' => '2026-11-05 10:00:00']);
        DB::table('trn_dinas_notification')->delete();
        $this->assertSame(0, $service->remind_unbooked(3), 'A booked trip is no longer reminded');
    }

    public function test_the_list_can_filter_by_claimer(): void
    {
        $this->bookedTransport();
        $trip = TrnDinasNewModel::findOrFail('TEST-TRIP');
        $trip->claimed_by = 'OM2';
        $trip->save();

        $this->assertSame(['TEST-TRIP'], (new DinasListQueryService())->apply(TrnDinasNewModel::query(), ['claimed_by' => 'OM2'])->pluck('id')->all());
        $this->assertSame([], (new DinasListQueryService())->apply(TrnDinasNewModel::query(), ['claimed_by' => 'none'])->pluck('id')->all());
    }
}
