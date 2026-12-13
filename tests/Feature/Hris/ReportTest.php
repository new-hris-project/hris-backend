<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use Illuminate\Support\Facades\DB;

/** All people and amounts in these tests are fictional. */
class ReportTest extends HrisTestCase
{
    public function test_reports_only_get_posted_results_in_the_scope_with_the_right_menu(): void
    {
        $db = DB::connection('hris');
        foreach (['/department' => 'D1', '/komponen_gaji' => 'I12'] as $c => $k) {
            $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => "Name $k", 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
        }
        $runs = [];
        foreach (['Salary' => '2026-11', 'THR' => '2026-12'] as $type => $period) {
            $runs[$type] = $db->table('payroll_runs')->insertGetId(['type' => $type, 'code' => $type === 'THR' ? 'T' : '', 'period' => $period, 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        }
        $result = function (int $employee, string $type, string $status, array $totals, int $revision = 1) use ($db, $runs) {
            $db->table('payroll_results')->insert(['run_id' => $runs[$type], 'employee_id' => $employee, 'revision' => $revision, 'status' => $status, 'department_code' => 'D1', 'company_code' => 'O01',
                'totals_encrypted' => app(PayrollService::class)->sealTotals($employee, $totals), 'created_at' => HrisTime::now()]);
        };
        foreach (['0012' => 'O01', '0013' => 'J26', '0014' => 'O01'] as $no => $company) {
            $id = $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => "Person $no", 'employment_status' => 'Active', 'company_code' => $company, 'department_code' => 'D1', 'job_title_code' => 'J1',
                'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2025-01-01', 'created_at' => HrisTime::now()]);
            $salary = ['basic' => '7319555', 'comp' => [['I12', '-250000.5']], 'cat' => 'A', 'ptkp' => 'TK/0', 'tk' => ['base' => '7319555'], 'dt' => false, 'cnb' => ['I08 Not paid']];
            $result($id, 'Salary', $no === '0014' ? 'Processed' : 'Posted', $salary);
            $result($id, 'Salary', 'Replaced', ['basic' => '1'] + $salary, 2);
            $result($id, 'THR', 'Posted', ['total' => '5000000', 'pph' => '100', 'parts' => [['T01', '5000000']], 'name' => 'THR A', 'mos' => '12']);
        }
        $get = fn (string $menu = '/salary_analysis', string $from = '2026-11', string $to = '2026-12') => $this->api('GET', "reports/payroll?menu=$menu&from=$from&to=$to");
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $d = $get()->assertOk()->json('data');
        $rows = $d['payruns'][0]['rows'];
        // Salary Analysis also gives a generated result that is not posted yet, to check it before Post (the user, 12-12-2026)
        $this->assertSame(['0012', '0013', '0014'], array_column($rows, 'nik'));
        $this->assertSame(['Yes', 'No'], [$rows[0]['is_posted'], $rows[2]['is_posted']]);
        $this->assertSame(['0012', '0013'], array_column($get('/rpt_upah')->assertOk()->json('data.payruns.0.rows'), 'nik'));
        $this->assertSame([3, 2], [$this->api('GET', 'reports/payroll?menu=/salary_analysis&from=2026-11&to=2026-11&index=1')->assertOk()->json('data.payruns.0.n'),
            $this->api('GET', 'reports/payroll?menu=/rpt_upah&from=2026-11&to=2026-11&index=1')->assertOk()->json('data.payruns.0.n')]);
        $this->assertSame([7319555, [['Name I12', -250000.5, 'I12']], 'A', 'Name D1', '2026-11-30', 7319555, ['I08 Not paid']],
            [$rows[0]['upah'], $rows[0]['calc']['comp'], $rows[0]['calc']['cat'], $rows[0]['nama_department'], $rows[0]['tanggal_periode'], $rows[0]['calc']['tk']['base'], $rows[0]['calc']['cnb']]);
        $this->assertSame([3, 5000000, 'THR A', 'T', [['T01', 5000000]]], [count($d['thr'][0]['rows']), $d['thr'][0]['rows'][0]['upah'], $d['thr'][0]['rows'][0]['thr_name'],
            $d['thr'][0]['rows'][0]['thr_kode'], $d['thr'][0]['rows'][0]['parts']]);
        $this->assertSame([], $get('/salary_analysis', '2026-01', '2026-02')->assertOk()->json('data.payruns'));
        $get('/salary_analysis', '2026-12', '2026-11')->assertStatus(422);
        $get('/salary_analysis', '2025-01', '2026-12')->assertStatus(422);
        $get('/personal_data_center')->assertStatus(404);
        $this->assertSame(3, $this->audit('Report', 'Success'));
        // with compare=1 the results that are not posted yet come too, with the lines of the slip (to compare before Post)
        $cmp = $this->api('GET', 'reports/payroll?menu=/salary_analysis&from=2026-11&to=2026-11&compare=1')->assertOk()->json('data.payruns.0.rows');
        $this->assertSame(['0012', '0013', '0014'], array_column($cmp, 'nik'));
        $this->assertSame(['Posted', 'Processed'], [$cmp[0]['status'], $cmp[2]['status']]);
        $this->assertContains(['I12', 'Deduction', 250000.5], $cmp[0]['slip']);
        $this->assertArrayNotHasKey('slip', $rows[0]);

        $g = $this->group('REP', 'Ordinary', ['/rpt_upah' => []], ['member_rule' => '{"trustee":"Selected"}']);
        $db->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'J26']);
        $this->account('rep1', $g);
        $this->signIn('rep1')->assertOk();
        $this->assertSame(['0013'], array_column($get('/rpt_upah')->assertOk()->json('data.payruns.0.rows'), 'nik'));
        $get()->assertStatus(403);
        $this->api('GET', 'reports/payroll?menu=/rpt_upah&from=2026-11&to=2026-11&compare=1')->assertStatus(403);

        // a report of other data does not open the salaries without a payroll report, nor with Payroll = No (pen test 13-12-2026)
        $this->account('pdc1', $this->group('PDC', 'Ordinary', ['/pdc_report_builder' => [], '/report_builder' => [], '/rpt_facecard' => []]));
        $this->signIn('pdc1')->assertOk();
        foreach (['/pdc_report_builder', '/report_builder', '/rpt_facecard'] as $m) {
            $get($m)->assertStatus(403);
        }
        $both = $this->group('PDC2', 'Ordinary', ['/pdc_report_builder' => [], '/rpt_upah' => []]);
        $this->account('pdc2', $both);
        $this->signIn('pdc2')->assertOk();
        $this->assertSame(['0012', '0013'], array_column($get('/pdc_report_builder')->assertOk()->json('data.payruns.0.rows'), 'nik'));
        $this->account('pdc3', $both, ['payroll' => false]);
        $this->signIn('pdc3')->assertOk();
        $get('/pdc_report_builder')->assertStatus(403);
        $this->assertStringNotContainsString('7319555', json_encode($db->table('audit_logs')->get()));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }
}
