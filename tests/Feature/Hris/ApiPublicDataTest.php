<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * API v1 data for the public applications built by the Evan team (12-12-2026): employees by id card, posted payroll periods and the
 * payroll masters of the C&B proposal (scope masters.payroll). Only sample data.
 */
class ApiPublicDataTest extends HrisTestCase
{
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection('hris_owner');
        foreach (['api_call_logs', 'api_clients', 'payroll_results', 'payroll_runs'] as $t) {
            $db->table($t)->delete();
        }
        $now = HrisTime::now();
        $base = ['company_code' => 'ZZC1', 'department_code' => 'ZZD', 'job_title_code' => 'ZZJ', 'job_level_code' => 'ZZL1', 'employee_type_code' => 'ZZT',
            'physical_location_code' => 'ZZLOC', 'payroll_location_code' => 'ZZLOC', 'join_date' => '2020-01-01', 'is_foreign_worker' => 0, 'created_at' => $now];
        $one = $db->table('employees')->insertGetId(['employee_no' => '9900000101', 'full_name' => 'SAMPLE ACTIVE', 'employment_status' => 'Active'] + $base);
        $left = $db->table('employees')->insertGetId(['employee_no' => '9900000102', 'full_name' => 'SAMPLE LEFT', 'employment_status' => 'Inactive', 'resign_date' => '2026-01-31'] + $base);
        $sealed = app(SensitiveData::class);
        foreach ([[$one, 'KTP', '1111222233334444'], [$left, 'KTP', '5555666677778888'], [$one, 'Paspor', '1111222233334444']] as $i => [$id, $type, $no]) {
            $s = $sealed->seal('employee:id_card', $no);
            $db->table('employee_details')->insert(['employee_id' => $id, 'section' => 'id_card', 'sequence' => $i + 1, 'type_code' => $type, 'number_encrypted' => $s['encrypted'],
                'number_hash' => $s['hash'], 'number_last4' => $s['last4'], 'is_active' => true, 'data' => '{}', 'created_at' => $now]);
        }
        $run = fn (string $code, string $period, string $status) => $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => $code, 'period' => $period,
            'status' => $status, 'engine_version' => 1, 'is_historical' => 0, 'created_at' => $now]);
        $nov = $run('ZZ-2026-11', '2026-11', 'Posted');
        $run('ZZ-2026-12', '2026-12', 'Processed');
        $db->table('payroll_results')->insert(['run_id' => $nov, 'employee_id' => $one, 'revision' => 1, 'status' => 'Posted', 'company_code' => 'ZZC1',
            'totals_encrypted' => 'x', 'created_at' => $now]);
        $db->table('master_records')->insert([
            ['collection' => '/bpjs_tk', 'record_key' => 'ZZBPJS', 'name' => 'SAMPLE BPJS', 'status' => 'Active', 'version' => 1, 'created_at' => $now,
                'data' => json_encode(['jkk' => 1.74, 'maks_gaji_jp' => 11086300])],
            ['collection' => '/kriteria_gaji', 'record_key' => 'ZZK', 'name' => 'SAMPLE CRITERIA', 'status' => 'Active', 'version' => 1, 'created_at' => $now,
                'data' => json_encode(['amounts' => ['_salary' => 's1:0123abcd:sealed']])],
        ]);
        foreach (['api-ess', 'portal', 'psikotes'] as $app) {
            Artisan::call('hris:api-client', ['name' => $app]);
            preg_match('/Key \(shown once.*\): (\S+)/', Artisan::output(), $m);
            $this->keys[$app] = $m[1];
            RateLimiter::clear('hris-api-v1|'.$app);
        }
    }

    private function v1(string $app, string $method, string $uri, array $body = [])
    {
        return $this->json($method, '/hris-api/v1/'.$uri, $body, ['X-Service-Key' => $this->keys[$app]]);
    }

    public function test_an_employee_is_found_by_the_id_card_without_the_number(): void
    {
        $r = $this->v1('api-ess', 'POST', 'employees/by-id-card', ['type' => 'ktp', 'number' => '1111 2222 3333 4444'])->assertOk();
        $this->assertSame([['employee_no' => '9900000101', 'full_name' => 'SAMPLE ACTIVE', 'active' => true, 'termination_date' => null]], $r->json('data'));
        $this->assertStringNotContainsString('1111222233334444', $r->getContent());
        $this->assertSame([false], array_column($this->v1('api-ess', 'POST', 'employees/by-id-card', ['type' => 'KTP', 'number' => '5555666677778888'])->json('data'), 'active'));
        $this->assertSame([], $this->v1('api-ess', 'POST', 'employees/by-id-card', ['type' => 'KTP', 'number' => '9999'])->json('data'));
        $this->v1('api-ess', 'POST', 'employees/by-id-card', ['type' => 'KTP'])->assertStatus(400)->assertJsonPath('error.fields.number', 'required');
        // the scope is needed
        $this->v1('psikotes', 'POST', 'employees/by-id-card', ['type' => 'KTP', 'number' => '1111222233334444'])->assertStatus(403);
    }

    public function test_the_posted_payroll_periods(): void
    {
        $this->assertSame([['code' => 'ZZ-2026-11', 'type' => 'Salary', 'period' => '2026-11', 'status' => 'Posted', 'cutoff_date' => null,
            'transfer_date' => null, 'payment_date' => null]], $this->v1('api-ess', 'GET', 'payroll/periods')->assertOk()->json('data'));
        $this->assertCount(1, $this->v1('api-ess', 'GET', 'payroll/periods?employee_no=9900000101')->json('data'));
        $this->assertCount(0, $this->v1('api-ess', 'GET', 'payroll/periods?employee_no=9900000102')->json('data'));
        $this->assertCount(0, $this->v1('api-ess', 'GET', 'payroll/periods?from=2026-12')->json('data'));
        $this->v1('api-ess', 'GET', 'payroll/periods?employee_no=NOPE')->assertStatus(404);
        $this->v1('api-ess', 'GET', 'payroll/periods?from=2026-13')->assertStatus(400);
        $this->v1('psikotes', 'GET', 'payroll/periods')->assertStatus(403);
    }

    public function test_the_payroll_masters_keep_their_amounts_only_with_masters_payroll(): void
    {
        $r = $this->v1('portal', 'GET', 'masters/bpjs-employment')->assertOk();
        $this->assertSame(11086300, $r->json('data.0.attributes.maks_gaji_jp'));
        // a sealed value is never sent
        $this->assertSame([], (array) $this->v1('portal', 'GET', 'masters/salary-criteria/ZZK')->assertOk()->json('data.attributes.amounts'));
        $this->assertContains('bpjs-employment', array_column($this->v1('portal', 'GET', 'masters')->json('data'), 'name'));
        // api-ess reads every other master, not these
        $this->v1('api-ess', 'GET', 'masters/bpjs-employment')->assertStatus(403);
        $this->assertNotContains('bpjs-employment', array_column($this->v1('api-ess', 'GET', 'masters')->json('data'), 'name'));
    }

    public function test_the_payroll_cutoff_of_a_month(): void
    {
        // no Payroll Policy saved: the default cut-off day 16, so the 15th is the last join date paid in the month
        $this->assertSame(['month' => '2026-02', 'cutoff_day' => 16, 'cutoff_date' => '2026-02-15'], $this->v1('portal', 'GET', 'payroll/cutoff?month=2026-02')->assertOk()->json('data'));
        $this->v1('portal', 'GET', 'payroll/cutoff?month=2026-2')->assertStatus(400);
        $this->v1('psikotes', 'GET', 'payroll/cutoff?month=2026-02')->assertStatus(403);
    }

    public function test_the_criteria_amounts_of_a_job_that_is_not_an_employee_yet(): void
    {
        $now = HrisTime::now();
        $h = fn (string $code, array $d) => ['collection' => '/kriteria_gaji', 'record_key' => $code, 'name' => null, 'status' => 'Active', 'version' => 1, 'created_at' => $now,
            'data' => json_encode(['kode' => $code, 'start_date' => '2026-01-01', 'end_date' => '', 'jadwal' => 'No'] + $d)];
        // the sample criteria of setUp holds a fake sealed amount, which the payroll cannot open
        DB::connection('hris_owner')->table('master_records')->where('collection', '/kriteria_gaji')->where('record_key', 'ZZK')->delete();
        DB::connection('hris_owner')->table('master_records')->insert([
            $h('ZZA', ['kriteria' => 'Job Level + Location', 'prorate' => 'No', 'amounts' => [['v' => ['ZZL1', 'ZZLOC'], 'upah' => 750000], ['v' => ['(NULL)', 'ZZLOC'], 'upah' => 100]]]),
            $h('ZZB', ['kriteria' => 'Job Level', 'prorate' => 'Yes', 'amounts' => [['v' => ['ZZL9'], 'upah' => 5]]]),
            $h('ZZS', ['kriteria' => 'Job Level', 'dari_sk' => 'Yes', 'amounts' => [['v' => ['ZZL1'], 'upah' => 9]]]),
        ]);
        $body = ['date' => '2026-03-01', 'salary_items' => ['ZZA', 'ZZB', 'ZZS', 'ZZN'],
            'job' => ['company_code' => 'ZZC1', 'location_code' => 'ZZLOC', 'payroll_location_code' => 'ZZLOC', 'job_level_code' => 'ZZL1', 'employee_type_code' => 'ZZT']];
        $r = $this->v1('portal', 'POST', 'payroll/criteria-amounts', $body)->assertOk();
        // the row with the most own values wins; a level without a row gives nothing; paid from the salary decision is not for a new hire
        $this->assertSame([['code' => 'ZZA', 'amount' => '750000', 'prorate' => false, 'matched' => [['criterion' => 'level', 'value' => 'ZZL1'], ['criterion' => 'location', 'value' => 'ZZLOC']]]], $r->json('data.items'));
        $this->assertSame(['ZZN'], $r->json('data.no_criteria'));
        $this->assertSame(['ZZS'], $r->json('data.not_for_new_hire'));
        $this->v1('portal', 'POST', 'payroll/criteria-amounts', ['date' => 'x'] + $body)->assertStatus(400)->assertJsonPath('error.fields.date', 'invalid');
        $this->v1('api-ess', 'POST', 'payroll/criteria-amounts', $body)->assertStatus(403);
    }

    public function test_the_cnb_proposal_settings_are_payroll_masters(): void
    {
        DB::connection('hris_owner')->table('master_records')->insert(['collection' => '/cnb_setting/kpp_map', 'record_key' => 'ZZC1|ZZLOC|ZZL1', 'status' => 'Active',
            'version' => 1, 'created_at' => HrisTime::now(), 'data' => json_encode(['kode_perusahaan' => 'ZZC1', 'kode_lokasi' => 'ZZLOC', 'kode_tingkat_jabatan' => 'ZZL1', 'kode_kpp' => 'ZZKPP'])]);
        $this->assertSame('ZZKPP', $this->v1('portal', 'GET', 'masters/cnb-tax-office-map')->assertOk()->json('data.0.attributes.kode_kpp'));
        $this->v1('api-ess', 'GET', 'masters/cnb-tax-office-map')->assertStatus(403);
    }
}
