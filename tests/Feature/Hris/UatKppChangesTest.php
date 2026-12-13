<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/**
 * UAT 13-12-2026: Employee KPP Changes lists only real changes (the first KPP of a new hire is not a change) with the From
 * and To KPP; the KPP month grid is blank before the first record; the BPJS membership form gets the BU / NPP and template
 * from the mapping. All data is fictional.
 */
class UatKppChangesTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/perusahaan' => ['O01'], '/lokasi' => ['KP01'], '/tingkat_jabatan' => ['C1'], '/kpp' => ['KA', 'KB'], '/bpjs_kesehatan' => ['BK1'], '/bpjs_tk' => ['BT1']] as $c => $keys) {
            foreach ($keys as $k) {
                DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $c, 'record_key' => $k],
                    ['name' => 'Name '.$k, 'status' => 'Active', 'data' => json_encode((object) []), 'created_at' => HrisTime::now()]);
            }
        }
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => '/npp_bpjs_kes', 'record_key' => 'NK1'],
            ['name' => 'BU NK1', 'status' => 'Active', 'data' => json_encode(['kode_perusahaan' => 'O01']), 'created_at' => HrisTime::now()]);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function employee(string $no, string $join): int
    {
        return DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01',
            'payroll_location_code' => 'KP01', 'grade_code' => 'C', 'join_date' => $join, 'created_at' => HrisTime::now()]);
    }

    private function kpp(int $emp, string $code, string $from, ?string $to = null): void
    {
        DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $emp, 'type' => 'KPP', 'code' => $code, 'effective_from' => $from, 'effective_to' => $to,
            'is_active' => true, 'created_at' => HrisTime::now()]);
    }

    public function test_only_a_move_to_another_kpp_is_a_change_with_from_and_to(): void
    {
        $new = $this->employee('N1', '2026-11-09');
        $this->kpp($new, 'KA', '2026-11-09');
        $moved = $this->employee('M1', '2025-01-01');
        $this->kpp($moved, 'KA', '2025-01-01', '2026-10-31');
        $this->kpp($moved, 'KB', '2026-11-01');

        $d = $this->api('GET', 'employees/assignment-history?kind=KPP&changes=1')->assertOk()->json('data');
        $this->assertSame(1, $d['total']);
        $r = $d['rows'][0];
        $this->assertSame(['M1', '2026-11', 'KA', 'KB', '2026-11-01'], [$r['employee_no'], $r['period'], $r['from']['kpp'], $r['to']['kpp'], $r['effective_from']]);
        $this->assertSame('O01', $r['to']['company']);
        $this->assertSame(0, $this->api('GET', 'employees/assignment-history?kind=KPP&changes=1&period=2026-10')->assertOk()->json('data.total'));
        $this->assertSame(1, $this->api('GET', 'employees/assignment-history?kind=KPP&changes=1&period=2026-11')->assertOk()->json('data.total'));
        // the list of every record stays as it was
        $this->assertSame(3, $this->api('GET', 'employees/assignment-history?kind=KPP')->assertOk()->json('data.total'));
    }

    public function test_the_months_before_the_first_kpp_are_blank(): void
    {
        $emp = $this->employee('N2', '2026-11-09');
        $this->kpp($emp, 'KA', '2026-11-09');
        $m = $this->api('GET', "employees/$emp/records/KPP/months?year=2026")->assertOk()->json('data');
        $this->assertNull($m[9]['code']);
        $this->assertSame('KA', $m[10]['code']);
        $this->assertSame('KA', $m[11]['code']);
    }

    public function test_the_bpjs_mapping_gives_the_bu_and_the_template(): void
    {
        $this->api('PUT', 'settings/values/nppKesMem', ['version' => 0, 'value' => [['npp' => 'NK1', 'co' => ['O01']]]])->assertOk();
        $emp = $this->employee('B1', '2026-01-01');
        $d = $this->api('GET', "employees/$emp/records/BPJS_HEALTH/mapping")->assertOk()->json('data');
        $this->assertSame('NK1', $d['registration_code']);
        $this->assertSame('BK1', $d['code']);
        // no setting yet: no BU, still a template
        $d = $this->api('GET', "employees/$emp/records/BPJS_EMPLOYMENT/mapping")->assertOk()->json('data');
        $this->assertNull($d['registration_code']);
        $this->assertSame('BT1', $d['code']);
        $this->api('GET', "employees/$emp/records/KPP/mapping")->assertStatus(404);
    }
}
