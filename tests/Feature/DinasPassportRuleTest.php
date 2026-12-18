<?php

namespace Tests\Feature;

use App\Models\TrnDinasDestinationModel;
use App\Models\TrnDinasNewModel;
use App\Models\TrnDinasPassengerModel;
use App\Services\DinasRuleService;
use ReflectionMethod;
use Tests\TestCase;

class DinasPassportRuleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['database.default' => 'no_database', 'database.connections' => []]);
    }

    public function test_employee_on_an_international_flight_needs_a_passport(): void
    {
        $message = $this->check($this->trip(true, 'AIRPLANE', null, null));
        $this->assertStringContainsString('the employee', (string) $message);
        $this->assertStringContainsString('Passport number and expiry are required', (string) $message);
    }

    public function test_passport_must_not_expire_before_the_trip_ends(): void
    {
        $message = $this->check($this->trip(true, 'AIRPLANE', 'A1234567', '2026-11-30'));
        $this->assertStringContainsString('expires before the trip ends', (string) $message);
    }

    public function test_valid_passport_passes_on_an_international_flight(): void
    {
        $this->assertNull($this->check($this->trip(true, 'AIRPLANE', 'A1234567', '2027-06-01')));
    }

    public function test_domestic_trip_needs_no_passport(): void
    {
        $this->assertNull($this->check($this->trip(false, 'AIRPLANE', null, null)));
    }

    public function test_international_trip_without_a_flight_needs_no_passport(): void
    {
        $this->assertNull($this->check($this->trip(true, 'BUS', null, null)));
    }

    private function check(TrnDinasNewModel $trip): ?string
    {
        return (new ReflectionMethod(DinasRuleService::class, 'check_passengers'))->invoke(new DinasRuleService(), $trip);
    }

    private function trip(bool $international, string $transport_type, ?string $passport, ?string $expiry): TrnDinasNewModel
    {
        $trip = new TrnDinasNewModel();
        $trip->forceFill(['nik' => 'EMP', 'employee_travels' => 1, 'kode_candidate' => null, 'end_date' => '2026-12-01']);
        $employee = new TrnDinasPassengerModel();
        $employee->forceFill(['passenger_type' => 'employee', 'nik' => 'EMP', 'canceled_at' => null,
            'passport_number' => $passport, 'passport_expiry' => $expiry]);
        $leg = new TrnDinasDestinationModel();
        $leg->forceFill(['seq' => 1, 'canceled_at' => null]);
        $leg->setRelation('transports', collect([(object) [
            'canceled_at' => null,
            'kode_transport_type' => $transport_type,
            'passengers' => collect([(object) ['passenger' => $employee]]),
        ]]));
        $trip->setRelation('trip_type', (object) ['is_international' => $international]);
        $trip->setRelation('passengers', collect([$employee]));
        $trip->setRelation('destinations', collect([$leg]));

        return $trip;
    }
}
