<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use Illuminate\Support\Facades\DB;

/** Pre-payroll Check, Payroll this month vs last month and Weekly Reminder Summary (the user, 15-12-2026). All people and amounts are fictional. */
class PayrollInsightTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/komponen_gaji' => ['I01' => 'Gaji Pokok', 'I12' => 'Tunjangan', 'D62' => 'Potongan'], '/perusahaan' => ['O01' => 'Company One'],
            '/tipe_karyawan' => ['PKWT' => 'Contract']] as $c => $rows) {
            foreach ($rows as $k => $name) {
                DB::connection('hris')->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $name, 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
            }
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function employee(string $no, array $more = []): int
    {
        return DB::connection('hris')->table('employees')->insertGetId($more + ['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2025-01-01', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
    }

    /** a complete employee: bank account, NPWP, BPJS TK and Kesehatan */
    private function complete(int $id): void
    {
        $db = DB::connection('hris');
        $now = HrisTime::now();
        $db->table('employee_bank_accounts')->insert(['employee_id' => $id, 'bank_code' => 'BK1', 'account_encrypted' => 'x', 'account_hash' => str_repeat('a', 64), 'account_last4' => '1234',
            'account_holder' => 'Holder', 'account_type' => 'TAB', 'effective_from' => '2025-01-01', 'is_active' => true, 'created_at' => $now]);
        $db->table('employees')->where('id', $id)->update(['tax_number_hash' => str_repeat('b', 64)]);
        foreach (['BPJS_EMPLOYMENT', 'BPJS_HEALTH'] as $t) {
            $db->table('employee_assignments')->insert(['employee_id' => $id, 'type' => $t, 'code' => 'N1', 'is_member' => true, 'is_active' => true, 'effective_from' => '2025-01-01', 'created_at' => $now]);
        }
    }

    private function slipOf(string $period, int $employee, array $totals): void
    {
        $db = DB::connection('hris');
        $run = $db->table('payroll_runs')->where('type', 'Salary')->where('period', $period)->value('id') ?? $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '',
            'period' => $period, 'status' => 'Posted', 'engine_version' => 'test', 'created_at' => HrisTime::now()]);
        $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $employee, 'status' => 'Posted', 'company_code' => 'O01', 'join_date' => '2025-01-01',
            'totals_encrypted' => app(PayrollService::class)->sealTotals($employee, $totals + ['comp' => [], 'pph' => '0']), 'created_at' => HrisTime::now()]);
    }

    /** A: complete, THP +33.3 %; B: nothing, basic 0 and THP below 0 (new); C: complete, not generated in November (left); D: resigned before */
    private function months(): array
    {
        $a = $this->employee('A');
        $b = $this->employee('B');
        $c = $this->employee('C');
        $this->employee('D', ['employment_status' => 'Inactive', 'resign_date' => '2026-09-30']);
        $this->complete($a);
        $this->complete($c);
        $this->salary($c, '5000000');
        $this->slipOf('2026-10', $a, ['basic' => '10000000', 'thp' => '9000000']);
        $this->slipOf('2026-10', $c, ['basic' => '5000000', 'thp' => '4500000']);
        $this->slipOf('2026-11', $a, ['basic' => '10000000', 'comp' => [['I12', '2000000']], 'thp' => '12000000']);
        $this->slipOf('2026-11', $b, ['basic' => '0', 'comp' => [['D62', '-100000']], 'thp' => '-100000']);

        return [$a, $b, $c];
    }

    public function test_the_pre_payroll_check_counts_the_problems_of_the_month_and_lists_the_employees(): void
    {
        $this->months();
        $d = $this->api('GET', 'payroll/pre-check', ['period' => '2026-11'])->assertOk()->json('data');
        $this->assertSame(['not_generated' => 1, 'no_bank' => 1, 'no_npwp' => 1, 'no_bpjs_tk' => 1, 'no_bpjs_kes' => 1, 'basic_zero' => 1, 'thp_negative' => 1, 'pay_change' => 1],
            array_column($d['problems'], 'count', 'key'));
        $this->assertSame([20, 2, 3, 'not_generated', ['C']], [$d['pct'], $d['generated'], $d['employees'], $d['problem'], array_column($d['rows'], 'employee_no')]);
        $who = fn (string $p, array $q = []) => array_column($this->api('GET', 'payroll/pre-check', $q + ['period' => '2026-11', 'problem' => $p])->assertOk()->json('data.rows'), 'employee_no');
        $this->assertSame([['B'], ['B'], ['B'], ['A']], [$who('no_bank'), $who('basic_zero'), $who('thp_negative'), $who('pay_change')]);
        $row = $this->api('GET', 'payroll/pre-check', ['period' => '2026-11', 'problem' => 'pay_change'])->json('data.rows.0');
        $this->assertSame([33.3, 'THP up 33.3%'], [$row['pct'], $row['what']]);

        // X is a choice of the Payroll Policy: another value is refused, 50 % leaves A out
        $this->api('PUT', 'policies/pay', ['version' => 0, 'data' => ['check_pct' => '33']])->assertStatus(422);
        $this->api('PUT', 'policies/pay', ['version' => 0, 'data' => ['check_pct' => '50']])->assertOk();
        $d = $this->api('GET', 'payroll/pre-check', ['period' => '2026-11'])->assertOk()->json('data');
        $this->assertSame([50, 0, 'THP changed by more than 50% vs last month'], [$d['pct'], array_column($d['problems'], 'count', 'key')['pay_change'], $d['problems'][7]['label']]);
        $this->api('GET', 'payroll/pre-check', ['period' => '2026-11', 'problem' => 'unknown'])->assertStatus(422);
    }

    public function test_payroll_this_month_vs_last_month_per_item_with_the_employees_new_and_left(): void
    {
        $this->months();
        $d = $this->api('GET', 'payroll/month-compare', ['period' => '2026-11'])->assertOk()->json('data');
        $this->assertSame(['2026-10', 2, 2, 1, 1, [['code' => 'O01', 'name' => 'Company One']]], [$d['previous'], $d['employees_this'], $d['employees_last'], $d['new'], $d['left'], $d['companies']]);
        $items = collect($d['items'])->keyBy('code');
        $this->assertSame(['Gaji Pokok', '10000000', '15000000', '-5000000', -33.3], [$items['I01']['name'], $items['I01']['this'], $items['I01']['last'], $items['I01']['diff'], $items['I01']['pct']]);
        $this->assertSame(['2000000', '0', null], [$items['I12']['this'], $items['I12']['last'], $items['I12']['pct']]);
        $this->assertSame(['Deduction', '100000'], [$items['D62']['kind'], $items['D62']['this']]);
        $this->assertSame(['11900000', '13500000'], [$d['thp']['this'], $d['thp']['last']]);

        $e = fn (array $q) => $this->api('GET', 'payroll/month-compare/employees', $q + ['period' => '2026-11'])->assertOk()->json('data');
        $i = $e(['item' => 'I01']);
        $this->assertSame([1, 'Gaji Pokok', [['C', 'Left', '0', '5000000', '-5000000']]], [$i['total'], $i['item_name'],
            array_map(fn ($r) => [$r['employee_no'], $r['in'], $r['this'], $r['last'], $r['diff']], $i['rows'])]);
        $this->assertSame([['B'], ['C']], [array_column($e(['show' => 'new'])['rows'], 'employee_no'), array_column($e(['show' => 'left'])['rows'], 'employee_no')]);
        // biggest difference first, one page at a time
        $p = $e(['limit' => 1, 'page' => 2]);
        $this->assertSame([3, ['A']], [$p['total'], array_column($p['rows'], 'employee_no')]);
        $this->assertSame(0, $this->api('GET', 'payroll/month-compare', ['period' => '2026-11', 'company' => 'O99'])->json('data.employees_this'));
    }

    private function day(int $days): string
    {
        return date('Y-m-d', strtotime(HrisTime::today().' '.($days < 0 ? '' : '+').$days.' days'));
    }

    public function test_reminders_group_contracts_retirement_and_documents_per_week(): void
    {
        $this->employee('E', ['employee_type_code' => 'PKWT', 'contract_end' => $this->day(3)]);
        $this->employee('F', ['birth_date' => date('Y-m-d', strtotime($this->day(10).' -56 years'))]);
        $g = $this->employee('G');
        $this->employee('H', ['birth_date' => date('Y-m-d', strtotime($this->day(10).' -56 years')), 'employment_status' => 'Inactive']);
        DB::connection('hris')->table('employee_details')->insert(['employee_id' => $g, 'section' => 'id_card', 'sequence' => 1, 'type_code' => 'KITAS', 'date_to' => $this->day(-2),
            'is_active' => true, 'data' => '{}', 'created_at' => HrisTime::now()]);

        // the Weekly view of Reminders: the counts per kind and week, the retirement age of the Termination Policy (56)
        $d = $this->api('GET', 'reminders', ['days' => 14, 'page' => 1])->assertOk()->json('data');
        $this->assertSame([3, 1, 1, 1], [$d['total'], $d['weeks']['Contract']['This week'], $d['weeks']['Retirement']['Next week'], $d['weeks']['Document']['Overdue']]);
        $this->assertSame([['G', 'Document', 'Overdue'], ['E', 'Contract', 'This week'], ['F', 'Retirement', 'Next week']], array_map(fn ($r) => [$r['employee_no'], $r['kind'], $r['week']], $d['rows']));
        $this->assertSame('Age 56', $d['rows'][2]['what']);
        $this->assertSame(['G', 'E'], array_column($this->api('GET', 'reminders', ['days' => 7, 'page' => 1])->json('data.rows'), 'employee_no'));
        $this->assertSame(['F'], array_column($this->api('GET', 'reminders', ['days' => 14, 'page' => 1, 'week' => 'Next week'])->json('data.rows'), 'employee_no'));
        $this->api('GET', 'reminders', ['days' => 14, 'page' => 1, 'week' => 'Someday'])->assertStatus(422);
    }
}
