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

    public function test_the_rules_of_first_resources_and_the_amounts_of_the_business_group(): void
    {
        // the user, 12-12-2026 (BPC guide of First Resources): at most 5 persons; a child up to 23 years, Belum Nikah and Not
        // Working (empty = Belum Nikah / Not Working; the migrated Yes = Working); a female employee alone
        $db = DB::connection('hris');
        $this->master('/perusahaan', 'C2', ['kode_grup_bisnis' => 'G2']);
        $this->master('/perusahaan', 'C3', ['kode_grup_bisnis' => 'G3']);
        $this->master('/group_bisnis', 'G2', ['bpc_island_map' => 'BALI=JAWA', 'bpc_max_persons' => '5', 'bpc_spouse' => 'Yes', 'bpc_child_max' => '3', 'bpc_child_age' => '23', 'bpc_child_single' => 'Yes', 'bpc_female_alone' => 'Yes']);
        $this->master('/group_bisnis', 'G3', []);
        $emp = fn (string $no, string $co, string $gender) => $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => $co, 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'L1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'OF02', 'payroll_location_code' => 'OF02', 'gender' => $gender, 'join_date' => '2020-01-01', 'created_at' => HrisTime::now()]);
        $man = $emp('F1', 'C2', 'Male');
        $woman = $emp('F2', 'C2', 'Female');
        $other = $emp('F3', 'C3', 'Male');
        $n = 0;
        foreach ([$man, $woman] as $id) {
            foreach ([['Spouse', ['tgl' => '1990-01-01']], ['Child', ['tgl' => '2003-07-01']], ['Child', ['tgl' => '2002-12-01']], ['Child', ['tgl' => '2010-01-01', 'kawin' => 'Nikah']],
                ['Child', ['tgl' => '2011-01-01', 'kerja' => 'Yes']], ['Child', ['tgl' => '2012-01-01', 'kawin' => 'Belum Nikah', 'kerja' => 'Not Working']], ['Child', ['tgl' => '2014-01-01']], ['Child', ['tgl' => '2016-01-01']]] as [$rel, $data]) {
                $db->table('employee_details')->insert(['employee_id' => $id, 'section' => 'family', 'sequence' => ++$n, 'name' => 'Member '.$n, 'type_code' => $rel,
                    'data' => json_encode($data + ['rel' => $rel, 'hidup' => 'Yes']), 'is_active' => true, 'created_at' => HrisTime::now()]);
            }
        }
        $d = app(PayrollData::class)->load([$man, $woman, $other], '2026');
        $family = fn (int $id, string $gender) => (new \ReflectionMethod($d, 'leaveFamily'))->invoke($d, ['id' => $id, 'company' => 'C2', 'gender' => $gender], '2027-01-01');
        // spouse + the child of 23 (born 2003-07) + Belum Nikah children (2012, 2014, 2016) = 5, at most 3 children and 4 next to
        // the employee: 4; the child of 24, the married child and the working child do not count
        $this->assertSame(4, $family($man, 'Male'));
        $this->assertSame(0, $family($woman, 'Female'));

        // the amounts: the rows of the business group first, then the rows of no group; a city kept by its name finds its province
        $this->master('/provinsi', 'DKI');
        $this->master('/provinsi', 'RIAU');
        $this->master('/provinsi', 'BALI');
        $this->master('/kota', 'PEKANBARU', ['nama' => 'Pekanbaru', 'kode_provinsi' => 'RIAU']);
        $this->master('/lokasi', 'OF02', ['kode_kota' => 'Pekanbaru']);
        $store = app(\App\Services\Hris\ModuleStore::class);
        foreach (['ltaArea' => [['kode' => 'JAWA', 'members' => ['DKI']], ['kode' => 'SUMATERA', 'members' => ['RIAU']], ['kode' => 'NTTNTB', 'members' => ['BALI']]],
            'ltaMx' => [['from' => 'JAWA', 'to' => 'SUMATERA', 'amt' => 1000000, 'eff' => '2024-01-01'], ['from' => 'JAWA', 'to' => 'SUMATERA', 'amt' => 2000000, 'eff' => '2011-07-01', 'grp' => 'G2'],
                ['from' => 'JAWA', 'to' => 'SUMATERA', 'amt' => 3000000, 'eff' => '2011-07-01', 'grp' => 'G9']]] as $key => $value) {
            $db->table('module_records')->insert($store->columns('_setting', $key, [], ['value' => $value]) + ['collection' => '_setting', 'record_key' => $key, 'status' => 'Active', 'created_at' => HrisTime::now()]);
        }
        $d = app(PayrollData::class)->load([$man, $other], '2026');
        $rate = fn (string $group, string $poh = 'DKI') => (string) (new \ReflectionMethod($d, 'leaveRate'))->invoke($d, $poh, 'OF02', '2027-01-01', $group);
        $this->assertSame(['2000000', '1000000', '1000000'], [$rate('G2'), $rate('G3'), $rate('')]);
        // for G2 Bali is Jawa (the user, 12-12-2026: First Resources); for the others Bali is NTT/NTB, which has no amount here
        $this->assertSame(['2000000', '0'], [$rate('G2', 'BALI'), $rate('G3', 'BALI')]);
    }
}
