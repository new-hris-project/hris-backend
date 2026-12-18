<?php

namespace Tests\Feature\Hris;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** API v1 for the other applications (docs/KONTRAK-API-FULL-API.md). Only sample data. */
class ApiVersionOneTest extends HrisTestCase
{
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection('hris_owner');
        foreach (['api_call_logs', 'api_clients', 'employee_details', 'trn_struktur_organisasi'] as $t) {
            $db->table($t)->delete();
        }
        $db->table('mst_struktur_organisasi_detail')->update(['id_so_detail' => null]);
        $db->table('mst_struktur_organisasi_detail')->delete();
        $db->table('mst_struktur_organisasi')->delete();
        $db->table('employees')->where('employee_no', 'like', '99000000%')->update(['manager_employee_id' => null]);
        $db->table('employees')->where('employee_no', 'like', '99000000%')->delete();
        $db->table('master_records')->where('record_key', 'like', 'ZZ%')->delete();
        $now = now()->format('Y-m-d H:i:s');
        $db->table('master_records')->insert([
            ['collection' => '/perusahaan', 'record_key' => 'ZZC1', 'name' => 'SAMPLE COMPANY', 'status' => 'Active', 'data' => json_encode(['kode' => 'ZZC1', 'kode_grup_bisnis' => 'ZZG']), 'created_at' => $now, 'updated_at' => $now],
            ['collection' => '/tingkat_jabatan', 'record_key' => 'ZZL1', 'name' => 'SAMPLE LEVEL', 'status' => 'Active', 'data' => json_encode(['kode_jl_group' => 'E']), 'created_at' => $now, 'updated_at' => $now],
            ['collection' => '/negara', 'record_key' => 'ZZN', 'name' => 'SAMPLE COUNTRY', 'status' => 'Inactive', 'data' => '{}', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $base = ['employment_status' => 'Active', 'company_code' => 'ZZC1', 'department_code' => 'ZZD', 'job_title_code' => 'ZZJ', 'job_level_code' => 'ZZL1',
            'employee_type_code' => 'ZZT', 'physical_location_code' => 'ZZLOC', 'payroll_location_code' => 'ZZLOC', 'join_date' => '2020-01-01',
            'gender' => 'Male', 'birth_date' => '1990-01-31', 'phone_1' => '081200000001', 'created_at' => $now, 'updated_at' => $now];
        $top = $db->table('employees')->insertGetId(['employee_no' => '9900000003', 'full_name' => 'SAMPLE TOP'] + $base);
        $mid = $db->table('employees')->insertGetId(['employee_no' => '9900000002', 'full_name' => 'SAMPLE MIDDLE', 'manager_employee_id' => $top] + $base);
        $me = $db->table('employees')->insertGetId(['employee_no' => '9900000001', 'full_name' => 'SAMPLE ONE', 'manager_employee_id' => $mid,
            'tax_number_encrypted' => 'v1:sample', 'tax_number_last4' => '1234', 'tax_address' => 'SAMPLE STREET'] + $base);
        $db->table('employees')->insert(['employee_no' => '9900000009', 'full_name' => 'SAMPLE LEFT', 'employment_status' => 'Inactive',
            'resign_date' => now()->subDay()->toDateString()] + $base);
        $db->table('employee_details')->insert(['employee_id' => $me, 'section' => 'id_card', 'sequence' => 1, 'type_code' => 'KTP',
            'number_encrypted' => 'v1:sample', 'number_last4' => '5678', 'is_active' => true, 'data' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        foreach (['api-users-new', 'api-ess', 'psikotes'] as $app) {
            Artisan::call('hris:api-client', ['name' => $app]);
            preg_match('/Key \(shown once.*\): (\S+)/', Artisan::output(), $m);
            $this->keys[$app] = $m[1];
            RateLimiter::clear('hris-api-v1|'.$app);
        }
    }

    protected function tearDown(): void
    {
        // the base test deletes every employee, so the managers of the sample rows are taken away first
        DB::connection('hris_owner')->table('employees')->whereNotNull('manager_employee_id')->update(['manager_employee_id' => null]);
        DB::connection('hris_owner')->table('trn_struktur_organisasi')->whereIn('id_so_detail', [9911, 9912, 9913, 9914])->delete();
        DB::connection('hris_owner')->table('mst_struktur_organisasi_detail')->whereIn('id', [9911, 9912, 9913, 9914])->update(['id_so_detail' => null]);
        DB::connection('hris_owner')->table('mst_struktur_organisasi_detail')->whereIn('id', [9911, 9912, 9913, 9914])->delete();
        DB::connection('hris_owner')->table('mst_struktur_organisasi')->where('id', 9901)->delete();
        parent::tearDown();
    }

    private function v1(string $app, string $method, string $uri, array $body = [])
    {
        return $this->json($method, '/hris-api/v1/'.$uri, $body, ['X-Service-Key' => $this->keys[$app] ?? 'none']);
    }

    public function test_a_key_is_needed_and_kept_only_as_a_hash(): void
    {
        $this->v1('nobody', 'GET', 'employees/9900000001')->assertStatus(401)->assertJsonPath('error.code', 'service_key_invalid');
        $this->assertSame(0, DB::connection('hris')->table('api_clients')->where('key_hash', $this->keys['api-ess'])->count());
        $this->v1('api-ess', 'GET', 'employees/9900000001')->assertOk();
        Artisan::call('hris:api-client', ['name' => 'api-ess', '--disable' => true]);
        $this->v1('api-ess', 'GET', 'employees/9900000001')->assertStatus(401);
    }

    public function test_one_employee_with_superiors_and_masked_numbers(): void
    {
        $d = $this->v1('api-ess', 'GET', 'employees/9900000001')->assertOk()->json('data');
        $this->assertSame(['SAMPLE ONE', 'M', '9900000002', '9900000003', 'SAMPLE COMPANY', 'E', 'ZZG', 'active', '1990-01-31', '***********1234', 'SAMPLE STREET'],
            [$d['full_name'], $d['gender'], $d['superior_1'], $d['superior_2'], $d['company_name'], $d['job_level_group_code'], $d['business_group_code'],
                $d['status'], $d['birth_date'], $d['npwp'], $d['npwp_address']]);
        $this->assertStringEndsWith('+07:00', $d['updated_at']);
        $this->assertArrayNotHasKey('base_salary', $d);
        $this->v1('api-ess', 'GET', 'employees/9900000077')->assertStatus(404)->assertJsonPath('error.code', 'employee_not_found');
    }

    public function test_rights_per_key_and_personal_fields(): void
    {
        // psikotes reads an employee but not the personal fields
        $d = $this->v1('psikotes', 'GET', 'employees/9900000001')->assertOk()->json('data');
        $this->assertSame([null, null, null], [$d['birth_date'], $d['phone_1'], $d['npwp_address']]);
        // api-users-new reads the personal fields too (My Info phone in ESS, user decision U-10 18-12-2026); it may search (54c443a) but not read the details
        $d = $this->v1('api-users-new', 'GET', 'employees/9900000001')->assertOk()->json('data');
        $this->assertNotNull($d['birth_date']);
        $this->v1('api-users-new', 'GET', 'employees/9900000001/family')->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
        // psikotes reads only companies and locations
        $this->v1('psikotes', 'GET', 'masters/companies')->assertOk();
        $this->v1('psikotes', 'GET', 'masters/countries')->assertStatus(403);
        $this->assertSame(['companies', 'locations'], array_column($this->v1('psikotes', 'GET', 'masters')->assertOk()->json('data'), 'name'));
    }

    public function test_batch_search_and_paging(): void
    {
        $this->v1('api-ess', 'POST', 'employees/batch', ['employee_no' => ['9900000001', '9900000002', '9900000077']])->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.not_found', ['9900000077']);
        $this->v1('api-ess', 'POST', 'employees/batch', ['employee_no' => []])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $r = $this->v1('api-ess', 'GET', 'employees?q=sample%20m&per_page=1')->assertOk();
        $this->assertSame([['9900000002'], 1], [array_column($r->json('data'), 'employee_no'), $r->json('meta.total')]);
        $this->assertSame(3, $this->v1('api-ess', 'GET', 'employees?company_code=zzc1')->json('meta.total'));
        $this->assertSame(4, $this->v1('api-ess', 'GET', 'employees?company_code=ZZC1&status=all')->json('meta.total'));
        $this->v1('api-ess', 'GET', 'employees?per_page=501')->assertStatus(400)->assertJsonPath('error.code', 'bad_request');
        $this->v1('api-ess', 'GET', 'employees?updated_since=not-a-date')->assertStatus(400);
    }

    public function test_search_by_superior_and_details_of_many(): void
    {
        $nos = fn (string $q) => array_column($this->v1('api-ess', 'GET', 'employees?status=all&'.$q)->assertOk()->json('data'), 'employee_no');
        $this->assertSame(['9900000002'], $nos('superior_1=9900000003'));
        $this->assertSame(['9900000001'], $nos('superior_2=9900000003'));
        $this->assertSame(['9900000001', '9900000002'], $nos('superior_1=9900000002,9900000003'));
        $this->assertSame([], $nos('superior_1=9900000077'));
        $this->v1('api-ess', 'GET', 'employees?superior_1='.implode(',', range(1, 501)))->assertStatus(400);
        // a loop (TOP reports to MIDDLE, MIDDLE to TOP): the rows give TOP no superior_2 (it would be TOP), the filter neither
        $db = DB::connection('hris_owner');
        $db->table('employees')->where('employee_no', '9900000003')->update(['manager_employee_id' => $db->table('employees')->where('employee_no', '9900000002')->value('id')]);
        $this->assertSame(['9900000001'], $nos('superior_2=9900000003'));
        $this->assertNull($this->v1('api-ess', 'GET', 'employees/9900000003')->json('data.superior_2'));
        $this->assertSame(['9900000001', '9900000002', '9900000003'], $nos('superior_1=9900000002,9900000003'));
        DB::connection('hris_owner')->table('employee_details')->insert(['employee_id' => DB::connection('hris_owner')->table('employees')->where('employee_no', '9900000001')->value('id'),
            'section' => 'family', 'sequence' => 1, 'name' => 'SAMPLE SPOUSE', 'is_active' => false, 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $body = ['type' => 'family', 'employee_no' => ['9900000001']];
        $this->v1('api-ess', 'POST', 'employees/details', $body)->assertOk()->assertJsonCount(0, 'data');
        $this->v1('api-ess', 'POST', 'employees/details', $body + ['all' => 1])->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'SAMPLE SPOUSE')->assertJsonPath('data.0.active', false);
    }

    public function test_status_subordinates_and_details(): void
    {
        $this->v1('api-users-new', 'GET', 'employees/9900000001/status')->assertOk()->assertJsonPath('data.can_login', true);
        $this->v1('api-users-new', 'GET', 'employees/9900000009/status')->assertOk()->assertJsonPath('data.can_login', false)->assertJsonPath('data.active', false);
        $this->v1('api-users-new', 'GET', 'employees/9900000001/superiors')->assertOk()->assertJsonPath('data.superior_2', '9900000003');
        $this->assertSame(['9900000002'], array_column($this->v1('api-ess', 'GET', 'employees/9900000003/subordinates')->json('data'), 'employee_no'));
        $this->assertSame([1, 2], array_column($this->v1('api-ess', 'GET', 'employees/9900000003/subordinates?level=2')->json('data'), 'level'));
        $this->v1('api-ess', 'GET', 'employees/9900000001/id-cards')->assertOk()->assertJsonPath('data.0.number', '************5678');
        $this->v1('api-ess', 'GET', 'employees/9900000001/family')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_masters_with_cache_tag(): void
    {
        $r = $this->v1('api-ess', 'GET', 'masters/countries')->assertOk();
        $this->assertContains('ZZN', array_column($r->json('data'), 'code'));
        $this->assertStringContainsString('max-age=300', (string) $r->headers->get('Cache-Control'));
        $this->json('GET', '/hris-api/v1/masters/countries', [], ['X-Service-Key' => $this->keys['api-ess'], 'If-None-Match' => $r->headers->get('ETag')])->assertStatus(304);
        $this->assertNotContains('ZZN', array_column($this->v1('api-ess', 'GET', 'masters/countries?active=1')->json('data'), 'code'));
        $this->v1('api-ess', 'GET', 'masters/companies/zzc1')->assertOk()->assertJsonPath('data.attributes.kode_grup_bisnis', 'ZZG');
        $this->v1('api-ess', 'GET', 'masters/unknown-list')->assertStatus(404)->assertJsonPath('error.code', 'master_not_found');
    }

    public function test_several_masters_and_several_employees_in_one_call(): void
    {
        $r = $this->v1('api-ess', 'GET', 'masters-bundle?names=companies,countries')->assertOk()->json('data');
        $this->assertSame(['companies', 'countries'], array_keys($r));
        // the same rows as masters/{name}, inactive ones too
        $alone = $this->v1('api-ess', 'GET', 'masters/countries?per_page=500')->json('data');
        $this->assertSame($alone, array_slice($r['countries'], 0, count($alone)));
        $this->assertContains('ZZN', array_column($r['countries'], 'code'));
        $few = $this->v1('api-ess', 'GET', 'masters-bundle?names=companies,countries&codes=ZZC1')->assertOk()->json('data');
        $this->assertSame([['ZZC1'], []], [array_column($few['companies'], 'code'), $few['countries']]);
        // the rights are asked per master: psikotes may not read countries, api-ess may not read payroll masters
        $this->v1('psikotes', 'GET', 'masters-bundle?names=companies,locations')->assertOk();
        $this->v1('psikotes', 'GET', 'masters-bundle?names=companies,countries')->assertStatus(403);
        $this->v1('api-ess', 'GET', 'masters-bundle?names=companies,salary-templates')->assertStatus(403);
        $this->v1('api-ess', 'GET', 'masters-bundle?names=companies,nothing')->assertStatus(404);
        $this->v1('api-ess', 'GET', 'masters-bundle')->assertStatus(422);
        // a deleted record is not sent any more
        DB::connection('hris_owner')->table('master_records')->where('record_key', 'ZZN')->update(['status' => 'Deleted', 'record_key' => 'ZZN~deleted1']);
        $this->assertNotContains('ZZN~deleted1', array_column($this->v1('api-ess', 'GET', 'masters-bundle?names=countries')->json('data.countries'), 'code'));
        $this->assertNotContains('ZZN~deleted1', array_column($this->v1('api-ess', 'GET', 'masters/countries?per_page=500')->json('data'), 'code'));
        $many = $this->v1('api-ess', 'GET', 'employees?employee_no=9900000001,9900000009,9900000077&status=all')->assertOk()->json('data');
        $this->assertSame(['9900000001', '9900000009'], array_column($many, 'employee_no'));
    }

    public function test_districts_and_letterheads_for_the_recruitment_portal(): void
    {
        // Evan team (12-12-2026): /kecamatan and /kop_surat (Recruitment > Configuration > Letterhead & District) for the portal
        $db = DB::connection('hris_owner');
        $now = now()->format('Y-m-d H:i:s');
        $db->table('master_records')->insert([
            ['collection' => '/kecamatan', 'record_key' => 'ZZK1', 'name' => 'SAMPLE DISTRICT', 'parent_key' => 'ZZCITY', 'status' => 'Active',
                'data' => json_encode(['kode' => 'ZZK1', 'nama' => 'SAMPLE DISTRICT', 'kode_kota' => 'ZZCITY']), 'created_at' => $now, 'updated_at' => $now],
            ['collection' => '/kop_surat', 'record_key' => 'ZZC1', 'name' => null, 'parent_key' => null, 'status' => 'Active',
                'data' => json_encode(['kode_perusahaan' => 'ZZC1', 'kota_alamat_1' => 'SAMPLE CITY', 'alamat_1' => 'SAMPLE STREET', 'show_alamat_di_kop' => 'Yes', 'logo' => '']),
                'created_at' => $now, 'updated_at' => $now],
        ]);
        $this->v1('api-ess', 'GET', 'masters/districts/zzk1')->assertOk()->assertJsonPath('data.parent_code', 'ZZCITY')->assertJsonPath('data.attributes.kode_kota', 'ZZCITY');
        $this->v1('api-ess', 'GET', 'masters/letterheads/zzc1')->assertOk()->assertJsonPath('data.attributes.alamat_1', 'SAMPLE STREET')
            ->assertJsonPath('data.attributes.show_alamat_di_kop', 'Yes');
        $schema = json_decode(file_get_contents(resource_path('hris/schema.json')), true)['collections'];
        $this->assertSame(['/recruitment_letter_settings'], $schema['/kecamatan']['menus']['edit']);
        $this->assertSame(['/recruitment_letter_settings'], $schema['/kop_surat']['menus']['edit']);
    }

    private function structure(): void
    {
        $db = DB::connection('hris_owner');
        $now = now()->format('Y-m-d H:i:s');
        $pos = $db->table('master_records')->insertGetId(['collection' => '/trn_posisi', 'record_key' => 'ZZD|ZZLOC|ZZJ', 'name' => null, 'status' => 'Active',
            'data' => json_encode(['kode_department' => 'ZZD', 'kode_lokasi' => 'ZZLOC', 'kode_posisi' => 'ZZJ']), 'created_at' => $now, 'updated_at' => $now]);
        $db->table('mst_struktur_organisasi')->insert(['id' => 9901, 'nama' => 'SAMPLE SO']);
        foreach ([[9911, null], [9912, 9911], [9913, 9912]] as [$id, $parent]) {
            $db->table('mst_struktur_organisasi_detail')->insert(['id' => $id, 'id_so' => 9901, 'id_so_detail' => $parent, 'id_trn_posisi' => $pos,
                'kode_group_tingkat_jabatan' => 'E', 'allow_request_ptk' => $id === 9912 ? 1 : 0, 'start_date' => '2020-01-01']);
        }
        $db->table('trn_struktur_organisasi')->insert([['id_so_detail' => 9911, 'nik' => '9900000003', 'start_date' => '2020-01-01', 'end_date' => null],
            ['id_so_detail' => 9913, 'nik' => '9900000001', 'start_date' => '2020-01-01', 'end_date' => null],
            // a past holder of the vacant slot, and a slot that ended (only with ?history=1)
            ['id_so_detail' => 9912, 'nik' => '9900000002', 'start_date' => '2020-01-01', 'end_date' => '2021-06-30']]);
        $db->table('mst_struktur_organisasi_detail')->where('id', 9912)->update(['budget' => 2]);
        $db->table('mst_struktur_organisasi_detail')->insert(['id' => 9914, 'id_so' => 9901, 'id_so_detail' => 9911, 'id_trn_posisi' => $pos,
            'kode_group_tingkat_jabatan' => 'E', 'allow_request_ptk' => 0, 'start_date' => '2020-01-01', 'end_date' => '2021-01-01']);
    }

    public function test_organization_structure_slots_and_report_to(): void
    {
        $this->structure();
        $tree = $this->v1('api-ess', 'GET', 'org/structure')->assertOk()->json('data');
        $this->assertSame([9911, 9912, 9913], [$tree[0]['so_detail_id'], $tree[0]['children'][0]['so_detail_id'], $tree[0]['children'][0]['children'][0]['so_detail_id']]);
        $this->assertSame('ZZC1', $tree[0]['company_code']);
        $vacant = $this->v1('api-ess', 'GET', 'org/slots?vacant=1&department_code=zzd')->assertOk()->json('data');
        $this->assertSame([[9912, 'ZZJ', true]], array_map(fn ($s) => [$s['so_detail_id'], $s['job_title_code'], $s['allow_request_ptk']], $vacant));
        $this->assertSame([9912, 9913], array_column($this->v1('api-ess', 'GET', 'org/slots?under=9911')->json('data'), 'so_detail_id'));
        // budget, and ?history=1: ended slots and past holders (with end_date); vacant still counts today's holders only
        $slots = collect($this->v1('api-ess', 'GET', 'org/slots')->json('data'))->keyBy('so_detail_id');
        $this->assertSame(2, $slots[9912]['budget']);
        $this->assertSame([], $slots[9912]['holders']);
        $this->assertFalse($slots->has(9914));
        $past = collect($this->v1('api-ess', 'GET', 'org/slots?history=1')->json('data'))->keyBy('so_detail_id');
        $this->assertTrue($past->has(9914));
        $this->assertTrue($past[9912]['vacant']);
        $this->assertNull($past[9912]['holder_employee_no']);
        $this->assertSame([['employee_no' => '9900000002', 'start_date' => '2020-01-01', 'end_date' => '2021-06-30']], $past[9912]['holders']);
        $this->assertSame('9900000001', $past[9913]['holder_employee_no']);
        $this->v1('api-ess', 'GET', 'org/slots?history=2')->assertStatus(400);
        // the slot above is vacant, so the employee reports to the holder of the slot above that
        $this->v1('api-ess', 'GET', 'org/report-to?employee_no=9900000001')->assertOk()->assertJsonPath('data.0.report_to_employee_no', ['9900000003']);
        $this->v1('api-ess', 'GET', 'org/report-to?employee_no=9900000002')->assertStatus(404);
        $this->v1('api-users-new', 'GET', 'org/slots')->assertStatus(403);
    }

    public function test_personal_data_change_from_ess_waits_for_hr(): void
    {
        $this->v1('api-ess', 'POST', 'personal-data-changes', ['employee_no' => '9900000001', 'requested_by' => '9900000002',
            'changes' => [['section' => 'personal', 'action' => 'edit', 'field' => 'phone_2', 'new_value' => '081200000009']]])->assertStatus(403);
        $this->v1('api-users-new', 'POST', 'personal-data-changes', [])->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
        $this->v1('api-ess', 'GET', 'personal-data-changes?employee_no=9900000001')->assertOk()->assertJsonCount(0, 'data');
    }

    /** The user, 15-12-2026: an employee may ask for a PTKP change in ESS; HR approves it and it counts from 1 January of the next year. */
    public function test_a_ptkp_change_from_ess_waits_for_hr_and_counts_from_next_january(): void
    {
        $db = DB::connection('hris');
        $me = (int) $db->table('employees')->where('employee_no', '9900000001')->value('id');
        $db->table('employee_assignments')->insert(['employee_id' => $me, 'type' => 'PTKP', 'code' => 'TK/0', 'effective_from' => '2020-01-01', 'is_active' => true, 'created_at' => now()]);
        $send = fn (array $c) => $this->v1('api-ess', 'POST', 'personal-data-changes', ['employee_no' => '9900000001', 'requested_by' => '9900000001', 'changes' => [$c]]);
        $send(['section' => 'ptkp', 'action' => 'delete', 'row_id' => 1])->assertStatus(422);
        $send(['section' => 'ptkp', 'action' => 'add', 'row' => ['code' => 'XX']])->assertStatus(422);
        $send(['section' => 'ptkp', 'action' => 'add', 'row' => ['code' => 'K/0']])->assertStatus(201);
        // one PTKP change per request
        $send(['section' => 'personal', 'action' => 'edit', 'field' => 'ptkp', 'new_value' => 'K/1'])->assertStatus(409);
        $row = $db->table('personal_data_changes')->where('employee_id', $me)->first();
        $items = json_decode((string) app(\App\Services\Hris\SensitiveData::class)->open('personal_data_change:'.$me, $row->changes_encrypted), true);
        $this->assertSame([['PTKP', 'add', 'K/0', ((int) substr(\App\Services\Hris\HrisTime::today(), 0, 4) + 1).'-01-01']],
            array_map(fn ($c) => [$c['kind'], $c['op'], $c['data']['code'], $c['data']['effective_from']], $items));
        // nothing is written before HR posts it
        $this->assertSame(1, $db->table('employee_assignments')->where('employee_id', $me)->where('type', 'PTKP')->count());
    }

    /** Team Evan, 16-12-2026: the proof goes with the request; HR opens it from Personal Data Change, and a refused request keeps no file. */
    public function test_a_ptkp_change_from_ess_keeps_its_files_and_a_family_member(): void
    {
        $db = DB::connection('hris');
        $me = (int) $db->table('employees')->where('employee_no', '9900000001')->value('id');
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $send = fn (array $changes, array $files) => $this->v1('api-ess', 'POST', 'personal-data-changes',
            ['employee_no' => '9900000001', 'requested_by' => '9900000001', 'changes' => $changes, 'attachments' => $files]);
        $ptkp = ['section' => 'ptkp', 'action' => 'add', 'row' => ['code' => 'K/1']];
        $disk = \App\Services\Hris\AttachmentStore::disk();
        $before = count($disk->files());

        $send([$ptkp], [['name' => 'kk.jpg', 'content' => $png], ['name' => 'virus.pdf', 'content' => base64_encode('not a pdf')]])->assertStatus(422)->assertJsonPath('error.code', 'FILE');
        $send([$ptkp], array_fill(0, 4, ['name' => 'kk.png', 'content' => $png]))->assertStatus(422);
        $this->assertSame([0, 0, $before], [$db->table('attachments')->where('employee_id', $me)->count(), $db->table('personal_data_changes')->where('employee_id', $me)->count(), count($disk->files())]);

        $db->table('master_records')->insert(['collection' => '/family_relation', 'record_key' => 'QSP', 'name' => 'QA Spouse', 'status' => 'Active', 'data' => '{}', 'created_at' => now()]);
        $send([$ptkp, ['section' => 'family', 'action' => 'add', 'row' => ['rel' => 'QA Spouse', 'nama' => 'Person Two', 'jk' => 'Female', 'tgl' => '1995-02-03']]],
            [['name' => 'KK | 2026 · #9.png', 'content' => $png], ['name' => str_repeat('a', 90).'.png', 'content' => $png]])->assertStatus(201);
        $files = $db->table('attachments')->where('employee_id', $me)->orderBy('id')->get();
        $row = $db->table('personal_data_changes')->where('employee_id', $me)->first();
        $this->assertSame(['Open', 'KK 2026 9.png · 1 KB · #'.$files[0]->id.' | '.str_repeat('a', 41).'.png · 1 KB · #'.$files[1]->id], [$row->status, $row->document]);
        $this->v1('api-ess', 'GET', 'personal-data-changes?employee_no=9900000001')->assertOk()->assertJsonPath('data.0.documents', ['KK 2026 9.png', str_repeat('a', 41).'.png'])
            ->assertJsonPath('data.0.changes.0.kind', 'PTKP')->assertJsonPath('data.0.changes.1.section', 'family')->assertJsonMissingPath('data.0.document');

        // a later change joins the open request: its file is added, the first ones stay
        $send([['section' => 'family', 'action' => 'add', 'row' => ['rel' => 'QA Spouse', 'nama' => 'Person Three', 'tgl' => '2020-02-03']]], [['name' => 'b.png', 'content' => $png]])->assertStatus(201);
        $this->assertCount(3, explode(' | ', $db->table('personal_data_changes')->where('id', $row->id)->value('document')));
        $this->assertNull(\App\Services\Hris\PdcChange::documents(null, ''));
        $this->assertSame('file · #12 | file · #13', \App\Services\Hris\PdcChange::documents(str_repeat('x', 200).' · #12', str_repeat('y', 200).' · #13'));

        // who decides the request opens its proof without Personal Data Center; another file of the employee stays closed
        $other = $db->table('attachments')->insertGetId(array_diff_key(['storage_key' => 'qa-other', 'category' => 'KTP'] + (array) $files[0], ['id' => 1]));
        $this->account('pdcuser', $this->group('PDC', 'Ordinary', ['/personal_data_change' => ['Approve']]));
        $this->signIn('pdcuser')->assertOk();
        $this->assertSame($png, $this->api('GET', 'attachments/'.$files[0]->id)->assertOk()->json('data.content'));
        $this->api('GET', 'attachments/'.$other)->assertStatus(403);
        $this->account('nomenu', $this->group('NOM', 'Ordinary', ['/leave_schedule' => []]));
        $this->signIn('nomenu')->assertOk();
        $this->api('GET', 'attachments/'.$files[0]->id)->assertStatus(403);
        $db->table('attachments')->where('id', $other)->delete();
        foreach ($db->table('attachments')->where('employee_id', $me)->pluck('storage_key') as $k) {
            \App\Services\Hris\AttachmentStore::forget($k);
        }
    }

    public function test_limit_per_minute_and_the_call_log(): void
    {
        Artisan::call('hris:api-client', ['name' => 'psikotes', '--rate' => 2]);
        $this->v1('psikotes', 'GET', 'employees/9900000001')->assertOk();
        $this->v1('psikotes', 'GET', 'employees/9900000001')->assertOk();
        $this->v1('psikotes', 'GET', 'employees/9900000001')->assertStatus(429)->assertHeader('Retry-After');
        $log = DB::connection('hris')->table('api_call_logs')->where('client_name', 'psikotes')->orderBy('id')->pluck('status')->all();
        $this->assertSame([200, 200, 429], $log);
        $this->assertSame(0, DB::connection('hris')->table('api_call_logs')->where('route', 'like', '%9900000001%')->count());
    }
}
