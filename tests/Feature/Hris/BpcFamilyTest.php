<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use Illuminate\Support\Facades\DB;

/** The leave travel allowance (BPC) counts the living family members by the rules of the business group (the user, 12-12-2026). */
class BpcFamilyTest extends HrisTestCase
{
    private function master(string $collection, string $key, array $data = []): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name '.$key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    public function test_living_spouse_and_children_by_age_and_maximum_and_parents_by_the_group(): void
    {
        $db = DB::connection('hris');
        $this->master('/perusahaan', 'C1', ['kode_grup_bisnis' => 'G1']);
        $this->master('/group_bisnis', 'G1', ['bpc_child_max' => '2', 'bpc_child_age' => '21']);
        $id = $db->table('employees')->insertGetId(['employee_no' => 'B1', 'full_name' => 'Person B1', 'employment_status' => 'Active', 'company_code' => 'C1', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'L1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'K1', 'payroll_location_code' => 'K1',
            'join_date' => '2020-01-01', 'created_at' => HrisTime::now()]);
        $n = 0;
        foreach ([['Spouse', ['tgl' => '1990-01-01', 'hidup' => 'Yes']], ['Child', ['tgl' => '2010-05-01', 'hidup' => 'Yes']], ['Child', ['tgl' => '2012-05-01', 'hidup' => 'Yes']],
            ['Child', ['tgl' => '2014-05-01', 'hidup' => 'Yes']], ['Child', ['tgl' => '2000-01-01', 'hidup' => 'Yes']], ['Child', ['tgl' => '2015-01-01', 'hidup' => 'No']],
            ['Father', ['tgl' => '1960-01-01', 'hidup' => 'Yes']], ['Mother', ['tgl' => '1962-01-01', 'hidup' => 'Yes', 'tgl_wafat' => '2026-06-01']]] as [$rel, $data]) {
            $db->table('employee_details')->insert(['employee_id' => $id, 'section' => 'family', 'sequence' => ++$n, 'name' => 'Member '.$n, 'type_code' => $rel,
                'data' => json_encode($data + ['rel' => $rel]), 'is_active' => true, 'created_at' => HrisTime::now()]);
        }
        $count = function () use ($id) {
            $d = app(PayrollData::class)->load([$id], '2026');

            return (new \ReflectionMethod($d, 'leaveFamily'))->invoke($d, ['id' => $id, 'company' => 'C1'], '2027-01-01');
        };
        // spouse 1 + children under 21 that live (3), at most 2; the child of 26 and the dead child do not count; no parents
        $this->assertSame(3, $count());
        // parents counted: the father; the mother died before the payment
        $this->master('/group_bisnis', 'G1', ['bpc_child_max' => '', 'bpc_child_age' => '', 'bpc_parents' => 'Yes', 'bpc_spouse' => 'No']);
        $this->assertSame(5, $count());
    }
}
