<?php

namespace Tests\Feature\Hris;

use Illuminate\Support\Facades\DB;

/**
 * Medical of HRIS calls the old API of the ESS data inside the process (MedicalEssController), for the signed-in user (the user, 10-12-2026).
 * Reads only, and refusals: the ESS databases are the local ones of the developer.
 */
class MedicalEssTest extends HrisTestCase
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
        $this->account('proc', $this->group('MP', 'Ordinary', ['/ess_medical_claim' => []]), ['employee_no' => 'E101']);
        $this->account('req', $this->group('MR', 'Ordinary', ['/ess_medical_request' => ['Add']]), ['employee_no' => 'E102']);
        $this->account('cfg', $this->group('MC', 'Ordinary', ['/ess_medical_template_assignment' => ['Add'], '/ess_kelas_kamar' => []]), ['employee_no' => 'E103']);
        $this->account('none', $this->group('MN', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E104']);

        $this->signIn('proc')->assertOk();
        $this->api('GET', 'medical-ess/medical_claim_list?page=1&limit=1')->assertOk()->assertJsonStructure(['data', 'summary' => ['waiting_om', 'approved_month_total']]);
        $this->api('GET', 'medical-ess/ess_medical_type?page=1&limit=1')->assertOk();
        // Approve is a button the group does not have: refused before the old route runs, and written in the audit
        $this->api('POST', 'medical-ess/approved_medical', ['id' => '0', 'klaim_penyesuaian' => 1])->assertStatus(403);
        $this->api('POST', 'medical-ess/rejected_medical', ['id' => '0', 'reason' => 'x'])->assertStatus(403);
        $this->assertTrue(DB::connection('hris')->table('audit_logs')->where('action', 'Access')->where('result', 'Denied')->exists());
        // another module through this door, a step outside: not found
        $this->api('GET', 'medical-ess/trn_dinas')->assertStatus(404);
        $this->api('GET', 'medical-ess/ess_medical_type/../agama')->assertStatus(404);
        // the dashboard and the template are other menus
        $this->api('GET', 'medical-ess/dashboard_medical')->assertStatus(403);
        $this->api('GET', 'medical-ess/ess_medical_template')->assertStatus(403);

        // Medical Request without Medical Process: only the claims the user created (mine=1 from the server)
        $this->signIn('req')->assertOk();
        $this->api('GET', 'medical-ess/medical_claim_list?page=1&limit=50')->assertOk();
        $this->api('GET', 'medical-ess/employees?search=zz')->assertOk();
        $this->api('PUT', 'medical-ess/revise_medical', ['id' => '0'])->assertStatus(403);

        // the employee picker of Assign, and a master of the menu
        $this->signIn('cfg')->assertOk();
        $this->api('GET', 'medical-ess/employees?search=zz')->assertOk();
        $this->api('GET', 'medical-ess/ess_kelas_kamar?page=1&limit=1')->assertOk();
        $this->api('POST', 'medical-ess/ess_kelas_kamar', ['kode' => 'ZZ', 'nama' => 'Never', 'rank' => 1])->assertStatus(403);
        $this->api('POST', 'medical-ess/generate_medical', ['tahun' => 2026])->assertStatus(403);

        $this->signIn('none')->assertOk();
        $this->api('GET', 'medical-ess/medical_claim_list')->assertStatus(403);
        $this->api('GET', 'medical-ess/ess_medical_type')->assertStatus(403);
    }

    public function test_the_dashboard_the_recap_and_the_generate_log_from_api_hris(): void
    {
        $this->account('dash', $this->group('MD', 'Ordinary', ['/ess_medical_dashboard' => [], '/ess_medical_recap' => [], '/log_generate_medical' => [], '/generate_medical' => []]), ['employee_no' => 'E105']);

        $this->signIn('dash')->assertOk();
        $this->api('GET', 'medical-ess/dashboard_medical?from=2026-11-12&to=2026-12-11')->assertOk()
            ->assertJsonStructure(['kpi' => ['waiting_om', 'waiting_superior', 'approved', 'rejected'], 'aging', 'by_type', 'trend', 'paid_first', 'patients', 'largest', 'by_company', 'filter_options']);
        $this->api('GET', 'medical-ess/report_medical_rekap?from=2026-11-12&to=2026-12-11')->assertOk()->assertJsonStructure(['data', 'types', 'totals', 'grand_total']);
        $this->api('GET', 'medical-ess/log_generate_medical?page=1&limit=1')->assertOk();
        $this->api('GET', 'medical-ess/saldo_medical?tahun=2026&page=1&limit=1')->assertOk();
        // Generate is the Add button of the menu
        $this->api('POST', 'medical-ess/generate_medical', ['tahun' => 2026])->assertStatus(403);
    }
}
