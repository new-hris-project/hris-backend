<?php

namespace Tests\Feature\Hris;

use Illuminate\Support\Facades\DB;

/**
 * Business Trip of HRIS calls the old API of the ESS data inside the process, for the signed-in user (the user, 09-12-2026).
 * Reads only: the ESS databases are the local ones of the developer.
 */
class BusinessTripTest extends HrisTestCase
{
    use Concerns\SeedsHrisData;

    protected function setUp(): void
    {
        // the routes are loaded when the application starts
        $_ENV['HRIS_BUSINESS_TRIP'] = $_SERVER['HRIS_BUSINESS_TRIP'] = 'on';
        putenv('HRIS_BUSINESS_TRIP=on');
        parent::setUp();
        config(['hris.legacy_api' => false]);
    }

    protected function tearDown(): void
    {
        $this->clearHrisManagers();
        unset($_ENV['HRIS_BUSINESS_TRIP'], $_SERVER['HRIS_BUSINESS_TRIP']);
        putenv('HRIS_BUSINESS_TRIP');
        parent::tearDown();
    }

    public function test_the_old_route_runs_for_the_hris_user_with_the_right_of_the_menu(): void
    {
        $this->account('bt', $this->group('BT', 'Ordinary', ['/ess_dinas_trip_type' => []]), ['employee_no' => 'E001']);
        $this->account('nobt', $this->group('NB', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E002']);
        $this->account('nonik', $this->group('NN', 'Ordinary', ['/ess_dinas_trip_type' => []]));

        $this->signIn('bt')->assertOk();
        $this->api('GET', 'business-trip/ess_dinas_trip_type?page=1&limit=5')->assertOk()->assertJsonPath('success', true);
        // a route of another module, a missing one or a step outside: not found
        $this->api('GET', 'business-trip/agama')->assertStatus(404);
        $this->api('GET', 'business-trip/nothing_here')->assertStatus(404);
        $this->api('GET', 'business-trip/ess_dinas_trip_type/../agama')->assertStatus(404);
        // Add is a button the group does not have: refused before the old route runs, and written in the audit
        $this->api('POST', 'business-trip/ess_dinas_trip_type', ['kode' => 'ZZ', 'nama' => 'Never'])->assertStatus(403);
        $this->assertTrue(DB::connection('hris')->table('audit_logs')->where('action', 'Access')->where('result', 'Denied')->exists());
        // another menu: no key of the route
        $this->api('GET', 'business-trip/ess_hotel')->assertStatus(403);

        $this->signIn('nobt')->assertOk();
        $this->api('GET', 'business-trip/ess_dinas_trip_type')->assertStatus(403);
        $this->api('GET', 'business-trip/dinas_request/types')->assertStatus(403);

        $this->signIn('nonik')->assertOk();
        $this->api('GET', 'business-trip/ess_dinas_trip_type')->assertStatus(422)->assertJsonPath('code', 'NO_NIK');
    }

    public function test_the_lookups_and_the_employee_picker_need_a_menu_of_the_module(): void
    {
        $this->account('hotel', $this->group('HT', 'Ordinary', ['/ess_transport_location' => []]), ['employee_no' => 'E003']);
        $this->account('other', $this->group('OT', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E004']);

        $this->signIn('hotel')->assertOk();
        // the city of a transport location: a lookup of every Business Trip menu (its own key is of the hotel menu)
        $this->api('GET', 'business-trip/kota?page=1&limit=1')->assertOk();
        $this->api('GET', 'business-trip/ess_transport_location_type?page=1&limit=1')->assertOk();
        $this->api('GET', 'business-trip-employees?search=zz')->assertOk()->assertJsonPath('success', true);
        // the access lists stay behind their own menu
        $this->api('GET', 'business-trip/dinas_golden_ticket')->assertStatus(403);

        $this->signIn('other')->assertOk();
        $this->api('GET', 'business-trip/kota?page=1&limit=1')->assertStatus(403);
        $this->api('GET', 'business-trip-employees')->assertStatus(403);
    }

    public function test_the_dashboard_the_purchase_report_and_the_realisation_from_api_hris(): void
    {
        $this->account('dash', $this->group('DB', 'Ordinary', ['/ess_dinas_dashboard' => []]), ['employee_no' => 'E005']);
        $this->account('rep', $this->group('PR', 'Ordinary', ['/ess_dinas_purchase_report' => []]), ['employee_no' => 'E006']);
        $this->account('omv', $this->group('OV', 'Ordinary', ['/ess_transport_accommodation' => []]), ['employee_no' => 'E007']);
        $this->account('omp', $this->group('OP', 'Ordinary', ['/ess_transport_accommodation' => ['Post']]), ['employee_no' => 'E008']);

        $this->signIn('dash')->assertOk();
        $this->api('GET', 'business-trip/dashboard_dinas?from=2026-01-01&to=2026-12-31')->assertOk()->assertJsonPath('success', true);
        $this->api('GET', 'business-trip/report_dinas_ticket')->assertStatus(403);
        // the medical dashboard is not a route of Business Trip: the proxy does not know it
        $this->api('GET', 'business-trip/dashboard_medical')->assertStatus(404);

        $this->signIn('rep')->assertOk();
        $this->api('GET', 'business-trip/report_dinas_ticket?from=2026-01-01&to=2026-12-31')->assertOk()->assertJsonPath('success', true);
        $this->api('GET', 'business-trip/report_dinas_hotel?from=2026-01-01&to=2026-12-31')->assertOk()->assertJsonPath('success', true);
        $this->api('GET', 'business-trip/dashboard_dinas')->assertStatus(403);

        $this->signIn('omv')->assertOk();
        $this->api('GET', 'business-trip/dinas_realization?type=transport')->assertOk()->assertJsonPath('success', true);
        // realising is the Post button of the menu
        $this->api('PATCH', 'business-trip/dinas_realization', ['type' => 'transport', 'items' => []])->assertStatus(403);

        $this->signIn('omp')->assertOk();
        // allowed through; the old route refuses the empty list itself
        $this->api('PATCH', 'business-trip/dinas_realization', ['type' => 'transport', 'items' => []])
            ->assertJsonPath('success', false);
    }

    // own process: after the other tests of this class the ESS connection of the same PHP process loses the rows saved inside the
    // create transaction (test state only; every real request is a fresh process)
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_the_create_rules_and_lookups_from_api_hris(): void
    {
        $this->account('req', $this->group('RQ', 'Ordinary', ['/ess_dinas_reservation' => []]), ['employee_no' => 'E009']);
        // a real employee number: the trip's created_by is a foreign key of mst_biodata
        $this->account('add', $this->group('RA', 'Ordinary', ['/ess_dinas_reservation' => ['Add']]), ['employee_no' => '9969863458']);
        $guest = ['nik' => '9959542361', 'employee_travels' => 0, 'start_date' => '2027-06-01', 'end_date' => '2027-06-03',
            'purpose' => 'Test', 'kode_trip_type' => 'DOM', 'domestic_area' => 'REGIONAL', 'kode_route_type' => 'ROUND', 'kode_request_type' => 'TICKET',
            'guests' => [['ref' => 'guest_1', 'guest_name' => 'Tamu Uji', 'guest_ktp' => '1111222233334444', 'guest_phone' => '0811']],
            'destinations' => [['origin_city' => 'MEDAN', 'destination_city' => 'DUMAI', 'departure_date' => '2027-06-01', 'return_date' => '2027-06-03',
                'transports' => [['kode_transport_type' => 'AIRPLANE', 'departure_at' => '2027-06-01 08:00:00', 'return_at' => '2027-06-03 08:00:00', 'passengers' => ['guest_1']]],
                'hotels' => []]]];

        // the menu without Add: no create, no province
        $this->signIn('req')->assertOk();
        $this->api('POST', 'business-trip/trn_dinas', $guest)->assertStatus(403);

        // full-api: the employee, provinces and cities are HRIS data (hris_test)
        $this->hrisEmployee('9969863458', 'Superior Test');
        $this->hrisEmployee('9959542361', 'Requester Test', ['manager_employee_id' => DB::connection('hris')->table('employees')->where('employee_no', '9969863458')->value('id')]);
        $this->hrisMaster('/perusahaan', 'O01', 'Company Test');
        $this->hrisMaster('/lokasi', 'LOC01', 'Location Test');
        $this->hrisMaster('/detail_perusahaan', 'O01|LOC01', 'Company Test - Location Test', ['kode_perusahaan' => 'O01', 'kode_lokasi' => 'LOC01']);
        $this->hrisMaster('/provinsi', 'RIAU', 'Riau', ['kode_negara' => 'INA']);
        $this->hrisMaster('/provinsi', 'SUMUT', 'Sumatera Utara', ['kode_negara' => 'INA']);
        $this->hrisMaster('/provinsi', 'SGP', 'Singapore', ['kode_negara' => 'SGP']);
        $this->hrisMaster('/kota', 'MEDAN', 'Medan', ['kode_provinsi' => 'SUMUT', 'is_kota_besar' => 'Yes', 'tampil_regional' => 'Yes']);
        $this->hrisMaster('/kota', 'DUMAI', 'Dumai', ['kode_provinsi' => 'RIAU', 'is_kota_besar' => 'No', 'tampil_regional' => 'Yes']);
        $this->hrisMaster('/kota', 'PEKANBARU', 'Pekanbaru', ['kode_provinsi' => 'RIAU', 'is_kota_besar' => 'Yes', 'tampil_regional' => 'Yes']);
        $this->hrisMaster('/kota', 'SINGAPORE', 'Singapore', ['kode_provinsi' => 'SGP', 'is_kota_besar' => 'Yes', 'tampil_regional' => 'No']);
        $this->signIn('add')->assertOk();
        // the province of a Regional trip and the city lists by area
        $this->api('GET', 'business-trip/provinsi?page=1&limit=100&text=RIAU')->assertOk()->assertJsonPath('success', true);
        $rows = $this->api('GET', 'business-trip/kota?area=regional&kode_provinsi=RIAU&limit=50')->assertOk()->json('data');
        $this->assertNotEmpty($rows);
        foreach ($rows as $r) {
            $this->assertSame('RIAU', $r['kode_provinsi']);
        }
        // national = the big cities of Indonesia only; international = the big cities of every country
        $big = fn (bool $domestic) => \App\Models\Compat\KotaModel::query()->where('aktif', 1)->where('is_kota_besar', 1)
            ->when($domestic, fn ($q) => $q->whereHas('provinsi', fn ($q) => $q->where('kode_negara', config('dinas.domestic_negara'))))->count();
        $this->assertCount(min($big(true), 50), $this->api('GET', 'business-trip/kota?area=national&limit=50')->json('data'));
        $isBig = fn (string $kode) => \App\Models\Compat\KotaModel::query()->where('kode', $kode)->where('aktif', 1)->where('is_kota_besar', 1)->exists();
        $this->assertCount(min($big(false), 50), $this->api('GET', 'business-trip/kota?area=international&limit=50')->json('data'));

        // Add = the guest key too; the Regional rule refuses cities of two provinces (nothing is saved)
        $before = DB::connection('ess_transaction')->table('trn_dinas_new')->count();
        $this->api('POST', 'business-trip/trn_dinas', $guest)->assertJsonPath('success', false)
            ->assertJsonPath('message', 'A Regional trip stays inside one province. Use National for a trip between provinces.');
        // a National trip only takes the big cities
        $this->api('POST', 'business-trip/trn_dinas', ['domestic_area' => 'NATIONAL'] + $guest)->assertJsonPath('success', false)
            ->assertJsonPath('message', match (false) {
                $isBig('MEDAN') => 'Medan is not on the National list. Pick a city from the list, or use Regional.',
                $isBig('DUMAI') => 'Dumai is not on the National list. Pick a city from the list, or use Regional.',
                default => 'All cities of this trip are in one province. Use Regional for a trip inside one province.',
            });
        $this->assertSame($before, DB::connection('ess_transaction')->table('trn_dinas_new')->count());
    }

    public function test_the_file_of_a_supplier_cancellation_can_be_opened_by_office_management(): void
    {
        // 12-12-2026: the refund proof Office Management attached was only visible in the mobile app
        $this->account('om', $this->group('OM', 'Ordinary', ['/ess_transport_accommodation' => []]), ['employee_no' => 'E001']);
        $this->signIn('om')->assertOk();
        $this->api('GET', 'business-trip/dinas_file?type=nothing&id=1')->assertStatus(400)
            ->assertJsonPath('success', false)->assertSee('booking_cancellation');
        $this->api('GET', 'business-trip/dinas_file?type=booking_cancellation&id=0')->assertStatus(400)->assertJsonPath('message', 'File not found');
        // a path that is not recorded for that cancellation is never served
        $this->api('GET', 'business-trip/dinas_file?type=booking_cancellation&id=0&file_path=../../.env')->assertStatus(400);
    }

    public function test_outside_callers_never_reach_the_old_api(): void
    {
        $this->getJson('/api/ess_dinas_trip_type')->assertStatus(404);
        $this->withHeaders(['Authorization' => 'Bearer 1|x'])->getJson('/api/trn_dinas')->assertStatus(404);
    }
}
