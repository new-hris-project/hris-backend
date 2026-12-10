<?php

namespace Tests\Feature;

use App\Models\MstTransportTypeModel;
use App\Models\MstDinasRouteTypeModel;
use App\Models\TrnDinasTransportModel;
use App\Services\DinasProviderService;
use App\Services\DinasBookingService;
use App\Services\DinasRuleService;
use App\Services\DinasRefusal;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\Support\DinasDatabaseTestCase;

class DinasTransportAdjustmentsTest extends DinasDatabaseTestCase
{
    public function test_om_can_book_with_a_manual_provider_without_writing_master_data(): void
    {
        [$row, , $round] = $this->bookedTransport();
        $row->booking_at = null;
        $row->id_current_booking_round = null;
        $row->save();
        $round->delete();
        (new DinasBookingService())->book($row, 'booking.pdf', 'OM', operator_text: 'Pelita Air');

        $this->assertSame('Pelita Air', $row->fresh()->operator_text);
        $this->assertSame('Pelita Air', $row->fresh()->current_round->operator_text);
        $this->assertSame(0, DB::table('mst_transport_operator')->count());
    }

    public function test_manual_provider_rejects_master_duplicates_ignoring_punctuation_and_case(): void
    {
        DB::table('mst_transport_operator')->insert(['kode' => 'GA', 'nama' => 'Garuda Indonesia', 'active' => 1, 'kode_transport_type' => 'AIRPLANE']);
        $row = new TrnDinasTransportModel();
        $row->forceFill(['kode_transport_type' => 'AIRPLANE', 'operator_requested_text' => 'garuda-INDONESIA']);
        $this->expectException(DinasRefusal::class);
        (new DinasProviderService())->validate($row);
    }

    public function test_manual_provider_rejects_a_duplicate_of_a_provider_that_serves_any_type(): void
    {
        DB::table('mst_transport_operator')->insert(['kode' => 'BB', 'nama' => 'Blue Bird', 'active' => 1, 'kode_transport_type' => null]);
        $row = new TrnDinasTransportModel();
        $row->forceFill(['kode_transport_type' => 'TAXI', 'operator_requested_text' => 'bluebird']);
        $this->expectException(DinasRefusal::class);
        (new DinasProviderService())->validate($row);
    }

    public function test_om_can_book_an_extra_row_of_a_type_that_has_locations(): void
    {
        [$row, , $round] = $this->bookedTransport();
        $row->forceFill(['kode_transport_type' => 'BUS', 'is_extra' => 1, 'origin_text' => 'Home', 'destination_text' => 'Airport', 'booking_at' => null, 'id_current_booking_round' => null]);
        $row->save();
        $round->delete();
        (new DinasBookingService())->book($row, 'booking.pdf', 'OM', operator_text: 'Bus Company');

        $this->assertNotNull($row->fresh()->booking_at);
        $this->assertSame(1, (int) $row->fresh()->is_extra);
        $this->assertSame('Bus Company', $row->fresh()->current_round->operator_text);
    }

    public function test_extra_row_of_a_type_with_locations_needs_locations_like_a_normal_row(): void
    {
        [$bus] = $this->bookedTransport();
        $trip = $bus->leg->dinas;
        $leg = $bus->leg;
        $leg->departure_date = '2027-01-01';
        $leg->return_date = '2027-01-10';
        $leg->origin_city = 'JKT';
        $leg->destination_city = 'BALI';
        $route = new MstDinasRouteTypeModel();
        $route->is_round_trip = 0;
        $trip->setRelation('route_type', $route);
        $trip->setRelation('passengers', $bus->passengers->map->passenger);
        $this->table('mst_kota', ['kode', 'kode_provinsi']);
        $this->table('mst_provinsi', ['kode', 'kode_negara']);
        DB::table('mst_kota')->insert([['kode' => 'JKT', 'kode_provinsi' => 'DKI'], ['kode' => 'BALI', 'kode_provinsi' => 'BALI']]);
        DB::table('mst_transport_location')->insert([
            ['kode' => 'TER1', 'kode_kota' => 'JKT', 'kode_location_type' => 'STATION'],
            ['kode' => 'TER2', 'kode_kota' => 'BALI', 'kode_location_type' => 'STATION'],
        ]);
        $type = new MstTransportTypeModel();
        $type->forceFill(['kode' => 'TRAIN', 'nama' => 'Train', 'is_intercity' => 1, 'kode_location_type' => 'STATION']);
        $bus->forceFill(['kode_transport_type' => 'TRAIN', 'departure_at' => '2027-01-02 09:00:00', 'return_at' => null,
            'is_extra' => 1, 'origin_location' => 'TER1', 'destination_location' => null, 'origin_text' => 'Home', 'destination_text' => 'Airport']);
        $bus->setRelation('transport_type', $type);
        $leg->setRelation('transports', collect([$bus]));
        $leg->setRelation('hotels', collect());
        $trip->setRelation('destinations', collect([$leg]));
        $check = new ReflectionMethod(DinasRuleService::class, 'check_transports');
        $rules = new DinasRuleService();

        // api-hris 72a54e7a (2026-11-17): the requester may leave a location empty or type it; Office Management sets both when booking
        $this->assertNull($check->invoke($rules, $trip), 'requester: extra row with only one location');
        $this->assertNotNull($check->invoke($rules, $trip, true), 'OM: extra row with only one location');

        $bus->forceFill(['origin_location' => null]);
        $this->assertNull($check->invoke($rules, $trip), 'requester: extra row with free text only');
        $this->assertNotNull($check->invoke($rules, $trip, true), 'OM: extra row with free text only');

        $bus->forceFill(['origin_location' => 'TER1', 'destination_location' => 'TER2']);
        $this->assertNull($check->invoke($rules, $trip), 'requester: extra row with both locations');
        $this->assertNull($check->invoke($rules, $trip, true), 'OM: extra row with both locations');

        $bus->forceFill(['is_extra' => 0]);
        $this->assertNull($check->invoke($rules, $trip, true), 'a normal row takes the same locations');
        $bus->forceFill(['destination_location' => null]);
        $this->assertNotNull($check->invoke($rules, $trip, true), 'a normal row still needs both locations');
    }

