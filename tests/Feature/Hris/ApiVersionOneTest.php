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
        foreach (['api_call_logs', 'api_clients', 'employee_details'] as $t) {
            $db->table($t)->delete();
        }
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
        // api-users-new reads an employee but not the personal fields, and may not search
        $d = $this->v1('api-users-new', 'GET', 'employees/9900000001')->assertOk()->json('data');
        $this->assertSame([null, null, null], [$d['birth_date'], $d['phone_1'], $d['npwp_address']]);
        $this->v1('api-users-new', 'GET', 'employees')->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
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
