<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\RoleHolders;
use Illuminate\Support\Facades\DB;

/**
 * IDP and Talent Development of HRIS call the old IdpController on the talent_development database (DevelopmentController), for the
 * signed-in user (the user, 10-12-2026: the same data as mobile ESS My Task; informance is gone). Talent Development is its own
 * program (trn_talent_development, TalentDevelopmentController), not an IDP. The talent_development database is the local one of the
 * developer: what a test writes there is rolled back.
 */
class DevelopmentTest extends HrisTestCase
{
    use Concerns\SeedsHrisData;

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
        // the uploaded file and the files of the progress entries: read with the view right of their own menu (17-12-2026)
        $this->api('GET', 'development/idp_file/IDPX')->assertStatus(404);
        $this->api('GET', 'development/idp_file/IDPX?actual=1&n=0')->assertStatus(404);
        $this->api('GET', 'development/talent_development_file/TDX?actual=1&n=0')->assertStatus(403);
        // Add / Edit / Delete (Cancel IDP) / Upload are buttons the group does not have: refused before the old route runs
        $this->api('POST', 'development/idp', [])->assertStatus(403);
        $this->api('PUT', 'development/idp/IDPX', [])->assertStatus(403);
        $this->api('PUT', 'development/cancel_idp/IDPX', ['cancel_reason' => 'x'])->assertStatus(403);
        $this->api('PUT', 'development/upload_file_idp/IDPX', ['file_idp_base64' => 'x'])->assertStatus(403);
        // another module through this door, a step outside: not found
        $this->api('GET', 'development/trn_dinas')->assertStatus(404);
        $this->api('GET', 'development/idp/../agama')->assertStatus(404);

        $this->signIn('talent')->assertOk();
        $this->api('GET', 'development/talent_development?page=1&limit=1')->assertOk()->assertJsonStructure(['data', 'total_data', 'total_pages', 'page']);
        $this->api('POST', 'development/talent_development', [])->assertStatus(403);
        $this->api('PUT', 'development/talent_development/TDX', [])->assertStatus(403);
        $this->api('PUT', 'development/cancel_talent_development/TDX', ['cancel_reason' => 'x'])->assertStatus(403);
        $this->api('GET', 'development/idp')->assertStatus(403);
        $this->api('GET', 'development/talent_development_file/TDX?actual=1&n=0')->assertStatus(404);
        $this->api('GET', 'development/idp_file/IDPX')->assertStatus(403);

