<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Transactions\TerminationModule;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** full-api (Evan team, 13-12-2026): a business trip in ESS after the effective date blocks the termination (EssTrips). */
class TerminationTripCheckTest extends TestCase
{
    private function later(string $date): ?string
    {
        $m = app(TerminationModule::class);
        $employee = (object) ['id' => 0, 'employee_no' => '9900000001', 'join_date' => '2020-01-01'];

        return (new \ReflectionMethod($m, 'laterRecord'))->invoke($m, ['tanggal_efektif' => $date], $employee);
    }

    private function ess(): void
    {
        config(['hris_bridge.ess_api_url' => 'http://ess.test/api', 'hris_bridge.service_key' => 'test-key']);
    }

    public function test_a_trip_after_the_effective_date_blocks_and_asks_ess_with_the_employee_and_date(): void
    {
        $this->ess();
        Http::fake(['ess.test/api/hris/trip_rows' => Http::response(['success' => true, 'data' => [
            ['id' => 'DNS/2026/12/00012', 'nik' => '9900000001', 'start_date' => '2026-12-22', 'end_date' => '2026-12-24', 'last_day' => '2026-12-24', 'status' => 'Approved'],
        ]])]);

        $why = $this->later('2026-12-20');

        $this->assertSame('Business trip DNS/2026/12/00012 of 22-12-2026 to 24-12-2026 (Approved) is after the effective date 20-12-2026. '
            .'Cancel that trip or close it with the actual return date in Business Trip, or choose a later effective date.', $why);
        Http::assertSent(fn ($r) => $r['nik'] === ['9900000001'] && $r['after'] === '2026-12-20' && $r->hasHeader('X-Service-Key', 'test-key'));
    }

    public function test_no_trip_after_the_date_passes(): void
    {
        $this->ess();
        Http::fake(['ess.test/api/hris/trip_rows' => Http::response(['success' => true, 'data' => []])]);

        $this->assertNull($this->later('2026-12-24'));
    }

    public function test_ess_failing_refuses_and_a_server_without_ess_does_not_check(): void
    {
        $this->ess();
        Http::fake(['ess.test/api/hris/trip_rows' => Http::response(['success' => false, 'message' => 'x'], 500)]);
        $this->assertSame('The business trips of this employee could not be checked in ESS. Try again later.', $this->later('2026-12-20'));

        config(['hris_bridge.ess_api_url' => '']);
        Http::fake(fn () => throw new \RuntimeException('ESS must not be asked'));
        $this->assertNull($this->later('2026-12-20'));
    }
}
