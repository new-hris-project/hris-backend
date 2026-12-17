<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/**
 * UAT 16-12-2026, PPh-21 Employee Define: a saved PPh End Date waits as a Personal Data Change and the form shows it from
 * records-pending; after Approve and Post the record has the new end date. KTP as NPWP = No needs an own NPWP (15 or 16
 * digits). The NPWP address is read with the employee. All data is fictional.
 */
class PphDefine1216Test extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => '/pph_template', 'record_key' => 'T1'],
            ['name' => 'Name T1', 'status' => 'Active', 'data' => json_encode((object) []), 'created_at' => HrisTime::now()]);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function employee(string $no, string $status, array $more = []): int
    {
        return DB::connection('hris')->table('employees')->insertGetId($more + ['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => $status, 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01',
            'payroll_location_code' => 'KP01', 'grade_code' => 'C', 'join_date' => '2025-01-01', 'gender' => 'Male', 'birth_date' => '1990-01-01',
            'marital_status_code' => 'M1', 'religion_code' => 'R1', 'created_at' => HrisTime::now()]);
    }

    private function postPdc(int $r): void
    {
        $v = (int) DB::connection('hris')->table('personal_data_changes')->where('id', $r)->value('version');
        $this->api('POST', "data-changes/$r/approve", ['version' => $v])->assertOk();
        $this->api('POST', "data-changes/$r/post", ['version' => $v + 1])->assertOk()->assertJsonPath('data.status', 'Posted');
    }

    public function test_a_saved_pph_end_date_is_shown_as_waiting_and_counts_after_posting(): void
    {
        $emp = $this->employee('X1', 'Inactive');
        $tpl = DB::connection('hris')->table('employee_assignments')->insertGetId(['employee_id' => $emp, 'type' => 'PPH_TEMPLATE', 'code' => 'T1',
            'effective_from' => '2025-01-01', 'effective_to' => '2026-11-30', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $this->api('GET', "employees/$emp/records-pending")->assertOk()->assertJsonPath('data.number', null)->assertJsonPath('data.rows', []);
        $r = $this->api('PUT', "employees/$emp/records/PPH_TEMPLATE/$tpl", ['version' => 1, 'is_active' => true, 'data' => ['effective_to' => '2026-12-31']])
            ->assertStatus(201)->assertJsonPath('data.pending', true)->json('data.id');
        // waiting: the record is unchanged, the form shows the waiting end date
        $this->assertSame('2026-11-30', DB::connection('hris')->table('employee_assignments')->where('id', $tpl)->value('effective_to'));
        $p = $this->api('GET', "employees/$emp/records-pending")->assertOk()->json('data');
        $this->assertSame(['PPH_TEMPLATE', 'edit', $tpl, '2026-12-31'], [$p['rows'][0]['kind'], $p['rows'][0]['op'], $p['rows'][0]['row_id'], $p['rows'][0]['data']['effective_to']]);
        $this->assertSame('Open', $p['status']);
        $this->postPdc($r);
        $this->assertSame('2026-12-31', $this->api('GET', 'employees/assignments?kinds=PPH_TEMPLATE&latest=1')->assertOk()->json('data.PPH_TEMPLATE.X1.effective_to'));
        $this->api('GET', "employees/$emp/records-pending")->assertOk()->assertJsonPath('data.number', null);
    }

    public function test_ktp_as_npwp_no_needs_an_own_npwp(): void
    {
        $emp = $this->employee('X2', 'Active', ['ktp_as_npwp' => true, 'tax_address' => 'Jl. Contoh 1']);
        $v = fn () => (int) DB::connection('hris')->table('employees')->where('id', $emp)->value('version');
        $this->assertSame('Jl. Contoh 1', $this->api('GET', "employees/$emp")->assertOk()->json('data.employee.tax_address'));
        $this->api('PUT', "employees/$emp", ['version' => $v(), 'data' => ['ktp_as_npwp' => 'No']])->assertStatus(422)
            ->assertJsonPath('errors.tax_number.0', 'Fill the NPWP: KTP as NPWP is No.');
        $this->api('PUT', "employees/$emp", ['version' => $v(), 'data' => ['ktp_as_npwp' => 'No', 'tax_number' => '12345']])->assertStatus(422)
            ->assertJsonPath('errors.tax_number.0', 'Use 15 or 16 digits.');
        $r = $this->api('PUT', "employees/$emp", ['version' => $v(), 'data' => ['ktp_as_npwp' => 'No', 'tax_number' => '01.234.567.8-901.000']])->assertStatus(201)->json('data.id');
        $p = $this->api('GET', "employees/$emp/records-pending")->assertOk()->json('data.fields');
        $this->assertSame('No', $p['ktp_as_npwp']);
        $this->assertArrayHasKey('tax_number', $p);
        $this->postPdc($r);
        $e = $this->api('GET', "employees/$emp")->assertOk()->json('data.employee');
        $this->assertSame('No', $e['ktp_as_npwp']);
        $this->assertNotSame('', (string) $e['tax_number']);
        // an NPWP cannot be cleared while KTP as NPWP is No; an employee without one keeps saving other fields
        $this->api('PUT', "employees/$emp", ['version' => $v(), 'data' => ['tax_number' => '']])->assertStatus(422)->assertJsonPath('errors.tax_number.0', 'Fill the NPWP: KTP as NPWP is No.');
        $old = $this->employee('X3', 'Active', ['ktp_as_npwp' => false]);
        $this->api('PUT', "employees/$old", ['version' => 1, 'data' => ['phone_1' => '081234567890']])->assertStatus(201);
    }
}
