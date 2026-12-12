<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\EssMedicalPull;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryVault;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A medical claim approved by HR in ESS and paid by the employee is paid back through the payroll (the user, 05-12-2026). People and amounts are made up. */
class EssMedicalPullTest extends HrisTestCase
{
    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employee = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active',
            'company_code' => 'O01', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN',
            'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2020-01-15', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
        $this->account('ess', $this->group('ADM', 'Administrator'));
        Schema::connection('hris')->dropIfExists('trn_medical');
        Schema::connection('hris')->create('trn_medical', function (Blueprint $t) {
            $t->string('id', 17)->primary();
            $t->string('nik');
            $t->string('kode_medical_type');
            $t->date('tgl_dokumen');
            $t->enum('pembayaran_muka', ['Perusahaan', 'Employee'])->default('Employee');
            $t->integer('klaim_total')->nullable();
            $t->integer('klaim_total_penyesuaian')->nullable();
            foreach (['approved_hrd_at', 'rejected_hrd_at', 'rejected_superior_at', 'canceled_at', 'cancel_approved_at'] as $c) {
                $t->dateTime($c)->nullable();
            }
        });
        config(['hris_ess.enabled' => true, 'hris_ess.user' => 'ess', 'hris_ess.from' => '2026-11-01']);
        $this->app->instance(\App\Services\Hris\Bridge\EssPullSource::class, new TableEssPullSource);
    }

    protected function tearDown(): void
    {
        Schema::connection('hris')->dropIfExists('trn_medical');
        parent::tearDown();
    }

    private function claim(string $id, array $more): void
    {
        DB::connection('hris')->table('trn_medical')->insert($more + ['id' => $id, 'nik' => 'E1', 'kode_medical_type' => 'RJ', 'tgl_dokumen' => '2026-11-28',
            'pembayaran_muka' => 'Employee', 'klaim_total' => 500000]);
    }

    private function record(string $id): ?object
    {
        $r = app(ModuleStore::class)->query(EssMedicalPull::COLLECTION)->where('record_key', $id)->first();
        if ($r) {
            $r->fields = app(ModuleStore::class)->fields($r);
        }

        return $r;
    }

    /** a posted salary of a month, calculated at $at, with these income lines on the payslip */
    private function postedSalary(string $period, array $lines = [], ?string $at = null, ?int $employee = null): void
    {
        $employee ??= $this->employee;
        $db = DB::connection('hris');
        $run = $db->table('payroll_runs')->where('type', 'Salary')->where('period', $period)->value('id')
            ?? $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => $period, 'status' => 'Posted', 'engine_version' => 't', 'created_at' => HrisTime::now()]);
        $result = $db->table('payroll_results')->insertGetId(['run_id' => $run, 'employee_id' => $employee, 'status' => 'Posted', 'totals_encrypted' => 'x', 'created_at' => $at ?? HrisTime::now()]);
        $i = 0;
        foreach ($lines as $code => $amount) {
            $db->table('payroll_result_lines')->insert(['result_id' => $result, 'line_no' => ++$i, 'item_code' => $code, 'kind' => 'Income',
                'amount_encrypted' => app(SalaryVault::class)->seal(SalaryVault::purpose('payroll_result_lines.amount', $employee), $amount)]);
        }
    }

    /** sets when a claim began to wait for its month */
    /** HR posts every Open claim in the Medical module */
    private function postAll(): void
    {
        $ids = DB::connection('hris')->table('module_records')->where('collection', EssMedicalPull::COLLECTION)->where('status', 'Open')->pluck('id')->all();
        app(EssMedicalPull::class)->post($ids, (int) DB::connection('hris')->table('users')->value('id'));
    }

    private function since(string $id, string $at): void
    {
        $r = app(ModuleStore::class)->query(EssMedicalPull::COLLECTION)->where('record_key', $id)->first();
        DB::connection('hris')->table('module_records')->where('id', $r->id)->update(['data' => json_encode(['since' => $at] + json_decode($r->data, true))]);
    }

    private function medicalItem(): void
    {
        $this->master('/komponen_gaji', 'M02', ['metode' => 'System', 'sistem' => EssMedicalPull::METHOD, 'iod' => 'Income']);
    }

    public function test_approved_claims_paid_by_the_employee_are_taken_for_the_open_month_and_a_cancel_reverses_them(): void
    {
        $this->medicalItem();
        $this->postedSalary('2026-12');
        $this->claim('MDC26120000000001', ['klaim_total_penyesuaian' => 450000, 'approved_hrd_at' => '2026-11-20 10:00:00']);
        $this->claim('MDC26120000000002', ['approved_hrd_at' => '2026-12-03 10:00:00', 'klaim_total' => 300000]);           // December is posted: January
        $this->claim('MDC26120000000003', ['approved_hrd_at' => '2026-12-03 10:00:00', 'pembayaran_muka' => 'Perusahaan']); // paid by the company
        $this->claim('MDC26120000000004', []);                                                                                 // not approved by HR yet
        $this->claim('MDC26120000000005', ['approved_hrd_at' => '2026-12-03 10:00:00', 'nik' => 'E9']);                       // not in HRIS

        $this->assertSame(['taken' => 2, 'reversed' => 0, 'errors' => 1], app(EssMedicalPull::class)->run());
        $one = $this->record('MDC26120000000001');
        $this->assertSame(['Open', $this->employee, '2026-11', '450000'], [$one->status, (int) $one->employee_id, $one->fields['periode'], $one->fields['amount']]);
        // the amount is only in the private part
        $this->assertStringNotContainsString('450000', $one->data);
        $two = $this->record('MDC26120000000002');
        $this->assertSame(['2027-01', '300000'], [$two->fields['periode'], $two->fields['amount']]);
        $this->assertNull($this->record('MDC26120000000003'));
        $this->assertNull($this->record('MDC26120000000004'));
        $this->assertSame(['Error', 'The employee E9 is not in HRIS.'], [$this->record('MDC26120000000005')->status, $this->record('MDC26120000000005')->fields['message']]);
        // once only (the error is tried again)
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 1], app(EssMedicalPull::class)->run());
        $this->postAll();

        // canceled in ESS before it is paid: canceled in HRIS
        DB::connection('hris')->table('trn_medical')->where('id', 'MDC26120000000001')->update(['canceled_at' => '2026-11-25 08:00:00']);
        $this->assertSame(['taken' => 0, 'reversed' => 1, 'errors' => 1], app(EssMedicalPull::class)->run());
        $this->assertSame('Canceled', $this->record('MDC26120000000001')->status);

        // canceled in ESS after its month is posted with it: it stays paid, with a message for HR, once
        $this->postedSalary('2027-01', ['M02' => '300000']);
        DB::connection('hris')->table('trn_medical')->where('id', 'MDC26120000000002')->update(['cancel_approved_at' => '2027-02-02 08:00:00']);
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 2], app(EssMedicalPull::class)->run());
        $two = $this->record('MDC26120000000002');
        $this->assertSame('Active', $two->status);
        $this->assertStringContainsString('after it was paid in the payroll of 2027-01', $two->fields['message']);
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 1], app(EssMedicalPull::class)->run());
    }

    public function test_the_payroll_pays_the_claims_of_the_month_on_the_item_calculated_by_medical_claim(): void
    {
        foreach (['I01' => ['metode' => 'Individual', 'iod' => 'Income'], 'M02' => ['metode' => 'System', 'sistem' => EssMedicalPull::METHOD, 'iod' => 'Income']] as $k => $m) {
            $this->master('/komponen_gaji', $k, $m + ['pph21' => 'Taxable', 'bpjs_base' => 'No']);
        }
        $this->master('/bpjs_tk', 'TK', ['jkk' => '0.54', 'jk' => '0.3', 'jht_p' => '3.7', 'jht_tk' => '2', 'jp_p' => '2', 'jp_tk' => '1', 'maks_gaji_jp' => '11086300', 'maks_umur_jp' => '59', 'min_gaji' => '1000000']);
        $this->master('/bpjs_kesehatan', 'KS', ['perusahaan' => '4', 'karyawan' => '1', 'premi_maks' => '12000000', 'tipe_bpjs' => 'by Current Salary']);
        $this->master('/pph_ter', '2026|A|0', ['kode_ter' => 'TER A', 'pendapatan_mulai' => '0', 'pendapatan_akhir' => '0', 'persentase' => '5']);
        $this->master('/ptkp', 'P', ['jenis_ptkp' => 'TK/0', 'ptkp' => '54000000']);
        $this->master('/biaya_jabatan', 'B', ['persentase' => '5', 'maximum_biaya' => '500000']);
        $this->salary($this->employee, '10000000');
        $this->claim('MDC26110000000001', ['klaim_total_penyesuaian' => 450000, 'approved_hrd_at' => '2026-11-20 10:00:00']);
        $this->claim('MDC26110000000002', ['klaim_total' => 125000, 'approved_hrd_at' => '2026-11-21 10:00:00']);
        $this->claim('MDC26110000000003', ['klaim_total' => 70000, 'approved_hrd_at' => '2026-11-22 10:00:00']);
        $this->assertSame(['taken' => 3, 'reversed' => 0, 'errors' => 0], app(EssMedicalPull::class)->run());
        $comp0 = fn (string $p) => array_map(fn ($c) => [$c[0], Q::text($c[1])],
            (new Engine(app(PayrollData::class)->load([$this->employee], '2026')))->calculate($this->employee, $p)['comp']);
        // not posted in the Medical module: not paid
        $this->assertSame([], array_values(array_filter($comp0('2026-11'), fn ($c) => $c[0] === 'M02')));
        $this->postAll();
        DB::connection('hris')->table('trn_medical')->where('id', 'MDC26110000000003')->update(['canceled_at' => '2026-11-23 08:00:00']);
        $this->assertSame(['taken' => 0, 'reversed' => 1, 'errors' => 0], app(EssMedicalPull::class)->run());

        $comp = fn (string $p) => array_map(fn ($c) => [$c[0], Q::text($c[1])],
            (new Engine(app(PayrollData::class)->load([$this->employee], '2026')))->calculate($this->employee, $p)['comp']);
        $this->assertContains(['M02', '575000'], $comp('2026-11'));
        $this->assertSame([], array_values(array_filter($comp('2026-12'), fn ($c) => $c[0] === 'M02')));

        // without an item calculated by "Medical Claim (ESS)" nothing is paid
        DB::connection('hris')->table('master_records')->where('record_key', 'M02')->update(['data' => json_encode(['metode' => 'Editable', 'iod' => 'Income'])]);
        $this->assertSame([], array_values(array_filter($comp('2026-11'), fn ($c) => $c[0] === 'M02')));
    }

    public function test_a_claim_its_posted_month_did_not_pay_moves_to_the_next_open_month_and_nothing_is_paid_twice(): void
    {
        $this->medicalItem();
        $this->claim('MDC26110000000001', ['klaim_total' => 450000, 'approved_hrd_at' => '2026-11-10 10:00:00']);
        $this->claim('MDC26110000000002', ['klaim_total' => 125000, 'approved_hrd_at' => '2026-11-20 10:00:00']);
        $this->assertSame(['taken' => 2, 'reversed' => 0, 'errors' => 0], app(EssMedicalPull::class)->run());
        $this->postAll();
        // the November payroll was calculated on the 25th: the first claim was in, the second came in later
        $this->since('MDC26110000000001', '2026-11-11 08:00:00.000');
        $this->since('MDC26110000000002', '2026-11-26 08:00:00.000');
        $this->postedSalary('2026-11', ['M02' => '450000'], '2026-11-25 08:00:00.000');
        $this->postedSalary('2026-12', [], '2026-12-25 08:00:00.000');   // December is posted too: the next open month is January

        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 0], app(EssMedicalPull::class)->run());
        $one = $this->record('MDC26110000000001');
        $two = $this->record('MDC26110000000002');
        $this->assertSame(['2026-11', '2026-11'], [$one->fields['periode'], $one->fields['paid_in']]);
        $this->assertSame('2027-01', $two->fields['periode']);
        $this->assertArrayNotHasKey('paid_in', $two->fields);
        $this->assertStringContainsString('Not paid in the payroll of 2026-11', $two->fields['message']);
        // again: nothing changes
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 0], app(EssMedicalPull::class)->run());
        $this->assertSame('2027-01', $this->record('MDC26110000000002')->fields['periode']);

        // January posted without any medical line (no item yet): the claim moves on again
        $this->postedSalary('2027-01');
        app(EssMedicalPull::class)->run();
        $this->assertSame('2027-02', $this->record('MDC26110000000002')->fields['periode']);

        // February paid an amount that matches no set of claims: nothing moves, HR gets a message once
        $this->postedSalary('2027-02', ['M02' => '100000']);
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 1], app(EssMedicalPull::class)->run());
        $this->assertSame('2027-02', $this->record('MDC26110000000002')->fields['periode']);
        $this->assertStringContainsString('does not match the claims of the month', $this->record('MDC26110000000002')->fields['message']);
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 0], app(EssMedicalPull::class)->run());

        // the paid claim is not canceled by ESS any more
        DB::connection('hris')->table('trn_medical')->where('id', 'MDC26110000000001')->update(['canceled_at' => '2026-12-01 08:00:00']);
        $this->assertSame(['taken' => 0, 'reversed' => 0, 'errors' => 1], app(EssMedicalPull::class)->run());
        $this->assertSame('Active', $this->record('MDC26110000000001')->status);
    }

    public function test_hr_reads_the_claims_of_a_month_within_the_data_scope(): void
    {
        $this->medicalItem();
        DB::connection('hris')->table('employees')->insert(['employee_no' => 'E2', 'full_name' => 'Person E2', 'employment_status' => 'Active',
            'company_code' => 'O02', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN',
            'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2020-01-15', 'created_at' => HrisTime::now()]);
        $this->claim('MDC26110000000001', ['klaim_total' => 450000, 'approved_hrd_at' => '2026-11-10 10:00:00']);
        $this->claim('MDC26110000000002', ['klaim_total' => 90000, 'approved_hrd_at' => '2026-11-11 10:00:00', 'nik' => 'E2']);
        $this->claim('MDC26110000000003', ['klaim_total' => 70000, 'approved_hrd_at' => '2026-11-12 10:00:00']);
        $this->claim('MDC26110000000004', ['approved_hrd_at' => '2026-11-12 10:00:00', 'nik' => 'E9']);
        app(EssMedicalPull::class)->run();
        $this->signIn('ess')->assertOk();
        $ids = DB::connection('hris')->table('module_records')->where('collection', EssMedicalPull::COLLECTION)->pluck('id')->all();
        $this->api('POST', 'medical/claims-payroll/post', ['ids' => $ids])->assertOk()->assertJsonPath('data.done', 3)->assertJsonPath('data.skipped', 1);
        $this->api('POST', 'medical/claims-payroll/unpost', ['ids' => [$this->record('MDC26110000000002')->id]])->assertOk()->assertJsonPath('data.done', 1);
        $this->assertSame('Open', $this->record('MDC26110000000002')->status);
        $this->api('POST', 'medical/claims-payroll/post', ['ids' => [$this->record('MDC26110000000002')->id]])->assertOk()->assertJsonPath('data.done', 1);
        DB::connection('hris')->table('trn_medical')->where('id', 'MDC26110000000003')->update(['canceled_at' => '2026-11-13 08:00:00']);
        app(EssMedicalPull::class)->run();
        $this->postedSalary('2026-11', ['M02' => '450000']);
        app(EssMedicalPull::class)->run();

        $this->signIn('ess')->assertOk();
        $rows = fn (string $q) => collect($this->api('GET', 'medical/claims-payroll'.$q)->assertOk()->json('data'))
            ->map(fn ($r) => [$r['claim_no'], $r['employee_no'], $r['amount'], $r['period'], $r['status']])->all();
        $this->assertSame([['MDC26110000000004', 'E9', null, null, 'Error'], ['MDC26110000000001', 'E1', '450000', '2026-11', 'Paid'],
            ['MDC26110000000003', 'E1', '70000', '2026-11', 'Canceled'], ['MDC26110000000002', 'E2', '90000', '2026-11', 'Active']], $rows(''));
        $this->assertSame([], $rows('?period=2026-12'));
        $this->api('GET', 'medical/claims-payroll?period=11-2026')->assertStatus(422);

        // a user of company O01 only: not the claim of E2, nor the one without an employee
        $g = $this->group('VW', 'Ordinary', ['/ess_medical_claims' => []], ['member_rule' => json_encode(['trustee' => 'Selected'])]);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('view1', $g);
        $this->signIn('view1')->assertOk();
        $this->assertSame(['MDC26110000000001', 'MDC26110000000003'], array_column($rows('?period=2026-11'), 0));
        // without the menu
        $this->account('none1', $this->group('NO', 'Ordinary', ['/payroll_process' => []]));
        $this->signIn('none1')->assertOk();
        $this->api('GET', 'medical/claims-payroll')->assertStatus(403);
    }

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name '.$key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }
}
