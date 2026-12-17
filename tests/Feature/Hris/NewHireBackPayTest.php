<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;

/**
 * New Hire back pay (the user, 17-12-2026, option A): Monthly Salary of month M pays on Rapel (+) I07 every earlier month from the
 * Salary Effective Date of the New Employee in which the employee has no salary yet; never twice. All data in these tests is fictional.
 */
class NewHireBackPayTest extends HrisTestCase
{
    private const ACCOUNT = '7001234567';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['I01' => ['Individual', 'Income'], 'I12' => ['Editable', 'Income'], 'I13' => ['Individual', 'Income'], 'I31' => ['Individual', 'Income'], 'D51' => ['Editable', 'Deduction']] as $k => [$m, $iod]) {
            $this->master('/komponen_gaji', $k, ['metode' => $m, 'iod' => $iod, 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        }
        $this->master('/bpjs_tk', 'TK', ['jkk' => '0.54', 'jk' => '0.3', 'jht_p' => '3.7', 'jht_tk' => '2', 'jp_p' => '2', 'jp_tk' => '1', 'maks_gaji_jp' => '11086300', 'maks_umur_jp' => '59', 'min_gaji' => '1000000']);
        $this->master('/bpjs_kesehatan', 'KS', ['perusahaan' => '4', 'karyawan' => '1', 'premi_maks' => '12000000', 'tipe_bpjs' => 'by Current Salary']);
        foreach (['A' => [[0, 5400000, 0], [5400001, 20000000, 5], [20000001, 0, 10]], 'B' => [[0, 0, 4]]] as $cat => $rows) {
            foreach ($rows as [$a, $b, $r]) {
                $this->master('/pph_ter', "2026|$cat|$a", ['kode_ter' => "TER $cat", 'pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
            }
        }
        foreach ([[0, 60000000, 5], [60000001, 250000000, 15], [250000001, 0, 25]] as [$a, $b, $r]) {
            $this->master('/pph_pajak', "2026|$a", ['pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
        }
        $this->master('/ptkp', 'P', ['jenis_ptkp' => 'TK/0', 'ptkp' => '54000000']);
        $this->master('/biaya_jabatan', 'B', ['persentase' => '5', 'maximum_biaya' => '500000']);
        $this->master('/__terminasi', 'RSG', ['nama' => 'Resign']);
        $this->master('/bank', 'BK1', []);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name '.$key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function employee(string $no, string $salary = '10000000', array $more = []): int
    {
        $id = DB::connection('hris')->table('employees')->insertGetId($more + ['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2025-01-01', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
        $this->salary($id, $salary);
        // a member of BPJS, as every new employee (no row: nothing is charged)
        foreach (['BPJS_HEALTH', 'BPJS_EMPLOYMENT'] as $type) {
            DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $id, 'type' => $type, 'is_member' => true, 'effective_from' => '2000-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        }
        $sealed = app(SensitiveData::class)->seal('employee:bank_account', self::ACCOUNT.$id);
        DB::connection('hris')->table('employee_bank_accounts')->insert(['employee_id' => $id, 'bank_code' => 'BK1', 'account_holder' => 'Person', 'account_type' => 'TAB', 'effective_from' => '2025-01-01',
            'is_active' => true, 'account_encrypted' => $sealed['encrypted'], 'account_hash' => $sealed['hash'], 'account_last4' => $sealed['last4'], 'created_at' => HrisTime::now()]);

        return $id;
    }

    private function generate(string $period = '2026-11', array $more = [])
    {
        return $this->api('POST', 'payroll/generate', $more + ['type' => 'Salary', 'period' => $period, 'companies' => ['O01']]);
    }

    /** A posted New Employee of HRIS: basic I01 and allowance I13, effective from the Salary Effective Date (its lines). */
    private function newHire(string $no, string $join, string $from, string $basic = '3100000', string $allowance = '310000'): int
    {
        $id = $this->employee($no, $basic, ['join_date' => $join, 'start_date' => $from]);
        $db = DB::connection('hris');
        $t = $db->table('transactions')->insertGetId(['type' => '/new_employee', 'employee_id' => $id, 'subject_name' => 'Person '.$no, 'company_code' => 'O01', 'transaction_date' => $join,
            'effective_date' => $join, 'status' => 'Posted', 'posted_at' => HrisTime::now(), 'data' => json_encode(['salary' => ['effective_from' => $from]]), 'created_at' => HrisTime::now()]);
        foreach (['I01' => $basic, 'I13' => $allowance] as $i => $amount) {
            $db->table('transaction_lines')->insert(['transaction_id' => $t, 'line_no' => $i === 'I01' ? 1 : 2, 'item_code' => $i, 'effective_from' => $from,
                'amount_encrypted' => app(SalaryVault::class)->seal(SalaryVault::purpose('transaction_lines.amount', $id), $amount)]);
        }

        return $id;
    }

    private function resultOf(int $employee, string $period): ?array
    {
        $r = DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as u', 'u.id', '=', 'r.run_id')->where('u.type', 'Salary')->where('u.period', $period)
            ->where('r.employee_id', $employee)->where('r.status', '<>', 'Replaced')->first(['r.*']);

        return $r ? app(PayrollService::class)->totals($r) : null;
    }

    private function rapel(int $employee, string $period = '2026-12'): array
    {
        $t = $this->resultOf($employee, $period) ?? [];

        return [array_map(fn ($b) => [$b['month'], Q::text(Q::n($b['amount']))], $t['rapel'] ?? []),
            Q::text(Q::add(0, ...array_column(array_filter($t['comp'] ?? [], fn ($c) => $c[0] === 'I07'), 1)))];
    }

    public function test_december_pays_the_months_from_the_salary_effective_date_without_a_salary_once(): void
    {
        $this->master('/komponen_gaji', 'I07', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $this->employee('OLD');
        foreach (['2026-09', '2026-10'] as $p) {
            $this->generate($p)->assertOk();
        }
        // joined 01-10 and in HRIS before November: November paid November and October (carry); December pays only December
        $paidNov = $this->newHire('PAIDNOV', '2026-10-01', '2026-10-01');
        $this->generate('2026-11')->assertOk();
        $this->assertNotNull($this->resultOf($paidNov, '2026-11'));
        // (a) joined 01-10, start 01-12, entered in December: October and November are back-paid in December
        $a = $this->newHire('A', '2026-10-01', '2026-10-01');
        // (b) an employee of 2020 new in HRIS, salary from 01-12-2026: nothing back
        $b = $this->newHire('B', '2020-01-01', '2026-12-01');
        // a mid-month Salary Effective Date: October 15-31 = 17 of 31 days
        $mid = $this->newHire('MID', '2026-10-15', '2026-10-15');
        $run = (int) $this->generate('2026-12')->assertOk()->json('data.id');
        $this->assertSame([[['2026-10', '3410000'], ['2026-11', '3410000']], '6820000'], $this->rapel($a));
        $this->assertSame([[], '0'], $this->rapel($b));
        $this->assertSame([[], '0'], $this->rapel($paidNov));
        // 3,100,000 x 17/31 = 1,700,000 and 310,000 x 17/31 = 170,000; November whole
        $this->assertSame([[['2026-10', '1870000'], ['2026-11', '3410000']], '5280000'], $this->rapel($mid));
        // December itself is a whole month for all of them
        foreach ([$a, $b, $mid, $paidNov] as $id) {
            $this->assertSame('3100000', Q::text(Q::n($this->resultOf($id, '2026-12')['basic'])));
        }
        // the back pay is a taxable income of December
        $this->assertTrue(Q::cmp($this->resultOf($a, '2026-12')['bruto'], $this->resultOf($b, '2026-12')['bruto']) > 0);
        // ungenerate and generate again: the same back pay, once
        $version = (int) DB::connection('hris')->table('payroll_runs')->where('id', $run)->value('version');
        $this->api('POST', "payroll/runs/$run/ungenerate", ['version' => $version])->assertOk();
        $this->generate('2026-12')->assertOk();
        $this->assertSame([[['2026-10', '3410000'], ['2026-11', '3410000']], '6820000'], $this->rapel($a));
        // a later month sees October and November paid by the December result: never paid again
        $data = app(PayrollData::class)->load([$a], '2027');
        $months = array_keys($data->salaryPaidMonths($a, '2026-10-01', '2027-01'));
        sort($months);
        $this->assertSame(['2026-10', '2026-11', '2026-12'], $months);
        // the detail of a result shows the months
        $id = (int) DB::connection('hris')->table('payroll_results')->where('employee_id', $a)->where('status', 'Processed')->value('id');
        $run = (int) DB::connection('hris')->table('payroll_results')->where('id', $id)->value('run_id');
        $this->assertSame(['2026-10', '2026-11'], array_column($this->api('GET', "payroll/runs/$run/results/$id")->assertOk()->json('data.totals.rapel'), 'month'));
    }

    public function test_no_back_pay_before_the_first_payroll_month_of_the_company(): void
    {
        $this->master('/komponen_gaji', 'I07', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $this->employee('OLD');
        $this->generate('2026-11')->assertOk();
        // salary from 01-01-2026, but the company has a payroll in HRIS only from November: only November is back-paid
        $a = $this->newHire('A', '2026-01-01', '2026-01-01');
        $this->generate('2026-12')->assertOk();
        $this->assertSame([[['2026-11', '3410000']], '3410000'], $this->rapel($a));
    }
}
