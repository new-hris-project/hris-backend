<?php

namespace Tests\Feature\Hris;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\TimeManagement\AttendanceStatus;
use App\Services\Hris\TimeManagement\EssTimeData;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/** full-api (Evan team, 12-12-2026): Time Management reads the ESS shifts and activities from the ESS API, not the ESS databases. */
class TimeManagementEssTest extends HrisTestCase
{
    private const ESS = 'http://ess.test/api';

    protected function setUp(): void
    {
        parent::setUp();
        config(['hris_bridge.ess_api_url' => self::ESS, 'hris_bridge.service_key' => 'k-test-time']);
    }

    private function fakeEss(): void
    {
        Http::fake([
            self::ESS.'/hris/time_masters' => Http::response(['success' => true, 'data' => [
                'activities' => [['kode' => 'ACT001', 'nama' => 'Hadir ', 'is_present' => true], ['kode' => 'ACT004', 'nama' => 'Cuti', 'is_present' => false]],
                'shifts' => [['kode' => 'S01', 'nama' => 'Office', 'days' => [['hari' => 'Monday', 'waktu_masuk' => '08:00:00', 'waktu_keluar' => '17:00:00'], ['hari' => 'Sunday', 'waktu_masuk' => null, 'waktu_keluar' => null]]]],
                'shift_assignments' => [['kode_shift' => 'S01', 'kode_lokasi' => 'LOC1']],
            ]]),
            self::ESS.'/hris/time_rows' => Http::response(['success' => true, 'data' => [
                'shifts' => [['nik' => '9900000001', 'kode_shift' => 'S01', 'tanggal_awal' => '2026-12-01', 'tanggal_akhir' => null]],
                'activities' => [['nik' => '9900000001', 'kode_activity' => 'ACT004', 'date' => '2026-12-07', 'time_in' => null, 'time_out' => null]],
            ]]),
            self::ESS.'/hris/shift_change' => Http::response(['success' => false, 'message' => 'This shift is not found in Shift Setting.', 'code' => 'SHIFT_NOT_FOUND'], 400),
        ]);
    }

    public function test_the_shifts_and_codes_come_from_the_ess_api(): void
    {
        $this->fakeEss();
        $status = app(AttendanceStatus::class);
        $this->assertSame(['code' => 'S01', 'name' => 'Office', 'days' => ['Monday' => ['08:00', '17:00'], 'Sunday' => [null, null]]], $status->shifts()['S01']);
        $this->assertSame('Hadir', $status->codes()['ACT001']['name']);
        // the choice of Attendance Payment and Attendance Penalty: the ESS attendance code master (re-UAT 14-12-2026)
        $this->assertSame(AttendanceStatus::ESS_SOURCE, $status->codes()['ACT004']['source']);
        $this->assertSame(['ACT001', 'ACT004'], array_keys($status->essCodes()));
        $this->assertNull($status->essError);
        // the NIKs go as text (array keys turn them into numbers), with the service key and no employee
        app(EssTimeData::class)->rows(array_keys(['9900000001' => 1]), '2026-12-01', '2026-12-31');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/hris/time_rows') && $r['nik'] === ['9900000001']
            && $r->header('X-Service-Key') === ['k-test-time'] && ! $r->hasHeader('X-Nik'));
    }

    /** Mass Leave of ESS is a holiday of the company + location, except for its exception employees (17-12-2026). */
    public function test_a_mass_leave_of_ess_is_a_holiday_except_for_its_exception_employees(): void
    {
        Http::fake([
            self::ESS.'/hris/time_masters' => Http::response(['success' => true, 'data' => ['activities' => [], 'shifts' => [], 'shift_assignments' => []]]),
            self::ESS.'/hris/time_rows' => Http::response(['success' => true, 'data' => ['shifts' => [], 'activities' => [], 'mass_leave' => [
                ['kode_perusahaan' => 'C1', 'kode_lokasi' => 'L1', 'tanggal' => '2026-12-09', 'nama' => 'Cuti Bersama', 'exception' => ['9900000002']]]]]),
        ]);
        $e = fn (int $id, string $no, string $company) => (object) ['id' => $id, 'employee_no' => $no, 'company_code' => $company, 'physical_location_code' => 'L1', 'join_date' => '2020-01-01', 'resign_date' => null];
        $days = app(AttendanceStatus::class)->days([$e(1, '9900000001', 'C1'), $e(2, '9900000002', 'C1'), $e(3, '9900000003', 'C2')], '2026-12-09', '2026-12-09');
        $holiday = fn (int $id) => collect($days[$id])->first()['holiday'];
        $this->assertSame(['Cuti Bersama', null, null], [$holiday(1), $holiday(2), $holiday(3)]);
    }

    public function test_an_unknown_shift_is_refused_by_ess(): void
    {
        $this->fakeEss();
        try {
            app(EssTimeData::class)->changeShift('9900000001', 'ZZZ', '2027-01-01', null, 'qatest');
            $this->fail('no stop');
        } catch (HrisStop $e) {
            $this->assertSame('SHIFT_NOT_FOUND', $e->errorCode);
        }
    }

    public function test_ess_down_leaves_the_hris_data(): void
    {
        Http::fake([self::ESS.'/*' => Http::response('down', 500)]);
        $status = app(AttendanceStatus::class);
        $this->assertSame([], $status->shifts());
        $this->assertSame('The ESS shifts could not be read.', $status->essError);
        $this->assertArrayHasKey(AttendanceStatus::ABSENT, $status->codes());
    }
}
