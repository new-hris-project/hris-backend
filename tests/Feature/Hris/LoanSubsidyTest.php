<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * USER DECISION C (13-12-2026): a loan of a subsidized loan type is the Loan Amount x the employee share, applied once when it is
 * saved; the payroll deducts that loan as it is and never splits it again. A loan saved before keeps the payroll split. Also the
 * Loan Elimination / Loan Application states and the order of the deductions of the slip. All data in these tests is fictional.
 */
class LoanSubsidyTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['E1', 'E2'] as $no) {
            $id = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
                'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2025-01-01', 'created_at' => HrisTime::now()]);
            $this->salary($id, '10000000');
        }
        $this->master('/perusahaan', 'O01', []);
        $this->master('/tipe_pinjaman', 'L01', []);
        $this->master('/tipe_pinjaman', 'L05', ['subsidi_perusahaan' => '50', 'porsi_karyawan' => '50']);
        $this->master('/komponen_gaji', 'D01', ['iod' => 'Deduction', 'sistem' => 'Loan']);
        $this->master('/komponen_gaji', 'I01', ['iod' => 'Income', 'metode' => 'Individual']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->insert(['collection' => $collection, 'record_key' => $key, 'name' => $key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function loan(string $no, string $type, string $total, string $tenor): int
    {
        $t = $this->api('POST', 'transactions', ['type' => '/employee_loan', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
            'data' => ['loan_type' => $type, 'handover_date' => '2026-08-01', 'effective_date' => '2026-09-01', 'total' => $total, 'tenor' => $tenor]])->assertStatus(201)->json('data.id');
        foreach (['approve' => 1, 'post' => 2] as $action => $version) {
            $this->api('POST', "transactions/$t/$action", ['version' => $version])->assertOk();
        }

        return $t;
    }

    private function loanOf(string $no, string $period): array
    {
        return collect($this->api('GET', "payroll/loans?period=$period")->assertOk()->json('data'))->firstWhere('employee_no', $no);
    }

    public function test_a_subsidized_loan_becomes_the_employee_part_once_and_the_payroll_does_not_split_it_again(): void
    {
        $t = $this->loan('E1', 'L05', '10000000', '10');
        $data = json_decode((string) DB::connection('hris')->table('transactions')->where('id', $t)->value('data'), true);
        $this->assertSame('50', (string) $data['employee_share']);
        // 10 million, subsidy 50% = a loan of 5 million: 10 x 500,000
        $l = $this->loanOf('E1', '2026-09');
        $this->assertSame(['5000000', '500000', '4500000'], [$l['total'], $l['installment'], $l['outstanding']]);
        $this->assertSame('0', $this->loanOf('E1', '2027-06')['outstanding']);
        // the payroll deducts the whole installment of the employee loan (not 50% of it again)
        $run = $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => '2026-09', 'companies' => ['O01']])->assertOk()->json('data');
        $rows = collect($this->api('GET', "payroll/runs/{$run['id']}/results")->json('data.rows'))->keyBy('employee_no');
        $totals = $this->api('GET', "payroll/runs/{$run['id']}/results/{$rows['E1']['id']}")->assertOk()->json('data.totals');
        $this->assertSame('500000', $totals['loan']);
        $this->assertTrue(empty($totals['loanCo']) || $totals['loanCo'] === '0');
    }

    public function test_a_loan_saved_before_the_decision_keeps_the_payroll_split(): void
    {
        $t = $this->loan('E2', 'L05', '10000000', '10');
        // as saved before USER DECISION C: the full amount as the loan, no employee_share
        $db = DB::connection('hris');
        $data = json_decode((string) $db->table('transactions')->where('id', $t)->value('data'), true);
        unset($data['employee_share']);
        $db->table('transactions')->where('id', $t)->update(['data' => json_encode($data)]);
        $vault = app(\App\Services\Hris\SalaryVault::class);
        $e = (int) $db->table('employees')->where('employee_no', 'E2')->value('id');
        $db->table('employee_loans')->where('transaction_id', $t)->update(['principal_amount_encrypted' => $vault->seal(\App\Services\Hris\SalaryVault::purpose('employee_loans.principal_amount', $e), '10000000'),
            'installment_amount_encrypted' => $vault->seal(\App\Services\Hris\SalaryVault::purpose('employee_loans.installment_amount', $e), '1000000')]);
        $run = $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => '2026-09', 'companies' => ['O01']])->assertOk()->json('data');
        $rows = collect($this->api('GET', "payroll/runs/{$run['id']}/results")->json('data.rows'))->keyBy('employee_no');
        $totals = $this->api('GET', "payroll/runs/{$run['id']}/results/{$rows['E2']['id']}")->assertOk()->json('data.totals');
        // the same deduction as before: 50% of the installment of 1,000,000
        $this->assertSame(['500000', '500000'], [$totals['loan'], $totals['loanCo']]);
    }

    public function test_a_type_without_subsidy_is_the_whole_loan_and_the_installment_is_checked_against_the_employee_part(): void
    {
        $t = $this->loan('E1', 'L01', '7319000', '10');
        $this->assertSame('100', (string) json_decode((string) DB::connection('hris')->table('transactions')->where('id', $t)->value('data'), true)['employee_share']);
        $this->assertSame(['7319000', '731900'], [$this->loanOf('E1', '2026-09')['total'], $this->loanOf('E1', '2026-09')['installment']]);
        // By Amount: more than the employee loan (5,000,000 of 10,000,000) is refused
        $this->api('POST', 'transactions', ['type' => '/employee_loan', 'employee_no' => 'E2', 'request_id' => (string) Str::uuid(),
            'data' => ['loan_type' => 'L05', 'effective_date' => '2026-09-01', 'total' => '10000000', 'loan_by' => 'By Amount', 'amount_per_month' => '6000000']])
            ->assertStatus(422)->assertJsonValidationErrors('amount_per_month');
    }

    public function test_loan_states_open_and_closed(): void
    {
        $this->loan('E1', 'L01', '1000000', '2');
        $this->loan('E2', 'L01', '3000000', '10');
        $page = fn (string $state, string $p) => $this->api('GET', "payroll/loans?state=$state&period=$p&page=1&limit=25")->assertOk()->json('data');
        // October: the loan of E1 (2 months) is paid off; E2 runs
        $this->assertSame(['E2'], array_column($page('open', '2026-10')['rows'], 'employee_no'));
        $this->assertSame(['E1'], array_column($page('closed', '2026-10')['rows'], 'employee_no'));
        $this->assertSame(1, $page('closed', '2026-10')['total']);
        // September: both still have a balance
        $this->assertSame(2, $page('open', '2026-09')['total']);
        $this->assertSame(0, $page('closed', '2026-09')['total']);
        $this->api('GET', 'payroll/loans?state=other&period=2026-10&page=1')->assertStatus(422);
    }

    public function test_a_loan_type_stays_editable_in_a_processed_month_unless_it_changes_the_split_of_a_running_older_loan(): void
    {
        $db = DB::connection('hris');
        $db->table('master_records')->where('collection', '/tipe_pinjaman')->get()->each(fn ($m) => $db->table('master_records')->where('id', $m->id)
            ->update(['data' => json_encode(['kode' => $m->record_key, 'nama' => 'Type '.$m->record_key, 'kode_grup_tipe_pinjaman' => 'PER'] + (json_decode($m->data, true) ?: []) + ['subsidi_perusahaan' => '0', 'porsi_karyawan' => '100'])]));
        $this->loan('E1', 'L05', '10000000', '10');
        // a loan of L01 as saved before USER DECISION C (no employee_share): the payroll splits it by its loan type
        $t = $this->loan('E2', 'L01', '3000000', '10');
        $data = json_decode((string) $db->table('transactions')->where('id', $t)->value('data'), true);
        unset($data['employee_share']);
        $db->table('transactions')->where('id', $t)->update(['data' => json_encode($data)]);
        $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => '2026-09', 'companies' => ['O01']])->assertOk();
        $id = fn (string $k) => (int) $db->table('master_records')->where('collection', '/tipe_pinjaman')->where('record_key', $k)->value('id');
        $put = fn (string $k, array $d) => $this->api('PUT', 'masters/'.$id($k), ['version' => (int) $db->table('master_records')->where('id', $id($k))->value('version') ?: 1, 'status' => 'Active', 'data' => $d]);
        // a new loan type: no loan uses it, so it is free
        $this->api('POST', 'masters', ['collection' => '/tipe_pinjaman', 'data' => ['kode' => 'L99', 'nama' => 'Test', 'kode_grup_tipe_pinjaman' => 'PER', 'subsidi_perusahaan' => '70', 'porsi_karyawan' => '30']])->assertStatus(201);
        // the split of L05: its loan keeps its own share, so the payroll does not change
        $put('L05', ['subsidi_perusahaan' => '70', 'porsi_karyawan' => '30'])->assertOk();
        // the name of L01: the payroll does not read it
        $put('L01', ['nama' => 'Renamed'])->assertOk();
        // the split of L01 changes the deduction of the running older loan of September: refused
        $put('L01', ['subsidi_perusahaan' => '50', 'porsi_karyawan' => '50'])->assertStatus(409)->assertJson(['code' => 'PAYROLL_PROCESSED']);
    }

    public function test_the_deductions_of_the_slip_are_in_the_order_of_their_codes(): void
    {
        $slip = PayrollService::slip('Salary', ['basic' => '10000000', 'comp' => [['D10', '-50000']], 'tk' => ['jhtE' => '200000', 'jpE' => '100000', 'jkk' => '24000', 'jkm' => '30000', 'jpC' => '200000', 'jhtC' => '370000'],
            'kesE' => '100000', 'kesC' => '400000', 'pph' => '300000', 'loan' => '700000', 'loans' => ['D02' => '200000', 'D01' => '500000']]);
        $ded = array_values(array_map(fn ($r) => $r[0], array_filter($slip, fn ($r) => in_array($r[1], ['Deduction', 'Tax'], true))));
        $sorted = $ded;
        natsort($sorted);
        $this->assertSame(array_values($sorted), $ded);
        $this->assertSame('D01', $ded[0]);
        // incomes first, employer parts last
        $this->assertSame('Income', $slip[0][1]);
        $this->assertSame('Employer', end($slip)[1]);
    }
}
