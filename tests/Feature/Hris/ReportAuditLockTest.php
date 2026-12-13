<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use Illuminate\Support\Facades\DB;

/**
 * The audit row of a report locks the audit chain (settings.audit_head) until the commit. It is written after the report is
 * read, so a report of thousands of employees does not hold every change and every other report (load test 13-12-2026).
 * All people and amounts in these tests are fictional.
 */
class ReportAuditLockTest extends HrisTestCase
{
    public function test_a_report_locks_the_audit_chain_only_after_reading_the_results(): void
    {
        $db = DB::connection('hris');
        $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '', 'period' => '2026-11', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $id = $db->table('employees')->insertGetId(['employee_no' => '0012', 'full_name' => 'Person 0012', 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2025-01-01', 'created_at' => HrisTime::now()]);
        $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $id, 'revision' => 1, 'status' => 'Posted', 'department_code' => 'D1', 'company_code' => 'O01',
            'totals_encrypted' => app(PayrollService::class)->sealTotals($id, ['basic' => '7000000', 'comp' => [], 'cat' => 'A']), 'created_at' => HrisTime::now()]);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();

        $sql = [];
        $db->listen(function ($q) use (&$sql) {
            $sql[] = strtolower($q->sql);
        });
        $this->api('GET', 'reports/payroll?menu=/salary_analysis&from=2026-11&to=2026-11')->assertOk()->assertJsonPath('data.payruns.0.rows.0.nik', '0012');

        $lock = array_key_last(array_filter($sql, fn ($s) => str_contains($s, '`settings`') && str_contains($s, 'for update')));
        $read = array_key_last(array_filter($sql, fn ($s) => str_contains($s, '`payroll_results`')));
        $this->assertNotNull($lock);
        $this->assertNotNull($read);
        $this->assertGreaterThan($read, $lock, 'the audit chain is locked before the results are read');
        $this->assertSame(1, $this->audit('Report', 'Success'));
    }
}
