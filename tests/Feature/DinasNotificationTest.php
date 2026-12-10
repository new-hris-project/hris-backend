<?php

namespace Tests\Feature;

use App\Mail\HRISEmail;
use App\Services\DinasNotificationService;
use App\Services\DinasBookingRoundService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\DinasDatabaseTestCase;

class DinasNotificationTest extends DinasDatabaseTestCase
{
    public function test_booking_notifies_creator_and_traveller_once_when_they_are_the_same(): void
    {
        [$row] = $this->bookedTransport();
        $this->table('mst_biodata', ['nik', 'nama', 'email_kantor', 'email_pribadi']);
        DB::table('mst_biodata')->insert(['nik' => 'EMP', 'nama' => 'Employee', 'email_kantor' => 'employee@example.test']);
        Mail::fake();
        (new DinasNotificationService())->booked($row->leg->id_dinas);
        Mail::assertSent(HRISEmail::class, 1);
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('employee@example.test') && str_contains($mail->body, 'TEST-TRIP'));
    }

    public function test_superior_cancellation_answers_tell_the_requester_by_inbox_and_email(): void
    {
        $this->bookedTransport();
        $this->table('mst_biodata', ['nik', 'email_kantor', 'email_pribadi']);
        DB::table('mst_biodata')->insert(['nik' => 'EMP', 'email_kantor' => 'employee@example.test']);
        Mail::fake();
        $service = new DinasNotificationService();
        $service->trip_cancellation_rejected('TEST-TRIP', 7, 'Still needed');
        $service->trip_canceled_unbooked('TEST-TRIP', 8);

        $this->assertSame(['trip_cancel_rejected', 'trip_canceled_unbooked'], DB::table('trn_dinas_notification')->where('recipient_nik', 'EMP')->orderBy('id')->pluck('kind')->all());
        Mail::assertSent(HRISEmail::class, 2);
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => str_contains($mail->body, 'Still needed'));
        // A repeated call is one event: the key holds the cancellation id.
        $service->trip_cancellation_rejected('TEST-TRIP', 7, 'Still needed');
        $this->assertSame(2, DB::table('trn_dinas_notification')->count());
    }

    /** Replaces the push service with one that records every call as [niks, title, body, data]. */
    private function pushes(): \ArrayObject
    {
        $calls = new \ArrayObject();
        $push = \Mockery::mock(\App\Services\PushNotificationService::class);
        $push->shouldReceive('sendToNiks')->andReturnUsing(function (array $niks, string $title, string $body, ?string $image = null, array $data = []) use ($calls): array {
            $calls[] = [$niks, $title, $body, $data];

            return [];
        });
        app()->instance(\App\Services\PushNotificationService::class, $push);

        return $calls;
    }

    public function test_a_person_event_pushes_to_the_phone_with_the_trip_to_open(): void
    {
        $this->bookedTransport();
        $calls = $this->pushes();
        (new DinasNotificationService())->trip_cancellation_rejected('TEST-TRIP', 7, 'Still needed');

        $this->assertCount(1, $calls);
        $this->assertSame([['EMP'], 'Cancellation rejected', 'Still needed', ['context' => 'dinas_request', 'context_id' => 'TEST-TRIP']], $calls[0]);
    }

    public function test_events_for_office_management_do_not_push(): void
    {
        $this->omSeatsWithPendingChange();
        $calls = $this->pushes();
        (new DinasNotificationService())->changed('TEST-TRIP');
        (new DinasNotificationService())->approved('TEST-TRIP');

        // approved() also pushes to the requester, but never to an OM seat.
        $toOm = array_filter($calls->getArrayCopy(), fn (array $call): bool => array_intersect($call[0], ['OM', 'OM2']) !== []);
        $this->assertCount(0, $toOm);
    }

    /** Requester REQ, employee traveller EMP, two OM seats, every address known; returns the push log. */
    private function approvedTripWithTravellerAndOm(): \ArrayObject
    {
        $this->omSeatsWithPendingChange();
        DB::table('mst_biodata')->insert(['nik' => 'EMP', 'email_kantor' => 'emp@example.test']);
        DB::table('mst_biodata')->insert(['nik' => 'REQ', 'email_kantor' => 'req@example.test']);
        DB::table('trn_dinas_new')->where('id', 'TEST-TRIP')->update(['created_by' => 'REQ']);
        Mail::fake();

        return $this->pushes();
    }

    public function test_approval_tells_requester_and_traveller_by_email_and_push_and_emails_om_once(): void
    {
        $calls = $this->approvedTripWithTravellerAndOm();
        $service = new DinasNotificationService();
        $service->approved('TEST-TRIP');

        Mail::assertSent(HRISEmail::class, 4);
        foreach (['req@example.test', 'emp@example.test', 'om1@example.test', 'om2@example.test'] as $address) {
            Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo($address) && str_contains($mail->body, 'TEST-TRIP'));
        }
        $this->assertCount(1, $calls);
        $this->assertSame(['REQ', 'EMP'], $calls[0][0]);
        $this->assertSame('Business trip approved', $calls[0][1]);
        $this->assertStringContainsString('was approved.', $calls[0][2]);
        // A repeated call is the same event: nothing more is sent.
        $service->approved('TEST-TRIP');
        Mail::assertSent(HRISEmail::class, 4);
        $this->assertCount(1, $calls);
    }

    public function test_approval_of_a_guest_trip_tells_only_the_requester(): void
    {
        $calls = $this->approvedTripWithTravellerAndOm();
        DB::table('trn_dinas_new')->where('id', 'TEST-TRIP')->update(['employee_travels' => 0]);
        (new DinasNotificationService())->approved('TEST-TRIP');

        $this->assertSame([['REQ']], [$calls[0][0]]);
        Mail::assertNotSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('emp@example.test'));
    }

    public function test_golden_ticket_approval_says_the_system_approved_it(): void
    {
        $calls = $this->approvedTripWithTravellerAndOm();
        (new DinasNotificationService())->approved('TEST-TRIP', true);

        $this->assertStringContainsString('approved automatically by the system', $calls[0][2]);
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('req@example.test') && str_contains($mail->body, 'automatically by the system'));
    }

    public function test_rejection_tells_only_the_requester_with_the_reason(): void
    {
        $calls = $this->approvedTripWithTravellerAndOm();
        DB::table('trn_dinas_new')->where('id', 'TEST-TRIP')->update(['rejected_at' => '2026-11-06 10:00:00', 'rejected_reason' => 'Not budgeted']);
        (new DinasNotificationService())->rejected('TEST-TRIP');

        Mail::assertSent(HRISEmail::class, 1);
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('req@example.test') && str_contains($mail->body, 'Not budgeted'));
        $this->assertCount(1, $calls);
        $this->assertSame(['REQ'], $calls[0][0]);
        $this->assertSame('Business trip rejected', $calls[0][1]);
    }

    public function test_nothing_is_sent_for_a_trip_that_was_not_rejected(): void
    {
        $calls = $this->approvedTripWithTravellerAndOm();
        (new DinasNotificationService())->rejected('TEST-TRIP');

        Mail::assertNothingSent();
        $this->assertCount(0, $calls);
    }

    public function test_a_failing_push_does_not_undo_the_inbox_event(): void
    {
        $this->bookedTransport();
        $push = \Mockery::mock(\App\Services\PushNotificationService::class);
        $push->shouldReceive('sendToNiks')->andThrow(new \RuntimeException('FCM down'));
        app()->instance(\App\Services\PushNotificationService::class, $push);

        (new DinasNotificationService())->trip_cancellation_rejected('TEST-TRIP', 7, 'Still needed');

        $this->assertSame(1, DB::table('trn_dinas_notification')->where('kind', 'trip_cancel_rejected')->count());
    }

    public function test_booking_events_for_office_management_are_emailed_once_and_never_pushed(): void
    {
        [, , $round] = $this->bookedTransport();
        $this->seedOm();
        $this->table('mst_biodata', ['nik', 'nama', 'email_kantor', 'email_pribadi']);
        DB::table('mst_biodata')->insert(['nik' => 'OM', 'email_kantor' => 'om1@example.test']);
        Mail::fake();
        $calls = $this->pushes();
        $service = new DinasNotificationService();
        $service->offer_decided($round, true);
        $service->new_offer_needed($round);
        $service->supplier_follow_up($round, 5);

        Mail::assertSent(HRISEmail::class, 3);
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('om1@example.test') && str_contains($mail->body, 'Issue the transport'));
        $this->assertCount(0, $calls);
        // The same events again are not announced twice.
        $service->offer_decided($round, true);
        $service->supplier_follow_up($round, 5);
        Mail::assertSent(HRISEmail::class, 3);
    }

    public function test_booking_events_go_only_to_the_om_user_who_claimed_the_trip(): void
    {
        [, , $round] = $this->bookedTransport();
        $this->seedOm();
        $this->table('mst_biodata', ['nik', 'nama', 'email_kantor', 'email_pribadi']);
        DB::table('mst_biodata')->insert(['nik' => 'OM', 'email_kantor' => 'om1@example.test']);
        DB::table('mst_biodata')->insert(['nik' => 'CLAIMER', 'email_kantor' => 'claimer@example.test']);
        DB::table('trn_dinas_new')->where('id', 'TEST-TRIP')->update(['claimed_by' => 'CLAIMER']);
        Mail::fake();
        (new DinasNotificationService())->new_offer_needed($round);

        Mail::assertSent(HRISEmail::class, 1);
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('claimer@example.test'));
    }

    public function test_issuing_emails_and_pushes_the_requester_and_traveller(): void
    {
        [$row] = $this->bookedTransport();
        $this->table('mst_biodata', ['nik', 'nama', 'email_kantor', 'email_pribadi']);
        DB::table('mst_biodata')->insert(['nik' => 'EMP', 'email_kantor' => 'emp@example.test']);
        DB::table('mst_biodata')->insert(['nik' => 'REQ', 'email_kantor' => 'req@example.test']);
        DB::table('trn_dinas_new')->where('id', 'TEST-TRIP')->update(['created_by' => 'REQ']);
        Mail::fake();
        $calls = $this->pushes();
        (new DinasNotificationService())->issued('TEST-TRIP', 'transport', (int) $row->id);

        Mail::assertSent(HRISEmail::class, 2);
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('req@example.test') && ! str_contains($mail->body, 'forward'));
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('emp@example.test'));
        $this->assertCount(2, $calls);
    }

    public function test_issuing_a_guest_ticket_asks_the_requester_to_forward_it(): void
    {
        [$row] = $this->bookedTransport();
        $this->table('mst_biodata', ['nik', 'nama', 'email_kantor', 'email_pribadi']);
        DB::table('mst_biodata')->insert(['nik' => 'EMP', 'email_kantor' => 'emp@example.test']);
        DB::table('mst_biodata')->insert(['nik' => 'REQ', 'email_kantor' => 'req@example.test']);
        DB::table('trn_dinas_new')->where('id', 'TEST-TRIP')->update(['created_by' => 'REQ']);
        $guest = new \App\Models\TrnDinasPassengerModel();
        $guest->forceFill(['id_dinas' => 'TEST-TRIP', 'passenger_type' => 'guest', 'guest_name' => 'Budi Guest'])->save();
        $link = new \App\Models\TrnDinasTransportPassengerModel();
        $link->forceFill(['id_transport' => $row->id, 'id_passenger' => $guest->id, 'issued_at' => '2026-11-06 10:00:00'])->save();
        Mail::fake();
        $this->pushes();
        (new DinasNotificationService())->issued('TEST-TRIP', 'transport', (int) $row->id);

        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('req@example.test') && str_contains($mail->body, 'Budi Guest') && str_contains($mail->body, 'forward'));
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('emp@example.test') && ! str_contains($mail->body, 'Budi Guest'));
    }

    public function test_issuing_twice_in_the_same_minute_pushes_once(): void
    {
        [$row] = $this->bookedTransport();
        $this->table('mst_biodata', ['nik', 'nama', 'email_kantor', 'email_pribadi']);
        $calls = $this->pushes();
        $service = new DinasNotificationService();
        $service->issued('TEST-TRIP', 'transport', (int) $row->id);
        $afterFirst = count($calls);
        $service->issued('TEST-TRIP', 'transport', (int) $row->id);

        $this->assertGreaterThan(0, $afterFirst);
        $this->assertCount($afterFirst, $calls);
    }

    public function test_rolled_back_booking_does_not_send_email(): void
    {
        [$row] = $this->bookedTransport();
        Mail::fake();
        DB::connection('ess_transaction')->beginTransaction();
        (new DinasNotificationService())->booked($row->leg->id_dinas);
        DB::connection('ess_transaction')->rollBack();
        Mail::assertNothingSent();
    }

    public function test_replacement_offer_notification_waits_for_commit(): void
    {
        [$row] = $this->bookedTransport();
        $this->table('mst_biodata', ['nik', 'email_kantor', 'email_pribadi']);
        DB::table('mst_biodata')->insert(['nik' => 'EMP', 'email_kantor' => 'employee@example.test']);
        Mail::fake();
        DB::connection('ess_transaction')->beginTransaction();
        (new DinasBookingRoundService())->publish_offer($row, 'OM', 'Replacement', notify: true);
        Mail::assertNothingSent();
        DB::connection('ess_transaction')->commit();
        Mail::assertSent(HRISEmail::class, 1);
    }

    public function test_requester_change_notifies_every_active_office_management_seat_and_marks_the_log_sent(): void
    {
        $this->omSeatsWithPendingChange();
        Mail::fake();
        $service = new DinasNotificationService();
        $service->changed('TEST-TRIP');

        Mail::assertSent(HRISEmail::class, 2);
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('om1@example.test') && str_contains($mail->body, 'TEST-TRIP'));
        Mail::assertSent(HRISEmail::class, fn (HRISEmail $mail): bool => $mail->hasTo('om2@example.test'));
        $this->assertSame(0, DB::table('trn_dinas_change_log')->where('notification_pending', 1)->count());
        $service->changed('TEST-TRIP');
        Mail::assertSent(HRISEmail::class, 2);
    }

    public function test_change_notification_waits_until_the_trip_is_finally_approved_again(): void
    {
        $this->omSeatsWithPendingChange();
        DB::table('trn_dinas_new')->where('id', 'TEST-TRIP')->update(['approved_final_at' => null]);
        Mail::fake();
        $service = new DinasNotificationService();
        $service->changed('TEST-TRIP');

        Mail::assertNothingSent();
        $this->assertSame(1, DB::table('trn_dinas_change_log')->where('notification_pending', 1)->count());
        DB::table('trn_dinas_new')->where('id', 'TEST-TRIP')->update(['approved_final_at' => '2026-11-06 10:00:00']);
        $service->changed('TEST-TRIP');
        Mail::assertSent(HRISEmail::class, 2);
    }

    public function test_one_failing_address_does_not_stop_the_other_office_management_emails(): void
    {
        $this->omSeatsWithPendingChange();
        $mailer = $this->failingMailer(['om1@example.test']);
        Mail::swap($mailer);
        (new DinasNotificationService())->changed('TEST-TRIP');

        $this->assertSame(['om2@example.test'], $mailer->sent);
        $this->assertSame(0, DB::table('trn_dinas_change_log')->where('notification_pending', 1)->count());
    }

    public function test_change_log_stays_pending_when_every_delivery_fails(): void
    {
        $this->omSeatsWithPendingChange();
        $mailer = $this->failingMailer(['om1@example.test', 'om2@example.test']);
        Mail::swap($mailer);
        (new DinasNotificationService())->changed('TEST-TRIP');

        $this->assertSame([], $mailer->sent);
        $this->assertSame(1, DB::table('trn_dinas_change_log')->where('notification_pending', 1)->count());
    }

    /** A stand-in for the mail facade: throws for the listed addresses and records the others. */
    private function failingMailer(array $failing): object
    {
        return new class($failing) {
            public array $sent = [];
            private string $to = '';

            public function __construct(private array $failing)
            {
            }

            public function to(string $address): static
            {
                $this->to = $address;

                return $this;
            }

            public function send(object $mail): void
            {
                if (in_array($this->to, $this->failing, true)) {
                    throw new \RuntimeException('smtp down');
                }
                $this->sent[] = $this->to;
            }
        };
    }

    private function omSeatsWithPendingChange(): void
    {
        $this->bookedTransport();
        $this->seedOm();
        $this->seedOm('OM', 'OM2');
        $this->table('mst_biodata', ['nik', 'nama', 'email_kantor', 'email_pribadi']);
        DB::table('mst_biodata')->insert(['nik' => 'OM', 'email_kantor' => 'om1@example.test']);
        DB::table('mst_biodata')->insert(['nik' => 'OM2', 'email_pribadi' => 'om2@example.test']);
        $this->table('trn_dinas_change_log', ['id_dinas', 'item_type', 'item_id', 'action', 'changes', 'reason', 'reapproval', 'seen_by_om_at', 'seen_by_om_by', 'created_by', 'notification_pending']);
        DB::table('trn_dinas_change_log')->insert(['id_dinas' => 'TEST-TRIP', 'item_type' => 'transport', 'action' => 'edit', 'notification_pending' => 1]);
    }
}
