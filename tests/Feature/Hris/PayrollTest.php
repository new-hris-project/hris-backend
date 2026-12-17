<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\PayrollMonthLock;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SalaryStore;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** All people, numbers and amounts in these tests are fictional. */
class PayrollTest extends HrisTestCase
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

    private function act(int $run, string $action, array $more = [])
    {
        $version = (int) DB::connection('hris')->table('payroll_runs')->where('id', $run)->value('version');

        return $this->api('POST', "payroll/runs/$run/$action", $more + ['version' => $version]);
    }

    private function rows(int $run): array
    {
        return array_column($this->api('GET', "payroll/runs/$run/results")->assertOk()->json('data.rows'), null, 'employee_no');
    }

    private function income(int $employee, string $amount, string $item = 'I12', string $period = '2026-11'): int
    {
        $no = DB::connection('hris')->table('employees')->where('id', $employee)->value('employee_no');
        $id = $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => $period, 'kode_komponen_gaji' => $item, 'upah' => $amount]])->assertStatus(201)->json('data.id');
        foreach (['approve' => 1, 'post' => 2] as $action => $version) {
            $this->api('POST', "transactions/$id/$action", ['version' => $version])->assertOk();
        }

        return $id;
    }

    public function test_a_salary_month_can_have_its_own_cut_off_date(): void
    {
        // normally the 15th; some months use another date, given at Generate (the user, 12-12-2026)
        $this->employee('E1', '10000000', ['join_date' => '2026-11-18']);
        $this->employee('E2');
        $this->generate('2026-11', ['cutoff' => '2026-12-15'])->assertStatus(422)->assertJsonPath('code', 'CUTOFF');
        $this->generate()->assertOk();
        $deferred = fn () => collect($this->api('GET', 'payroll/rule-check?period=2026-11')->assertOk()->json('data.rows'))->keyBy('employee_no')['E1']['deferred'] ?? null;
        // joined after the 15th: not paid in November (no result or a deferred one)
        $this->assertNotSame(false, $deferred());
        $this->generate('2026-11', ['cutoff' => '2026-11-20'])->assertStatus(409)->assertJsonPath('code', 'CUTOFF');
        $this->act(DB::connection('hris')->table('payroll_runs')->where('type', 'Salary')->value('id'), 'ungenerate')->assertOk();
        $this->generate('2026-11', ['cutoff' => '2026-11-20'])->assertOk();
        $this->assertFalse($deferred());
        $this->assertSame('2026-11-20', substr((string) DB::connection('hris')->table('payroll_runs')->where('type', 'Salary')->value('cutoff_date'), 0, 10));
    }

    public function test_the_monthly_salary_editor_changes_one_employee_without_ungenerate(): void
    {
        // the user, 14-12-2026: edit one employee in the pop-up of Monthly Salary, no ungenerate; Save calculates him again
        $a = $this->employee('E1');
        $this->employee('E2');
        $run = (int) $this->generate()->assertOk()->json('data.id');
        $db = DB::connection('hris');
        $net = fn (int $e) => $db->table('payroll_results')->where('employee_id', $e)->where('status', '<>', 'Replaced')->get(['status', 'totals_encrypted'])->map(fn ($r) => $r->status)->all();
        $post = function (string $text) {
            $id = $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
                'data' => ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '500000', 'deskripsi' => $text]])->assertStatus(201)->json('data.id');
            $this->api('POST', "transactions/$id/approve", ['version' => 1])->assertOk();

            return $this->api('POST', "transactions/$id/post", ['version' => 2]);
        };
        // another source is still refused while the month is processed
        $post('Upload')->assertStatus(409)->assertJsonPath('code', 'PAYROLL_PROCESSED');
        // the editor may post it; recalculate keeps the result Processed and takes the new item
        $post('Monthly Salary Editor')->assertOk();
        $this->act($run, 'recalculate', ['employees' => [$a]])->assertOk();
        $this->assertSame(['Processed'], $net($a));
        $this->assertSame('500000', (string) Q::n(collect($this->rows($run)['E1']['slip'] ?? $this->api('GET', "payroll/runs/$run/results/".$db->table('payroll_results')->where('employee_id', $a)->where('status', 'Processed')->value('id'))->json('data.slip'))->firstWhere('item', 'I12')['amount'] ?? 0));
        // a second Save: the editor takes its record back (with a reason) and posts the new amount, still without ungenerate
        $old = (int) $db->table('transactions')->where('type', '/ScreenSalaryAdjustment')->where('status', 'Posted')->value('id');
        foreach (['unpost', 'unapprove', 'cancel'] as $action) {
            $this->api('POST', "transactions/$old/$action", ['version' => (int) $db->table('transactions')->where('id', $old)->value('version'), 'reason' => 'Changed in Monthly Salary Editor'])->assertOk();
        }
        $id = $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '700000', 'deskripsi' => 'Monthly Salary Editor']])->assertStatus(201)->json('data.id');
        $this->api('POST', "transactions/$id/approve", ['version' => 1])->assertOk();
        $this->api('POST', "transactions/$id/post", ['version' => 2])->assertOk();
        $this->act($run, 'recalculate', ['employees' => [$a]])->assertOk();
        $slip = $this->api('GET', "payroll/runs/$run/results/".$db->table('payroll_results')->where('employee_id', $a)->where('status', 'Processed')->value('id'))->json('data.slip');
        $this->assertSame('700000', (string) Q::n(collect($slip)->firstWhere('item', 'I12')['amount'] ?? 0));
        // a posted month stays locked, also for the editor; recalculate only takes Processed results
        $this->act($run, 'post', ['employees' => [$a]])->assertOk();
        $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '100000', 'deskripsi' => 'Monthly Salary Editor']])->assertStatus(422);
        $this->act($run, 'recalculate', ['employees' => [$a]])->assertStatus(422);
        // ungenerate cancels the changes of the editor: a new Generate starts from the data again (the user, 14-12-2026)
        $this->act($run, 'unpost', ['employees' => [$a]])->assertOk();
        $this->act($run, 'ungenerate', ['employees' => [$a]])->assertOk();
        // only the records of the editor: the uploaded record (still Approved, refused at Post above) is not touched
        $this->assertSame(['Approved'], $db->table('transactions')->where('type', '/ScreenSalaryAdjustment')->where('employee_id', $a)->whereIn('status', ['Open', 'Approved', 'Posted'])->pluck('status')->all());
        $this->generate('2026-11', ['employees' => ['E1']])->assertOk();
        $slip = $this->api('GET', "payroll/runs/$run/results/".$db->table('payroll_results')->where('employee_id', $a)->where('status', 'Processed')->value('id'))->json('data.slip');
        $this->assertNull(collect($slip)->firstWhere('item', 'I12'));
    }


    public function test_an_employee_without_salary_data_is_not_processed(): void
    {
        // no basic salary and no posted Salary Decision: not processed, shown in the errors (the user, 12-12-2026)
        $this->employee('E1');
        $none = $this->employee('E2', '0');
        $errors = collect($this->generate()->assertOk()->json('data.errors'))->keyBy('employee_no');
        $this->assertSame(PayrollService::NO_SALARY, $errors['E2']['message'] ?? null);
        $this->assertFalse(DB::connection('hris')->table('payroll_results')->where('employee_id', $none)->exists());
        $this->assertTrue(DB::connection('hris')->table('payroll_results')->where('employee_id', '<>', $none)->exists());
    }

    public function test_a_salary_decision_with_basic_0_and_an_allowance_is_accepted_and_processed(): void
    {
        // the user, 12-12-2026: trainees and interns have basic 0 and an allowance; only an employee without any SK is not processed
        $this->employee('E1');
        $trainee = $this->employee('E3', '0');
        $this->master('/komponen_gaji', 'T01', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $sk = fn (string $basic) => $this->api('POST', 'transactions', ['type' => '/trn_personal_salary', 'employee_no' => 'E3', 'request_id' => (string) Str::uuid(),
            'data' => ['tanggal_efektif' => '2026-11-01', 'upah_baru' => $basic, 'sk_items' => '{"T01":"2500000"}']]);
        $sk('-1')->assertStatus(422)->assertJsonPath('errors.upah_baru.0', 'Use an amount of 0 or more, with at most 2 decimals.');
        $id = $sk('0')->assertStatus(201)->json('data.id');
        foreach (['approve', 'post'] as $step) {
            $this->api('POST', "transactions/$id/$step", ['version' => (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version')])->assertOk();
        }
        $errors = collect($this->generate()->assertOk()->json('data.errors'))->keyBy('employee_no');
        $this->assertArrayNotHasKey('E3', $errors->all());
        $this->assertTrue(DB::connection('hris')->table('payroll_results')->where('employee_id', $trainee)->exists());
    }

    public function test_an_individual_item_whose_upload_replaces_it_is_paid_from_the_salary_decision_unless_uploaded(): void
    {
        // Premi Muatan (the user, 13-12-2026): the current amount comes from Individual Salary Changes; an upload of a month replaces it
        $this->employee('E1');
        $this->master('/komponen_gaji', 'I32', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'type' => 'Non Upah', 'upload_replaces' => 'Yes']);
        $id = $this->api('POST', 'transactions', ['type' => '/trn_personal_salary', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['tanggal_efektif' => '2026-11-01', 'upah_baru' => '10000000', 'sk_items' => '{"I32":"2000000"}']])->assertStatus(201)->json('data.id');
        foreach (['approve', 'post'] as $step) {
            $this->api('POST', "transactions/$id/$step", ['version' => (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version')])->assertOk();
        }
        $item = function (int $run) {
            $row = $this->rows($run)['E1'];

            return collect($this->api('GET', "payroll/runs/$run/results/{$row['id']}")->assertOk()->json('data.slip'))->where('item', 'I32')->sum(fn ($s) => (int) $s['amount']);
        };
        $run = $this->generate()->assertOk()->json('data.id');
        $this->assertSame(2000000, $item($run));
        $this->act($run, 'ungenerate')->assertOk();
        // O-30 (17-12-2026): an Individual item is no longer uploaded, also not with Monthly Upload Replaces = Yes
        $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-11', 'kode_komponen_gaji' => 'I32', 'upah' => '1500000']])->assertStatus(422)
            ->assertJsonPath('errors.kode_komponen_gaji.0', 'I32 is an Individual item: change it with Individual Salary Changes.');
        // an upload posted before keeps replacing it: the decision keeps the current 2.000.000 for the next months
        $this->master('/komponen_gaji', 'I32', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'type' => 'Non Upah']);
        $this->income(DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('id'), '1500000', 'I32');
        $this->master('/komponen_gaji', 'I32', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'type' => 'Non Upah', 'upload_replaces' => 'Yes']);
        $this->assertSame(1500000, $item($this->generate()->assertOk()->json('data.id')));
        $this->assertSame(2000000, $item($this->generate('2026-12')->assertOk()->json('data.id')));
        // the THR tax of the month takes the month without its upload items (the user, 13-12-2026: "Ya, tanpa upload")
        $eid = (int) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('id');
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load([$eid], '2026');
        $engine = new \App\Services\Hris\Payroll\Engine($data);
        $full = $engine->monthBruto($eid, '2026-11');
        $this->assertSame((string) Q::n($full)->minus(1500000), (string) Q::n($engine->monthBruto($eid, '2026-11', true)));
    }

    public function test_the_rule_check_shows_each_calculated_employee_of_the_month(): void
    {
        $this->employee('E1');
        $this->api('GET', 'payroll/rule-check?period=2026-11')->assertOk()->assertJsonPath('data.rows', []);
        $this->generate()->assertOk();
        $rows = collect($this->api('GET', 'payroll/rule-check?period=2026-11')->assertOk()->json('data.rows'))->keyBy('employee_no');
        $this->assertSame(['1', '0', false], [$rows['E1']['share'], $rows['E1']['carry'], $rows['E1']['deferred']]);
        $this->api('GET', 'payroll/rule-check?period=2026-13')->assertStatus(422);
    }

    public function test_the_rule_check_loads_only_the_employees_of_the_month(): void
    {
        // load test 13-12-2026: all 19,214 employees were loaded for 3,198 results (18 s, 718 MB)
        $in = $this->employee('E1');
        $this->employee('E2', '10000000', ['employment_status' => 'Inactive', 'join_date' => '2015-01-01', 'resign_date' => '2018-01-31']);
        $this->generate()->assertOk();
        $data = app(\App\Services\Hris\Payroll\PayrollData::class);
        $this->app->instance(\App\Services\Hris\Payroll\PayrollData::class, $data);
        $rows = $this->api('GET', 'payroll/rule-check?period=2026-11')->assertOk()->json('data.rows');
        $this->assertSame(['E1'], array_column($rows, 'employee_no'));
        $this->assertSame([$in], array_keys((new \ReflectionProperty($data, 'employees'))->getValue($data)));
    }

    public function test_a_large_payroll_is_posted_in_parts_and_the_home_follows_each_change(): void
    {
        config(['hris.payroll_part' => 1]);
        $a = $this->employee('E1');
        $b = $this->employee('E2', '5000000');
        $run = $this->generate()->assertOk()->json('data.id');
        $this->act($run, 'post')->assertStatus(422)->assertJson(['code' => 'IN_PARTS']);
        $this->act($run, 'post', ['employees' => [$a, $b]])->assertStatus(422);
        $home = fn () => $this->api('GET', 'dashboard')->assertOk()->json('data.payroll.2026-11');
        $gross = array_map(fn ($r) => (int) $r['gross'], $this->rows($run));

        $this->act($run, 'post', ['employees' => [$a]])->assertOk();
        $this->assertEquals($gross['E1'], $home());
        // the second time it comes from the sealed copy: the same total
        $this->assertEquals($gross['E1'], $home());
        $this->act($run, 'post', ['employees' => [$b]])->assertOk();
        $this->assertEquals($gross['E1'] + $gross['E2'], $home());
        $this->act($run, 'unpost', ['employees' => [$a]])->assertOk();
        $this->assertEquals($gross['E2'], $home());
    }

    public function test_a_month_from_generate_to_payment_and_back(): void
    {
        $a = $this->employee('E1');
        $this->employee('E2', '5000000');
        $income = $this->income($a, '7319555');
        $r = $this->generate()->assertOk()->assertJsonPath('data.employees', 2);
        $run = $r->json('data.id');
        // 10.000.000 + 7.319.555, health 4% + 1%, JKK 54.000 + JKM 30.000, JHT 200.000, JP 100.000, TER A 5%
        $row = $this->rows($run)['E1'];
        $this->assertSame(['17319555', '890178', '16029377', 'Processed'], [$row['gross'], $row['tax'], $row['net'], $row['status']]);
        $slip = $this->api('GET', "payroll/runs/$run/results/{$row['id']}")->assertOk()->json('data.slip');
        $sum = fn (array $kinds) => array_sum(array_map(fn ($s) => in_array($s['kind'], $kinds, true) ? (int) $s['amount'] : 0, $slip));
        $this->assertSame(16029377, $sum(['Income']) - $sum(['Deduction', 'Tax']));

        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertStatus(409);
        $this->act($run, 'post', ['employees' => [$a]])->assertOk()->assertJsonPath('data.status', 'Processed');
        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertStatus(409);
        $this->act($run, 'post')->assertOk()->assertJsonPath('data.status', 'Posted')->assertJsonPath('data.employees', 1);
        // a transaction that the payroll used cannot be unposted
        $this->api('POST', "transactions/$income/unpost", ['version' => 3, 'reason' => 'x'])->assertStatus(409)->assertJson(['message' => 'Payroll 2026-11 is already posted. Unpost that payroll first.']);
        $this->act($run, 'ungenerate')->assertStatus(409)->assertJson(['code' => 'POSTED']);
        // Generate again keeps the posted results
        $before = DB::connection('hris')->table('payroll_results')->count();
        $this->generate()->assertStatus(409)->assertJson(['code' => 'POSTED']);
        $this->assertSame($before, DB::connection('hris')->table('payroll_results')->count());

        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertOk()->assertJsonPath('data.status', 'Transferred');
        $this->generate()->assertStatus(409);
        $this->act($run, 'unpost')->assertStatus(409);
        $this->api('GET', "payroll/runs/$run/bank-file")->assertStatus(409);
        $this->act($run, 'pay', ['date' => '2026-11-26'])->assertOk()->assertJsonPath('data.status', 'Paid');
        $file = $this->api('GET', "payroll/runs/$run/bank-file")->assertOk()->json('data');
        $this->assertSame([['E1', 'Transfer', self::ACCOUNT.$a, '16029377']], array_map(fn ($x) => [$x['employee_no'], $x['method'], $x['account'], $x['amount']], array_slice($file, 0, 1)));
        $this->act($run, 'cancel-transfer')->assertStatus(409);
        $this->act($run, 'cancel-payment')->assertOk();
        $this->act($run, 'cancel-transfer')->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->act($run, 'transfer', ['date' => '2026-11-27'])->assertOk();
        $this->assertEquals(['Canceled' => 2, 'Prepared' => 2], DB::connection('hris')->table('payroll_payments')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all());
        $this->act($run, 'cancel-transfer')->assertOk();

        // after unposting the month is still processed: the data it used stays locked until it is ungenerated (payroll month
        // lock, the user 11-12-2026); then the new data counts
        $this->act($run, 'unpost')->assertOk()->assertJsonPath('data.status', 'Processed');
        $this->api('POST', "transactions/$income/unpost", ['version' => 3, 'reason' => 'x'])->assertStatus(409)->assertJson(['code' => 'BLOCKED']);
        $this->assertSame('17319555', $this->rows($run)['E1']['gross']);
        $this->act($run, 'ungenerate')->assertOk();
        $this->api('POST', "transactions/$income/unpost", ['version' => 3, 'reason' => 'x'])->assertOk();
        $run = $this->generate()->assertOk()->json('data.id');
        $this->act($run, 'post')->assertOk();
        $this->assertSame('10000000', $this->rows($run)['E1']['gross']);

        $raw = '';
        foreach (['payroll_runs', 'payroll_results', 'payroll_result_lines', 'payroll_payments', 'audit_logs'] as $t) {
            $raw .= json_encode(DB::connection('hris')->table($t)->get());
        }
        foreach (['7319555', '17319555', '16029377', self::ACCOUNT] as $plain) {
            $this->assertStringNotContainsString($plain, $raw);
        }
        app(SalaryStore::class)->check(DB::connection('hris'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_an_inactive_account_holds_the_salary_until_it_is_paid_alone(): void
    {
        // Employee Bank Account as in Blue (the user, 04-12-2026): making the account inactive holds the salary
        $this->employee('E1');
        $b = $this->employee('E2', '5000000');
        DB::connection('hris')->table('employee_bank_accounts')->where('employee_id', $b)->update(['is_active' => false]);
        $this->assertSame(['E1'], array_column($this->api('GET', 'bank-accounts', ['has' => 'yes'])->assertOk()->json('data.rows'), 'employee_no'));
        $no = $this->api('GET', 'bank-accounts', ['has' => 'no'])->assertOk()->json('data');
        $this->assertSame([1, 'E2', 'Held (inactive)', 1], [$no['total'], $no['rows'][0]['employee_no'], $no['rows'][0]['state'], $no['rows'][0]['accounts']]);

        $run = $this->generate()->json('data.id');
        $this->act($run, 'post')->assertOk();
        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertOk();
        $this->act($run, 'pay', ['date' => '2026-11-26'])->assertOk()->assertJsonPath('data.employees', 1);
        $this->assertSame(['E1'], array_column($this->api('GET', "payroll/runs/$run/bank-file")->assertOk()->json('data'), 'employee_no'));
        [$u] = $this->api('GET', "payroll/runs/$run/unpaid")->assertOk()->json('data');
        $this->assertSame(['E2', 'Not paid', 'Account inactive (salary held)', false], [$u['employee_no'], $u['status'], $u['reason'], $u['can_pay']]);
        $this->api('POST', 'payroll/payments/'.$u['id'].'/pay', ['version' => $u['version'], 'date' => '2026-12-05'])->assertStatus(409)->assertJsonPath('code', 'NO_ACCOUNT');

        DB::connection('hris')->table('employee_bank_accounts')->where('employee_id', $b)->update(['is_active' => true]);
        $this->assertTrue($this->api('GET', "payroll/runs/$run/unpaid")->json('data.0.can_pay'));
        $this->api('POST', 'payroll/payments/'.$u['id'].'/pay', ['version' => $u['version'], 'date' => '2026-12-05'])->assertOk()->assertJsonPath('data.status', 'Paid');
        $this->assertSame([], $this->api('GET', "payroll/runs/$run/unpaid")->json('data'));
        $this->assertSame([['E1', '2026-11-26'], ['E2', '2026-12-05']], array_map(fn ($x) => [$x['employee_no'], $x['payment_date']], $this->api('GET', "payroll/runs/$run/bank-file")->json('data')));
        $this->act($run, 'cancel-payment')->assertOk();
        $this->assertSame(['Prepared'], DB::connection('hris')->table('payroll_payments')->distinct()->pluck('status')->all());
    }

    public function test_upah_and_non_upah_are_transferred_and_paid_on_their_own(): void
    {
        $this->master('/komponen_gaji', 'I12', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'type' => 'Non Upah']);
        $a = $this->employee('E1');
        $this->employee('E2', '5000000');
        $this->income($a, '7319555');
        $run = $this->generate()->assertOk()->json('data.id');
        $this->act($run, 'post')->assertOk();
        $paid = fn (string $part) => array_map(fn ($x) => [$x['employee_no'], $x['amount']], $this->api('GET', "payroll/runs/$run/bank-file?part=".urlencode($part))->assertOk()->json('data'));

        // Non Upah comes after Upah; Upah closes the month
        $this->act($run, 'transfer', ['date' => '2026-12-01', 'part' => 'Non Upah'])->assertStatus(409);
        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertOk()->assertJsonPath('data.status', 'Transferred')->assertJsonPath('data.employees', 2);
        $this->generate()->assertStatus(409);
        $this->act($run, 'transfer', ['date' => '2026-12-01', 'part' => 'Non Upah'])->assertOk()->assertJsonPath('data.employees', 1);
        $this->act($run, 'transfer', ['date' => '2026-12-01', 'part' => 'Non Upah'])->assertStatus(409);
        $this->act($run, 'cancel-transfer')->assertStatus(409);
        $this->act($run, 'pay', ['date' => '2026-12-01', 'part' => 'Non Upah'])->assertOk()->assertJsonPath('data.status', 'Transferred');
        $this->assertSame([['E1', '7319555']], $paid('Non Upah'));
        $this->api('GET', "payroll/runs/$run/bank-file")->assertStatus(409);
        $this->act($run, 'pay', ['date' => '2026-11-25'])->assertOk()->assertJsonPath('data.status', 'Paid');
        // 16.029.377 take home pay of E1 without the Non Upah; every deduction is in Upah
        $this->assertSame('8709822', $paid('Upah')[0][1]);
        $listed = $this->api('GET', 'payroll/runs?type=Salary')->assertOk()->json('data');
        $this->assertSame(['2026-12-01', '2026-12-01'], [collect($listed)->firstWhere('id', $run)['nu_transfer_date'], collect($listed)->firstWhere('id', $run)['nu_payment_date']]);

        // back in the opposite order
        $this->act($run, 'cancel-transfer', ['part' => 'Non Upah'])->assertStatus(409);
        $this->act($run, 'cancel-payment', ['part' => 'Non Upah'])->assertOk();
        $this->act($run, 'cancel-transfer', ['part' => 'Non Upah'])->assertOk();
        $this->act($run, 'cancel-payment')->assertOk();
        $this->act($run, 'cancel-transfer')->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame(3, DB::connection('hris')->table('payroll_payments')->where('status', 'Canceled')->count());
    }

    public function test_each_wage_type_of_the_month_is_paid_on_its_own_and_an_old_month_keeps_ik_inside_non_upah(): void
    {
        // the user, 16-12-2026: Upah, Non Upah and IK are wage types of the Monthly Salary (master /wage_type), each paid on its own
        $this->master('/komponen_gaji', 'I12', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'type' => 'NU']);
        $this->master('/komponen_gaji', 'I30', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'type' => 'IK']);
        $db = DB::connection('hris');
        $a = $this->employee('E1');
        $this->employee('E2', '5000000');
        $this->income($a, '7319555');
        $this->income($a, '1000000', 'I30');
        $run = $this->generate()->assertOk()->json('data.id');
        $this->act($run, 'post')->assertOk();
        $paid = fn (string $part) => array_map(fn ($x) => [$x['employee_no'], $x['amount'], $x['part']], $this->api('GET', "payroll/runs/$run/bank-file?part=".urlencode($part))->assertOk()->json('data'));
        $parts = fn () => array_map(fn ($p) => [$p['code'], $p['transfer_date'], $p['payment_date']], collect($this->api('GET', 'payroll/runs?type=Salary')->assertOk()->json('data'))->firstWhere('id', $run)['parts']);
        $this->assertSame([['UPAH', null, null], ['NU', null, null], ['IK', null, null]], $parts());

        // IK comes after the main type (Upah), as Non Upah; a type that is not of the month is refused
        $this->act($run, 'transfer', ['date' => '2026-12-01', 'part' => 'IK'])->assertStatus(409);
        $this->act($run, 'transfer', ['date' => '2026-12-01', 'part' => 'THR'])->assertStatus(422)->assertJsonPath('code', 'PART');
        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertOk()->assertJsonPath('data.employees', 2);
        $this->act($run, 'transfer', ['date' => '2026-11-28', 'part' => 'IK'])->assertOk()->assertJsonPath('data.employees', 1);
        $this->act($run, 'transfer', ['date' => '2026-12-01', 'part' => 'Non Upah'])->assertOk()->assertJsonPath('data.employees', 1);
        $this->act($run, 'cancel-transfer')->assertStatus(409)->assertJsonPath('message', 'Cancel the Non Upah and Insentif Kinerja transfer first.');
        $this->act($run, 'pay', ['date' => '2026-11-28', 'part' => 'IK'])->assertOk()->assertJsonPath('data.status', 'Transferred');
        $this->act($run, 'pay', ['date' => '2026-12-01', 'part' => 'NU'])->assertOk();
        $this->act($run, 'pay', ['date' => '2026-11-25'])->assertOk()->assertJsonPath('data.status', 'Paid');
        $this->assertSame([['UPAH', '2026-11-25', '2026-11-25'], ['NU', '2026-12-01', '2026-12-01'], ['IK', '2026-11-28', '2026-11-28']], $parts());
        $this->assertSame([['E1', '1000000', 'Insentif Kinerja']], $paid('IK'));
        $this->assertSame([['E1', '7319555', 'Non Upah']], $paid('NU'));
        // the three parts are the take home pay; every deduction is in Upah
        $upah = collect($paid('UPAH'))->firstWhere(0, 'E1')[1];
        $this->assertSame(Q::text(Q::n($this->rows($run)['E1']['net'])), Q::text(Q::add($upah, '7319555', '1000000')));
        $this->assertSame(['IK' => 'Paid', 'NU' => 'Paid', 'UPAH' => 'Paid'], collect($this->rows($run)['E1']['payment'])->sortKeys()->all());
        // the month keeps the items of its first transfer: a later change of the master does not move a paid amount
        $this->master('/komponen_gaji', 'I30', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'type' => 'NU']);
        \App\Services\Hris\Payroll\WageType::forget();
        $this->assertSame(['UPAH', 'NU', 'IK'], array_column($parts(), 0));

        // back in the opposite order
        foreach (['IK', 'NU'] as $p) {
            $this->act($run, 'cancel-payment', ['part' => $p])->assertOk();
            $this->act($run, 'cancel-transfer', ['part' => $p])->assertOk();
        }
        $this->act($run, 'cancel-payment')->assertOk();
        $this->act($run, 'cancel-transfer')->assertOk()->assertJsonPath('data.status', 'Posted');

        // a month made before the Wage Type master (the migration keeps Upah / Non Upah with I30 inside Non Upah): no IK payment,
        // Non Upah has both items, the numbers stay as they were
        $db->table('payroll_run_parts')->where('run_id', $run)->delete();
        $db->table('payroll_run_parts')->insert(['run_id' => $run, 'wage_type' => 'NU', 'items' => json_encode(['I12', 'I30']), 'created_at' => HrisTime::now()]);
        $this->assertSame([['UPAH', null, null], ['NU', null, null]], $parts());
        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertOk();
        $this->act($run, 'transfer', ['date' => '2026-12-01', 'part' => 'IK'])->assertStatus(422)->assertJsonPath('code', 'PART');
        $this->act($run, 'transfer', ['date' => '2026-12-01', 'part' => 'NU'])->assertOk()->assertJsonPath('data.employees', 1);
        $this->act($run, 'pay', ['date' => '2026-12-01', 'part' => 'NU'])->assertOk();
        $this->assertSame([['E1', '8319555', 'Non Upah']], $paid('NU'));
    }

    public function test_ungenerate_generate_again_and_employees_who_do_not_belong_any_more(): void
    {
        $a = $this->employee('E1');
        $b = $this->employee('E2');
        $this->employee('E3', '9000000', ['company_code' => 'J26']);
        $this->employee('E4', '9000000', ['join_date' => '2026-12-01']);
        $run = $this->generate()->assertJsonPath('data.employees', 2)->json('data.id');
        $this->act($run, 'ungenerate', ['employees' => [$a]])->assertOk()->assertJsonPath('data.employees', 1);
        $this->act($run, 'ungenerate', ['employees' => [$a]])->assertStatus(422);
        $this->assertSame(['E2'], array_keys($this->rows($run)));
        $this->generate('2026-11', ['employees' => ['E1']])->assertOk()->assertJsonPath('data.employees', 1);
        $this->assertSame(['E1', 'E2'], array_keys($this->rows($run)));
        $this->assertSame([1, 2], DB::connection('hris')->table('payroll_results')->where('employee_id', $a)->orderBy('revision')->pluck('revision')->all());
        // the other company does not touch these results
        $this->generate('2026-11', ['companies' => ['J26']])->assertOk()->assertJsonPath('data.employees', 1);
        $this->assertSame(['E1', 'E2', 'E3'], array_keys($this->rows($run)));
        // in parts: one employee at a time, until next is null
        $p1 = $this->generate('2026-11', ['companies' => ['O01', 'J26'], 'limit' => 2])->assertOk()->assertJsonPath('data.employees', 2)->json('data');
        $this->assertSame($b, $p1['next']);
        $p2 = $this->generate('2026-11', ['companies' => ['O01', 'J26'], 'limit' => 2, 'after' => $p1['next']])->assertOk()->assertJsonPath('data.employees', 1)->json('data');
        $this->assertNull($p2['next']);
        $this->assertSame(['E1', 'E2', 'E3'], array_keys($this->rows($run)));
        // left before the month: not posted by accident, and gone after Generate
        DB::connection('hris')->table('employees')->where('id', $b)->update(['employment_status' => 'Inactive', 'resign_date' => '2026-10-15']);
        $this->act($run, 'post')->assertStatus(409)->assertJson(['code' => 'NOT_ELIGIBLE']);
        $this->assertSame(0, DB::connection('hris')->table('payroll_results')->where('status', 'Posted')->count());
        $this->generate()->assertOk();
        $this->assertSame(['E1', 'E3'], array_keys($this->rows($run)));
        $this->act($run, 'post')->assertOk()->assertJsonPath('data.employees', 2)->assertJsonPath('data.status', 'Posted');
        // recorded history cannot be changed
        DB::connection('hris')->table('payroll_runs')->update(['is_historical' => true]);
        foreach (['unpost' => [], 'transfer' => ['date' => '2026-11-25'], 'ungenerate' => []] as $action => $more) {
            $this->act($run, $action, $more)->assertStatus(409)->assertJson(['code' => 'HISTORICAL']);
        }
        $this->generate()->assertStatus(409);
    }

    public function test_requests_at_the_same_time_make_one_result_and_one_payment(): void
    {
        $a = $this->employee('E1');
        $this->employee('E2');
        $body = ['type' => 'Salary', 'period' => '2026-11', 'companies' => ['O01']];
        $this->assertSame([200, 200, 200], $this->together(array_fill(0, 3, ['payroll/generate', $body])));
        $run = (int) DB::connection('hris')->table('payroll_runs')->value('id');
        $this->assertSame([1, 2], [DB::connection('hris')->table('payroll_runs')->count(), DB::connection('hris')->table('payroll_results')->where('status', '<>', 'Replaced')->count()]);
        $version = fn () => (int) DB::connection('hris')->table('payroll_runs')->value('version');
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ["payroll/runs/$run/post", ['version' => $version()]])));
        $this->assertSame(2, DB::connection('hris')->table('payroll_results')->where('status', 'Posted')->count());
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ["payroll/runs/$run/transfer", ['version' => $version(), 'date' => '2026-11-25']])));
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ["payroll/runs/$run/pay", ['version' => $version(), 'date' => '2026-11-25']])));
        $this->assertSame([2, 2], [DB::connection('hris')->table('payroll_payments')->count(), DB::connection('hris')->table('payroll_payments')->where('status', 'Paid')->count()]);
        // posting December while its income is unposted: never a posted payroll with an income that is not posted
        for ($i = 0; $i < 3; $i++) {
            $p = '2027-0'.($i + 1);
            $income = $this->income($a, '123456', 'I12', $p);
            $r = $this->generate($p)->json('data');
            $codes = $this->together([["payroll/runs/{$r['id']}/post", ['version' => $r['version']]], ["transactions/$income/unpost", ['version' => 3, 'reason' => 'x']]]);
            $status = DB::connection('hris')->table('transactions')->where('id', $income)->value('status');
            $result = DB::connection('hris')->table('payroll_results')->where('run_id', $r['id'])->where('employee_id', $a)->where('status', 'Posted')->first();
            $this->assertSame($status === 'Posted' ? [200, 409] : [200, 200], $codes);
            $this->assertSame($status === 'Posted' ? '10123456' : '10000000', app(PayrollService::class)->totals($result)['gross']);
        }
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_buttons_and_the_data_scope(): void
    {
        $this->employee('E1');
        $b = $this->employee('E2', '8000000', ['company_code' => 'J26']);
        $run = $this->generate('2026-11', ['companies' => ['O01', 'J26']])->assertJsonPath('data.employees', 2)->json('data.id');
        $g = $this->group('PAY', 'Ordinary', ['/payroll_process' => ['Add', 'Post']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('pay1', $g);
        $this->signIn('pay1')->assertOk();
        $this->assertSame(['E1'], array_keys($this->rows($run)));
        $this->api('GET', 'payroll/runs?type=Salary')->assertOk()->assertJsonPath('data.0.employees', 1);
        $other = DB::connection('hris')->table('payroll_results')->where('employee_id', $b)->value('id');
        $this->api('GET', "payroll/runs/$run/results/$other")->assertStatus(404);
        $this->generate('2026-11', ['companies' => ['O01', 'J26']])->assertOk()->assertJsonPath('data.employees', 1);
        $this->act($run, 'post', ['employees' => [$b]])->assertStatus(422);
        $this->act($run, 'post')->assertOk()->assertJsonPath('data.employees', 1)->assertJsonPath('data.status', 'Processed');
        $this->act($run, 'unpost')->assertStatus(403);
        $this->api('GET', 'payroll/runs?type=THR')->assertStatus(403);
        $this->api('GET', 'payroll/final')->assertStatus(403);
        $this->signIn('admin1')->assertOk();
        $this->act($run, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');
        // a step of the whole month needs access to everyone in it
        $this->signIn('pay1')->assertOk();
        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertStatus(403)->assertJson(['code' => 'SCOPE']);
        $this->api('GET', "payroll/runs/$run/bank-file")->assertStatus(403);
        $this->api('POST', "payroll/runs/$run/unknown", ['version' => 1])->assertStatus(404);
        $this->generate('2026-13')->assertStatus(422);
    }

    public function test_thr_and_bonus_by_components_as_blue_with_the_monthly_tax_finalized_by_the_payroll(): void
    {
        $a = $this->employee('E1', '10000000');
        $this->employee('E2', '6000000', ['join_date' => '2026-08-26']);
        foreach (['T01' => 'Individual', 'T04' => 'Individual', 'B01' => 'Editable'] as $k => $m) {
            $this->master('/komponen_gaji', $k, ['metode' => $m, 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        }
        $setup = ['kode' => 'THRC', 'nama' => 'THR', 'jenis' => 'THR', 'komponen' => "T01 = I01
T04 = 0.5*I01
B01 = Editable", 'los' => '12=2', 'ref_date' => 'Join Date',
            'min_days' => '30', 'prorata' => 'Days worked / 365', 'term_days' => '30', 'tka_rule' => 'Not paid'];
        // the setup is checked when it is saved: every item exists, the lines can be read
        $bad = fn (array $d) => $this->api('POST', 'modules/records', ['collection' => '/thr_setup', 'request_id' => (string) Str::uuid(), 'data' => $d + $setup])->assertStatus(422)->json('message');
        $this->assertStringContainsString('X99 is not found', $bad(['komponen' => 'T01 = I01+X99']));
        $this->assertStringContainsString('ITEM = formula', $bad(['komponen' => 'I01']));
        $this->assertStringContainsString('months=times', $bad(['los' => '12 years']));
        $r = $this->api('POST', 'modules/records', ['collection' => '/thr_setup', 'request_id' => (string) Str::uuid(), 'data' => $setup])->assertStatus(201)->json('data');
        if ($r['status'] !== 'Active') {
            $r = $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Approved'])->assertOk()->json('data');
            $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Active'])->assertOk();
        }
        $this->income($a, '2500000', 'B01');
        $thr = $this->generate('2026-11', ['type' => 'THR', 'code' => 'THRC', 'cutoff' => '2026-11-23'])->assertOk()->assertJsonPath('data.employees', 2)->json('data.id');
        $rows = $this->rows($thr);
        // E1: 22 months of service = 2x: T01 10.000.000 x 2, T04 5.000.000 x 2, the bonus as uploaded; E2: 90 days of 365, 1x
        $this->assertSame(['32500000', '2219178'], [$rows['E1']['gross'], $rows['E2']['gross']]);
        $t = app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $thr)->where('employee_id', $a)->first());
        $this->assertSame([['T01', '20000000'], ['T04', '10000000'], ['B01', '2500000']], array_map(fn ($x) => [$x[0], (string) Q::n($x[1])], $t['parts']));

        // the monthly payroll does not pay the bonus again, and finalizes the TER of the month on the salary and the THR together
        $run = $this->generate()->assertOk()->json('data.id');
        $m = app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->first());
        $this->assertNotContains('B01', array_column($m['comp'], 0));
        $this->assertSame('32500000', (string) Q::n($m['thrAmount']));
        $this->assertSame((string) Q::round(Q::pct(Q::add($m['bruto'], 32500000), $m['rate'])), (string) Q::n($m['terAll']));
        $this->assertSame((string) Q::sub($m['terAll'], $t['pph']), (string) Q::n($m['pph']));
    }

    public function test_thr_applies_to_the_chosen_business_groups(): void
    {
        // the user, 13-12-2026: a THR is registered for companies, work locations or business groups; THR Natal is not for Sugarcane,
        // which is paid once a year at Idul Fitri
        $this->employee('E1', '10000000');
        $this->employee('E2', '6000000', ['company_code' => 'J26']);
        $this->master('/group_bisnis', 'SGN', ['kode' => 'SGN']);
        $this->master('/perusahaan', 'J26', ['kode' => 'J26', 'kode_grup_bisnis' => 'SGN']);
        $this->master('/komponen_gaji', 'T01', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $setup = ['kode' => 'NTL', 'nama' => 'THR Natal', 'jenis' => 'THR', 'komponen' => 'T01 = I01', 'ref_date' => 'Join Date', 'prorata' => 'Days worked / 365', 'tka_rule' => 'Not paid'];
        $add = fn (array $d) => $this->api('POST', 'modules/records', ['collection' => '/thr_setup', 'request_id' => (string) Str::uuid(), 'data' => $d + $setup]);
        $this->master('/group_bisnis', 'AGR', ['kode' => 'AGR']);
        $this->master('/perusahaan', 'O01', ['kode' => 'O01', 'kode_grup_bisnis' => 'AGR']);
        $this->assertStringContainsString('XYZ is not an active code', $add(['scope_by' => 'Business Group', 'scope_codes' => 'AGR,XYZ'])->assertStatus(422)->json('message'));
        $this->assertStringContainsString('choose at least one code', $add(['scope_by' => 'Company', 'scope_codes' => ''])->assertStatus(422)->json('message'));
        $r = $add(['scope_by' => 'Business Group', 'scope_codes' => 'agr'])->assertStatus(201)->json('data');
        if ($r['status'] !== 'Active') {
            $r = $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Approved'])->assertOk()->json('data');
            $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Active'])->assertOk();
        }
        $thr = $this->generate('2026-11', ['type' => 'THR', 'code' => 'NTL', 'cutoff' => '2026-11-23'])->assertOk()->json('data.id');
        $this->assertSame(['E1'], array_keys($this->rows($thr)));
        // the THR is taxed with the salary of its own month: counted now while it is not processed, the processed salary once it is
        // (the user, 13-12-2026)
        $res = fn (int $run) => app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('status', '<>', 'Replaced')->first());
        $this->assertSame('2026-11', $res($thr)['basePeriod']);
        $novRun = $this->generate()->assertOk()->json('data.id');
        $salary = $res($novRun);
        $again = $res($this->generate('2026-11', ['type' => 'THR', 'code' => 'NTL', 'cutoff' => '2026-11-23'])->assertOk()->json('data.id'));
        // no posted month before: the current salary of the THR month (basic and taxed fixed items, a whole month, no benefits), not the
        // processed bruto (the user, 13-12-2026: "Ya, Current Desember")
        $this->assertSame(['2026-11', '10000000'], [$again['basePeriod'], (string) Q::n($again['month'])]);
        $this->assertTrue(Q::n($salary['bruto'])->isGreaterThan(10000000));
        $this->act($novRun, 'post')->assertOk();
        $this->generate('2026-12')->assertOk();
        $decThr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'NTL', 'cutoff' => '2026-12-20'])->assertOk()->json('data.id');
        $dec = $res($decThr);
        $this->assertSame(['2026-11', (string) Q::n($salary['bruto'])], [$dec['basePeriod'], (string) Q::n($dec['month'])]);
        // Post keeps the salary the THR was taxed with at Generate, even when November is unposted after it (the user, 13-12-2026)
        $this->act(DB::connection('hris')->table('payroll_runs')->where(['type' => 'Salary', 'period' => '2026-12'])->value('id'), 'ungenerate')->assertOk();
        $this->act($novRun, 'unpost')->assertOk();
        $this->act($decThr, 'post')->assertOk();
        $posted = $res($decThr);
        $this->assertSame(['2026-11', (string) Q::n($salary['bruto']), (string) Q::n($dec['pph'])], [$posted['basePeriod'], (string) Q::n($posted['month']), (string) Q::n($posted['pph'])]);
    }

    public function test_thr_as_blue_policy_service_period_name_items_and_process_entry(): void
    {
        $a = $this->employee('E1', '10000000');
        $b = $this->employee('E2', '6000000', ['join_date' => '2026-08-26']);
        foreach (['T01' => 'Individual', 'T02' => 'Individual', 'B01' => 'Editable'] as $k => $m) {
            $this->master('/komponen_gaji', $k, ['metode' => $m, 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'sistem' => 'THR']);
        }
        $add = fn (string $c, array $d) => $this->api('POST', 'modules/records', ['collection' => $c, 'request_id' => (string) Str::uuid(), 'data' => $d]);
        // THR Item Master takes only a salary item with Calculated by another module = THR (findings of THR, 12-12-2026)
        $this->master('/komponen_gaji', 'I05', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $this->assertStringContainsString('Calculated by another module = THR', $add('/thr_item', ['kode' => 'I05', 'nama' => 'Basic', 'pph' => 'Yes'])->assertStatus(422)->json('message'));
        // THR Item Master: T02 is paid without tax
        foreach (['T01' => 'Yes', 'T02' => 'No', 'B01' => 'Yes'] as $k => $pph) {
            $add('/thr_item', ['kode' => $k, 'nama' => 'Item '.$k, 'pph' => $pph])->assertStatus(201)->assertJsonPath('data.status', 'Active');
        }
        // Service Period: rows of months and a ratio; overlapping rows and an unreadable ratio are refused
        $this->assertStringContainsString('overlap', $add('/thr_service_period', ['kode' => 'X', 'nama' => 'X', 'baris' => json_encode([['from' => 0, 'to' => 12, 'ratio' => '1'], ['from' => 12, 'to' => 20, 'ratio' => '1']])])->assertStatus(422)->json('message'));
        $add('/thr_service_period', ['kode' => 'X', 'nama' => 'X', 'baris' => json_encode([['from' => 0, 'to' => 1, 'ratio' => 'half']])])->assertStatus(422);
        $add('/thr_service_period', ['kode' => 'SP', 'nama' => 'THR', 'baris' => json_encode([['from' => 0, 'to' => 1, 'ratio' => '000/001'], ['from' => 2, 'to' => 11, 'ratio' => '006/012'],
            ['from' => 12, 'to' => 59, 'ratio' => '1'], ['from' => 60, 'to' => 999, 'ratio' => '2']])])->assertStatus(201);
        // THR Name and its items
        $name = ['kode' => 'THRB', 'nama' => 'THR Idul Fitri', 'jenis' => 'THR', 'member' => 'All Employee', 'ref_date' => 'Join Date', 'tka_rule' => 'Not paid',
            'items' => json_encode([['code' => 'T01', 'type' => 'F', 'formula' => 'I01', 'period' => 'SP'], ['code' => 'T02', 'type' => 'F', 'formula' => '0.5*I01'], ['code' => 'B01', 'type' => 'E']])];
        $this->assertStringContainsString('THR Item Master', $add('/thr_setup', ['items' => json_encode([['code' => 'I01', 'type' => 'F', 'formula' => 'I01']])] + $name)->assertStatus(422)->json('message'));
        $this->assertStringContainsString('choose the employees', $add('/thr_setup', ['member' => 'Employee'] + $name)->assertStatus(422)->json('message'));
        $this->assertStringContainsString('Proportional Days', $add('/thr_setup', ['prop_days' => '0'] + $name)->assertStatus(422)->json('message'));
        $this->assertStringContainsString('average', $add('/thr_setup', ['items' => json_encode([['code' => 'T01', 'type' => 'A', 'formula' => 'I01', 'start' => '2026-05']])] + $name)->assertStatus(422)->json('message'));
        $r = $add('/thr_setup', $name)->assertStatus(201)->json('data');
        $r = $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Approved'])->assertOk()->json('data');
        $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Active'])->assertOk();
        $this->income($a, '2500000', 'B01');

        // by Month: E1 22 months = ratio 1; E2 3 months = 6/12; T02 has no template (1); the bonus as uploaded
        $gen = fn (array $more) => $this->generate('2026-11', $more + ['type' => 'THR', 'code' => 'THRB', 'cutoff' => '2026-11-23']);
        $thr = $gen(['service_by' => 'Month'])->assertOk()->assertJsonPath('data.employees', 2)->json('data.id');
        $rows = $this->rows($thr);
        $this->assertSame(['17500000', '6000000'], [$rows['E1']['gross'], $rows['E2']['gross']]);
        $total = fn (int $id) => app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $thr)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        $t = $total($a);
        $this->assertSame('12500000', (string) Q::n($t['taxable']));
        $this->assertTrue(Q::pos($t['pph']));
        // by Date: below 12 months the days / 365 for every formula item
        $gen(['service_by' => 'Date', 'prop_days' => 365])->assertOk();
        $this->assertSame('2219178', $this->rows($thr)['E2']['gross']);
        // the run list shows the choices of the Generate (findings of THR, 12-12-2026)
        $this->assertSame(['by' => 'Date', 'days' => 365], array_intersect_key(collect($this->api('GET', 'payroll/runs?type=THR')->assertOk()->json('data'))->firstWhere('id', $thr)['thr_opt'], ['by' => 1, 'days' => 1]));
        // PPh = No: no tax; Post keeps the choices of the generate
        $gen(['service_by' => 'Date', 'prop_days' => 365, 'pph' => false])->assertOk();
        $this->assertSame('0', (string) Q::n($total($a)['pph']));
        $this->act($thr, 'post')->assertOk();
        $this->assertSame(['0', '2219178'], [(string) Q::n($total($a)['pph']), $this->rows($thr)['E2']['gross']]);
        // the monthly payroll counts only the taxable THR (nothing here: PPh = No)
        $m = app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $this->generate()->json('data.id'))->where('employee_id', $a)->first());
        $this->assertArrayNotHasKey('thrAmount', $m);

        // THR Policy: a minimum of 4 months of service and one THR a year only
        $this->api('PUT', 'policies/pay', ['version' => 0, 'data' => ['thr_min_mos' => 4, 'thr_multi' => 'No']])->assertOk();
        $r = $add('/thr_setup', ['kode' => 'THRN', 'nama' => 'THR Natal'] + $name)->assertStatus(201)->json('data');
        $r = $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Approved'])->assertOk()->json('data');
        $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Active'])->assertOk();
        $this->generate('2026-11', ['type' => 'THR', 'code' => 'THRN', 'cutoff' => '2026-11-23', 'service_by' => 'Month'])->assertOk()->assertJsonPath('data.employees', 0);
        $this->assertNotNull($b);
    }

    public function test_the_tp_right_starts_at_the_salary_decision_that_gives_it_not_the_start_date(): void
    {
        // the user, 13-12-2026: "TP tdk boleh dari start date tp sesuai dengan SK Gaji / Tanggal efektif Individual Salary Changes"
        $a = $this->employee('E1', '10000000', ['join_date' => '2026-08-18', 'start_date' => '2026-11-18']);
        $b = $this->employee('E2', '10000000', ['join_date' => '2025-07-01', 'start_date' => '2026-03-01']);
        foreach (['E1' => '2026-08-18', 'E2' => '2026-11-01'] as $no => $date) {
            $id = $this->api('POST', 'transactions', ['type' => '/trn_personal_salary', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
                'data' => ['tanggal_efektif' => $date, 'upah_baru' => '10000000', 'sk_items' => '{"I31":"2000000"}']])->assertStatus(201)->json('data.id');
            foreach (['approve', 'post'] as $step) {
                $this->api('POST', "transactions/$id/$step", ['version' => (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version')])->assertOk();
            }
        }
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load([$a, $b], '2026');
        $engine = new \App\Services\Hris\Payroll\Engine($data);
        $this->assertSame('2026-08-18', $engine->tpFrom($data->employee($a, '2026-12'), 2026));
        $this->assertSame('2026-11-01', $engine->tpFrom($data->employee($b, '2026-12'), 2026));
    }

    public function test_a_pcn_gives_the_salary_by_criteria_amount_of_the_new_job_from_its_date(): void
    {
        // the user, 13-12-2026: "PCN bagian salary hrs loading salary by criteria"
        $id = $this->employee('E1');
        $this->master('/komponen_gaji', 'I51', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $this->master('/kriteria_gaji', 'I51', ['kode' => 'I51', 'kriteria' => 'Job Level', 'start_date' => '2026-01-01', 'end_date' => '2999-12-31', 'dari_sk' => 'Yes',
            'amounts' => json_encode([['v' => ['C1'], 'upah' => 350000], ['v' => ['C2'], 'upah' => 500000]])]);
        $sk = $this->api('POST', 'transactions', ['type' => '/trn_personal_salary', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['tanggal_efektif' => '2026-11-01', 'upah_baru' => '10000000', 'sk_items' => '{"I51":"350000"}']])->assertStatus(201)->json('data.id');
        foreach (['approve', 'post'] as $step) {
            $this->api('POST', "transactions/$sk/$step", ['version' => (int) DB::connection('hris')->table('transactions')->where('id', $sk)->value('version')])->assertOk();
        }
        $e = DB::connection('hris')->table('employees')->find($id);
        $m = app(\App\Services\Hris\Transactions\MovementModule::class);
        $this->assertSame(['I51' => '500000'], $m->criteriaSets($e, ['job_level_code' => 'C2'], '2026-12-01'));
        // the same level: nothing changes
        $this->assertSame([], $m->criteriaSets($e, ['job_level_code' => 'C1'], '2026-12-01'));
    }

    public function test_the_payroll_keeps_its_sequence(): void
    {
        // the user, 13-12-2026: November was unposted while December was generated; a THR was unposted after the salary
        $this->employee('E1');
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->act($nov, 'post')->assertOk();
        $dec = $this->generate('2026-12')->assertOk()->json('data.id');
        $this->act($nov, 'unpost')->assertStatus(409)->assertJsonPath('code', 'LATER_SALARY');
        $this->act($nov, 'ungenerate')->assertStatus(409)->assertJsonPath('code', 'LATER_SALARY');
        $this->act($dec, 'ungenerate')->assertOk();
        $this->act($nov, 'unpost')->assertOk();
        $this->act($nov, 'post')->assertOk();
        // a THR of December: not after the December salary is processed
        $this->master('/komponen_gaji', 'T01', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'sistem' => 'THR']);
        $add = fn (string $c, array $d) => $this->api('POST', 'modules/records', ['collection' => $c, 'request_id' => (string) Str::uuid(), 'data' => $d]);
        $add('/thr_item', ['kode' => 'T01', 'nama' => 'THR', 'pph' => 'Yes'])->assertStatus(201);
        $r = $add('/thr_setup', ['kode' => 'THRS', 'nama' => 'THR S', 'jenis' => 'THR', 'member' => 'All Employee', 'ref_date' => 'Join Date', 'tka_rule' => 'Not paid',
            'items' => json_encode([['code' => 'T01', 'type' => 'F', 'formula' => 'I01']])])->assertStatus(201)->json('data');
        $r = $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Approved'])->assertOk()->json('data');
        $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Active'])->assertOk();
        $thr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'THRS', 'cutoff' => '2026-12-20', 'service_by' => 'Month'])->assertOk()->json('data.id');
        $this->act($thr, 'post')->assertOk();
        $dec = $this->generate('2026-12')->assertOk()->json('data.id');
        $this->act($thr, 'unpost')->assertStatus(409)->assertJsonPath('code', 'SALARY_PROCESSED');
        $this->act($dec, 'ungenerate')->assertOk();
        $this->act($thr, 'unpost')->assertOk();
        $this->act($thr, 'ungenerate')->assertOk();
    }

    public function test_a_month_is_judged_by_the_cut_off_of_its_own_run(): void
    {
        // December 2026 (cut-off 13-12) paid again the November days of two employees who joined on 15-11, which November
        // (cut-off 15-11) had already paid
        $rules = new \App\Services\Hris\Payroll\Rules(config('hris.policy_default.pay'), []);
        $dec = $rules->withMonthCutoffs(['2026-11' => 16])->withCutoffDate('2026-12-13');
        $this->assertTrue(\App\Services\Hris\Payroll\Q::zero($dec->plan('2026-11-15', null, '2026-12')['carry']));
        $this->assertFalse(\App\Services\Hris\Payroll\Q::zero($dec->plan('2026-11-16', null, '2026-12')['carry']));
        $this->assertTrue($dec->plan('2026-12-14', null, '2026-12')['deferred']);
        // without a run of its own the month keeps the cut-off of the policy (16)
        $this->assertTrue(\App\Services\Hris\Payroll\Q::zero($rules->withCutoffDate('2026-12-13')->plan('2026-11-15', null, '2026-12')['carry']));
    }

    public function test_thr_process_entry_loan_thr_lalu_and_payment_monthly(): void
    {
        $a = $this->employee('E1', '10000000');
        $this->master('/tipe_pinjaman', 'L01', []);
        $this->master('/komponen_gaji', 'T01', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'sistem' => 'THR']);
        $this->master('/komponen_gaji', 'D01', ['iod' => 'Deduction', 'sistem' => 'Loan']);
        $add = fn (string $c, array $d) => $this->api('POST', 'modules/records', ['collection' => $c, 'request_id' => (string) Str::uuid(), 'data' => $d]);
        $add('/thr_item', ['kode' => 'T01', 'nama' => 'THR', 'pph' => 'Yes'])->assertStatus(201);
        foreach (['THRA', 'THRM'] as $k) {
            $r = $add('/thr_setup', ['kode' => $k, 'nama' => 'THR '.$k, 'jenis' => 'THR', 'member' => 'All Employee', 'ref_date' => 'Join Date', 'tka_rule' => 'Not paid',
                'items' => json_encode([['code' => 'T01', 'type' => 'F', 'formula' => 'I01']])])->assertStatus(201)->json('data');
            $r = $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Approved'])->assertOk()->json('data');
            $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => 'Active'])->assertOk();
        }
        // a loan of 6.000.000 in 6 installments of 1.000.000 from September
        $t = $this->api('POST', 'transactions', ['type' => '/employee_loan', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['loan_type' => 'L01', 'effective_date' => '2026-09-01', 'total' => '6000000', 'tenor' => '6', 'amount_per_month' => '1000000']])->assertStatus(201)->json('data.id');
        foreach (['approve' => 1, 'post' => 2] as $action => $version) {
            $this->api('POST', "transactions/$t/$action", ['version' => $version])->assertOk();
        }
        $db = DB::connection('hris');
        $total = fn (int $run) => app(PayrollService::class)->totals($db->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->where('status', '<>', 'Replaced')->first());
        $salary = function (string $p) use ($total) {
            $run = $this->generate($p)->assertOk()->json('data.id');
            $t = $total($run);
            $this->act($run, 'ungenerate')->assertOk();

            return $t;
        };
        $gen = fn (string $code, array $more, string $p = '2026-11') => $this->generate($p, $more + ['type' => 'THR', 'code' => $code, 'cutoff' => $p.'-20', 'service_by' => 'Month', 'pph' => false]);
        $outstanding = fn (string $p) => $this->api('GET', "payroll/loans?period=$p")->assertOk()->json('data.0.outstanding');

        // a THR is never cut by loan installments (the user, 10-12-2026): the loan choices of THR Process Entry change nothing,
        // the THR has no loan line and pays no installment, the payroll of the month takes it
        $thr = $gen('THRA', ['loan_by' => 'Schedule', 'loan_seq' => 'Next'])->assertOk()->json('data.id');
        $this->assertSame(['10000000', '0'], [(string) Q::n($total($thr)['total']), (string) Q::n($total($thr)['loan'] ?? 0)]);
        $this->assertNotContains('D01', array_column(PayrollService::slip('THR', $total($thr)), 0));
        $this->act($thr, 'post')->assertOk();
        $this->assertSame(0, $db->table('employee_loan_changes')->where('type', 'Payment')->where('source_type', 'THR>')->count());
        $this->assertSame(['1000000', '1000000'], [(string) Q::n($salary('2026-11')['loan']), (string) Q::n($salary('2026-12')['loan'])]);
        $this->assertSame('3000000', $outstanding('2026-11'));
        $this->act($thr, 'unpost')->assertOk();
        $this->act($thr, 'ungenerate')->assertOk();
        $gen('THRA', ['loan_by' => 'Percent', 'loan_pct' => 50, 'loan_seq' => 'Same'])->assertOk();
        $this->assertSame('0', (string) Q::n($total($thr)['loan'] ?? 0));
        $this->act($thr, 'ungenerate')->assertOk();

        // an item calculated by THR uploaded as 0 in Other Income of the THR month: no THR for this employee, the setup unchanged, and
        // the monthly payroll never pays a THR item (the user, 13-12-2026: "diupload nol saja tanpa merubah setup THR")
        $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-11', 'kode_komponen_gaji' => 'T01', 'upah' => '-1']])->assertStatus(422);
        $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '0']])->assertStatus(422)->assertJsonPath('errors.upah.0', 'Use a number above 0.');
        $zero = $this->income($a, '0', 'T01');
        $gen('THRA', [])->assertOk()->assertJsonPath('data.employees', 0);
        $this->assertNotContains('T01', array_column($salary('2026-11')['comp'], 0));
        foreach (['unpost', 'unapprove', 'cancel'] as $action) {
            $this->api('POST', "transactions/$zero/$action", ['version' => $db->table('transactions')->where('id', $zero)->value('version'), 'reason' => 'test'])->assertOk();
        }

        // a first payment of 25% in November, THR Lalu pays the rest in December
        $gen('THRA', ['pay_pct' => 25])->assertOk();
        $this->assertSame('2500000', (string) Q::n($total($thr)['total']));
        $this->act($thr, 'post')->assertOk();
        $dec = $gen('THRA', ['thr_lalu' => true], '2026-12')->assertOk()->json('data.id');
        $this->assertSame('7500000', (string) Q::n($total($dec)['total']));
        $this->act($dec, 'ungenerate')->assertOk();

        // Payment Monthly: no tax and no transfer of its own; the payroll of the month pays it and takes the tax of both
        $m = $gen('THRM', ['payment' => 'Monthly', 'pph' => true], '2026-12')->assertOk()->json('data.id');
        $this->assertSame(['10000000', '0', '10000000'], [(string) Q::n($total($m)['total']), (string) Q::n($total($m)['pph']), (string) Q::n($total($m)['taxable'])]);
        $this->act($m, 'post')->assertOk();
        $this->act($m, 'transfer', ['date' => '2026-12-20'])->assertStatus(409)->assertJsonPath('code', 'MONTHLY');
        $with = $salary('2026-12');
        $this->assertSame('10000000', (string) Q::n($with['thrPay']));
        $this->assertSame('10000000', (string) Q::n($with['thrAmount']));
        $this->act($m, 'unpost')->assertOk();
        $this->act($m, 'ungenerate')->assertOk();
        $without = $salary('2026-12');
        $this->assertSame((string) Q::add($without['thp'], 10000000, Q::sub($without['pph'], $with['pph'])), (string) Q::n($with['thp']));
        app(SalaryStore::class)->check($db);
    }

    public function test_thr_by_its_setup_and_final_tax_after_the_payroll(): void
    {
        $a = $this->employee('E1', '10000000');
        $this->employee('E2', '6000000', ['join_date' => '2026-08-26']);
        $this->employee('E3', '6000000', ['is_foreign_worker' => true]);
        $setup = ['kode' => 'THR', 'nama' => 'THR', 'agama' => '', 'cutoff' => '2026-11-23', 'min_mos' => '1', 'prorata' => 'Days worked / 365', 'basis' => 'Basic salary', 'kali' => '1',
            'kode_komponen_gaji' => 'T01', 'add_code' => '', 'resign_rule' => 'Not paid', 'excl_type' => '', 'tka_rule' => 'Not paid'];
        DB::connection('hris')->table('module_records')->insert(app(ModuleStore::class)->columns('/thr_setup', 'THR', $setup) + ['collection' => '/thr_setup', 'record_key' => 'THR', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        $this->generate('2026-11', ['type' => 'THR', 'code' => 'NONE'])->assertStatus(422);
        $thr = $this->generate('2026-11', ['type' => 'THR', 'code' => 'THR'])->assertOk()->assertJsonPath('data.employees', 2)->json('data.id');
        $rows = $this->rows($thr);
        // 90 days of 365
        $this->assertSame(['10000000', '1479452'], [$rows['E1']['gross'], $rows['E2']['gross']]);
        $this->act($thr, 'post')->assertOk();

        $run = $this->generate()->json('data.id');
        $this->act($run, 'post')->assertOk();
        $this->assertNull(app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->where('status', 'Posted')->first())['final'] ?? null);
        $this->assertSame([], $this->api('GET', 'payroll/final/cases')->assertOk()->json('data'));
        // the termination comes after the payroll was posted: a late resignation (the user, 12-12-2026) is posted; the posted
        // November salary does not change and the final tax goes through PPh21 Final
        $term = $this->api('POST', 'transactions', ['type' => '/employee_termination', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'RSG', 'tanggal_efektif' => '2026-11-30', 'tanggal_kerja_terakhir' => '2026-11-30']])->assertStatus(201)->json('data.id');
        $this->api('POST', "transactions/$term/approve", ['version' => 1])->assertOk();
        $this->api('POST', "transactions/$term/post", ['version' => 2])->assertOk();
        $payroll = DB::connection('hris')->table('payroll_results')->orderBy('id')->get()->toArray();
        $this->api('GET', 'payroll/final/cases')->assertOk()->assertJsonPath('data.0.id', $term)->assertJsonPath('data.0.why', null);
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ['payroll/final', ['terminations' => [$term]]])));
        $r = $this->api('GET', 'payroll/final')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['2026-11', 'Resign', 'Gross', false, '20484000'], [$r['period'], $r['reason'], $r['method'], $r['outdated'], $r['before']['bruto']]);
        // 20.484.000 - 5% (1.024.200) - 300.000 is below the PTKP, so all tax comes back
        $this->assertSame('0', $r['d']['pkp']);
        $this->assertSame('0', $r['after']['pph']);
        $this->assertEquals($payroll, DB::connection('hris')->table('payroll_results')->where('source_transaction_id', null)->orderBy('id')->get()->toArray());
        $this->assertSame([], $this->api('GET', 'payroll/final/cases')->json('data'));
        foreach ([$run, $thr] as $x) {
            $this->act($x, 'unpost', ['employees' => [$a]])->assertStatus(409)->assertJson(['message' => 'PPh21 Final is already processed for E1. Cancel it in PPh21 Final first.']);
        }
        $this->api('POST', "transactions/$term/unpost", ['version' => 3, 'reason' => 'x'])->assertStatus(409)->assertJson(['message' => 'PPh21 Final is already processed. Cancel it in PPh21 Final first.']);
        $this->api('POST', "payroll/final/{$r['id']}/cancel", ['version' => 9])->assertStatus(409);
        $this->api('POST', "payroll/final/{$r['id']}/cancel", ['version' => $r['version']])->assertOk();
        $this->act($run, 'unpost', ['employees' => [$a]])->assertOk();
        $this->assertStringContainsString('not posted yet', $this->api('GET', 'payroll/final/cases')->json('data.0.why'));
        $this->api('POST', 'payroll/final', ['terminations' => [$term]])->assertStatus(409);
        // posted again after the termination: now it is the final month
        $this->act($run, 'post', ['employees' => [$a]])->assertOk();
        $this->assertStringContainsString('Already calculated as final', $this->api('GET', 'payroll/final/cases')->json('data.0.why'));
        app(SalaryStore::class)->check(DB::connection('hris'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_a_final_tax_in_any_salary_month_from_the_termination_month_on_is_final_in_payroll(): void
    {
        $db = DB::connection('hris');
        $a = $this->employee('E1', '10000000', ['join_date' => '2026-10-26', 'resign_date' => '2026-10-28', 'employment_status' => 'Inactive']);
        $term = $db->table('transactions')->insertGetId(['type' => '/employee_termination', 'employee_id' => $a, 'transaction_date' => '2026-10-28', 'effective_date' => '2026-10-28',
            'reason_code' => 'RSG', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $run = fn (string $p) => $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '', 'period' => $p, 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $result = fn (int $run, array $totals) => $db->table('payroll_results')->insertGetId(['run_id' => $run, 'employee_id' => $a, 'revision' => 1, 'status' => 'Posted', 'company_code' => 'O01',
            'totals_encrypted' => app(PayrollService::class)->sealTotals($a, $totals), 'created_at' => HrisTime::now()]);
        $why = fn () => $this->api('GET', 'payroll/final/cases')->assertOk()->json('data.0.why');
        // joined after the cut-off: the only salary is November, a TER month: PPh21 Final is needed
        $oct = $run('2026-10');
        $nov = $run('2026-11');
        $last = $result($nov, ['ptkp' => 'TK/0', 'pph' => '0']);
        $this->assertNull($why());
        // the November salary has the final tax: final in payroll, not Processable
        $db->table('payroll_results')->where('id', $last)->update(['totals_encrypted' => app(PayrollService::class)->sealTotals($a, ['ptkp' => 'TK/0', 'pph' => '0', 'final' => ['reason' => 'Resign']])]);
        $this->assertSame('Already calculated as final in payroll 2026-11.', $why());
        // October paid too (two months from the termination month on), the final in the later month: still final in payroll
        $result($oct, ['ptkp' => 'TK/0', 'pph' => '0']);
        $this->api('GET', 'payroll/final/cases')->assertOk()->assertJsonPath('data.0.id', $term)->assertJsonPath('data.0.period', '2026-11')
            ->assertJsonPath('data.0.why', 'Already calculated as final in payroll 2026-11.');
        // without a final in any of them: two paid months must be checked first
        $db->table('payroll_results')->where('id', $last)->update(['totals_encrypted' => app(PayrollService::class)->sealTotals($a, ['ptkp' => 'TK/0', 'pph' => '0'])]);
        $this->assertStringContainsString('Paid in more than one month', $why());
    }

    public function test_one_employee_of_a_paid_month_is_canceled_calculated_again_and_paid_alone(): void
    {
        // the user, 15-12-2026: cancel transfer / payment, unpost and ungenerate one employee; transfer and payment per employee too
        $db = DB::connection('hris');
        $a = $this->employee('E1');
        $b = $this->employee('E2', '5000000');
        $run = $this->generate()->assertOk()->json('data.id');
        $this->act($run, 'post')->assertOk();
        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertOk();
        $this->act($run, 'pay', ['date' => '2026-11-26'])->assertOk()->assertJsonPath('data.status', 'Paid');
        $pay = fn (string $no) => collect($this->api('GET', "payroll/runs/$run/results?limit=10")->assertOk()->json('data.rows'))->firstWhere('employee_no', $no)['payment']['UPAH'] ?? null; // the payment per wage type code (UPAH = Upah, 16-12-2026)
        $this->assertSame(['Paid', 'Paid'], [$pay('E1'), $pay('E2')]);
        // the whole month still needs its payment canceled; one employee needs his own payment and transfer canceled
        $this->act($run, 'unpost')->assertStatus(409);
        $this->act($run, 'unpost', ['employees' => [$a]])->assertStatus(409)->assertJson(['code' => 'PAID']);
        $this->act($run, 'cancel-transfer', ['employees' => [$a]])->assertStatus(409);
        $this->act($run, 'cancel-payment', ['employees' => [$a]])->assertOk()->assertJsonPath('data.employees', 1)->assertJsonPath('data.status', 'Paid');
        $this->assertSame(['Transferred', 'Paid'], [$pay('E1'), $pay('E2')]);
        $this->act($run, 'cancel-transfer', ['employees' => [$a]])->assertOk()->assertJsonPath('data.status', 'Paid');
        $this->assertNull($pay('E1'));
        // E1 alone: unpost, ungenerate, generate, post; the month stays Paid for E2
        $this->act($run, 'unpost', ['employees' => [$a]])->assertOk()->assertJsonPath('data.status', 'Paid');
        $this->act($run, 'unpost', ['employees' => [$b]])->assertStatus(409);
        $this->act($run, 'ungenerate', ['employees' => [$a]])->assertOk()->assertJsonPath('data.status', 'Paid');
        $this->generate('2026-11', ['employees' => ['E1']])->assertOk()->assertJsonPath('data.employees', 1);
        $this->act($run, 'post', ['employees' => [$a]])->assertOk()->assertJsonPath('data.status', 'Paid');
        $this->act($run, 'transfer', ['date' => '2026-11-30', 'employees' => [$a, $b]])->assertOk()->assertJsonPath('data.employees', 1);
        $this->act($run, 'transfer', ['date' => '2026-11-30', 'employees' => [$b]])->assertStatus(422);
        $this->act($run, 'pay', ['date' => '2026-11-30', 'employees' => [$a]])->assertOk()->assertJsonPath('data.employees', 1);
        $this->assertSame(['Paid', 'Paid'], [$pay('E1'), $pay('E2')]);
        $this->assertCount(1, $this->api('GET', "payroll/runs/$run/bank-file?employees=$a")->assertOk()->json('data'));
        // every payment canceled one by one: the month goes back to Transferred and then to Posted
        $this->act($run, 'cancel-payment', ['employees' => [$a, $b]])->assertOk()->assertJsonPath('data.status', 'Transferred');
        $this->act($run, 'cancel-transfer', ['employees' => [$a, $b]])->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame('Posted', $db->table('payroll_runs')->where('id', $run)->value('status'));
        $this->assertNull($db->table('payroll_runs')->where('id', $run)->value('transfer_date'));
        // and per employee from a posted month: the first transfer makes the month Transferred
        $this->act($run, 'transfer', ['date' => '2026-11-25', 'employees' => [$b]])->assertOk()->assertJsonPath('data.status', 'Transferred');
        // nothing transferred waits: the month is Paid; E1 can still be transferred and paid alone
        $this->act($run, 'pay', ['date' => '2026-11-26', 'employees' => [$b]])->assertOk()->assertJsonPath('data.status', 'Paid');
        $this->act($run, 'transfer', ['date' => '2026-11-25', 'employees' => [$a]])->assertOk();
        $this->act($run, 'pay', ['date' => '2026-11-26', 'employees' => [$a]])->assertOk()->assertJsonPath('data.status', 'Paid');
    }

    public function test_a_termination_known_when_the_first_salary_after_it_is_processed_makes_that_month_final(): void
    {
        // joined after the October cut-off and resigned in October: first paid in November, the termination is known, November is final (the user, 15-12-2026)
        $db = DB::connection('hris');
        $a = $this->employee('E1', '10000000', ['join_date' => '2026-10-26', 'resign_date' => '2026-10-28', 'employment_status' => 'Inactive']);
        $db->table('transactions')->insert(['type' => '/employee_termination', 'employee_id' => $a, 'transaction_date' => '2026-10-28', 'effective_date' => '2026-10-28',
            'reason_code' => 'RSG', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $totals = fn (int $run) => app(PayrollService::class)->totals($db->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->where('status', '<>', 'Replaced')->first());
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->assertSame('Resign', $totals($nov)['final']['reason'] ?? null);
        $this->act($nov, 'ungenerate')->assertOk();
        // October was already processed with TER before the termination was known: November stays TER, PPh21 Final does the rest
        $oct = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '', 'period' => '2026-10', 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $db->table('payroll_results')->insert(['run_id' => $oct, 'employee_id' => $a, 'revision' => 1, 'status' => 'Posted', 'company_code' => 'O01',
            'totals_encrypted' => app(PayrollService::class)->sealTotals($a, ['ptkp' => 'TK/0', 'pph' => '0', 'bruto' => '1000000', 'tkE' => '0']), 'created_at' => HrisTime::now()]);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->assertArrayNotHasKey('final', $totals($nov));
    }

    public function test_the_thr_tax_is_what_it_adds_to_the_ter_of_the_month_and_december_takes_it_off(): void
    {
        $a = $this->employee('E1', '10000000');
        $setup = ['kode' => 'THRN', 'nama' => 'THR Natal', 'agama' => '', 'cutoff' => '2026-12-20', 'min_mos' => '1', 'prorata' => 'Months / 12', 'basis' => 'Basic salary', 'kali' => '1',
            'kode_komponen_gaji' => 'T01', 'add_code' => '', 'resign_rule' => 'Not paid', 'excl_type' => '', 'tka_rule' => 'Not paid'];
        DB::connection('hris')->table('module_records')->insert(app(ModuleStore::class)->columns('/thr_setup', 'THRN', $setup) + ['collection' => '/thr_setup', 'record_key' => 'THRN', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        $totals = function (int $run) use ($a) {
            return app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->where('status', '<>', 'Replaced')->first());
        };
        // the income of November is the base of the THR of December (the month before, as Blue)
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $novBruto = $totals($nov)['bruto'];
        $this->act($nov, 'ungenerate')->assertOk();
        // December without THR: the tax of the other months
        $run = $this->generate('2026-12')->assertOk()->json('data.id');
        $before = $totals($run);
        $this->act($run, 'ungenerate')->assertOk();

        $thr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'THRN'])->assertOk()->json('data.id');
        $t = $totals($thr);
        $this->assertSame('10000000', (string) Q::n($t['total']));
        $tax = app(PayrollData::class)->load([$a], '2026')->tax;
        $ter = fn ($v) => Q::round(Q::pct($v, $tax->rate('A', $v)));
        // no posted November: the current salary of the THR month (basic and taxed fixed items, a whole month, without the benefits of the
        // counted month) is the base (the user, 13-12-2026: "Ya, Current Desember"; the November joiners of THR Natal as Proint)
        $this->assertSame('2026-12', $t['basePeriod']);
        $this->assertSame('10000000', (string) Q::n($t['month']));
        $this->assertTrue(Q::n($before['bruto'])->isGreaterThan(10000000));
        $this->assertSame((string) Q::sub($ter(Q::n(20000000)), $ter(Q::n(10000000))), (string) Q::n($t['pph']));

        // December with the THR: the THR tax is paid already, so it is taken off the last tax
        $run = $this->generate('2026-12')->assertOk()->json('data.id');
        $f = $totals($run)['final'];
        $this->assertSame((string) Q::n($t['pph']), (string) Q::n($f['thrTax']));
        $this->assertSame((string) Q::add($before['final']['terPaid'], $t['pph']), (string) Q::n($f['terPaid']));
        $this->assertSame((string) Q::sub($f['taxDue'], $f['terPaid']), (string) Q::n($f['last']));
        $this->assertSame((string) Q::n($f['last']), (string) Q::n($totals($run)['pph']));
    }

    public function test_one_thr_name_serves_every_year_with_the_cut_off_date_given_at_generate(): void
    {
        $this->employee('E2', '6000000', ['join_date' => '2026-08-26']);
        $setup = ['kode' => 'THRN', 'nama' => 'THR Natal', 'agama' => '', 'min_mos' => '1', 'prorata' => 'Days worked / 365', 'basis' => 'Basic salary', 'kali' => '1',
            'kode_komponen_gaji' => 'T01', 'add_code' => '', 'resign_rule' => 'Not paid', 'excl_type' => '', 'tka_rule' => 'Not paid'];
        DB::connection('hris')->table('module_records')->insert(app(ModuleStore::class)->columns('/thr_setup', 'THRN', $setup) + ['collection' => '/thr_setup', 'record_key' => 'THRN', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        $thr = ['type' => 'THR', 'code' => 'THRN'];
        $this->generate('2026-11', $thr)->assertStatus(422)->assertJson(['code' => 'CUTOFF']);
        $this->generate('2026-11', $thr + ['cutoff' => '23-11-2026'])->assertStatus(422);
        // 90 days of 365
        $a = $this->generate('2026-11', $thr + ['cutoff' => '2026-11-23'])->assertOk()->json('data.id');
        $this->assertSame('1479452', $this->rows($a)['E2']['gross']);
        $this->assertSame('2026-11-23', substr((string) DB::connection('hris')->table('payroll_runs')->where('id', $a)->value('cutoff_date'), 0, 10));
        // the next part keeps the date; another date needs Ungenerate first
        $this->generate('2026-11', $thr)->assertOk();
        $this->generate('2026-11', $thr + ['cutoff' => '2026-12-23'])->assertStatus(409)->assertJson(['code' => 'CUTOFF']);
        $this->act($a, 'ungenerate')->assertOk();
        $this->generate('2026-11', $thr + ['cutoff' => '2026-12-23'])->assertOk();
        $this->assertSame('1972603', $this->rows($a)['E2']['gross']);
        // Post calculates with the date of the run
        $this->act($a, 'post')->assertOk();
        $this->assertSame('1972603', $this->rows($a)['E2']['gross']);
        // the same THR name in another month: its own date
        $b = $this->generate('2026-12', $thr + ['cutoff' => '2026-12-20'])->assertOk()->json('data.id');
        $this->assertNotSame($a, $b);
        $this->assertSame('1923288', $this->rows($b)['E2']['gross']);
    }

    public function test_the_job_cost_counts_only_the_months_with_salary(): void
    {
        $id = $this->employee('E7', '8000000');
        $d = app(PayrollData::class)->load([$id], '2026');
        $e = $d->employee($id, '2026-12');
        $months = [1000, 0, 2000, 0, 3000];
        (fn () => $this->taxPolicy['bj_months'] = 'From the first salary month')->call($d);
        $this->assertSame([3, 5, 1], [$d->taxMonths($e, 2026, 8, 12, $months), $d->taxMonths($e, 2026, 8, 12), $d->taxMonths($e, 2026, 8, 12, [0, 0])]);
        (fn () => $this->taxPolicy['bj_months'] = 'From the join month')->call($d);
        $this->assertSame(5, $d->taxMonths($e, 2026, 8, 12, $months));
    }

    public function test_a_foreign_worker_or_another_nationality_pays_no_pension(): void
    {
        $ids = ['W1' => $this->employee('W1', '8000000', ['nationality_code' => 'INA']), 'W2' => $this->employee('W2', '8000000', ['is_foreign_worker' => true]),
            'W3' => $this->employee('W3', '8000000', ['nationality_code' => 'MYS'])];
        $jpOf = function () use ($ids) {
            $run = $this->generate()->assertOk()->json('data.id');
            $jp = [];
            foreach ($ids as $no => $id) {
                $t = app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
                $jp[$no] = (string) Q::n($t['tk']['jpE'] ?? 0);
            }
            $this->act($run, 'ungenerate')->assertOk();

            return $jp;
        };
        $this->assertSame(['W1' => '80000', 'W2' => '0', 'W3' => '0'], $jpOf());
        // a setting of BPJS TK: when the government asks for it, foreign workers pay JP too
        $this->master('/bpjs_tk', 'TK', ['jkk' => '0.54', 'jk' => '0.3', 'jht_p' => '3.7', 'jht_tk' => '2', 'jp_p' => '2', 'jp_tk' => '1', 'maks_gaji_jp' => '11086300', 'maks_umur_jp' => '59', 'min_gaji' => '1000000', 'jp_tka' => 'Paid']);
        $this->assertSame(['W1' => '80000', 'W2' => '80000', 'W3' => '80000'], $jpOf());
    }

    public function test_the_months_of_the_occupational_expense_can_start_at_the_first_salary_month(): void
    {
        // joins after the cut-off day: October is paid in November, the last month
        $id = $this->employee('E5', '60000000', ['join_date' => '2026-10-20', 'resign_date' => '2026-11-30']);
        $months = function () use ($id) {
            $run = $this->generate()->assertOk()->json('data.id');
            $r = DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first();
            $f = app(PayrollService::class)->totals($r)['final'];
            $this->act($run, 'ungenerate')->assertOk();

            return [$f['n'], $f['bj']];
        };
        $this->assertSame([2, '1000000'], $months());
        $this->master('/policy', 'pph', ['bj_months' => 'From the first salary month']);
        $this->assertSame([1, '500000'], $months());
    }

    public function test_a_thr_after_the_leaving_month_taxes_the_year_again_with_only_the_tax_withheld(): void
    {
        $a = $this->employee('E1', '30000000', ['join_date' => '2026-10-01']);
        $setup = ['kode' => 'THRN', 'nama' => 'THR Natal', 'agama' => '', 'cutoff' => '2026-12-20', 'min_mos' => '1', 'prorata' => 'Days worked / 365', 'basis' => 'Basic salary', 'kali' => '1',
            'kode_komponen_gaji' => 'T01', 'add_code' => '', 'resign_rule' => 'Paid if within 30 days before the holiday', 'excl_type' => '', 'tka_rule' => 'Not paid',
            // the company chose to tax the year again (the default is Mantan Pegawai; the user, 12-12-2026)
            'leaver_tax' => 'Re-final'];
        DB::connection('hris')->table('module_records')->insert(app(ModuleStore::class)->columns('/thr_setup', 'THRN', $setup) + ['collection' => '/thr_setup', 'record_key' => 'THRN', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        $totals = fn (int $run) => app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->where('status', '<>', 'Replaced')->first());
        $oct = $this->generate('2026-10')->assertOk()->json('data.id');
        $this->act($oct, 'post')->assertOk();
        // leaves on 25 November, within 30 days of the cut-off: November is the final month
        DB::connection('hris')->table('employees')->where('id', $a)->update(['employment_status' => 'Inactive', 'resign_date' => '2026-11-25']);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->act($nov, 'post')->assertOk();
        $n = $totals($nov);
        $this->assertSame('Resign', $n['final']['reason']);

        $thr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'THRN', 'cutoff' => '2026-12-20'])->assertOk()->json('data.id');
        $t = $totals($thr);
        $this->assertTrue(Q::pos($t['total']));
        // first the TER tax of the THR on the posted income of November (the month before), as Proint
        $tax = app(PayrollData::class)->load([$a], '2026')->tax;
        $ter = fn ($v) => Q::round(Q::pct($v, $tax->rate('A', $v)));
        $this->assertSame('2026-11', $t['basePeriod']);
        $this->assertSame((string) Q::sub($ter(Q::add($n['bruto'], $t['total'])), $ter($n['bruto'])), (string) Q::n($t['thrTer']));
        // then the year again with the THR: what was really withheld (October and the final November) counts, not the monthly TER
        $f = $t['refinal'];
        $this->assertSame((string) Q::add($totals($oct)['pph'], $n['pph']), (string) Q::n($f['withheld']));
        $this->assertSame((string) Q::n($n['final']['taxDue']), (string) Q::add($totals($oct)['pph'], $n['pph']));
        $this->assertSame((string) Q::sub($f['taxDue'], $f['withheld']), (string) Q::n($t['pph']));
        $this->assertSame((string) Q::sub($t['pph'], $t['thrTer']), (string) Q::n($f['back']));
        $this->assertTrue(Q::cmp($f['taxDue'], $n['final']['taxDue']) > 0);
    }
    /**
     * A PPh 21 Template that ends after the resign month (the PPh 21 end date of the old HRIS, extended for a THR; the user, 12-12-2026):
     * the resign month stays a TER month and the THR in the month the template ends gives the final tax of the year.
     */
    public function test_a_pph_template_ending_later_moves_the_final_tax_to_the_thr_month(): void
    {
        $a = $this->employee('E1', '30000000', ['join_date' => '2026-10-01']);
        $setup = ['kode' => 'THRN', 'nama' => 'THR Natal', 'agama' => '', 'cutoff' => '2026-12-20', 'min_mos' => '1', 'prorata' => 'Days worked / 365', 'basis' => 'Basic salary', 'kali' => '1',
            'kode_komponen_gaji' => 'T01', 'add_code' => '', 'resign_rule' => 'Paid if within 30 days before the holiday', 'excl_type' => '', 'tka_rule' => 'Not paid'];
        DB::connection('hris')->table('module_records')->insert(app(ModuleStore::class)->columns('/thr_setup', 'THRN', $setup) + ['collection' => '/thr_setup', 'record_key' => 'THRN', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $a, 'type' => 'PPH_TEMPLATE', 'code' => 'UMUM', 'is_active' => true, 'effective_from' => '2026-10-01', 'effective_to' => '2026-12-31', 'created_at' => HrisTime::now()]);
        $totals = fn (int $run) => app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->where('status', '<>', 'Replaced')->first());
        $oct = $this->generate('2026-10')->assertOk()->json('data.id');
        $this->act($oct, 'post')->assertOk();
        DB::connection('hris')->table('employees')->where('id', $a)->update(['employment_status' => 'Inactive', 'resign_date' => '2026-11-30']);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->act($nov, 'post')->assertOk();
        $n = $totals($nov);
        $this->assertArrayNotHasKey('final', $n);

        $thr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'THRN', 'cutoff' => '2026-12-20'])->assertOk()->json('data.id');
        $t = $totals($thr);
        $this->assertArrayNotHasKey('mantan', $t);
        $f = $t['refinal'];
        $this->assertSame(['2026-10', '2026-12', true], [$f['from'], $f['to'], $f['extended']]);
        $this->assertSame((string) Q::add($totals($oct)['pph'], $n['pph']), (string) Q::n($f['withheld']));
        $this->assertSame((string) Q::add($totals($oct)['bruto'], $n['bruto'], $t['total']), (string) Q::n($f['bruto']));
        $this->assertSame((string) Q::sub($f['taxDue'], $f['withheld']), (string) Q::n($t['pph']));
    }

    /**
     * Pay after the resign month (the user, 12-12-2026): THR by default as a Mantan Pegawai (Pasal 17 x bruto, BP 21, not in the
     * 1721-A1); other rights only through Monthly Salary Terminated Employee (the year again) or Mantan Pegawai; Other Income refuses
     * an employee who left unless he was processed for that month.
     */
    public function test_pay_after_leaving_goes_through_its_menus_with_their_own_tax(): void
    {
        $a = $this->employee('E1', '30000000', ['join_date' => '2026-10-01']);
        $setup = ['kode' => 'THRN', 'nama' => 'THR Natal', 'agama' => '', 'cutoff' => '2026-12-20', 'min_mos' => '1', 'prorata' => 'Days worked / 365', 'basis' => 'Basic salary', 'kali' => '1',
            'kode_komponen_gaji' => 'T01', 'add_code' => '', 'resign_rule' => 'Paid if within 30 days before the holiday', 'excl_type' => '', 'tka_rule' => 'Not paid'];
        DB::connection('hris')->table('module_records')->insert(app(ModuleStore::class)->columns('/thr_setup', 'THRN', $setup) + ['collection' => '/thr_setup', 'record_key' => 'THRN', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        $result = fn (int $run) => DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->where('status', '<>', 'Replaced')->first();
        $totals = fn (int $run) => app(PayrollService::class)->totals($result($run));
        $oct = $this->generate('2026-10')->assertOk()->json('data.id');
        $this->act($oct, 'post')->assertOk();
        DB::connection('hris')->table('employees')->where('id', $a)->update(['employment_status' => 'Inactive', 'resign_date' => '2026-11-25']);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->act($nov, 'post')->assertOk();
        $n = $totals($nov);
        $withheld = Q::add($totals($oct)['pph'], $n['pph']);

        // THR by default (TER, as Proint; the user, 13-12-2026): the final of November stays, the THR is taxed as an employee
        $thr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'THRN', 'cutoff' => '2026-12-20'])->assertOk()->json('data.id');
        $t = $totals($thr);
        $this->assertArrayNotHasKey('refinal', $t);
        $this->assertArrayNotHasKey('mantan', $t);
        $tax = app(\App\Services\Hris\Payroll\PayrollData::class)->load([$a], '2026')->tax;
        $ter = fn ($v) => Q::round(Q::pct($v, $tax->rate($t['cat'], $v)));
        $this->assertSame((string) Q::sub($ter(Q::add($t['month'], $t['total'])), $ter($t['month'])), (string) Q::n($t['pph']));
        // a resign date on the 1st of the THR month (a Transfer) with the final already done in November: that final is taxed again with
        // the THR, as Proint (the user, 13-12-2026: "Ikuti Proint: 0")
        $this->act($thr, 'ungenerate')->assertOk();
        DB::connection('hris')->table('employees')->where('id', $a)->update(['resign_date' => '2026-12-01']);
        $thr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'THRN', 'cutoff' => '2026-12-20'])->assertOk()->json('data.id');
        $t = $totals($thr);
        $this->assertSame(['2026-10', '2026-11'], [$t['refinal']['from'], $t['refinal']['to']]);
        $this->assertSame((string) Q::n($t['refinal']['last']), (string) Q::n($t['pph']));
        $this->assertSame((string) $withheld, (string) Q::n($t['refinal']['withheld']));
        $this->act($thr, 'ungenerate')->assertOk();
        DB::connection('hris')->table('employees')->where('id', $a)->update(['resign_date' => '2026-11-25']);
        $thr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'THRN', 'cutoff' => '2026-12-20'])->assertOk()->json('data.id');
        // THR Name with Mantan Pegawai: Pasal 17 x bruto (5% below 60 million), no re-final
        $this->act($thr, 'ungenerate')->assertOk();
        DB::connection('hris')->table('module_records')->insert(app(ModuleStore::class)->columns('/thr_setup', 'THRM', ['kode' => 'THRM', 'leaver_tax' => 'Mantan Pegawai'] + $setup) + ['collection' => '/thr_setup', 'record_key' => 'THRM', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        $thr = $this->generate('2026-12', ['type' => 'THR', 'code' => 'THRM', 'cutoff' => '2026-12-20'])->assertOk()->json('data.id');
        $t = $totals($thr);
        $this->assertArrayNotHasKey('refinal', $t);
        $this->assertSame((string) Q::round(Q::pct($t['total'], 5)), (string) Q::n($t['pph']));
        $this->assertSame((string) Q::n($t['total']), (string) Q::n($t['mantan']['bruto']));

        // December salary: the employee who left is not paid, and Other Income refuses him (a wrong employee ID)
        $dec = $this->generate('2026-12')->assertOk()->json('data.id');
        $this->assertNull($result($dec));
        $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-12', 'kode_komponen_gaji' => 'I12', 'upah' => '2000000']])->assertStatus(422)->assertJsonPath('errors.periode.0', fn ($m) => str_contains($m, 'Monthly Salary Terminated Employee'));

        // Monthly Salary Terminated Employee: the list (a posted termination), then Process puts him in December; the editor then adds his rights
        DB::connection('hris')->table('transactions')->insert(['type' => '/employee_termination', 'employee_id' => $a, 'transaction_date' => '2026-11-25', 'effective_date' => '2026-11-25', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $list = $this->api('GET', 'payroll/terminated?period=2026-12')->assertOk()->json('data.rows');
        $this->assertSame(['E1'], array_column($list, 'employee_no'));
        $this->assertFalse($list[0]['processed']);
        $this->api('POST', 'payroll/terminated/process', ['period' => '2026-12', 'employees' => ['E1', 'NOPE']])->assertOk()->assertJsonPath('data.errors.0.employee_no', 'NOPE');
        $this->assertSame('Processed', $result($dec)->status);
        // his rights of the month: a processed result locks Other Income, so Ungenerate first (he stays processed), then Process again
        $oi = $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-12', 'kode_komponen_gaji' => 'I12', 'upah' => '2000000']])->assertStatus(201)->json('data.id');
        $this->api('POST', "transactions/$oi/approve", ['version' => 1])->assertOk();
        $this->api('POST', "transactions/$oi/post", ['version' => 2])->assertStatus(409);
        $this->api('POST', 'payroll/terminated/ungenerate', ['period' => '2026-12', 'employees' => ['E1']])->assertOk()->assertJsonPath('data.employees', 1);
        $this->assertNull($result($dec));
        $this->assertTrue($this->api('GET', 'payroll/terminated?period=2026-12&tab=res')->json('data.rows.0.processed'));
        $this->api('POST', "transactions/$oi/post", ['version' => 2])->assertOk();
        $this->api('POST', 'payroll/terminated/process', ['period' => '2026-12', 'employees' => ['E1']])->assertOk();
        $d = $totals($dec);
        // no salary, no BPJS: only the item; the year again up to the resign month, the payment is income of November
        $this->assertSame('2000000', (string) Q::n($d['bruto']));
        $this->assertTrue(Q::zero($d['tkE']) && Q::zero($d['kesE']));
        $this->assertTrue($d['final']['refinal']);
        $this->assertSame('2026-11', $d['final']['to']);
        $this->assertSame(2, $d['final']['n']);
        $this->assertSame((string) Q::sub($d['final']['taxDue'], $withheld), (string) Q::n($d['pph']));
        $this->assertSame((string) Q::add($n['final']['bruto'], 2000000), (string) Q::n($d['final']['bruto']));
        $this->assertTrue($this->api('GET', 'payroll/terminated?period=2026-12&tab=res')->json('data.rows.0.processed'));
        // the third month after the resign month is refused (Mantan Pegawai)
        $this->api('POST', 'payroll/terminated/process', ['period' => '2027-02', 'employees' => ['E1']])->assertOk()->assertJsonPath('data.errors.0.message', fn ($m) => str_contains($m, 'Mantan Pegawai'));
        // Cancel takes him out of the month again
        $this->api('POST', 'payroll/terminated/cancel', ['period' => '2026-12', 'employees' => ['E1']])->assertOk();
        $this->assertNull($result($dec));

        // Mantan Pegawai: only for someone who left before the tax period; Pasal 17 x the bruto of the period, earlier entries first
        $this->master('/komponen_gaji', 'B09', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable']);
        $entry = fn (string $no, string $p, string $amount) => $this->api('POST', 'transactions', ['type' => '/mantan_pegawai', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => $p, 'tanggal' => $p.'-15', 'kode_komponen_gaji' => 'B09', 'upah' => $amount, 'kode_objek' => '21-100-04', 'deskripsi' => 'Bonus']]);
        $this->employee('E2');
        $entry('E2', '2027-01', '1000000')->assertStatus(422);
        $entry('E1', '2026-11', '1000000')->assertStatus(422);
        $preview = $this->api('POST', 'payroll/former/preview', ['employee_no' => 'E1', 'periode' => '2027-01', 'upah' => '70000000'])->assertOk()->json('data');
        $this->assertSame(['70000000', '4500000', '65500000'], [$preview['bruto'], $preview['pph'], $preview['thp']]);
        $one = $entry('E1', '2027-01', '50000000')->assertStatus(201)->json('data.id');
        foreach (['approve' => 1, 'post' => 2] as $action => $version) {
            $this->api('POST', "transactions/$one/$action", ['version' => $version])->assertOk();
        }
        $this->assertSame('2500000', $this->api('GET', "payroll/former/$one")->assertOk()->json('data.pph'));
        $two = $entry('E1', '2027-01', '20000000')->assertStatus(201)->json('data.id');
        // 10 million at 5% up to 60 million, 10 million at 15%
        $this->assertSame(['50000000', '2000000'], [$this->api('GET', "payroll/former/$two")->json('data.earlier'), $this->api('GET', "payroll/former/$two")->json('data.pph')]);
        // the e-Bupot BP 21 of the period: only posted entries, each with its own tax
        $rep = $this->api('GET', 'payroll/former/report?period=2027-01')->assertOk()->json('data.rows');
        $this->assertSame([['Mantan Pegawai', '50000000', '2500000', '21-100-11']], array_map(fn ($r) => [$r['source'], $r['bruto'], $r['pph'], $r['object_code']], $rep));
        // the THR of a Mantan Pegawai is a BP 21 of its month once posted
        $this->act($thr, 'post')->assertOk();
        $rep = $this->api('GET', 'payroll/former/report?period=2026-12')->assertOk()->json('data.rows');
        $this->assertSame([['THR / Bonus', (string) Q::round($t['total']), (string) Q::n($t['pph'])]], array_map(fn ($r) => [$r['source'], $r['bruto'], $r['pph']], $rep));
        $pdf = $this->api('GET', "payroll/former/$one/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
    }

    /** Monthly Salary Terminated Employee (findings A2-29/A2-31, 16-12-2026): listed at once (no search needed), only in the 2 months after
     * the resign month, searched, filtered by resign month and paged on the server; processed employees are in the Process Result tab. */
    public function test_the_terminated_employee_list_is_searched_and_paged_on_the_server(): void
    {
        $db = DB::connection('hris');
        $leave = function (string $no, string $date, bool $posted = true) use ($db) {
            $id = $this->employee($no, '10000000', ['resign_date' => $date, 'termination_code' => 'RSG']);
            if ($posted) {
                $db->table('transactions')->insert(['type' => '/employee_termination', 'employee_id' => $id, 'transaction_date' => $date, 'effective_date' => $date, 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
            }

            return $id;
        };
        $a = $leave('E1', '2026-11-25');
        $leave('E2', '2027-01-15');
        $leave('E3', '2026-11-10', false);
        $leave('E4', '2025-06-01');
        $this->employee('E5');
        $leave('E6', '2026-10-05');
        $leave('E7', '2026-09-30');
        $this->master('/template_gaji', 'SILVER', ['tpl_items' => 'I01,I12']);
        $db->table('employee_assignments')->insert(['employee_id' => $a, 'type' => 'SALARY_TEMPLATE', 'code' => 'SILVER', 'effective_from' => '2025-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $get = fn (string $q = '') => $this->api('GET', 'payroll/terminated?period=2026-12'.$q)->assertOk()->json('data');
        // December: resigned in October or November only (not September, not a later end date)
        $d = $get();
        $this->assertSame(['open' => 2, 'res' => 0], $d['counts']);
        $this->assertSame(['2026-10', '2026-11'], $d['resign_months']);
        $this->assertSame(['E1', 'E6'], array_column($d['rows'], 'employee_no'));
        $this->assertSame([true, true], array_column($d['rows'], 'payable'));
        $this->assertSame(['SILVER', null], array_column($d['rows'], 'template'));
        $this->assertSame(['E6'], array_column($get('&resign_month=2026-10')['rows'], 'employee_no'));
        $this->api('GET', 'payroll/terminated?period=2026-12&resign_month=2026-09')->assertStatus(422)->assertJsonValidationErrors('resign_month');
        $this->assertSame(['E6'], array_column($get('&search=E6')['rows'], 'employee_no'));
        $this->assertSame(['E1'], array_column($get('&search=Person%20E1')['rows'], 'employee_no'));
        $page = $get('&limit=1&page=2');
        $this->assertSame([2, ['E6']], [$page['total'], array_column($page['rows'], 'employee_no')]);
        $this->assertSame([], $get('&tab=res')['rows']);
        // not in the resign month itself, nor in the third month after it
        $this->assertSame(['E6', 'E7'], array_column($this->api('GET', 'payroll/terminated?period=2026-11')->json('data.rows'), 'employee_no'));
        $this->assertSame([], $this->api('GET', 'payroll/terminated?period=2026-09&search=E7')->json('data.rows'));
        $this->api('POST', 'payroll/terminated/process', ['period' => '2026-12', 'employees' => ['E7']])->assertOk()
            ->assertJsonPath('data.errors.0.message', fn ($m) => str_contains($m, 'only in 2026-10 or 2026-11'));
        $db->table('transactions')->insert(['type' => '/terminated_salary', 'employee_id' => $a, 'transaction_date' => '2026-12-01', 'period' => '2026-12', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $res = $get('&tab=res');
        $this->assertSame([['open' => 1, 'res' => 1], ['E1'], true], [$res['counts'], array_column($res['rows'], 'employee_no'), $res['rows'][0]['processed']]);
        $this->assertSame(['E6'], array_column($get()['rows'], 'employee_no'));
        // January 2027: E1 (November 2026) is payable, a correction of 2026 (O-21, 17-12-2026); February 2027: E2 is payable
        $jan = $this->api('GET', 'payroll/terminated?period=2027-01')->json('data.rows');
        $this->assertSame([['E1', true]], array_map(fn ($r) => [$r['employee_no'], $r['payable']], $jan));
        $this->assertSame(['E2'], array_column($this->api('GET', 'payroll/terminated?period=2027-02')->json('data.rows'), 'employee_no'));
        $this->api('GET', 'payroll/terminated?period=2026-12&tab=all')->assertStatus(422);
    }

    /** A2-29/A2-30: the payment pays only the items of the salary template of the resign month; Other Income refuses another item;
     * the tax correction report gives the yearly tax before and after, the month processed and the month to correct. */
    public function test_a_terminated_payment_pays_the_template_items_and_reports_the_tax_correction(): void
    {
        $db = DB::connection('hris');
        $a = $this->employee('E1', '10000000', ['join_date' => '2026-10-01']);
        $oct = $this->generate('2026-10')->assertOk()->json('data.id');
        $this->act($oct, 'post')->assertOk();
        $db->table('employees')->where('id', $a)->update(['employment_status' => 'Inactive', 'resign_date' => '2026-11-25', 'termination_code' => 'RSG']);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->act($nov, 'post')->assertOk();
        $db->table('transactions')->insert(['type' => '/employee_termination', 'employee_id' => $a, 'transaction_date' => '2026-11-25', 'effective_date' => '2026-11-25', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $db->table('transactions')->insert(['type' => '/terminated_salary', 'employee_id' => $a, 'transaction_date' => '2026-12-01', 'period' => '2026-12', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        // two items entered before the template existed; the template of the resign month has only I12
        $this->income($a, '2000000', 'I12', '2026-12');
        $this->income($a, '100000', 'D51', '2026-12');
        $this->master('/template_gaji', 'SILVER', ['tpl_items' => 'I01,I12']);
        $db->table('employee_assignments')->insert(['employee_id' => $a, 'type' => 'SALARY_TEMPLATE', 'code' => 'SILVER', 'effective_from' => '2026-10-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $this->api('POST', 'transactions', ['type' => '/ScreenSalaryAdjustment', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['periode' => '2026-12', 'kode_komponen_gaji' => 'D51', 'upah' => '50000']])->assertStatus(422)->assertJsonPath('errors.kode_komponen_gaji.0', fn ($m) => str_contains($m, 'salary template'));
        $this->api('POST', 'payroll/terminated/process', ['period' => '2026-12', 'employees' => ['E1']])->assertOk()->assertJsonPath('data.errors', []);
        $dec = $db->table('payroll_runs')->where('type', 'Salary')->where('period', '2026-12')->value('id');
        $t = app(PayrollService::class)->totals($db->table('payroll_results')->where('run_id', $dec)->where('employee_id', $a)->where('status', '<>', 'Replaced')->first());
        $this->assertSame([['I12', '2000000']], array_map(fn ($c) => [$c[0], (string) Q::n($c[1])], $t['comp']));
        $this->assertTrue($t['final']['refinal']);
        // the report: processed in December, the tax of November (resign month) is corrected; the difference is this payment and its tax
        $rows = $this->api('GET', 'payroll/terminated/tax?year=2026')->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $r = $rows[0];
        $this->assertSame(['E1', '2026-12', '2026-11', '2026-10'], [$r['employee_no'], $r['processed_period'], $r['correction_period'], $r['m1']]);
        $this->assertSame(['2000000', (string) Q::n($t['pph'])], [$r['difference']['bruto'], (string) Q::n($r['difference']['pph'])]);
        $this->assertSame((string) Q::n($t['final']['bruto']), (string) Q::add($r['before']['bruto'], $r['difference']['bruto']));
        $this->assertSame((string) Q::n($r['after']['pph']), (string) Q::add($r['before']['pph'], $r['difference']['pph']));
        $this->assertSame([], $this->api('GET', 'payroll/terminated/tax?year=2025')->json('data.rows'));
        $this->api('GET', 'payroll/terminated/tax?year=26')->assertStatus(422);
    }

    /** O-21/O-22/O-23 (the user, 17-12-2026): resign November 2026, paid in January 2027 by Monthly Salary Terminated Employee: the final tax
     * of 2026 again (Pembetulan of November 2026); the difference is the PPh 21 (D04) of the slip and lowers the THP; the report by
     * correction year gives it under 2026. */
    public function test_a_terminated_payment_in_the_next_year_corrects_the_resign_year(): void
    {
        $db = DB::connection('hris');
        foreach (['A' => [[0, 5400000, 0], [5400001, 20000000, 5], [20000001, 0, 10]], 'B' => [[0, 0, 4]]] as $cat => $rows) {
            foreach ($rows as [$lo, $hi, $r]) {
                $this->master('/pph_ter', "2027|$cat|$lo", ['kode_ter' => "TER $cat", 'pendapatan_mulai' => (string) $lo, 'pendapatan_akhir' => (string) $hi, 'persentase' => (string) $r]);
            }
        }
        $a = $this->employee('E1', '10000000', ['join_date' => '2026-10-01']);
        $totals = fn (int $run) => app(PayrollService::class)->totals($db->table('payroll_results')->where('run_id', $run)->where('employee_id', $a)->where('status', '<>', 'Replaced')->first());
        $oct = $this->generate('2026-10')->assertOk()->json('data.id');
        $this->act($oct, 'post')->assertOk();
        $db->table('employees')->where('id', $a)->update(['employment_status' => 'Inactive', 'resign_date' => '2026-11-25', 'termination_code' => 'RSG']);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->act($nov, 'post')->assertOk();
        $n = $totals($nov);
        $withheld = Q::add($totals($oct)['pph'], $n['pph']);
        $db->table('transactions')->insert(['type' => '/employee_termination', 'employee_id' => $a, 'transaction_date' => '2026-11-25', 'effective_date' => '2026-11-25', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $this->api('POST', 'payroll/terminated/process', ['period' => '2027-01', 'employees' => ['E1']])->assertOk()->assertJsonPath('data.errors', []);
        $jan = (int) $db->table('payroll_runs')->where('type', 'Salary')->where('period', '2027-01')->value('id');
        $this->api('POST', 'payroll/terminated/ungenerate', ['period' => '2027-01', 'employees' => ['E1']])->assertOk();
        $this->income($a, '200000000', 'I12', '2027-01');
        $this->api('POST', 'payroll/terminated/process', ['period' => '2027-01', 'employees' => ['E1']])->assertOk()->assertJsonPath('data.errors', []);
        $d = $totals($jan);
        $this->assertSame('200000000', (string) Q::n($d['bruto']));
        $this->assertTrue($d['final']['refinal']);
        $this->assertSame(['2026-10', '2026-11'], [$d['final']['from'], $d['final']['to']]);
        $this->assertSame((string) Q::add($n['final']['bruto'], 200000000), (string) Q::n($d['final']['bruto']));
        $this->assertSame((string) Q::sub($d['final']['taxDue'], $withheld), (string) Q::n($d['pph']));
        $this->assertTrue(Q::pos($d['pph']));
        // O-22: the difference is the D04 line of the slip and lowers the take-home pay
        $rid = (int) $db->table('payroll_results')->where('run_id', $jan)->where('employee_id', $a)->where('status', '<>', 'Replaced')->value('id');
        $slip = collect($this->api('GET', "payroll/runs/$jan/results/$rid")->assertOk()->json('data.slip'))->keyBy('item');
        $this->assertSame((string) Q::n($d['pph']), (string) Q::n($slip['D04']['amount']));
        $this->assertSame((string) Q::sub(200000000, $d['pph']), (string) Q::n($d['thp']));
        // O-23: under 2026 by correction year, not by processed year; under 2027 by processed year
        $this->assertSame([['2027-01', '2026-11']], array_map(fn ($r) => [$r['processed_period'], $r['correction_period']], $this->api('GET', 'payroll/terminated/tax?year=2026&by=correction')->assertOk()->json('data.rows')));
        $this->assertSame([], $this->api('GET', 'payroll/terminated/tax?year=2026')->json('data.rows'));
        $this->assertCount(1, $this->api('GET', 'payroll/terminated/tax?year=2027')->json('data.rows'));
        // Display PPh-21 (the user, 17-12-2026): the payment is in November 2026 (the month it corrects) with Processed In, not in January 2027
        $months = collect($this->api('GET', 'pph/detail?employee=E1&year=2026')->assertOk()->json('data.months'))->keyBy('p');
        $this->assertSame(['2026-10', '2026-11'], $months->keys()->all());
        $c = $months['2026-11']['corrections'];
        $this->assertSame([['2027-01', (string) Q::n($d['pph'])]], array_map(fn ($x) => [$x['processed_in'], (string) Q::n($x['pph'])], $c));
        $this->assertSame((string) Q::add($n['bruto'], 200000000), (string) Q::n($months['2026-11']['bruto']));
        $this->assertSame((string) Q::n($d['final']['taxDue']), (string) Q::add($months['2026-10']['pph'], $months['2026-11']['pph']));
        $this->assertSame([], $this->api('GET', 'pph/items?from=2027-01&to=2027-01')->assertOk()->json('data.rows'));
        // Annual: the year 2026 adds up to the final tax of the A1; 2027 does not count it
        $year = collect($this->api('GET', 'payroll/tax-year?year=2026')->assertOk()->json('data'))->keyBy('no')['E1'];
        $this->assertSame([2, ['2027-01'], (int) (string) Q::round($d['final']['taxDue'])], [$year['m'], $year['corr'], (int) round($year['p'])]);
        $this->assertSame((int) (string) Q::round($d['final']['bruto']), (int) round($year['b']));
        $this->assertArrayNotHasKey('E1', collect($this->api('GET', 'payroll/tax-year?year=2027')->json('data'))->keyBy('no')->all());
    }

    /** A move to another company in the group (also without a PCN, as in imported history): the old one gives the final tax, the new one starts again (the user, 08-12-2026). */
    public function test_a_move_to_another_company_ends_the_tax_period_at_the_old_one(): void
    {
        $id = $this->employee('E1', '30000000', ['join_date' => '2026-09-01']);
        $totals = fn (int $run) => app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        foreach (['2026-09', '2026-10'] as $p) {
            $run = $this->generate($p)->assertOk()->json('data.id');
            $this->assertArrayNotHasKey('final', $totals($run));
            $this->act($run, 'post')->assertOk();
        }
        // from November at J26
        DB::connection('hris')->table('employees')->where('id', $id)->update(['company_code' => 'J26']);
        $nov = $this->generate('2026-11', ['companies' => ['J26']])->assertOk()->json('data.id');
        $this->act($nov, 'post')->assertOk();
        $data = app(PayrollData::class)->load([$id], '2026');
        $this->assertSame(11, $data->companyMonth($id, '2026-12'));
        $this->assertTrue($data->leavesCompany($id, '2026-10'));
        $this->assertFalse($data->leavesCompany($id, '2026-09'));
        $this->assertFalse($data->leavesCompany($id, '2026-11'));
        // October again: the last month at O01 is final, over September and October only
        $oct = (new \App\Services\Hris\Payroll\Engine($data))->calculate($id, '2026-10');
        $this->assertSame('Transfer', $oct['final']['reason']);
        $this->assertSame(2, $oct['final']['n']);
        // December at J26: November and December only
        $dec = $this->generate('2026-12', ['companies' => ['J26']])->assertOk()->json('data.id');
        $f = $totals($dec)['final'];
        $this->assertSame('December', $f['reason']);
        $this->assertSame(2, $f['n']);
        $this->assertSame((string) Q::add($totals($nov)['bruto'], $totals($dec)['bruto']), (string) Q::n($f['bruto']));
    }
    /**
     * A move to another company that came after the last month at the old one was posted: that month stays TER and PPh21
     * Final gives the final tax of the old company, like a termination after the payroll (the user, 08-12-2026 and 12-12-2026).
     */
    public function test_a_move_known_after_the_last_month_at_the_old_company_is_finalized_in_pph21_final(): void
    {
        $id = $this->employee('E1', '30000000', ['join_date' => '2026-09-01']);
        $db = DB::connection('hris');
        foreach (['2026-09', '2026-10'] as $p) {
            $this->act($this->generate($p)->assertOk()->json('data.id'), 'post')->assertOk();
        }
        $db->table('employees')->where('id', $id)->update(['company_code' => 'J26']);
        $nov = $this->generate('2026-11', ['companies' => ['J26']])->assertOk()->json('data.id');
        $this->act($nov, 'post')->assertOk();
        // without a PCN to J26 it cannot be processed
        $c = $this->api('GET', 'payroll/final/cases')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['Transfer', '2026-10', '2026-10-31', 'O01', 'J26', null], [$c['reason'], $c['period'], $c['resign_date'], $c['company'], $c['to_company'], $c['id']]);
        $this->assertStringContainsString('no posted PCN', $c['why']);
        // a migrated PCN: only its company and date
        $pcn = $db->table('transactions')->insertGetId(['type' => '/employee_movement', 'employee_id' => $id, 'company_code' => 'J26', 'transaction_date' => '2026-11-01', 'effective_date' => '2026-11-01',
            'status' => 'Posted', 'is_historical' => true, 'posted_at' => HrisTime::now(), 'data' => '{}', 'created_at' => HrisTime::now()]);
        $this->api('GET', 'payroll/final/cases')->assertOk()->assertJsonPath('data.0.id', $pcn)->assertJsonPath('data.0.why', null);
        $payroll = $db->table('payroll_results')->orderBy('id')->get()->toArray();
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ['payroll/final', ['terminations' => [$pcn]]])));
        $r = $this->api('GET', 'payroll/final')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['2026-10', 'Transfer', 'O01', false, 9, 10, 2], [$r['period'], $r['reason'], $r['company_code'], $r['outdated'], $r['m1'], $r['m2'], $r['n']]);
        // the same final tax as the payroll of October gives when the move is known in time
        $data = app(PayrollData::class)->load([$id], '2026');
        $oct = (new \App\Services\Hris\Payroll\Engine($data))->calculate($id, '2026-10');
        $this->assertSame('Transfer', $oct['final']['reason']);
        $this->assertSame((string) Q::n($oct['final']['taxDue']), (string) Q::n($r['d']['tax']));
        $this->assertSame((string) Q::n($oct['final']['last']), (string) Q::n($r['after']['pph']));
        // payroll never changes; done once
        $this->assertEquals($payroll, $db->table('payroll_results')->where('id', '<=', end($payroll)->id)->orderBy('id')->get()->toArray());
        $this->assertSame([], $this->api('GET', 'payroll/final/cases')->json('data'));
        $this->api('POST', "payroll/final/{$r['id']}/cancel", ['version' => $r['version']])->assertOk();
        $this->api('GET', 'payroll/final/cases')->assertOk()->assertJsonPath('data.0.id', $pcn);
    }
    /**
     * A migrated PCN keeps no old values and the master already has the new company: the months before it take the job of the
     * last posted slip, so the last month at the old company is paid there with the final tax (the user, 12-12-2026).
     */
    public function test_the_months_before_a_migrated_pcn_keep_the_job_of_the_last_posted_slip(): void
    {
        $id = $this->employee('E1', '30000000', ['join_date' => '2026-09-01']);
        $db = DB::connection('hris');
        $totals = fn (int $run) => app(PayrollService::class)->totals($db->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        foreach (['2026-09', '2026-10'] as $p) {
            $this->act($this->generate($p)->assertOk()->json('data.id'), 'post')->assertOk();
        }
        $old = (array) $db->table('employees')->where('id', $id)->first(['physical_location_code', 'payroll_location_code', 'department_code']);
        $db->table('employees')->where('id', $id)->update(['company_code' => 'J26', 'department_code' => 'NEWDEPT']);
        $db->table('transactions')->insert(['type' => '/employee_movement', 'employee_id' => $id, 'company_code' => 'J26', 'transaction_date' => '2026-11-20', 'effective_date' => '2026-12-01',
            'status' => 'Posted', 'is_historical' => true, 'posted_at' => HrisTime::now(), 'data' => '{}', 'created_at' => HrisTime::now()]);
        $data = app(PayrollData::class)->load([$id], '2026');
        $this->assertSame(['O01', $old['department_code']], [$data->employee($id, '2026-11')['company'], $data->employee($id, '2026-11')['department']]);
        $this->assertSame(['J26', 'NEWDEPT'], [$data->employee($id, '2026-12')['company'], $data->employee($id, '2026-12')['department']]);
        $this->assertTrue($data->leavesCompany($id, '2026-11'));
        // November at the old company, final over September to November
        $this->generate('2026-11', ['companies' => ['J26']])->assertOk()->assertJsonPath('data.employees', 0);
        $nov = $this->generate('2026-11')->assertOk()->assertJsonPath('data.employees', 1)->json('data.id');
        $r = $db->table('payroll_results')->where('run_id', $nov)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first();
        $this->assertSame(['O01', $old['department_code']], [$r->company_code, $r->department_code]);
        $this->assertSame(['Transfer', 3], [$totals($nov)['final']['reason'], $totals($nov)['final']['n']]);
        $this->act($nov, 'post')->assertOk();
        // December at the new company, a new tax period
        $dec = $this->generate('2026-12', ['companies' => ['J26']])->assertOk()->assertJsonPath('data.employees', 1)->json('data.id');
        $this->assertSame(['December', 1], [$totals($dec)['final']['reason'], $totals($dec)['final']['n']]);
        $this->assertSame('NEWDEPT', $db->table('payroll_results')->where('run_id', $dec)->where('employee_id', $id)->value('department_code'));
    }

    /** Not paid in a month whose salary was posted for others (entered later, paid the next month): no income of that month in the final tax (2026020193, the user 12-12-2026). */
    public function test_a_month_posted_without_the_employee_is_no_income_in_the_final_tax(): void
    {
        $this->employee('E0');
        $this->act($this->generate('2026-09')->assertOk()->json('data.id'), 'post')->assertOk();
        $id = $this->employee('E1', '8000000', ['join_date' => '2026-09-01']);
        $db = DB::connection('hris');
        $totals = fn (int $run) => app(PayrollService::class)->totals($db->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        $oct = $this->generate('2026-10')->assertOk()->json('data.id');
        $this->act($oct, 'post')->assertOk();
        $db->table('employees')->where('id', $id)->update(['resign_date' => '2026-11-20']);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $f = $totals($nov)['final'];
        // September was paid with October: not taxed again, and no TER of September counts as paid
        // the job cost months follow the policy (here From the join month: September to November)
        $this->assertSame(['Resign', 3], [$f['reason'], $f['n']]);
        $this->assertSame((string) Q::add($totals($oct)['bruto'], $totals($nov)['bruto']), (string) Q::n($f['bruto']));
        $this->assertSame((string) Q::n($totals($oct)['pph']), (string) Q::n($f['terPaid']));
    }

    /** An imported join month after the cut-off day that the next imported month paid again counts once in the tax of the year (2026060747, the user 12-12-2026). */
    public function test_an_imported_join_month_paid_again_next_month_counts_once(): void
    {
        $id = $this->employee('E1', '12000000', ['join_date' => '2026-09-01']);
        $db = DB::connection('hris');
        $totals = fn (int $run) => app(PayrollService::class)->totals($db->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        $runs = [];
        foreach (['2026-09', '2026-10'] as $p) {
            $runs[$p] = $this->generate($p)->assertOk()->json('data.id');
            $this->act($runs[$p], 'post')->assertOk();
        }
        // as imported from the old HRIS: joined after the cut-off day, the join month has its own slip
        $db->table('employees')->where('id', $id)->update(['join_date' => '2026-09-20']);
        $db->table('payroll_runs')->whereIn('id', $runs)->update(['is_historical' => true]);
        $data = app(PayrollData::class)->load([$id], '2026');
        $this->assertTrue($data->carriedJoin($id, '2026-09'));
        $this->assertTrue(Q::zero($data->posted($id, '2026-09')['bruto']));
        $this->assertSame((string) Q::n($totals($runs['2026-09'])['pph']), (string) Q::n($data->posted($id, '2026-09')['pph']));
        $db->table('payroll_runs')->where('id', $runs['2026-10'])->update(['is_historical' => false]);
        $this->assertFalse(app(PayrollData::class)->load([$id], '2026')->carriedJoin($id, '2026-09'));
        $db->table('payroll_runs')->where('id', $runs['2026-10'])->update(['is_historical' => true]);
        $db->table('employees')->where('id', $id)->update(['resign_date' => '2026-11-20']);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $f = $totals($nov)['final'];
        $this->assertSame((string) Q::add($totals($runs['2026-10'])['bruto'], $totals($nov)['bruto']), (string) Q::n($f['bruto']));
        $this->assertSame((string) Q::add($totals($runs['2026-09'])['pph'], $totals($runs['2026-10'])['pph']), (string) Q::n($f['terPaid']));
    }

    /** A negative amount of an Income item (I07 Rapel (+) -641.060 takes back an overpayment) lowers the gross, the BPJS base and the bruto, as the old HRIS (2026060736, the user 12-12-2026). */
    public function test_a_negative_income_item_lowers_the_gross_the_bpjs_base_and_the_bruto(): void
    {
        $this->master('/komponen_gaji', 'I07', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'Yes', 'bpjs_kes_base' => 'No']);
        $a = $this->employee('E1', '10000000');
        $b = $this->employee('E2', '10000000');
        // the screen takes 0 or more; a negative amount comes only from the old HRIS (migrated)
        $tx = $this->income($a, '1000000', 'I07');
        DB::connection('hris')->table('transaction_lines')->where('transaction_id', $tx)
            ->update(['amount_encrypted' => app(SalaryVault::class)->seal(SalaryVault::purpose('transaction_lines.amount', $a), '-1000000')]);
        $run = $this->generate()->assertOk()->json('data.id');
        $t = fn (int $id) => app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        [$ta, $tb] = [$t($a), $t($b)];
        $this->assertSame((string) Q::sub($tb['tk']['base'], 1000000), (string) Q::n($ta['tk']['base']));
        $this->assertSame((string) Q::sub($tb['gross'], 1000000), (string) Q::n($ta['gross']));
        $this->assertSame((string) Q::n($tb['kesE']), (string) Q::n($ta['kesE']));
        $this->assertTrue(Q::cmp($ta['bruto'], Q::sub($tb['bruto'], 1000000)) < 0);
        $this->assertTrue(Q::zero($ta['ded']));
        $this->assertContains(['I07', 'Income', '-1000000'], PayrollService::slip('Salary', $ta));
        // take home pay: the gross less the employee BPJS and the tax, as before
        $this->assertSame((string) Q::sub($ta['gross'], $ta['kesE'], $ta['tkE'], $ta['pph']), (string) Q::n($ta['thp']));
    }
    /** Joined before the cut-off day but entered after that month was posted: the days are paid the next month (as the old HRIS; the user, 08-12-2026). */
    public function test_a_hire_entered_after_the_join_month_was_posted_gets_those_days_next_month(): void
    {
        $this->employee('E1', '10000000');
        $oct = $this->generate('2026-10')->assertOk()->json('data.id');
        $this->act($oct, 'post')->assertOk();
        $late = $this->employee('E2', '3100000', ['join_date' => '2026-10-05']);
        $on = $this->employee('E3', '3100000', ['join_date' => '2026-11-05']);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $basic = fn (int $id) => (string) Q::n(app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $nov)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first())['basic']);
        // 27 of 31 days of October and the whole of November
        $this->assertSame('5800000', $basic($late));
        // joined in November itself: only November
        $this->assertSame((string) Q::round(Q::mul(3100000, Q::div(26, 30))), $basic($on));
    }
    /** Not registered in BPJS (no membership row, as imported from the old HRIS): nothing is charged (the user, 08-12-2026). */
    public function test_an_employee_without_a_bpjs_membership_pays_no_bpjs(): void
    {
        $a = $this->employee('E1');
        $b = $this->employee('E2');
        DB::connection('hris')->table('employee_assignments')->where('employee_id', $b)->whereIn('type', ['BPJS_HEALTH', 'BPJS_EMPLOYMENT'])->delete();
        $run = $this->generate()->assertOk()->json('data.id');
        $t = fn (int $id) => app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        $this->assertTrue(Q::pos($t($a)['kesE']) && Q::pos($t($a)['tkE']));
        foreach (['kesE', 'kesC', 'tkE', 'tkC'] as $k) {
            $this->assertTrue(Q::zero($t($b)[$k]), $k);
        }
    }
    /** Salary by Schedule is paid as scheduled, and criteria with Prorate = No in full: neither is prorated in a leaving month (as the old HRIS; the user, 08-12-2026). */
    public function test_a_schedule_and_an_unprorated_criteria_item_are_not_prorated(): void
    {
        $this->master('/komponen_gaji', 'I17', ['metode' => 'Items by Schedule', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $this->master('/komponen_gaji', 'I10', ['metode' => 'Items by Schedule', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        // leaves on 15 November: half of November
        $id = $this->employee('E1', '3000000', ['resign_date' => '2026-11-15']);
        foreach (['I17' => '3225806', 'I10' => '500000'] as $code => $amount) {
            $this->posted('/salary_by_schedule', ['kode_komponen_gaji' => $code, 'tanggal_awal' => '2026-11-01', 'tanggal_akhir' => '2026-11-30', 'interval_per_periode' => '1', 'upah_per_periode' => $amount], 'E1');
        }
        // the I10 schedule comes from the PCN or the new employee; a schedule of an item paid by schedule from its Salary by
        // Criteria cannot be added by hand (UAT 11-12-2026), so the criteria are set after the schedules
        $this->master('/kriteria_gaji', 'I10', ['kode' => 'I10', 'kriteria' => 'Job Level', 'start_date' => '2026-01-01', 'end_date' => '2999-12-31', 'prorate' => 'No', 'dari_sk' => 'Yes', 'jadwal' => 'Yes']);
        $run = $this->generate()->assertOk()->json('data.id');
        $t = app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        $comp = [];
        foreach ($t['comp'] as $c) {
            $comp[$c[2] ?? $c[0]] = (string) Q::n($c[1]);
        }
        $this->assertSame('1500000', (string) Q::n($t['basic']));
        $this->assertSame('3225806', $comp['I17'] ?? null);
        $this->assertSame('500000', $comp['I10'] ?? null);
    }

    /**
     * USER DECISION B (13-12-2026): a KPP change at the same company makes the month before it final for the old KPP, and the
     * month of the change starts a new tax period. A change known after that month was posted without a final keeps the period.
     */
    public function test_a_kpp_change_finalizes_the_month_before_and_starts_a_new_tax_period(): void
    {
        $kpp = fn (int $id, string $code, string $from) => DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $id, 'type' => 'KPP', 'code' => $code,
            'is_active' => true, 'effective_from' => $from, 'created_at' => HrisTime::now()]);
        $a = $this->employee('E1', '30000000', ['join_date' => '2026-09-01']);
        $b = $this->employee('E2', '30000000', ['join_date' => '2026-09-01']);
        $kpp($a, 'K1', '2026-01-01');
        $kpp($b, 'K1', '2026-01-01');
        $totals = fn (int $run, int $id) => app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        $sep = $this->generate('2026-09')->assertOk()->json('data.id');
        $this->act($sep, 'post')->assertOk();
        // E1 moves to K2 from November, known before October is generated
        $kpp($a, 'K2', '2026-11-01');
        $oct = $this->generate('2026-10')->assertOk()->json('data.id');
        $f = $totals($oct, $a)['final'] ?? null;
        $this->assertSame(['KPP Change', 2], [$f['reason'] ?? null, $f['n'] ?? null]);
        $this->assertSame('K1', $totals($oct, $a)['kpp']);
        $this->assertArrayNotHasKey('final', $totals($oct, $b));
        $this->act($oct, 'post')->assertOk();
        // E2 moves to K2 from November too, but October is already posted without a final: the period goes on
        $kpp($b, 'K2', '2026-11-01');
        $data = app(PayrollData::class)->load([$a, $b], '2026');
        $this->assertSame([11, 'KPP Change', null], [$data->companyMonth($a, '2026-12'), $data->periodEnd($a, '2026-10'), $data->periodEnd($a, '2026-11')]);
        $this->assertSame([null, null], [$data->companyMonth($b, '2026-12'), $data->periodEnd($b, '2026-10')]);
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->assertArrayNotHasKey('final', $totals($nov, $a));
        $this->assertSame('K2', $totals($nov, $a)['kpp']);
        $this->act($nov, 'post')->assertOk();
        // December under K2: November and December only; E2 the whole time from September
        $dec = $this->generate('2026-12')->assertOk()->json('data.id');
        $fa = $totals($dec, $a)['final'];
        $this->assertSame(['December', 2], [$fa['reason'], $fa['n']]);
        $this->assertSame((string) Q::add($totals($nov, $a)['bruto'], $totals($dec, $a)['bruto']), (string) Q::n($fa['bruto']));
        $this->assertSame(['December', 4], [$totals($dec, $b)['final']['reason'], $totals($dec, $b)['final']['n']]);
    }

    /** @return int the id of a posted transaction */
    private function posted(string $type, array $data, string $no): int
    {
        $id = $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => $no, 'request_id' => (string) \Illuminate\Support\Str::uuid(), 'data' => $data])->assertStatus(201)->json('data.id');
        $this->api('POST', "transactions/$id/approve", ['version' => 1])->assertOk();
        $this->api('POST', "transactions/$id/post", ['version' => 2])->assertOk();

        return $id;
    }
    public function test_monthly_salary_opens_month_by_month_after_the_bank_transfer(): void
    {
        // the user, 15-12-2026: January not processed but March could be processed - wrong; a new month opens after the transfer
        config(['hris.payroll_in_order' => true]);
        $this->employee('E1');
        $nov = $this->generate('2026-11')->assertOk()->json('data.id');
        $this->generate('2026-11')->assertOk();
        $this->generate('2027-01')->assertStatus(409)->assertJsonPath('code', 'ORDER');
        $this->generate('2026-12')->assertStatus(409)->assertJsonPath('code', 'ORDER');
        $this->act($nov, 'post')->assertOk();
        $this->generate('2026-12')->assertStatus(409)->assertJsonPath('code', 'ORDER');
        $this->assertFalse(DB::connection('hris')->table('payroll_runs')->where('period', '2026-12')->exists());
        $this->act($nov, 'transfer', ['date' => '2026-11-25'])->assertOk()->assertJsonPath('data.status', 'Transferred');
        $this->generate('2026-12')->assertOk();
        $this->generate('2026-10')->assertStatus(409)->assertJsonPath('code', 'ORDER');
        // and back month by month: November cannot change while December has results
        // (unpost and ungenerate of a transferred month already wait for its transfer to be canceled)
        foreach (['cancel-transfer', 'cancel-payment'] as $act) {
            $this->act($nov, $act)->assertStatus(409)->assertJsonPath('code', 'LATER_MONTH');
        }
        $dec = DB::connection('hris')->table('payroll_runs')->where('period', '2026-12')->value('id');
        $this->act($dec, 'ungenerate')->assertOk();
        $this->act($nov, 'cancel-transfer')->assertOk();
        $this->act($nov, 'unpost')->assertOk();


    }
}
