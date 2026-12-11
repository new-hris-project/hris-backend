<?php

namespace Tests\Feature\Hris\Concerns;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/**
 * full-api: the modules of the Evan team read employees and masters from HRIS (hris_test), not from hr_master. hris_test is emptied
 * by HrisTestCase::setUp, so a test writes the few rows it needs here.
 */
trait SeedsHrisData
{
    protected function hrisMaster(string $collection, string $key, string $name, array $data = []): void
    {
        DB::connection('hris')->table('master_records')->insert(['collection' => $collection, 'record_key' => $key, 'name' => $name,
            'status' => 'Active', 'data' => json_encode($data + ['nama' => $name]), 'version' => 1, 'created_at' => HrisTime::now()]);
    }

    protected function hrisEmployee(string $no, string $name, array $more = []): void
    {
        DB::connection('hris')->table('employees')->insert($more + ['employee_no' => $no, 'full_name' => $name, 'employment_status' => 'Active',
            'company_code' => 'O01', 'department_code' => 'D01', 'job_title_code' => 'J01', 'job_level_code' => 'L01', 'employee_type_code' => 'PERM',
            'physical_location_code' => 'LOC01', 'payroll_location_code' => 'LOC01',
            'join_date' => '2020-01-01', 'is_foreign_worker' => 0, 'created_at' => HrisTime::now()]);
    }

    /** employees.manager_employee_id points to employees: cleared before HrisTestCase::setUp deletes the employees */
    protected function clearHrisManagers(): void
    {
        DB::connection('hris')->table('employees')->update(['manager_employee_id' => null]);
    }
}
