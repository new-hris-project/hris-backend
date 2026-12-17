<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\FinalTaxService;
use App\Services\Hris\Payroll\PayrollService;
use Illuminate\Support\Facades\DB;

/**
 * UAT notes of 17-12-2026 (tracker A4-03..A4-10): PPh21 Final follows the PPh End Date, Display PPh-21 shows a posted PPh21 Final,
 * the PPh21 Final result has the job attributes and the PPh Start Date, PPh-21 Employee Define corrects the PPh Start Date, the
 * PPh-21 Income Master opens the months from the PPh Start Date or after the last processed payroll month, a KPP change finalizes
 * the last month of the old KPP, and the Income Master counts as income in PPh21 Final. All people and amounts are fictional.
 */
class PphFinalIncomeUatTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/kpp' => ['K1', 'K2'], '/komponen_pph' => ['01', '03'], '/pph_template' => ['T1'], '/posisi' => ['J1'], '/tingkat_jabatan' => ['C2'], '/lokasi' => ['KP01'], '/perusahaan' => ['O01'], '/department' => ['D1']] as $c => $keys) {
            foreach ($keys as $k) {
                DB::connection('hris')->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => 'Name '.$k, 'status' => 'Active',
                    'data' => json_encode(['nama' => 'Name '.$k]), 'created_at' => HrisTime::now()]);
            }
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function emp(string $no, array $more = []): int
    {
        $this->person($no);
        $db = DB::connection('hris');
        if ($more) {
            $db->table('employees')->where('employee_no', $no)->update($more);
        }

        return (int) $db->table('employees')->where('employee_no', $no)->value('id');
    }

    private function assign(int $id, string $type, string $code, string $from, ?string $to = null): int
    {
        return DB::connection('hris')->table('employee_assignments')->insertGetId(['employee_id' => $id, 'type' => $type, 'code' => $code, 'effective_from' => $from,
            'effective_to' => $to, 'is_active' => true, 'created_at' => HrisTime::now()]);
    }

    private function payResult(int $id, string $type, string $period, array $totals, string $status = 'Posted'): int
    {
        $db = DB::connection('hris');
        $run = $db->table('payroll_runs')->where(['type' => $type, 'period' => $period])->value('id')
            ?? $db->table('payroll_runs')->insertGetId(['type' => $type, 'code' => '', 'period' => $period, 'status' => $status, 'engine_version' => 'x', 'created_at' => HrisTime::now()]);

        return $db->table('payroll_results')->insertGetId(['run_id' => $run, 'employee_id' => $id, 'revision' => 1, 'status' => $status, 'company_code' => 'O01',
            'job_title_code' => 'J1', 'job_level_code' => 'C2', 'department_code' => 'D1', 'payroll_location_code' => 'KP01', 'physical_location_code' => 'KP01',
            'totals_encrypted' => app(PayrollService::class)->sealTotals($id, $totals), 'created_at' => HrisTime::now()]);
    }

    private function income(string $no, string $year, array $months, array $more = [])
    {
        $row = array_fill(0, 12, null);
        foreach ($months as $m) {
            $row[$m - 1] = 5000000;
        }

        return $this->api('POST', 'pph/income', $more + ['employee' => $no, 'year' => $year, 'netto' => ['01' => $row], 'gross' => []]);
    }

    private function postPdc(int $r): void
    {
        $v = (int) DB::connection('hris')->table('personal_data_changes')->where('id', $r)->value('version');
        $this->api('POST', "data-changes/$r/approve", ['version' => $v])->assertOk();
        $this->api('POST', "data-changes/$r/post", ['version' => $v + 1])->assertOk()->assertJsonPath('data.status', 'Posted');
    }

    public function test_pph_final_waits_for_the_month_of_a_later_pph_end_date(): void
    {
        // A4-03: resign 30-11, PPh End Date 31-12, THR paid in December and finalized there: November is not finalized by PPh21 Final
        $db = DB::connection('hris');
        $a = $this->emp('F1', ['employment_status' => 'Inactive', 'resign_date' => '2025-11-30', 'join_date' => '2021-06-07']);
        $tpl = $this->assign($a, 'PPH_TEMPLATE', 'T1', '2021-06-07', '2025-11-30');
        $term = $db->table('transactions')->insertGetId(['type' => '/employee_termination', 'employee_id' => $a, 'transaction_date' => '2025-11-30', 'effective_date' => '2025-11-30',
            'reason_code' => 'RSG', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $this->payResult($a, 'Salary', '2025-11', ['ptkp' => 'TK/0', 'pph' => '0', 'bruto' => '6000000']);
        $case = fn () => $this->api('GET', 'payroll/final/cases')->assertOk()->json('data.0');
        // PPh End Date = resign date: November can be processed
        $this->assertNull($case()['why']);
        // PPh End Date in December and the payroll of December not posted yet: refused, the final is made in December
        $db->table('employee_assignments')->where('id', $tpl)->update(['effective_to' => '2025-12-31']);
        $c = $case();
        $this->assertStringStartsWith('The PPh End Date is 31 Dec 2025: the final PPh 21 is made in 2025-12', $c['why']);
        $this->api('POST', 'payroll/final', ['terminations' => [$term]])->assertStatus(409)->assertJsonPath('code', 'NOT_READY');
        // a THR of December that finalized the year: final there (tab Final in Payroll), the month is December
        $thr = $this->payResult($a, 'THR', '2025-12', ['total' => '1000000', 'pph' => '0', 'refinal' => ['last' => '0']]);
        $c = $case();
        $this->assertSame(['Already calculated as final in THR 2025-12 (PPh End Date 31 Dec 2025).', '2025-12'], [$c['why'], $c['period']]);
        // a THR without the final: the final belongs to December, not November
        $db->table('payroll_results')->where('id', $thr)->update(['totals_encrypted' => app(PayrollService::class)->sealTotals($a, ['total' => '1000000', 'pph' => '0'])]);
        $this->assertStringContainsString('income was paid in 2025-12 after this month', $case()['why']);
        $this->api('POST', 'payroll/final', ['terminations' => [$term]])->assertStatus(409);
    }

    public function test_display_pph_shows_a_posted_pph21_final_and_the_result_has_the_job_attributes(): void
    {
        // A4-04 and A4-05
        $a = $this->emp('F2', ['employment_status' => 'Inactive', 'resign_date' => '2025-11-30']);
        $this->assign($a, 'PPH_TEMPLATE', 'T1', '2020-01-01', '2025-11-30');
        $this->payResult($a, 'Salary', '2025-11', ['ptkp' => 'TK/0', 'cat' => 'A', 'rate' => '2', 'pph' => '120000', 'bruto' => '6000000', 'tkE' => '0']);
        $this->payResult($a, 'Final Tax', '2025-11', ['ptkp' => 'TK/0', 'reason' => 'Resign', 'method' => 'Netto', 'n' => 11, 'm1' => 1, 'm2' => 11, 'period' => '2025-11', 'resign' => '2025-11-30',
            'before' => ['bruto' => '6000000', 'pph' => '120000', 'tunj' => '0'], 'after' => ['bruto' => '6000000', 'pph' => '-50000', 'tunj' => '0'], 'source' => 'x',
            'd' => ['bruto' => '66000000', 'bj' => '3300000', 'iur' => '0', 'neto' => '62700000', 'netoTax' => '62700000', 'pt' => '54000000', 'pkp' => '8700000', 'tax' => '435000', 'terPaid' => '485000']]);
        $m = collect($this->api('GET', 'pph/detail?employee=F2&year=2025')->assertOk()->json('data.months'))->firstWhere('p', '2025-11');
        $this->assertSame(['PPh21 Final', 'Resign', '435000', '-50000', '120000'], [$m['final']['by'], $m['final']['reason'], $m['final']['taxDue'], $m['pph'], $m['terMonthly']]);
        $this->assertSame(['120000', '-50000', '170000'], [$m['pph_final']['before'], $m['pph_final']['after'], $m['pph_final']['difference']]);
        $row = collect($this->api('GET', 'pph/items?from=2025-11&to=2025-11')->assertOk()->json('data.rows'))->firstWhere('no', 'F2');
        $this->assertSame('PPh21 Final', $row['final']['by']);
        $this->assertTrue(collect($this->api('GET', 'payroll/tax-year?year=2025')->assertOk()->json('data'))->firstWhere('no', 'F2')['fin']);
        $r = $this->api('GET', 'payroll/final')->assertOk()->json('data.0');
        $this->assertSame(['2025-01-01', 'Name O01', 'J1', 'Name J1', 'Name C2', 'Name D1', 'KP01', 'Name KP01', 'T1', 'Name T1'],
            [$r['pph_start'], $r['company_name'], $r['job_title_code'], $r['job_title_name'], $r['job_level_name'], $r['organization_name'], $r['work_location_code'], $r['payroll_location_name'], $r['pph_template'], $r['pph_template_name']]);
    }

    public function test_the_pph_start_date_is_corrected_and_opens_the_income_master_months(): void
    {
        // A4-06 and A4-08: joined 08-12, income from October: the PPh Start Date moves to 01-10 (a Personal Data Change)
        $a = $this->emp('F3', ['join_date' => '2025-12-08']);
        $this->assign($a, 'KPP', 'K1', '2025-12-08');
        $tpl = $this->assign($a, 'PPH_TEMPLATE', 'T1', '2025-12-08');
        $one = fn () => $this->api('GET', 'pph/income/one?employee=F3&year=2025')->assertOk();
        $this->assertSame([['12'], '2025-12-08'], [$one()->json('data.open_months'), $one()->json('data.pph_start')]);
        $this->income('F3', '2025', [10])->assertStatus(422)->assertJsonPath('code', 'NOT_ACTIVE');
        $r = $this->api('PUT', "employees/$a/records/PPH_TEMPLATE/$tpl", ['version' => 1, 'is_active' => true, 'data' => ['effective_from' => '2025-10-01']])
            ->assertStatus(201)->assertJsonPath('data.pending', true)->json('data.id');
        $this->postPdc($r);
        $this->assertSame('2025-10-01', DB::connection('hris')->table('employee_assignments')->where('id', $tpl)->value('effective_from'));
        $this->assertSame([['10', '11', '12'], '2025-10-01'], [$one()->json('data.open_months'), $one()->json('data.pph_start')]);
        // the payroll of October is processed: only the months after it
        $this->payResult($a, 'Salary', '2025-10', ['ptkp' => 'TK/0', 'pph' => '0', 'bruto' => '6000000'], 'Processed');
        $this->assertSame([['11', '12'], '2025-10'], [$one()->json('data.open_months'), $one()->json('data.last_processed')]);
        // a month the payroll paid with Link to Payroll = Yes is kept with a warning (B4), the payroll is used
        $this->assertSame(['10'], $this->income('F3', '2025', [10, 11])->assertOk()->json('data.payroll_months'));
        DB::connection('hris')->table('module_records')->where('employee_id', $a)->update(['status' => 'Canceled', 'record_key' => 'x']);
        // on save the PPh 21 of the months is calculated
        $s = $this->income('F3', '2025', [11])->assertOk();
        $this->assertSame([11], array_keys($s->json('data.tax')));
        $this->assertNotNull($s->json('data.tax.11.pph'));
        // a saved month that does not change is kept when the record is saved again
        DB::connection('hris')->table('payroll_results')->where('employee_id', $a)->update(['status' => 'Replaced']);
        $this->income('F3', '2025', [10, 11], ['version' => 1])->assertOk();
        $this->payResult($a, 'Salary', '2025-11', ['ptkp' => 'TK/0', 'pph' => '0', 'bruto' => '6000000'], 'Processed');
        $this->income('F3', '2025', [10, 11, 12], ['version' => 2])->assertOk();
        $this->income('F3', '2025', [11, 12], ['version' => 3])->assertStatus(422)->assertJsonPath('code', 'PAYROLL_DONE');
    }

    public function test_months_of_one_kpp_other_than_the_current_kpp_finalize_the_last_month(): void
    {
        // A4-09: October and November entered under K1, the employee is under K2 from December: November is final (KPP Change)
        $a = $this->emp('F4');
        $this->assign($a, 'PPH_TEMPLATE', 'T1', '2020-01-01');
        $this->assign($a, 'KPP', 'K1', '2020-01-01', '2025-11-30');
        $this->assign($a, 'KPP', 'K2', '2025-12-01');
        $t = $this->income('F4', '2025', [10, 11], ['kpp' => 'K1'])->assertOk()->json('data.tax');
        $this->assertSame([false, true, 'KPP Change'], [$t['10']['final'], $t['11']['final'], $t['11']['reason']]);
        // the same KPP as the current one: no final before December
        $t = $this->income('F4', '2025', [10, 11], ['kpp' => 'K2', 'version' => 1])->assertOk()->json('data.tax');
        $this->assertSame([false, false], [$t['10']['final'], $t['11']['final']]);
    }

    public function test_the_income_master_is_income_of_the_month_in_pph21_final(): void
    {
        // A4-10: an Approved Income Master of January to March counts in the months of the PPh21 Final calculation
        $a = $this->emp('F5', ['employment_status' => 'Active']);
        $this->assign($a, 'PPH_TEMPLATE', 'T1', '2020-01-01');
        $this->assign($a, 'KPP', 'K1', '2020-01-01');
        $this->assign($a, 'PTKP', 'TK/0', '2020-01-01');
        $id = $this->income('F5', '2025', [1, 2, 3])->assertOk()->json('data.id');
        $this->api('POST', "pph/income/$id/approve", ['version' => 1])->assertOk();
        $this->payResult($a, 'Salary', '2025-04', ['ptkp' => 'TK/0', 'pph' => '0', 'bruto' => '6000000', 'tkE' => '0']);
        $m = new \ReflectionMethod(FinalTaxService::class, 'months');
        $rows = $m->invoke(app(FinalTaxService::class), $a, '2025-04-30', '2025-04');
        $this->assertSame(['2025-01', '2025-02', '2025-03', '2025-04'], array_column($rows, 'p'));
        $this->assertSame('5000000', (string) $rows[0]['b']);
        $this->assertTrue($rows[0]['income']);
        // e-Bupot 21 Monthly: the Income Master month with its bruto, PTKP and TER rate
        $x = collect($this->api('GET', 'pph/income/months?year=2025')->assertOk()->json('data'))->firstWhere('period', '2025-01');
        $this->assertSame(['F5', '5000000', 'TK/0'], [$x['no'], $x['bruto'], $x['ptkp']]);
        $this->assertNotSame('', (string) $x['rate']);
    }
}
