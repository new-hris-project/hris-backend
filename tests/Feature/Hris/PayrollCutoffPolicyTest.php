<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\Payroll\Rules;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;

/**
 * Payroll Policy "Proration & Cut-off" (the user, 17-12-2026): with cut-off day 23 someone who joins on 21-12 is paid in December
 * (prorated 11/31); on or after the 23rd he is paid in January with the December days added. All data in these tests is fictional.
 */
class PayrollCutoffPolicyTest extends HrisTestCase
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

    private function deferredAndShare(string $period): array
    {
        return collect($this->api('GET', "payroll/rule-check?period=$period")->assertOk()->json('data.rows'))->keyBy('employee_no')
            ->map(fn ($r) => [$r['deferred'], Q::text(Q::n($r['share'])), Q::text(Q::n($r['carry']))])->all();
    }

    public function test_cut_off_day_23_of_the_payroll_policy_pays_a_join_on_the_21st_in_december(): void
    {
        $this->master('/policy', 'pay', ['cutoff' => '23', 'prorate' => 'Calendar days', 'defer_leave' => 'Paid next month']);
        $this->employee('E21', '10000000', ['join_date' => '2026-12-21']);
        $this->employee('E23', '10000000', ['join_date' => '2026-12-23']);
        $this->employee('E24', '10000000', ['join_date' => '2026-12-24']);
        $this->employee('OLD');
        // Generate without a cut-off date = the cut-off of the Payroll Policy
        $this->generate('2026-12')->assertOk();
        $rows = $this->deferredAndShare('2026-12');
        // joined on the 21st, before the 23rd: in December, 11 of 31 days
        $this->assertSame([false, Q::text(Q::div(11, 31)), '0'], $rows['E21']);
        // on or after the 23rd: not in December
        foreach (['E23', 'E24'] as $no) {
            $this->assertFalse(isset($rows[$no]) && $rows[$no][0] === false, "$no must not be paid in December");
        }
        $this->assertSame([false, '1', '0'], $rows['OLD']);
        // January: the December days come with the full January (23-31 = 9 days, 24-31 = 8 days); the 21st was paid in December
        $rules = new Rules(['cutoff' => 23] + config('hris.policy_default.pay'), []);
        $this->assertTrue($rules->plan('2026-12-23', null, '2026-12')['deferred']);
        $this->assertTrue($rules->plan('2026-12-24', null, '2026-12')['deferred']);
        $this->assertFalse($rules->plan('2026-12-21', null, '2026-12')['deferred']);
        $this->assertSame(Q::text(Q::div(9, 31)), Q::text($rules->plan('2026-12-23', null, '2027-01')['carry']));
        $this->assertSame(Q::text(Q::div(8, 31)), Q::text($rules->plan('2026-12-24', null, '2027-01')['carry']));
        $this->assertSame('1', Q::text($rules->plan('2026-12-23', null, '2027-01')['now']));
        $this->assertSame('0', Q::text($rules->plan('2026-12-21', null, '2027-01')['carry']));
    }

    public function test_a_cut_off_date_given_at_generate_replaces_the_policy_for_that_month(): void
    {
        $this->master('/policy', 'pay', ['cutoff' => '23', 'prorate' => 'Calendar days', 'defer_leave' => 'Paid next month']);
        $this->employee('E21', '10000000', ['join_date' => '2026-12-21']);
        $this->employee('OLD');
        // a date at Generate: who joins after the 15th is paid next month, whatever the policy says
        $this->generate('2026-12', ['cutoff' => '2026-12-15'])->assertOk();
        $rows = $this->deferredAndShare('2026-12');
        $this->assertFalse(isset($rows['E21']) && $rows['E21'][0] === false);
    }

    public function test_after_ungenerate_generate_without_a_date_follows_the_policy_again(): void
    {
        $this->master('/policy', 'pay', ['cutoff' => '23', 'prorate' => 'Calendar days', 'defer_leave' => 'Paid next month']);
        $this->employee('E21', '10000000', ['join_date' => '2026-12-21']);
        $this->employee('OLD');
        $run = (int) $this->generate('2026-12', ['cutoff' => '2026-12-13'])->assertOk()->json('data.id');
        // a calculated month keeps its date when Generate gives none (a later batch or a new employee)
        $this->generate('2026-12')->assertOk();
        $this->assertSame('2026-12-13', substr((string) DB::connection('hris')->table('payroll_runs')->where('id', $run)->value('cutoff_date'), 0, 10));
        $version = (int) DB::connection('hris')->table('payroll_runs')->where('id', $run)->value('version');
        $this->api('POST', "payroll/runs/$run/ungenerate", ['version' => $version])->assertOk();
        // ungenerated, then Generate with an empty date: the Payroll Policy (day 23) again, so the 21st is paid in December
        $this->generate('2026-12')->assertOk();
        $this->assertNull(DB::connection('hris')->table('payroll_runs')->where('id', $run)->value('cutoff_date'));
        $this->assertSame([false, Q::text(Q::div(11, 31)), '0'], $this->deferredAndShare('2026-12')['E21']);
    }
}