        $this->signIn('none')->assertOk();
        $this->api('GET', 'development/idp')->assertStatus(403);
        $this->api('GET', 'development/talent_development')->assertStatus(403);
    }

    public function test_talent_development_is_its_own_program_and_a_target_with_progress_is_locked(): void
    {
        // the local talent_development of the test still has its foreign keys to mst_biodata (dropped in talent_development_api):
        // the NIKs are taken from there and made HRIS employees (hris_test), which the code reads (full-api)
        $bio = config('database.connections.'.config('database.default').'.database').'.mst_biodata';
        [$leader, $staff] = array_pad(DB::table($bio)->whereNull('tanggal_resign')->orderBy('nik')->limit(2)->pluck('nik')->map(fn ($n) => (string) $n)->all(), 2, null);
        if (! $leader || ! $staff) {
            $this->markTestSkipped('The local hr_master has no two active employees.');
        }
        $this->hrisEmployee($leader, 'Leader Test');
        $this->hrisEmployee($staff, 'Staff Test');
        $this->account('td', $this->group('TD', 'Ordinary', ['/talent_development' => ['Add', 'Edit', 'Delete']]), ['employee_no' => 'E221']);
        $this->signIn('td')->assertOk();
        $t = fn (array $more = []) => $more + ['target' => 'Daily report', 'deskripsi' => 'Fill the log', 'periode' => 'daily', 'due_date' => '2027-12-31'];
        $body = fn (array $targets, array $more = []) => $more + ['nik_leader' => $leader, 'nik_staff' => $staff, 'deskripsi' => 'Program (test)', 'talent_development_targets' => $targets];

        DB::beginTransaction();
        try {
            // refused before anything is written
            $this->api('POST', 'development/talent_development', $body([$t()], ['nik_staff' => $leader]))->assertStatus(400);
            $this->api('POST', 'development/talent_development', $body([]))->assertStatus(400);
            $this->api('POST', 'development/talent_development', $body([$t(['periode' => 'hourly'])]))->assertStatus(400);

            $made = $this->api('POST', 'development/talent_development', $body([$t(), $t(['target' => 'Weekly drill', 'periode' => 'weekly'])]))->assertOk();
            $id = $made->json('data.id');
            $this->assertMatchesRegularExpression('/^TD\d{6}\d{4}$/', $id);
            $this->assertSame([$id.'-01', $id.'-02'], array_column($made->json('data.talent_development_targets'), 'id'));
            $this->assertNull(DB::table('talent_development_api.trn_idp')->where('id', $id)->value('id'));

            // the staff logs target 01 in mobile ESS
            DB::table('talent_development_api.trn_talent_development_actual')->insert(['id' => $id.'-01-T', 'talent_development_target_id' => $id.'-01', 'actual_date' => '2026-12-10', 'deskripsi' => 'done']);
            $first = $t(['id' => $id.'-01']);
            $this->api('PUT', "development/talent_development/$id", $body([$t(['id' => $id.'-02'])]))->assertStatus(400)->assertJsonFragment(['success' => false]);
            $this->api('PUT', "development/talent_development/$id", $body([$t(['id' => $id.'-01', 'target' => 'Changed'])]))->assertStatus(400);
            $this->api('PUT', "development/talent_development/$id", $body([$first], ['nik_staff' => $leader, 'nik_leader' => $staff]))->assertStatus(400);
            $saved = $this->api('PUT', "development/talent_development/$id", $body([$first, $t(['target' => 'Exam', 'periode' => 'yearly'])]))->assertOk();
            $this->assertSame([$id.'-01', $id.'-03'], array_column($saved->json('data.talent_development_targets'), 'id'));
            $this->assertSame(1, $saved->json('data.actuals_count'));

            $this->api('PUT', "development/cancel_talent_development/$id", [])->assertStatus(400);
            $this->api('PUT', "development/cancel_talent_development/$id", ['cancel_reason' => 'test'])->assertOk();
            $this->assertSame([], array_column($this->api('GET', 'development/talent_development?status=active&text='.$id)->json('data'), 'id'));
            $this->assertSame([$id], array_column($this->api('GET', 'development/talent_development?status=canceled&text='.$id)->json('data'), 'id'));
            $this->api('PUT', "development/cancel_talent_development/$id", ['cancel_reason' => 'again'])->assertStatus(400);
        } finally {
            DB::rollBack();
        }
    }

    public function test_pdr_is_kept_in_trn_pdr_with_a_score_for_every_competency_once_per_staff_per_year(): void
    {
        // the local talent_development of the test still has its foreign keys to mst_biodata (dropped in talent_development_api):
        // the NIKs are taken from there and made HRIS employees (hris_test), which the code reads (full-api)
        $bio = config('database.connections.'.config('database.default').'.database').'.mst_biodata';
        [$leader, $staff] = array_pad(DB::table($bio)->whereNull('tanggal_resign')->orderBy('nik')->limit(2)->pluck('nik')->map(fn ($n) => (string) $n)->all(), 2, null);
        if (! $leader || ! $staff) {
            $this->markTestSkipped('The local hr_master has no two active employees.');
        }
        // the location (foreign key of trn_pdr in the local test database) and its group, made HRIS masters too
        $loc = DB::table('mst_lokasi')->join('mst_lokasi_grup', 'mst_lokasi_grup.kode', '=', 'mst_lokasi.kode_lokasi_grup')->first(['mst_lokasi.kode', 'mst_lokasi.kode_lokasi_grup']);
        $place = $loc?->kode;
        if ($loc) {
            $this->hrisMaster('/lokasi_group', (string) $loc->kode_lokasi_grup, 'Group Test');
            $this->hrisMaster('/lokasi', (string) $place, 'Location Test', ['kode_lokasi_grup' => (string) $loc->kode_lokasi_grup]);
        }
        $codes = DB::table('talent_development_api.mst_kompetensi_pdr')->pluck('kode')->all();
        if (! $leader || ! $staff || ! $place || ! $codes) {
            $this->markTestSkipped('The local databases have no two active employees, no location with a group or no PDR competency.');
        }
        foreach ([$leader, $staff] as $no) {
            $this->hrisEmployee($no, 'Person '.$no, ['physical_location_code' => $place, 'payroll_location_code' => $place]);
        }
        $this->account('pdr', $this->group('PDR', 'Ordinary', ['/pdr_result' => ['Add', 'Edit', 'Delete']]), ['employee_no' => 'E231']);
        $this->account('pdrview', $this->group('PDV', 'Ordinary', ['/pdr_result' => []]), ['employee_no' => 'E232']);
        $scores = fn (int $n = 4) => array_map(fn ($k) => ['kode_kompetensi' => $k, 'nilai' => $n, 'catatan' => ''], $codes);
        $body = fn (array $more = []) => $more + ['year' => 2025, 'nik_staff' => $staff, 'nik_leader' => $leader, 'kelebihan' => 'Strong', 'kelemahan' => 'Late reports',
            'saran' => 'Promosi', 'predikat' => 'Performer', 'details' => $scores()];

        DB::beginTransaction();
        try {
            $this->signIn('pdrview')->assertOk();
            $this->api('GET', 'development/pdr_kompetensi')->assertOk()->assertJsonPath('scale.min', 1);
            $this->api('POST', 'development/pdr', $body())->assertStatus(403);

            $this->signIn('pdr')->assertOk();
            $this->api('POST', 'development/pdr', $body(['nik_leader' => $staff]))->assertStatus(400);
            $this->api('POST', 'development/pdr', $body(['year' => 1999]))->assertStatus(400);
            $this->api('POST', 'development/pdr', $body(['saran' => 'Pensiun']))->assertStatus(400);
            $this->api('POST', 'development/pdr', $body(['details' => array_slice($scores(), 1)]))->assertStatus(400);
            $this->api('POST', 'development/pdr', $body(['details' => $scores(6)]))->assertStatus(400);

            $id = $this->api('POST', 'development/pdr', $body())->assertOk()->assertJsonPath('data.average', 4)->json('data.id');
            $this->assertSame(count($codes), DB::table('talent_development_api.trn_pdr_detail')->where('id_trn_pdr', $id)->count());
            $this->api('POST', 'development/pdr', $body(['predikat' => 'Star Performer']))->assertStatus(400);   // one per staff per year
            $this->api('PUT', "development/pdr/$id", $body(['year' => 2024, 'predikat' => 'Star Performer', 'details' => $scores(5)]))->assertOk()
                ->assertJsonPath('data.year', 2024)->assertJsonPath('data.average', 5);
            $this->assertSame([$id], array_column($this->api('GET', 'development/pdr?year=2024&predikat=Star+Performer&text='.$staff)->json('data'), 'id'));
            $this->api('DELETE', "development/pdr/$id")->assertOk();
            $this->assertSame(0, DB::table('talent_development_api.trn_pdr_detail')->where('id_trn_pdr', $id)->count());
            $this->api('GET', "development/pdr/$id")->assertNotFound();
        } finally {
            DB::rollBack();
        }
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
