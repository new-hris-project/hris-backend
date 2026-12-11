<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\NoLegacyDatabases;
use Illuminate\Support\Facades\DB;

/**
 * The organization structure of HRIS (OrganizationController + SoStructureService): the routes, rules and answers of the old
 * SOController, rewritten on the HRIS database (full-api, the user 11-12-2026), for the signed-in user with the User Group rights.
 */
class OrganizationTest extends HrisTestCase
{
    private const SO = 9921;

    protected function setUp(): void
    {
        // without the old route file (routes/api.php), as on 3388
        parent::setUp();
        config(['hris.legacy_api' => false]);
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        $db = DB::connection('hris');
        $slots = $db->table('mst_struktur_organisasi_detail')->where('id_so', self::SO)->pluck('id');
        $crs = $db->table('trn_so_change_request')->where('id_so', self::SO)->pluck('id');
        $db->table('trn_so_change_request_so_detail')->whereIn('id_trn_so_cr', $crs)->delete();
        $db->table('trn_so_change_request_trn_people')->whereIn('id_trn_so_cr', $crs)->delete();
        $db->table('trn_so_change_request_approval')->whereIn('id_trn_so_cr', $crs)->delete();
        $db->table('trn_so_change_request')->whereIn('id', $crs)->delete();
        $db->table('trn_struktur_organisasi')->whereIn('id_so_detail', $slots)->delete();
        $db->table('trn_struktur_organisasi_coordinated')->whereIn('id_so_detail_child', $slots)->delete();
        $db->table('mst_struktur_organisasi_detail')->whereIn('id', $slots)->update(['id_so_detail' => null]);
        $db->table('mst_struktur_organisasi_detail')->whereIn('id', $slots)->delete();
        $db->table('mst_struktur_organisasi')->where('id', self::SO)->delete();
    }

