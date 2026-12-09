<?php

namespace Tests\Unit;

use App\Models\TrnDinasNewModel;
use App\Services\DinasBookingRoundService;
use Tests\TestCase;

// In-memory only: the models are never saved, so this test does not touch the database.
// Since 09-12-2026 a candidate trip waits for its requester to accept OM's offer, as an employee trip does (OM no longer confirms it).
class DinasCandidateConfirmationTest extends TestCase
{
    private function trip(?string $kode_candidate, ?string $nik, string $created_by): TrnDinasNewModel
    {
        $trip = new TrnDinasNewModel();
        $trip->kode_candidate = $kode_candidate;
        $trip->nik = $nik;
        $trip->employee_travels = 1;
        $trip->created_by = $created_by;

        return $trip;
    }

    public function test_the_requester_of_a_candidate_trip_answers_the_offer(): void
    {
        $rounds = new DinasBookingRoundService();
        $trip = $this->trip('CAN001', null, '9900000002');

        $this->assertSame(['9900000002'], $rounds->confirmers($trip));
        $this->assertTrue($rounds->may_confirm($trip, '9900000002'));
        $this->assertFalse($rounds->may_confirm($trip, '9900000001'), 'OM (not the requester) may not confirm a candidate trip');
    }

    public function test_employee_trip_is_unchanged(): void
    {
        $rounds = new DinasBookingRoundService();
        $trip = $this->trip(null, '9900000003', '9900000002');

        $this->assertTrue($rounds->may_confirm($trip, '9900000002'));
        $this->assertTrue($rounds->may_confirm($trip, '9900000003'));
        $this->assertFalse($rounds->may_confirm($trip, '9900000001'));
    }

    public function test_the_old_auto_confirmation_is_gone(): void
    {
        $this->assertFalse(method_exists(DinasBookingRoundService::class, 'confirm_for_candidate'));
    }
}
