<?php

namespace Tests\Feature\Hris;

use Illuminate\Support\Facades\DB;

/**
 * The organization structure of HRIS calls the old SOController inside the process (OrganizationController), for the signed-in user
 * (the user, 10-12-2026: the concept of the old app, the look of the new HRIS). Reads and refusals only: the old databases are the
 * local ones of the developer.
 */
class OrganizationTest extends HrisTestCase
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
        $this->account('view', $this->group('OV', 'Ordinary', ['/organization_structure' => []]), ['employee_no' => 'E201']);
        $this->account('edit', $this->group('OE', 'Ordinary', ['/so_setup' => ['Add', 'Edit']]), ['employee_no' => 'E202']);
        $this->account('none', $this->group('ON', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E203']);

        $this->signIn('view')->assertOk();
        $this->api('GET', 'organization/list_department?page=1&limit=1')->assertOk()->assertJsonStructure(['data', 'current_page', 'total_page']);
        // changing the structure is SO Setup: refused before the old route runs, and written in the audit
        $this->api('POST', 'organization/change_request', ['id_so' => 1])->assertStatus(403);
        $this->assertTrue(DB::connection('hris')->table('audit_logs')->where('action', 'Access')->where('result', 'Denied')->where('route', '/so_setup')->exists());
        $this->api('GET', 'organization/trn_dinas')->assertStatus(404);
        $this->api('GET', 'organization/list_department/../agama')->assertStatus(404);

        $this->signIn('edit')->assertOk();
        $this->api('POST', 'organization/submit_draft/1')->assertStatus(403);   // Submit is the Post button
        $this->api('POST', 'organization/approved_so/1')->assertStatus(403);

        $this->signIn('none')->assertOk();
        $this->api('GET', 'organization/list_department?page=1&limit=1')->assertStatus(403);
    }

    public function test_the_level_group_of_a_slot_lies_in_the_range_of_its_position(): void
    {
        $posisi = DB::connection('hris')->table('hr_transaksi_2026.trn_posisi as p')
            ->join('hr_master_2026.mst_posisi as m', 'm.kode', '=', 'p.kode_posisi')
            ->where('m.kode_tingkat_jabatan_awal', 'B1')->where('m.kode_tingkat_jabatan_akhir', 'B3')->value('p.id');
        if (! $posisi) {
            $this->markTestSkipped('No position with the job level range B1-B3 in the local database.');
        }
        $this->account('edit', $this->group('OE', 'Ordinary', ['/so_setup' => ['Add', 'Edit']]), ['employee_no' => 'E202']);
        $this->signIn('edit')->assertOk();
        $change = ['type_cr' => 'so_detail', 'type' => 'Create', 'id_trn_posisi' => $posisi, 'kode_group_tingkat_jabatan' => 'A', 'budget' => 1, 'layer' => 2, 'id_parent' => null];
        $r = $this->api('POST', 'organization/change_request', ['id_so' => 1, 'change_so' => $change]);
        $this->assertFalse($r->json('success'));
        $this->assertStringContainsString('tidak sesuai dengan jabatan', (string) $r->json('message'));
        $this->assertStringContainsString('B1–B3', (string) $r->json('message'));

        // a slot always has a position (the column is NOT NULL): only an alias is refused before it reaches the draft
        $alias = $this->api('POST', 'organization/change_request', ['id_so' => 1, 'change_so' => ['type_cr' => 'so_detail', 'type' => 'Create', 'alias' => 'Only an alias',
            'kode_group_tingkat_jabatan' => 'B', 'budget' => 1, 'layer' => 2, 'id_parent' => null]]);
        $this->assertFalse($alias->json('success'));
        $this->assertSame('Posisi wajib dipilih', $alias->json('message'));
    }

    public function test_the_people_of_a_slot_are_checked_against_the_employees_of_the_new_hris(): void
    {
        $db = DB::connection('hris');
        $now = now();
        $pos = $db->table('master_records')->insertGetId(['collection' => '/trn_posisi', 'record_key' => 'D1|OF1|J1', 'status' => 'Active',
            'data' => json_encode(['kode_posisi' => 'J1', 'kode_department' => 'D1']), 'created_at' => $now]);
        foreach (['C1' => 'C', 'D1' => 'D'] as $k => $g) {
            $db->table('master_records')->insert(['collection' => '/tingkat_jabatan', 'record_key' => $k, 'status' => 'Active', 'data' => json_encode(['kode_jl_group' => $g]), 'created_at' => $now]);
        }
        foreach ([['N1', 'J1', 'D1', 'C1', 'Active'], ['N2', 'J9', 'D1', 'D1', 'Active'], ['N3', 'J1', 'D1', 'C1', 'Inactive']] as [$no, $job, $dept, $lvl, $st]) {
            $db->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => $st, 'company_code' => 'C1', 'department_code' => $dept,
                'job_title_code' => $job, 'job_level_code' => $lvl, 'employee_type_code' => 'PMN', 'physical_location_code' => 'OF1', 'payroll_location_code' => 'OF1',
                'join_date' => '2020-01-01', 'birth_date' => '1990-01-01', 'religion_code' => 'R1', 'created_at' => $now]);
        }
        $check = new \App\Services\Hris\EmployeeSlotCheck();

        // the same job title, department and level group as in HRIS: no warning
        $this->assertTrue($check->active('N1'));
        $this->assertNull($check->warning($pos, 'C', 'N1'));
        // another job title and level group than in HRIS (moved by a PCN, the structure not edited yet): a warning, never a refusal
        $this->assertSame("1. Jabatan tidak sesuai\n2. Tingkat jabatan tidak sesuai", $check->warning($pos, 'C', 'N2'));
        // left the company, or unknown to HRIS: the seat counts as vacant
        $this->assertFalse($check->active('N3'));
        $this->assertFalse($check->active('NOPE'));
        $this->assertNull($check->warning($pos, 'C', 'NOPE'));
    }
}
