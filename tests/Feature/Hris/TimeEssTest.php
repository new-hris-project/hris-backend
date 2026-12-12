<?php

namespace Tests\Feature\Hris;

use Illuminate\Support\Facades\DB;

/**
 * Shift Setting, Activity, Attendance Correction Setting, Leave Regulation and Mass Leave of ESS (the user, 11-12-2026): HRIS runs
 * the old API of the ESS data inside the process (TimeEssController), for the signed-in user, with the menus and buttons of User Group.
 * Reads only, and refusals: the ESS databases are the local ones of the developer.
 */
class TimeEssTest extends HrisTestCase
{
    protected function setUp(): void
    {
        // the old routes are loaded when the application starts
        $_ENV['HRIS_BUSINESS_TRIP'] = $_SERVER['HRIS_BUSINESS_TRIP'] = 'on';
        putenv('HRIS_BUSINESS_TRIP=on');
        parent::setUp();
        config(['hris.legacy_api' => false]);
    }

    protected function tearDown(): void
    {
        unset($_ENV['HRIS_BUSINESS_TRIP'], $_SERVER['HRIS_BUSINESS_TRIP']);
        putenv('HRIS_BUSINESS_TRIP');
        parent::tearDown();
    }

    public function test_the_menus_and_buttons_of_the_user_group_open_the_old_routes(): void
    {
        $this->account('shift', $this->group('TS', 'Ordinary', ['/ess_shift' => [], '/ess_attendance_correction_setting' => []]), ['employee_no' => 'E201']);
        $this->account('leave', $this->group('TL', 'Ordinary', ['/leave_regulation' => ['Add'], '/ess_mass_leave' => []]), ['employee_no' => 'E202']);
        $this->account('none', $this->group('TN', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E203']);

        $this->signIn('shift')->assertOk();
        $this->api('GET', 'time-ess/ess_shift?page=1&limit=1')->assertOk()->assertJsonStructure(['data']);
        $this->api('GET', 'time-ess/ess_shift_assignment')->assertOk();
        $this->api('GET', 'time-ess/perusahaan?page=1&limit=1&aktif=1')->assertOk();
        // Add / Edit / Delete are buttons the group does not have: refused before the old route runs, and written in the audit
        $this->api('POST', 'time-ess/ess_shift', ['kode' => 'ZZ', 'nama' => 'Never'])->assertStatus(403);
        $this->api('DELETE', 'time-ess/ess_shift', ['kode' => 'ZZ'])->assertStatus(403);
        $this->api('PUT', 'time-ess/perusahaan_backdate_absen', ['kode' => 'ZZ', 'maks_hari_kerja_backdate_absen' => 1])->assertStatus(403);
        $this->assertTrue(DB::connection('hris')->table('audit_logs')->where('action', 'Access')->where('result', 'Denied')->exists());
        // menus of the other group, another module through this door, a step outside
        $this->api('GET', 'time-ess/batas_plafon_cuti')->assertStatus(403);
        $this->api('GET', 'time-ess-grade-groups')->assertStatus(403);
        $this->api('GET', 'time-ess/trn_dinas')->assertStatus(404);
        $this->api('GET', 'time-ess/ess_shift/../agama')->assertStatus(404);

        $this->signIn('leave')->assertOk();
        $this->api('GET', 'time-ess/batas_plafon_cuti?limit=1')->assertOk();
        $this->api('GET', 'time-ess-grade-groups')->assertOk();
        $this->api('GET', 'time-ess/ess_mass_leave?page=1&limit=1')->assertOk();
        // Add of Leave Regulation reaches the old route (its own validation answers); Edit is not given
        $this->api('POST', 'time-ess/batas_plafon_cuti', [])->assertStatus(400);
        $this->api('PUT', 'time-ess/batas_plafon_cuti', ['id' => 0])->assertStatus(403);
        $this->api('POST', 'time-ess/ess_mass_leave', [])->assertStatus(403);
        $this->api('GET', 'time-ess/ess_shift')->assertStatus(403);

        $this->signIn('none')->assertOk();
        $this->api('GET', 'time-ess/ess_activity')->assertStatus(403);

        // Edit of Attendance Correction Setting: the company is looked up in the HRIS master (not the old database), and the
        // same key may not edit the company itself (Core HR)
        $this->account('corr', $this->group('TC', 'Ordinary', ['/ess_attendance_correction_setting' => ['Edit']]), ['employee_no' => 'E204']);
        $this->signIn('corr')->assertOk();
        $this->api('PUT', 'time-ess/perusahaan_backdate_absen', ['kode' => 'ZZ', 'maks_hari_kerja_backdate_absen' => 1])
            ->assertStatus(400)->assertJsonPath('message', 'Perusahaan not found');
        $this->api('PUT', 'time-ess/perusahaan_maks_koreksi_absen', ['kode' => 'ZZ', 'maks_koreksi_absen_per_bulan' => null])
            ->assertStatus(400)->assertJsonPath('message', 'Perusahaan not found');
        $this->api('PUT', 'time-ess/perusahaan', ['kode' => 'ZZ', 'nama' => 'Never'])->assertStatus(404);
    }
}
