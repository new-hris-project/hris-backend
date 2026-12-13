<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use Illuminate\Support\Facades\DB;

/** pen test 13-12-2026: the migrated salary history only for a user who may open Current Salary. All data are fictional. */
class SalaryHistoryAccessTest extends HrisTestCase
{
    public function test_the_salary_history_of_the_personal_data_center_needs_current_salary(): void
    {
        $db = DB::connection('hris');
        $id = $db->table('employees')->insertGetId(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2025-01-01', 'created_at' => HrisTime::now()]);
        $store = app(ModuleStore::class);
        foreach (['profile:salary' => ['efektif' => '2025-01-01'], 'profile:jobh' => ['efektif' => '2025-01-01', 'jab' => 'Helper']] as $c => $d) {
            $db->table('module_records')->insert($store->columns($c, 'R1', $d, $c === 'profile:salary' ? ['gaji' => '7319555'] : []) + ['collection' => $c, 'record_key' => 'R1',
                'employee_id' => $id, 'status' => 'Posted', 'created_at' => HrisTime::now()]);
        }
        $get = fn () => $this->api('GET', 'employees/details?profiles=salary,jobh')->assertOk()->json('data.profiles');

        $this->account('pdc', $this->group('PDC', 'Ordinary', ['/personal_data_center' => []]));
        $this->signIn('pdc')->assertOk();
        $p = $get();
        $this->assertArrayNotHasKey('salary', $p);
        $this->assertSame('Helper', $p['jobh']['E1'][0]['jab']);
        $this->assertStringNotContainsString('7319555', json_encode($p));

        $this->account('cnb', $this->group('CNB', 'Ordinary', ['/personal_data_center' => [], '/current_salary' => []]));
        $this->signIn('cnb')->assertOk();
        $this->assertSame('7319555', $get()['salary']['E1'][0]['gaji']);
        $this->account('cnb0', $this->group('CNB0', 'Ordinary', ['/personal_data_center' => [], '/current_salary' => []]), ['payroll' => false]);
        $this->signIn('cnb0')->assertOk();
        $this->assertArrayNotHasKey('salary', $get());
    }
}
