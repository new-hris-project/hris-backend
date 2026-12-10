<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\RoleHolders;

/**
 * IDP and Talent Development of HRIS call the old IdpController on the talent_development database (DevelopmentController), for the
 * signed-in user (the user, 10-12-2026: the same data as mobile ESS My Task; informance is gone). Reads and refusals only: the
 * talent_development database is the local one of the developer.
 */
class DevelopmentTest extends HrisTestCase
{
    protected function setUp(): void
    {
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

    public function test_the_idp_menu_and_its_buttons_open_the_old_routes(): void
    {
        $this->account('view', $this->group('IV', 'Ordinary', ['/idp' => []]), ['employee_no' => 'E201']);
        $this->account('talent', $this->group('IT', 'Ordinary', ['/talent_development' => []]), ['employee_no' => 'E202']);
        $this->account('none', $this->group('IN', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E203']);

        $this->signIn('view')->assertOk();
        $this->api('GET', 'development/idp?page=1&limit=1')->assertOk()->assertJsonStructure(['data', 'total_data', 'total_pages']);
        $this->api('GET', 'development/kompetensi_mentoring')->assertOk();
        $this->api('GET', 'development/developmentType')->assertOk();
        $this->api('GET', 'development/searchEmployee?text=zz')->assertOk();
        $this->api('GET', 'development/talent_development')->assertStatus(403);
        // Add / Edit / Delete (Cancel IDP) / Upload are buttons the group does not have: refused before the old route runs
        $this->api('POST', 'development/idp', [])->assertStatus(403);
        $this->api('PUT', 'development/idp/IDPX', [])->assertStatus(403);
        $this->api('PUT', 'development/cancel_idp/IDPX', ['cancel_reason' => 'x'])->assertStatus(403);
        $this->api('PUT', 'development/upload_file_idp/IDPX', ['file_idp_base64' => 'x'])->assertStatus(403);
        // another module through this door, a step outside: not found
        $this->api('GET', 'development/trn_dinas')->assertStatus(404);
        $this->api('GET', 'development/idp/../agama')->assertStatus(404);

        $this->signIn('talent')->assertOk();
        $this->api('GET', 'development/talent_development?page=1&limit=1')->assertOk()->assertJsonStructure(['data', 'total_page', 'current_page']);
        $this->api('GET', 'development/idp')->assertStatus(403);

        $this->signIn('none')->assertOk();
        $this->api('GET', 'development/idp')->assertStatus(403);
        $this->api('GET', 'development/talent_development')->assertStatus(403);
    }

    public function test_who_sees_all_in_mobile_ess_comes_from_the_user_group(): void
    {
        $this->account('idp', $this->group('VI', 'Ordinary', ['/idp' => []]), ['employee_no' => 'E211']);
        $this->account('fc', $this->group('VF', 'Ordinary', ['/rpt_facecard' => []]), ['employee_no' => 'E212']);
        $roles = app(RoleHolders::class);

        $this->assertContains('E211', $roles->forEmailKey('ess.idp.view_all'));
        $this->assertNotContains('E212', $roles->forEmailKey('ess.idp.view_all'));
        $this->assertNotContains('E211', $roles->forEmailKey('ess.talent_development.view_all'));
        $this->assertContains('E212', $roles->forEmailKey('ess.employees.view_all'));
        $this->assertNull($roles->forEmailKey('ess.unknown'));
    }
}