    /** the masters and employees of a small structure: one head slot (group G) with one employee */
    private function sample(): array
    {
        $db = DB::connection('hris');
        $now = now();
        $m = fn (string $c, string $k, array $d, ?string $name = null) => $db->table('master_records')->insertGetId(['collection' => $c, 'record_key' => $k,
            'name' => $name, 'status' => 'Active', 'data' => json_encode($d), 'created_at' => $now]);
        foreach (['B', 'C', 'G'] as $g) {
            $m('/jl_group', $g, ['kode' => $g]);
        }
        foreach (['B1' => 'B', 'B3' => 'B', 'C1' => 'C', 'G1' => 'G'] as $k => $g) {
            $m('/tingkat_jabatan', $k, ['kode_jl_group' => $g]);
        }
        $m('/posisi', 'J1', ['level_start' => 'G1', 'level_end' => 'G1'], 'Head Of Test');
        $m('/posisi', 'J2', ['level_start' => 'B1', 'level_end' => 'B3'], 'Test Staff');
        $head = $m('/trn_posisi', 'D1|OF1|J1', ['kode_posisi' => 'J1', 'kode_department' => 'D1']);
        $staff = $m('/trn_posisi', 'D1|OF1|J2', ['kode_posisi' => 'J2', 'kode_department' => 'D1']);
        foreach ([['N1', 'J1', 'G1', 'Active'], ['N2', 'J2', 'B1', 'Active'], ['N3', 'J2', 'B1', 'Inactive']] as [$no, $job, $lvl, $st]) {
            $db->table('employees')->insert(['employee_no' => $no, 'full_name' => 'PERSON '.$no, 'employment_status' => $st, 'company_code' => 'C1', 'department_code' => 'D1',
                'job_title_code' => $job, 'job_level_code' => $lvl, 'employee_type_code' => 'PMN', 'physical_location_code' => 'OF1', 'payroll_location_code' => 'OF1',
                'join_date' => '2020-01-01', 'birth_date' => '1990-01-01', 'religion_code' => 'R1', 'created_at' => $now]);
        }
        $db->table('mst_struktur_organisasi')->insert(['id' => self::SO, 'nama' => 'Test Department', 'created_at' => $now, 'updated_at' => $now]);
        $slot = $db->table('mst_struktur_organisasi_detail')->insertGetId(['id_so' => self::SO, 'id_trn_posisi' => $head, 'kode_group_tingkat_jabatan' => 'G',
            'allow_request_ptk' => 1, 'start_date' => '2026-01-01', 'budget' => 1, 'layer' => 1, 'horizontal' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $db->table('trn_struktur_organisasi')->insert(['id_so_detail' => $slot, 'nik' => 'N1', 'start_date' => '2026-01-01', 'created_at' => $now, 'updated_at' => $now]);

        return ['head' => $head, 'staff' => $staff, 'slot' => $slot];
    }

    private function admin(): void
    {
        $this->account('admin', $this->group('OA', 'Ordinary', ['/organization_structure' => [], '/so_setup' => ['Add', 'Edit', 'Delete', 'Post', 'Approve']]),
            ['employee_no' => 'N1']);
        $this->signIn('admin')->assertOk();
    }

    public function test_the_menus_and_buttons_of_the_user_group_open_the_routes(): void
    {
        $this->account('view', $this->group('OV', 'Ordinary', ['/organization_structure' => []]), ['employee_no' => 'E201']);
        $this->account('edit', $this->group('OE', 'Ordinary', ['/so_setup' => ['Add', 'Edit']]), ['employee_no' => 'E202']);
        $this->account('none', $this->group('ON', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E203']);

        $this->signIn('view')->assertOk();
        $this->api('GET', 'organization/list_department?page=1&limit=1')->assertOk()->assertJsonStructure(['success', 'data', 'current_page', 'total_page']);
        // changing the structure is SO Setup: refused before it runs, and written in the audit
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

    public function test_a_draft_is_made_submitted_and_shown_on_the_hris_tables(): void
    {
        $s = $this->sample();
        $this->admin();

        $list = $this->api('GET', 'organization/list_department?text=test%20dep&limit=5')->assertOk();
        $this->assertSame([['id' => self::SO, 'version' => 'v1', 'nama' => 'Test Department', 'id_cr' => null, 'status' => 'Approved']], $list->json('data'));

        $tree = $this->api('GET', 'organization/struktur_organisasi?id='.self::SO)->assertOk();
        $this->assertTrue($tree->json('success'));
        $this->assertSame('Test Department', $tree->json('data.nama'));
        $slot = collect($tree->json('data.detail'))->firstWhere('id', (string) $s['slot']);
        $this->assertSame('Head Of Test', $slot['nama_posisi']);
        $this->assertSame(['N1'], array_column($slot['people'], 'nik'));
        $this->assertSame('Person N1', $slot['people'][0]['nama_lengkap']);
        $this->assertSame('2020-01-01', $slot['people'][0]['tanggal_join']);
        $this->assertFalse($slot['people'][0]['vacant']);
        $this->assertNull($slot['people'][0]['warning']);
        $this->assertSame([['kode_group_tingkat_posisi' => 'G', 'actual' => 1, 'budget' => 1]], $tree->json('data.mpp'));

        // the rules of a slot: a position, a known level group, a group inside the job level range of the position
        $slotChange = ['type_cr' => 'so_detail', 'type' => 'Create', 'id_trn_posisi' => $s['staff'], 'kode_group_tingkat_jabatan' => 'C', 'budget' => 2, 'layer' => 2, 'id_parent' => $s['slot']];
        $r = $this->api('POST', 'organization/change_request', ['id_so' => self::SO, 'change_so' => $slotChange])->assertStatus(400);
        $this->assertStringContainsString('tidak sesuai dengan jabatan Test Staff (grup B)', (string) $r->json('message'));
        // the position picker gives the level groups of the job level range of the job title (the user, 12-12-2026)
        $pick = $this->api('GET', 'organization/trn_posisi?page=1&limit=20&aktif=1&text=staff')->assertOk();
        $this->assertSame([['id' => $s['staff'], 'kode_posisi' => 'J2', 'nama_posisi' => 'Test Staff', 'kode_department' => 'D1', 'nama_department' => null, 'level_groups' => ['B']]], $pick->json('data'));
        $this->assertSame('Posisi wajib dipilih', $this->api('POST', 'organization/change_request', ['id_so' => self::SO,
            'change_so' => ['id_trn_posisi' => null] + $slotChange])->json('message'));
        $this->assertSame('Tingkat Jabatan tidak dikenal', $this->api('POST', 'organization/change_request', ['id_so' => self::SO,
            'change_so' => ['kode_group_tingkat_jabatan' => 'Z'] + $slotChange])->json('message'));

        // a new slot in the draft, then an employee in it (a person who left is refused)
        $made = $this->api('POST', 'organization/change_request', ['id_so' => self::SO, 'change_so' => ['kode_group_tingkat_jabatan' => 'B'] + $slotChange])->assertOk();
        $cr = $made->json('data.id_cr');
        $draft = $this->api('GET', 'organization/struktur_organisasi?id='.self::SO.'&type=draft')->assertOk();
        $this->assertSame('Open', $draft->json('data.status'));
        $new = collect($draft->json('data.detail'))->firstWhere('nama_posisi', 'Test Staff');
        $this->assertTrue($new['changed']);
        $this->assertCount(2, $new['people']);
        $this->assertSame((string) $s['slot'], $new['id_parent']);

        $person = ['type_cr' => 'trn_people', 'type' => 'Create', 'id_so_detail' => $new['id'], 'nik' => 'N3'];
        $this->assertSame('Karyawan N3 tidak aktif atau tidak ditemukan di HRIS', $this->api('POST', 'organization/change_request',
            ['id_so' => self::SO, 'change_people' => $person])->json('message'));
        $this->api('POST', 'organization/change_request', ['id_so' => self::SO, 'change_people' => ['nik' => 'N2'] + $person])->assertOk()->assertJsonPath('data.id_cr', $cr);
        $this->assertSame('NIK sudah ada terdaftar pada SO yang sama', $this->api('POST', 'organization/change_request',
            ['id_so' => self::SO, 'change_people' => ['nik' => 'N2'] + $person])->json('message'));

        // Submit Draft puts the draft into the structure
        $this->api('POST', 'organization/submit_draft/'.self::SO)->assertOk()->assertJsonPath('message', 'Berhasil mengunggah draft');
        $this->assertSame('Tidak ada perubahan pada SO', $this->api('POST', 'organization/submit_draft/'.self::SO)->json('message'));
        $db = DB::connection('hris');
        $newSlot = $db->table('mst_struktur_organisasi_detail')->where('id_so', self::SO)->where('id_trn_posisi', $s['staff'])->first();
        $this->assertSame($s['slot'], (int) $newSlot->id_so_detail);
        $this->assertSame(0, (int) $newSlot->allow_request_ptk);   // group B is below E
        $holder = $db->table('trn_struktur_organisasi')->where('id_so_detail', $newSlot->id)->first();
        $this->assertSame('N2', $holder->nik);
        $this->assertTrue($db->table('audit_logs')->where('detail', 'Organization structure: POST submit_draft/'.self::SO)->exists());

        $tree = $this->api('GET', 'organization/struktur_organisasi?id='.self::SO)->assertOk();
        $staffSlot = collect($tree->json('data.detail'))->firstWhere('id', (string) $newSlot->id);
        $this->assertSame(['N2', null], array_column($staffSlot['people'], 'nik'));
        $this->assertSame(['G' => [1, 1], 'B' => [1, 2]], collect($tree->json('data.mpp'))->mapWithKeys(fn ($r) => [$r['kode_group_tingkat_posisi'] => [$r['actual'], $r['budget']]])->all());
        $this->assertSame([now()->format('Y-m-d')], $this->api('PATCH', 'organization/so_history/'.self::SO)->assertOk()->json('data'));
        $this->assertContains(['id_so_detail' => $s['slot'], 'nama_jabatan' => 'Head Of Test', 'kode_group_tingkat_jabatan' => 'G'],
            $this->api('GET', 'organization/so_jabatan')->assertOk()->json('data'));
        // the version counts the approved changes
        $this->assertSame('v2', $this->api('GET', 'organization/list_department?text=Test%20Department')->json('data.0.version'));

        // a person out of the slot
        $this->api('PATCH', 'organization/remove_people', ['id' => $holder->id])->assertOk();
        $this->assertNotNull($db->table('trn_struktur_organisasi')->where('id', $holder->id)->value('end_date'));
        $this->assertSame('Karyawan tidak ditemukan', $this->api('PATCH', 'organization/remove_people', ['id' => 999999])->assertStatus(400)->json('message'));
        // approvals: only a person of group G and above who is asked
        $this->assertSame([], $this->api('GET', 'organization/approval_list')->assertOk()->json('data'));
        $this->assertSame('Approval tidak valid', $this->api('POST', 'organization/approved_so/'.$cr)->json('message'));
    }

    public function test_full_api_has_no_connection_to_the_old_databases(): void
    {
        foreach (['SELECT * FROM hr_master_2026.mst_posisi', 'select x from `hr_transaksi_2026`.`trn_posisi`', 'SELECT 1 FROM prod_payroll_2026 . t',
            'select * from ess_transaction.trn_dinas', 'select * from hr_access.users'] as $sql) {
            $this->assertMatchesRegularExpression(NoLegacyDatabases::OLD_SCHEMA, $sql);
        }
        foreach (['SELECT * FROM master_records', 'select * from ess_master_api.x', 'select e.employee_no from employees e', "select '1.5' from payroll_runs"] as $sql) {
            $this->assertDoesNotMatchRegularExpression(NoLegacyDatabases::OLD_SCHEMA, $sql);
        }

        [$all, $default] = [config('database.connections'), config('database.default')];
        config(['database.connections.hris_test_api' => config('database.connections.hris')]);
        config(['database.connections.hris_test_api.database' => 'hris_test_api']);
        config(['database.connections.old' => ['driver' => 'mariadb', 'host' => '127.0.0.1', 'port' => '3307', 'database' => 'hr_master_2026']]);
        $removed = NoLegacyDatabases::lockConnections();
        $this->assertContains('old', $removed);
        $this->assertContains('hris', $removed);   // hris_test is not an *_api database
        $this->assertNotContains('hris_test_api', $removed);
        config(['database.connections' => $all, 'database.default' => $default]);
    }
}
