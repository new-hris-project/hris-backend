<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;

/**
 * Display PPh-21 Detail (UAT A11, 14-12-2026): the KPP of a month is the KPP the payroll result used, else the KPP in force
 * in that month, never a later KPP; a year with more than one KPP says so. All people, numbers and amounts are fictional.
 */
class PphDisplayKppTest extends HrisTestCase
{
    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['KA' => 'Kpp A', 'KB' => 'Kpp B'] as $key => $name) {
            DB::connection('hris')->table('master_records')->insert(['collection' => '/kpp', 'record_key' => $key, 'name' => $name, 'status' => 'Active',
                'data' => json_encode(['nama' => $name]), 'created_at' => HrisTime::now()]);
        }
        $this->person('E1');
        $this->id = (int) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('id');
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function kpp(string $code, string $from): void
    {
        DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $this->id, 'type' => 'KPP', 'code' => $code, 'is_active' => true, 'effective_from' => $from, 'created_at' => HrisTime::now()]);
    }

    private function postSalary(string $period, array $totals = []): void
    {
        $db = DB::connection('hris');
        $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => $period, 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $this->id, 'status' => 'Posted', 'created_at' => HrisTime::now(),
            'totals_encrypted' => app(SalaryVault::class)->seal(SalaryVault::purpose('payroll_results.totals', $this->id), json_encode($totals + ['basic' => 1000, 'bruto' => 1000, 'pph' => 0]))]);
    }

    public function test_kpp_a_until_july_and_kpp_b_from_august(): void
    {
        $this->kpp('KA', '2026-01-01');
        $this->kpp('KB', '2026-08-01');
        foreach (range(1, 9) as $m) {
            $this->postSalary(sprintf('2026-%02d', $m));
        }
        $d = $this->api('GET', 'pph/detail?employee=E1&year=2026')->assertOk();
        $kpp = array_column($d->json('data.months'), 'kpp', 'p');
        $this->assertSame(array_fill_keys(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07'], 'KA') + ['2026-08' => 'KB', '2026-09' => 'KB'], $kpp);
        $this->assertSame(['Kpp A', 'Kpp B'], array_values(array_unique(array_column($d->json('data.months'), 'kpp_name'))));
        // the header is the current KPP and the year has two
        $this->assertSame(['KB', true], [$d->json('data.info.kpp'), $d->json('data.info.kpp_multi')]);
        $this->assertSame([['code' => 'KA', 'name' => 'Kpp A'], ['code' => 'KB', 'name' => 'Kpp B']], $d->json('data.info.kpps'));
    }

    public function test_a_month_before_any_kpp_record_is_blank_and_the_saved_kpp_of_the_result_counts(): void
    {
        $this->kpp('KB', '2026-08-01');
        $this->postSalary('2026-06');
        // the result of July saved the KPP it used: that one is shown, not the assignment
        $this->postSalary('2026-07', ['kpp' => 'KA']);
        $this->postSalary('2026-08');
        $d = $this->api('GET', 'pph/detail?employee=E1&year=2026')->assertOk();
        $this->assertSame(['2026-06' => '', '2026-07' => 'KA', '2026-08' => 'KB'], array_column($d->json('data.months'), 'kpp', 'p'));
        $this->assertTrue($d->json('data.info.kpp_multi'));
    }

    public function test_one_kpp_in_the_year_is_not_multi(): void
    {
        $this->kpp('KA', '2020-01-01');
        $this->postSalary('2026-01');
        $this->postSalary('2026-02');
        $d = $this->api('GET', 'pph/detail?employee=E1&year=2026')->assertOk();
        $this->assertSame([false, 'KA'], [$d->json('data.info.kpp_multi'), $d->json('data.info.kpp')]);
    }
}