    public function test_manual_provider_rejects_a_duplicate_of_a_provider_registered_for_another_type(): void
    {
        DB::table('mst_transport_operator')->insert(['kode' => 'GA', 'nama' => 'Garuda Indonesia', 'active' => 1, 'kode_transport_type' => 'AIRPLANE']);
        $row = new TrnDinasTransportModel();
        $row->forceFill(['kode_transport_type' => 'BUS', 'operator_requested_text' => 'Garuda  Indonesia']);
        $this->expectException(DinasRefusal::class);
        (new DinasProviderService())->validate($row);
    }

    public function test_manual_provider_rejects_a_duplicate_of_an_inactive_provider_with_a_clear_message(): void
    {
        DB::table('mst_transport_operator')->insert(['kode' => 'LA', 'nama' => 'Lion Air', 'active' => 0, 'kode_transport_type' => 'AIRPLANE']);
        $row = new TrnDinasTransportModel();
        $row->forceFill(['kode_transport_type' => 'AIRPLANE', 'operator_requested_text' => 'lion-air']);
        $this->expectException(DinasRefusal::class);
        app()->setLocale('en');
        $this->expectExceptionMessage('Lion Air is already registered as a provider');
        (new DinasProviderService())->validate($row);
    }

    public function test_provider_code_and_text_are_mutually_exclusive(): void
    {
        $row = new TrnDinasTransportModel();
        $row->forceFill(['kode_operator' => 'GA', 'operator_text' => 'Another airline']);
        $this->expectException(DinasRefusal::class);
        (new DinasProviderService())->validate($row);
    }

    public function test_extra_bus_accepts_free_text_locations_and_no_return_beside_a_flight(): void
    {
        [$flight] = $this->bookedTransport();
        $trip = $flight->leg->dinas;
        $leg = $flight->leg;
        $leg->departure_date = '2027-01-01';
        $leg->return_date = '2027-01-10';
        $route = new MstDinasRouteTypeModel();
        $route->is_round_trip = 1;
        $trip->setRelation('route_type', $route);
        $trip->setRelation('passengers', $flight->passengers->map->passenger);
        $flight->forceFill(['kode_transport_type' => 'AIRPLANE', 'departure_at' => '2027-01-01 09:00:00', 'return_at' => '2027-01-10 09:00:00', 'origin_location' => 'CGK', 'destination_location' => 'DPS']);
        $leg->origin_city = 'JKT';
        $leg->destination_city = 'BALI';
        $this->table('mst_kota', ['kode', 'kode_provinsi']);
        $this->table('mst_provinsi', ['kode', 'kode_negara']);
        DB::table('mst_kota')->insert([['kode' => 'JKT', 'kode_provinsi' => 'DKI'], ['kode' => 'BALI', 'kode_provinsi' => 'BALI']]);
        DB::table('mst_transport_location')->insert([
            ['kode' => 'CGK', 'kode_kota' => 'JKT', 'kode_location_type' => 'AIRPORT'],
            ['kode' => 'DPS', 'kode_kota' => 'BALI', 'kode_location_type' => 'AIRPORT'],
        ]);
        $type = new MstTransportTypeModel();
        $type->forceFill(['kode' => 'AIRPLANE', 'nama' => 'Airplane', 'is_intercity' => 1, 'kode_location_type' => 'AIRPORT']);
        $flight->setRelation('transport_type', $type);
        $bus = clone $flight;
        $bus->forceFill(['kode_transport_type' => 'BUS', 'is_extra' => 1, 'origin_location' => null, 'destination_location' => null, 'origin_text' => 'Home', 'destination_text' => 'Airport', 'return_at' => null]);
        $busType = new MstTransportTypeModel();
        $busType->forceFill(['kode' => 'BUS', 'nama' => 'Bus', 'is_intercity' => 1, 'kode_location_type' => null]);
        $bus->setRelation('transport_type', $busType);
        $leg->setRelation('transports', collect([$flight, $bus]));
        $trip->setRelation('destinations', collect([$leg]));
        $rules = new DinasRuleService();
        $error = (new ReflectionMethod($rules, 'check_transports'))->invoke($rules, $trip);

        $this->assertNull($error);
        $bus->kode_transport_type = 'AIRPLANE';
        $bus->setRelation('transport_type', $type);
        $this->assertStringContainsString('extra', strtolower((new ReflectionMethod($rules, 'check_transports'))->invoke($rules, $trip)));

        $bus->kode_transport_type = 'BUS';
        $bus->setRelation('transport_type', $busType);
        $leg->departure_date = '2027-01-05';
        $leg->setRelation('transports', collect([$bus]));
        $this->assertNotNull((new ReflectionMethod($rules, 'check_transports'))->invoke($rules, $trip));
        $this->assertNull((new ReflectionMethod($rules, 'check_transports'))->invoke($rules, $trip, true));
        $leg->setRelation('hotels', collect());
        $preserved = $rules->preserved_date_windows($trip);
        $this->assertNull((new ReflectionMethod($rules, 'check_transports'))->invoke($rules, $trip, false, $preserved));
        $bus->departure_at = '2027-01-02 08:00:00';
        $this->assertNotNull((new ReflectionMethod($rules, 'check_transports'))->invoke($rules, $trip, false, $preserved));
    }
}
