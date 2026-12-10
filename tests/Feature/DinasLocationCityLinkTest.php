<?php

namespace Tests\Feature;

use App\Models\MstDinasRouteTypeModel;
use App\Models\MstTransportLocationModel;
use App\Models\MstTransportTypeModel;
use App\Services\DinasRuleService;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\Support\DinasDatabaseTestCase;
use Throwable;

/**
 * Rule E1: a location is accepted for a leg city when it is the location's home city (kode_kota), an airport, station or port whose home city
 * is in the same province as the leg city, or the pair is in mst_transport_location_city. In-memory SQLite, no configured server is contacted.
 */
class DinasLocationCityLinkTest extends DinasDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en'); // the assertions read the English refusal text
    }

    public function test_a_location_serves_its_home_city(): void
    {
        $this->assertTrue($this->serves('JAKA', 'DKI', [], 'JAKA', 'DKI'));
    }

    public function test_an_airport_serves_a_city_in_the_same_province(): void
    {
        $this->assertTrue($this->serves('JAKA', 'DKI', [], 'JAKBAR', 'DKI'));
        $this->assertTrue($this->serves('WKJT', 'JABAR', [], 'BDG', 'JABAR'));
    }

    public function test_an_airport_serves_a_linked_city_in_another_province(): void
    {
        $this->assertTrue($this->serves('JAKA', 'DKI', ['TRANG'], 'TRANG', 'BANTEN'));
    }

    public function test_an_airport_does_not_serve_a_city_in_another_province_without_a_link(): void
    {
        $this->assertFalse($this->serves('JAKA', 'DKI', [], 'TRANG', 'BANTEN'));
        $this->assertFalse($this->serves('JAKA', 'DKI', [], 'BDG', 'JABAR'));
    }

    public function test_stations_and_ports_follow_the_same_province_and_link_rules_as_airports(): void
    {
        foreach (['STATION', 'PORT'] as $type) {
            $this->assertTrue($this->serves('JAKA', 'DKI', [], 'JAKBAR', 'DKI', $type));
            $this->assertTrue($this->serves('JAKA', 'DKI', [], 'JAKA', 'DKI', $type));
            $this->assertTrue($this->serves('JAKA', 'DKI', ['TRANG'], 'TRANG', 'BANTEN', $type));
            $this->assertFalse($this->serves('JAKA', 'DKI', [], 'TRANG', 'BANTEN', $type));
        }
    }

    public function test_the_province_rule_is_not_for_other_location_types(): void
    {
        $this->assertFalse($this->serves('JAKA', 'DKI', [], 'JAKBAR', 'DKI', 'BUS_TERM'));
        $this->assertTrue($this->serves('JAKA', 'DKI', ['JAKBAR'], 'JAKBAR', 'DKI', 'BUS_TERM'));
    }

    public function test_an_empty_leg_city_is_never_served(): void
    {
        $this->assertFalse($this->serves('JAKA', 'DKI', ['JAKBAR'], null, null));
        $this->assertFalse($this->serves('JAKA', 'DKI', ['JAKBAR'], '', 'DKI'));
    }

    public function test_missing_provinces_never_match_each_other(): void
    {
        foreach ([null, '', '(none)'] as $location_province) {
            foreach ([null, '', '(none)'] as $city_province) {
                $this->assertFalse($this->serves('SYD', $location_province, [], 'MEL', $city_province));
            }
        }
        $this->assertFalse($this->serves('SYD', 'NSW', [], 'MEL', null));
    }

    public function test_check_transports_refuses_a_city_the_airports_do_not_serve(): void
    {
        $text = $this->checkFlight(origin_city: 'BDG', destination_city: 'SBY', link_city: null);

        $this->assertStringContainsString('is not in the origin city or province', $text);
    }

    public function test_check_transports_accepts_an_airport_in_the_same_province(): void
    {
        $text = $this->checkFlight(origin_city: 'JAKBAR', destination_city: 'SBY', link_city: null);

        $this->assertStringNotContainsString('is not in the origin city', $text);
        $this->assertStringNotContainsString('is not in the destination city', $text);
    }

    public function test_check_transports_accepts_an_airport_linked_to_the_leg_city(): void
    {
        $text = $this->checkFlight(origin_city: 'TRANG', destination_city: 'SBY', link_city: 'TRANG');

        $this->assertStringNotContainsString('is not in the origin city', $text);
        $this->assertStringNotContainsString('is not in the destination city', $text);
    }

    public function test_check_transports_refuses_a_destination_the_airport_does_not_serve(): void
    {
        $text = $this->checkFlight(origin_city: 'JAKA', destination_city: 'BDG', link_city: null);

        $this->assertStringContainsString('is not in the destination city or province', $text);
    }

    public function test_check_transports_lets_the_requester_leave_the_locations_of_an_extra_train_row(): void
    {
        // api-hris 72a54e7a (2026-11-17): optional for the requester, Office Management ($om) must set both when booking
        $this->assertSame('', $this->checkFlight(origin_city: 'JAKA', destination_city: 'SBY', link_city: null, transport: 'TRAIN', location_type: 'STATION', extra: true, locations: false));
    }

    public function test_check_transports_requires_locations_for_an_extra_train_row(): void
    {
        $text = $this->checkFlight(origin_city: 'JAKA', destination_city: 'SBY', link_city: null, transport: 'TRAIN', location_type: 'STATION', extra: true, locations: false, om: true);

        $this->assertStringContainsString('required', $text);
        $this->assertStringNotContainsString('free text', $text);
    }

    public function test_check_transports_accepts_stations_on_an_extra_train_row(): void
    {
        $text = $this->checkFlight(origin_city: 'JAKBAR', destination_city: 'SBY', link_city: null, transport: 'TRAIN', location_type: 'STATION', extra: true);

        $this->assertSame('', $text);
    }

    /** @param list<string> $linked */
    private function serves(string $home, ?string $home_province, array $linked, ?string $city, ?string $city_province, string $type = 'AIRPORT'): bool
    {
        $location = new MstTransportLocationModel();
        $location->forceFill(['kode' => 'APT-X', 'kode_kota' => $home, 'kode_location_type' => $type]);
        $method = new ReflectionMethod(DinasRuleService::class, 'serves_city');

        return $method->invoke(new DinasRuleService(), $location, collect($linked), $city, $home_province, $city_province);
    }

    /**
     * One flight row: origin airport APT-CGK (home JAKA), destination airport APT-SUB (home SBY).
     * With $link_city, APT-CGK is also linked to that city. Provinces: JAKA/JAKBAR DKI, SBY JATIM, BDG JABAR, TRANG BANTEN. Returns the refusal text, or '' when nothing was refused.
     */
    private function checkFlight(string $origin_city, string $destination_city, ?string $link_city, string $transport = 'AIRPLANE', string $location_type = 'AIRPORT', bool $extra = false, bool $locations = true, bool $om = false): string
    {
        [$row] = $this->bookedTransport();
        $leg = $row->leg;
        $trip = $leg->dinas;
        $leg->forceFill(['departure_date' => '2027-01-01', 'return_date' => '2027-01-10', 'origin_city' => $origin_city, 'destination_city' => $destination_city]);
        $route = new MstDinasRouteTypeModel();
        $route->is_round_trip = 0;
        $trip->setRelation('route_type', $route);
        $trip->setRelation('passengers', $row->passengers->map->passenger);
        DB::table('mst_transport_location')->insert([
            ['kode' => 'APT-CGK', 'nama' => 'Soekarno-Hatta', 'kode_kota' => 'JAKA', 'kode_location_type' => $location_type],
            ['kode' => 'APT-SUB', 'nama' => 'Juanda', 'kode_kota' => 'SBY', 'kode_location_type' => $location_type],
        ]);
        $this->table('mst_kota', ['kode', 'kode_provinsi']);
        $this->table('mst_provinsi', ['kode', 'kode_negara']);
        DB::table('mst_kota')->insert([
            ['kode' => 'JAKA', 'kode_provinsi' => 'DKI'], ['kode' => 'JAKBAR', 'kode_provinsi' => 'DKI'], ['kode' => 'SBY', 'kode_provinsi' => 'JATIM'],
            ['kode' => 'BDG', 'kode_provinsi' => 'JABAR'], ['kode' => 'TRANG', 'kode_provinsi' => 'BANTEN'],
        ]);
        if ($link_city !== null) {
            DB::table('mst_transport_location_city')->insert(['kode_location' => 'APT-CGK', 'kode_kota' => $link_city]);
        }
        $type = new MstTransportTypeModel();
        $type->forceFill(['kode' => $transport, 'nama' => ucfirst(strtolower($transport)), 'is_intercity' => 1, 'kode_location_type' => $location_type]);
        $row->forceFill(['kode_transport_type' => $transport, 'departure_at' => '2027-01-02 09:00:00', 'return_at' => null, 'is_extra' => (int) $extra,
            'origin_location' => $locations ? 'APT-CGK' : null, 'destination_location' => $locations ? 'APT-SUB' : null]);
        $row->setRelation('transport_type', $type);
        $leg->setRelation('transports', collect([$row]));
        $leg->setRelation('hotels', collect());
        $trip->setRelation('destinations', collect([$leg]));

        $result = (new ReflectionMethod(DinasRuleService::class, 'check_transports'))->invoke(new DinasRuleService(), $trip, $om);

        return $result instanceof Throwable ? $result->getMessage() : (string) $result;
    }
}
