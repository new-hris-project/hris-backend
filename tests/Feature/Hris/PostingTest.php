<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\Transactions\LoanModule;
use App\Services\Hris\Transactions\ViolationModule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** All people and amounts in these tests are fictional. */
class PostingTest extends HrisTestCase
{
    private const LOAN = ['loan_type' => 'L01', 'effective_date' => '2026-11-15', 'total' => '12000000', 'tenor' => '12', 'amount_per_month' => '1000000'];

    private const VIOLATION = ['kode_peringatan' => 'P1', 'kode_pelanggaran' => 'V1', 'tanggal_peringatan' => '2026-10-01', 'tanggal_mulai' => '2026-10-01', 'periode_potongan' => '2026-10'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->master('/tipe_pinjaman', 'L01', []);
        $this->master('/award_type', 'A1', []);
        $this->master('/pelanggaran', 'V1', []);
        $this->master('/pelanggaran', 'V2', []);
        $this->master('/tingkat_peringatan', 'P1', ['period_month' => 6, 'potongan_tp' => 50, 'potongan_bulan' => 2]);
        $this->master('/tingkat_peringatan', 'T1', ['period_month' => 6, 'potongan_tp' => 0]);
        $this->master('/tingkat_peringatan', 'T0', []);
        foreach (['I12' => ['metode' => 'Editable'], 'I17' => ['metode' => 'Items by Schedule'], 'I31' => ['metode' => 'Individual'], 'I99' => ['metode' => 'Individual'], 'I01' => ['metode' => 'Individual'],
            'I08' => ['metode' => 'Items by Criteria'], 'I15' => ['metode' => 'System', 'sistem' => 'Leave Travel Allowance']] as $k => $d) {
            $this->master('/komponen_gaji', $k, $d);
        }
        $this->employee('E1');
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data, string $status = 'Active'): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name of '.$key, 'status' => $status, 'data' => json_encode($data), 'created_at' => HrisTime::now()]);
    }

    private function employee(string $no, array $more = []): int
    {
        return DB::connection('hris')->table('employees')->insertGetId($more + [
            'employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2026-01-01', 'created_at' => HrisTime::now(),
        ]);
    }

    private function add(string $type, array $data, string $no = 'E1')
    {
        return $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => $no, 'request_id' => (string) Str::uuid(), 'data' => $data]);
    }

    private function act(int $id, string $action, int $version, ?string $reason = null)
    {
        return $this->api('POST', "transactions/$id/$action", ['version' => $version] + ($reason ? ['reason' => $reason] : []));
    }

    /** @return int the id of a posted transaction (version 3) */
    private function posted(string $type, array $data, string $no = 'E1'): int
    {
        $id = $this->add($type, $data, $no)->assertStatus(201)->json('data.id');
        $this->act($id, 'approve', 1)->assertOk();
        $this->act($id, 'post', 2)->assertOk()->assertJsonPath('data.status', 'Posted')->assertJsonPath('data.version', 3);

        return $id;
    }

    private function payroll(array $posted): void
    {
        $this->app->instance(PayrollLock::class, new class($posted) extends PayrollLock
        {
            public function __construct(private array $periods)
            {
            }

            public function posted(int $employeeId, string $from, ?string $to = null): array
            {
                return array_values(array_filter($this->periods, fn ($p) => $p >= $from && ($to === null || $p <= $to)));
            }
        });
    }

    public function test_the_simple_types_are_posted_unposted_and_posted_again(): void
    {
        $this->travelTo('2026-10-05'); // the running payroll month is October: the deduction may start in 2026-10 or 2026-11
        $oid = ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '5'];
        $sbs = ['kode_komponen_gaji' => 'I17', 'tanggal_awal' => '2026-11-01', 'tanggal_akhir' => '2027-10-31', 'interval_per_periode' => '1', 'upah_per_periode' => '5'];
        foreach (['/award_entry' => ['tanggal_award' => '2026-11-01', 'kode_award' => 'A1'], '/trn_pelanggaran' => self::VIOLATION, '/ScreenSalaryAdjustment' => $oid, '/salary_by_schedule' => $sbs] as $type => $data) {
            $before = (array) DB::connection('hris')->table('employees')->first();
            $id = $this->posted($type, $data);
            $row = DB::connection('hris')->table('transactions')->where('id', $id)->first();
            $this->assertNotNull($row->posted_by, $type);
            $this->assertSame('E1', json_decode($row->snapshot, true)['employee']['employee_no']);
            $this->assertStringContainsString('Name of ', $row->snapshot);
            $this->act($id, 'post', 3)->assertStatus(409)->assertJson(['code' => 'STATUS']);
            $this->act($id, 'unpost', 3)->assertStatus(422);
            $this->act($id, 'unpost', 2, 'old page')->assertStatus(409)->assertJson(['code' => 'CHANGED']);
            $this->act($id, 'unpost', 3, 'Wrong data')->assertOk()->assertJsonPath('data.status', 'Approved')->assertJsonPath('data.posted_at', null);
            $row = DB::connection('hris')->table('transactions')->where('id', $id)->first();
            $this->assertSame([null, null, null], [$row->posted_by, $row->snapshot, $row->undo_data]);
            $this->act($id, 'post', 4)->assertOk();
            $this->assertSame($before, (array) DB::connection('hris')->table('employees')->first(), 'posting does not change the employee');
        }
        $this->assertSame([8, 4], [$this->audit('Post', 'Success'), $this->audit('Unpost', 'Success')]);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_end_date_of_a_violation_follows_the_level(): void
    {
        $this->travelTo('2026-10-05'); // the running payroll month is October: the deduction may start in 2026-10 or 2026-11
        $end = fn (array $x) => $this->add('/trn_pelanggaran', $x + self::VIOLATION)->assertStatus(201)->json('data');
        $r = $end(['tanggal_akhir' => '2099-01-01']);
        $this->assertSame(['2027-03-31', '2027-03-31'], [$r['data']['tanggal_akhir'], $r['effective_to']]);
        // the same end date as on port 3100, also at the end of a month
        $this->assertSame('2027-03-02', $end(['tanggal_peringatan' => '2026-08-31', 'tanggal_mulai' => '2026-08-31'])['effective_to']);
        $this->assertSame('2026-12-24', $end(['kode_peringatan' => 'T0', 'tanggal_akhir' => '2026-12-24'])['effective_to']);
        $this->assertNull($end(['kode_peringatan' => 'T0', 'tanggal_peringatan' => '2026-10-02', 'tanggal_mulai' => '2026-10-02'])['effective_to']);
        $changed = $this->api('PUT', 'transactions/'.$r['id'], ['version' => 1, 'data' => ['tanggal_mulai' => '2026-11-15']])->assertOk();
        $this->assertSame('2027-05-14', $changed->json('data.effective_to'));
        $this->add('/trn_pelanggaran', ['tanggal_mulai' => '2026-09-30'] + self::VIOLATION)->assertStatus(422)->assertJsonPath('errors.tanggal_mulai.0', 'The issue date is before the incident date.');
        $this->master('/vio_level_map', 'P1|V2', ['warning_level_code' => 'P1', 'violation_code' => 'V2']);
        $this->add('/trn_pelanggaran', self::VIOLATION)->assertStatus(422)->assertJsonPath('errors.kode_pelanggaran.0', 'This violation is not in the list of this level.');
        $this->add('/trn_pelanggaran', ['kode_pelanggaran' => 'V2'] + self::VIOLATION)->assertStatus(201);
        $this->add('/trn_pelanggaran', ['kode_peringatan' => 'T1'] + self::VIOLATION)->assertStatus(201);
    }

    public function test_other_income_takes_editable_items_and_one_performance_allowance(): void
    {
        $add = fn (string $item, string $period = '2026-11', string $no = 'E1') => $this->add('/ScreenSalaryAdjustment', ['periode' => $period, 'kode_komponen_gaji' => $item, 'upah' => '5'], $no);
        $this->assertSame('I99 is an Individual item: change it with Individual Salary Changes.', $add('I99')->assertStatus(422)->json('errors.kode_komponen_gaji.0'));
        $this->assertSame('I15 is not an Editable item: it is calculated by Leave Travel Allowance.', $add('I15')->assertStatus(422)->json('errors.kode_komponen_gaji.0'));
        $add('I08')->assertStatus(422);
        $add('I12')->assertStatus(201);
        // the same item again in the month (an exact copy is refused as a duplicate)
        $this->add('/ScreenSalaryAdjustment', ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '6'])->assertStatus(201);
        $this->employee('E2');
        $first = $add('I31')->assertStatus(201)->json('data.id');
        $add('i31')->assertStatus(422)->assertJsonPath('errors.kode_komponen_gaji.0', 'This employee already has I31 for 2026-11. Cancel that record first.');
        $add('I31', '2026-12')->assertStatus(201);
        $add('I31', '2026-11', 'E2')->assertStatus(201);
        $this->api('PUT', "transactions/$first", ['version' => 1, 'data' => ['upah' => '7']])->assertOk();
        $this->act($first, 'cancel', 2, 'Again')->assertOk();
        $add('I31')->assertStatus(201);
        // another item is the performance allowance after the policy changes
        $this->master('/policy', 'pay', ['tp_code' => 'I99']);
        $add('I99')->assertStatus(201);
        $add('I31', '2027-01')->assertStatus(422);
    }

    public function test_an_employee_who_left_gets_a_one_off_deduction_through_other_income(): void
    {
        // a one-off deduction is an Editable item of the master (e.g. D97 next to the monthly D99 of Individual Salary Changes)
        $this->master('/komponen_gaji', 'D97', ['metode' => 'Editable', 'iod' => 'Deduction', 'pph21' => 'Not taxable']);
        $this->master('/komponen_gaji', 'D99', ['metode' => 'Individual', 'iod' => 'Deduction']);
        $this->employee('R1', ['employment_status' => 'Inactive', 'resign_date' => '2026-10-26']);
        $add = fn (string $item) => $this->add('/ScreenSalaryAdjustment', ['periode' => '2026-11', 'kode_komponen_gaji' => $item, 'upah' => '250000'], 'R1');
        $this->assertSame('D99 is an Individual item: change it with Individual Salary Changes.', $add('D99')->assertStatus(422)->json('errors.kode_komponen_gaji.0'));
        // someone who left is paid only after Monthly Salary Terminated Employee put him in the month (a wrong employee ID; the user, 12-12-2026)
        $this->assertStringContainsString('Monthly Salary Terminated Employee', $add('D97')->assertStatus(422)->json('errors.periode.0'));
        $r1 = DB::connection('hris')->table('employees')->where('employee_no', 'R1')->first();
        DB::connection('hris')->table('transactions')->insert(['type' => '/terminated_salary', 'employee_id' => $r1->id, 'request_id' => (string) Str::uuid(), 'company_code' => $r1->company_code,
            'department_code' => $r1->department_code, 'transaction_date' => '2026-11-01', 'period' => '2026-11', 'status' => 'Posted', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $id = $add('D97')->assertStatus(201)->json('data.id');
        $this->act($id, 'approve', 1)->assertOk();
    }

    public function test_salary_by_schedule_refuses_items_of_other_modules(): void
    {
        $this->employee('TKA', ['is_foreign_worker' => true]);
        $add = fn (string $item, string $no = 'E1') => $this->add('/salary_by_schedule', ['kode_komponen_gaji' => $item, 'tanggal_awal' => '2026-11-01', 'tanggal_akhir' => '2026-12-31', 'interval_per_periode' => '1', 'upah_per_periode' => '5'], $no);
        foreach (['I15', 'I01', 'I99', 'I08', 'I31'] as $item) {
            $add($item)->assertStatus(422);
        }
        $add('I17')->assertStatus(201);
        // only items with method Items by Schedule (UAT 11-12-2026): an Editable item is refused
        $add('I12')->assertStatus(422);
        $add('I31', 'TKA')->assertStatus(201);
        $add('I99', 'TKA')->assertStatus(422);
    }

    public function test_salary_by_schedule_names_the_item_and_where_it_belongs(): void
    {
        // Biaya Hidup: by criteria, amount from the SK, not by schedule (the user, 16-12-2026)
        $this->master('/komponen_gaji', 'I13', ['metode' => 'Items by Criteria']);
        $this->master('/kriteria_gaji', 'I13', ['dari_sk' => 'Yes', 'jadwal' => 'No', 'start_date' => '2026-01-01', 'end_date' => '2999-12-31']);
        $this->master('/komponen_gaji', 'I18', ['metode' => 'Items by Criteria']);
        $this->master('/kriteria_gaji', 'I18', ['dari_sk' => 'Yes', 'jadwal' => 'Yes', 'start_date' => '2026-01-01', 'end_date' => '2999-12-31']);
        $add = fn (string $item) => $this->add('/salary_by_schedule', ['kode_komponen_gaji' => $item, 'tanggal_awal' => '2026-11-01', 'tanggal_akhir' => '2026-12-31', 'interval_per_periode' => '1', 'upah_per_periode' => '5']);
        $this->assertSame(['Name of I13 (I13) is paid by criteria with the amount from Individual Salary Changes (SK), not by schedule.'], $add('I13')->assertStatus(422)->json('errors.kode_komponen_gaji'));
        $this->assertStringStartsWith('Name of I18 (I18) is paid by schedule from its Salary by Criteria', $add('I18')->assertStatus(422)->json('errors.kode_komponen_gaji.0'));
        $this->assertSame(['Name of I08 (I08) is an item by criteria: its amount comes from Salary by Criteria, not by schedule.'], $add('I08')->assertStatus(422)->json('errors.kode_komponen_gaji'));
        $this->assertSame(['Only salary items with method Items by Schedule can be used here; Name of I12 (I12) is not one.'], $add('I12')->assertStatus(422)->json('errors.kode_komponen_gaji'));
        // a record saved before the master changed is refused on approval too
        $id = $add('I17')->assertStatus(201)->json('data.id');
        $this->master('/komponen_gaji', 'I17', ['metode' => 'Items by Criteria']);
        $this->master('/kriteria_gaji', 'I17', ['dari_sk' => 'Yes', 'jadwal' => 'No', 'start_date' => '2026-01-01', 'end_date' => '2999-12-31']);
        $this->api('POST', "transactions/$id/approve", ['version' => 1])->assertStatus(422)->assertJsonPath('errors.kode_komponen_gaji.0', 'Name of I17 (I17) is paid by criteria with the amount from Individual Salary Changes (SK), not by schedule.');
    }

    public function test_a_loan_has_exact_amounts_and_follows_the_loan_policy(): void
    {
        $add = fn (array $x, string $no = 'E1') => $this->add('/employee_loan', $x + self::LOAN, $no);
        // there is no general limit for the tenor or the installment, also when old settings are still saved
        $this->master('/policy', 'loan', ['max_tenor' => 24, 'max_pct' => 30]);
        $add(['tenor' => '60', 'amount_per_month' => '99000000'])->assertStatus(201);
        $this->assertSame('1', $add(['tenor' => '', 'total' => '2500000', 'amount_per_month' => ''])->assertStatus(201)->json('data.data.tenor'));
        foreach ([['1000000', '3', '333333'], ['2000000', '3', '666666'], ['5', '2', '2'], ['9007199254740993', '1', '9007199254740993']] as [$total, $tenor, $amount]) {
            $this->assertSame($amount, app(LoanModule::class)->prepare(['total' => $total, 'tenor' => $tenor, 'amount_per_month' => ''])['amount_per_month']);
        }
        $this->master('/policy', 'loan', ['multi' => 'No']);
        $this->employee('E2');
        $one = $add(['tenor' => '60'], 'E2')->assertStatus(201)->json('data.id');
        $add([], 'E2')->assertStatus(422)->assertJsonPath('errors.loan_type.0', 'This employee already has an active loan (Loan Policy).');
        $this->api('PUT', "transactions/$one", ['version' => 1, 'data' => ['tenor' => '48']])->assertOk();
        $this->act($one, 'cancel', 2, 'x')->assertOk();
        $two = $this->posted('/employee_loan', self::LOAN, 'E2');
        $add([], 'E2')->assertStatus(422);
        DB::connection('hris')->table('employee_loans')->where('transaction_id', $two)->update(['eliminated_at' => '2026-12-01']);
        $add(['effective_date' => '2026-12-01'], 'E2')->assertStatus(201);
    }

    public function test_posting_a_loan_makes_one_loan_and_unpost_is_refused_after_a_payment(): void
    {
        $id = $this->posted('/employee_loan', ['total' => '12000000.50', 'handover_date' => '2026-11-10'] + self::LOAN);
        $loan = fn () => DB::connection('hris')->table('employee_loans')->where('transaction_id', $id)->first();
        $open = fn (object $x, string $c) => app(SalaryVault::class)->open("employee_loans.$c|{$x->employee_id}", $x->{$c.'_encrypted'});
        $l = $loan();
        $this->assertSame(['L01', '2026-11-10', '2026-11', '12000000.5', 12, 12, '1000000', 1],
            [$l->loan_type_code, $l->handover_date, $l->first_installment_period, $open($l, 'principal_amount'), $l->original_tenor, $l->tenor, $open($l, 'installment_amount'), $l->version]);
        $change = DB::connection('hris')->table('employee_loan_changes')->insertGetId(['loan_id' => $l->id, 'type' => 'Payment', 'change_date' => '2026-12-01', 'amount_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        $this->act($id, 'unpost', 3, 'x')->assertStatus(409)->assertJson(['code' => 'BLOCKED', 'message' => 'This loan already has installments or payments. Reverse them first.']);
        DB::connection('hris')->table('employee_loan_changes')->insert(['loan_id' => $l->id, 'type' => 'Reversal', 'change_date' => '2026-12-02', 'amount_encrypted' => 'x', 'reversal_of_id' => $change, 'created_at' => HrisTime::now()]);
        DB::connection('hris')->table('employee_loans')->where('id', $l->id)->update(['eliminated_at' => '2026-12-03']);
        $this->act($id, 'unpost', 3, 'x')->assertStatus(409)->assertJson(['message' => 'This loan is eliminated. Unpost the elimination first.']);
        DB::connection('hris')->table('employee_loans')->where('id', $l->id)->update(['eliminated_at' => null]);
        $this->act($id, 'unpost', 3, 'Wrong total')->assertOk();
        $this->assertNotNull($loan(), 'the loan row is kept');
        $this->act($id, 'unapprove', 4, 'Change it')->assertOk();
        $this->api('PUT', "transactions/$id", ['version' => 5, 'data' => ['total' => '6000000', 'tenor' => '6']])->assertOk();
        $this->act($id, 'approve', 6)->assertOk();
        $this->act($id, 'post', 7)->assertOk();
        $n = $loan();
        $this->assertSame([$l->id, '6000000', 6, 6, 2], [$n->id, $open($n, 'principal_amount'), $n->original_tenor, $n->tenor, $n->version]);
        $this->assertSame(1, DB::connection('hris')->table('employee_loans')->count());
    }

    public function test_a_posted_payroll_blocks_the_months_it_used(): void
    {
        $this->travelTo('2026-10-05'); // the running payroll month is October: the deduction may start in 2026-10 or 2026-11
        $oid = $this->posted('/ScreenSalaryAdjustment', ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '5']);
        $sbs = $this->posted('/salary_by_schedule', ['kode_komponen_gaji' => 'I17', 'tanggal_awal' => '2026-11-01', 'tanggal_akhir' => '2026-12-31', 'interval_per_periode' => '1', 'upah_per_periode' => '5']);
        $loan = $this->posted('/employee_loan', self::LOAN);
        $warning = $this->posted('/trn_pelanggaran', self::VIOLATION);
        $noCut = $this->posted('/trn_pelanggaran', ['kode_peringatan' => 'T1'] + self::VIOLATION);
        $award = $this->posted('/award_entry', ['tanggal_award' => '2026-11-01', 'kode_award' => 'A1']);
        $all = [$oid, $sbs, $loan, $warning, $noCut, $award];
        $try = function (array $periods) use ($all) {
            $this->payroll($periods);
            $out = [];
            foreach ($all as $id) {
                $r = $this->act($id, 'unpost', (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version'), 'Test');
                $out[] = $r->status();
                if ($r->status() === 200) {
                    $this->act($id, 'post', $r->json('data.version'))->assertStatus(in_array($id, [$all[0]], true) && in_array('2026-11', $periods, true) ? 422 : 200);
                }
            }

            return $out;
        };
        // the warning lowers the allowance in October and November; a loan is used from November on
        $this->assertSame([409, 409, 409, 409, 200, 200], $try(['2026-11']));
        $this->assertSame([200, 200, 200, 409, 200, 200], $try(['2026-10']));
        $this->assertSame([200, 409, 409, 200, 200, 200], $try(['2026-12']));
        $this->assertSame([200, 200, 409, 200, 200, 200], $try(['2027-05']));
        $this->payroll(['2026-11']);
        $this->add('/ScreenSalaryAdjustment', ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '5'])
            ->assertStatus(422)->assertJsonPath('errors.periode.0', 'Payroll 2026-11 is already posted. Unpost that payroll first.');
        $this->add('/ScreenSalaryAdjustment', ['periode' => '2026-12', 'kode_komponen_gaji' => 'I12', 'upah' => '5'])->assertStatus(201);
    }

    public function test_the_tp_deduction_starts_in_the_running_payroll_month_or_the_next(): void
    {
        // the user, 13-12-2026: the first month of the TP deduction is typed on the violation, but only the running payroll month
        // (the month after the last posted monthly payroll) or the month after
        $this->travelTo('2026-10-05');
        $v = fn (array $x) => $this->add('/trn_pelanggaran', $x + self::VIOLATION);
        $v(['periode_potongan' => ''])->assertStatus(422)->assertJsonPath('errors.periode_potongan.0', 'This level lowers the performance allowance: choose the first month of the deduction (2026-10 or 2026-11).');
        foreach (['2026-09', '2026-12', 'x'] as $m) {
            $v(['periode_potongan' => $m])->assertStatus(422)->assertJsonPath('errors.periode_potongan.0', 'Choose 2026-10 (the running payroll month) or 2026-11.');
        }
        $v(['kode_peringatan' => 'T1', 'periode_potongan' => ''])->assertStatus(201);
        $id = $v(['periode_potongan' => '2026-11'])->assertStatus(201)->json('data.id');
        // the month chosen, not the issue date, gives the payroll months of the deduction (2 months of level P1)
        $this->assertSame(['2026-11', '2026-12'], app(\App\Services\Hris\Transactions\ViolationModule::class)->payrollMonths(['kode_peringatan' => 'P1', 'tanggal_mulai' => '2026-10-01', 'periode_potongan' => '2026-11'], []));
        $this->assertSame(['2026-10', '2026-11'], $this->api('GET', 'transactions/hint?type=%2Ftrn_pelanggaran&employee_no=E1')->assertOk()->json('data.tp_months'));
        // later the running month moves on: a saved month is kept when the record is changed, a new month is checked again
        $this->travelTo('2026-12-05');
        $this->api('PUT', "transactions/$id", ['version' => 1, 'data' => ['catatan' => 'x']])->assertOk();
        $this->api('PUT', "transactions/$id", ['version' => 2, 'data' => ['periode_potongan' => '2026-10']])->assertStatus(422);
        // Payroll Policy TP Deduction Start = from the running payroll month without a limit
        $this->master('/policy', 'pay', ['sp_tp_start' => 'From the running payroll month (no limit)']);
        $v(['periode_potongan' => '2026-11'])->assertStatus(422)->assertJsonPath('errors.periode_potongan.0', 'Choose 2026-12 (the running payroll month) or a later month (YYYY-MM).');
        $this->assertArrayNotHasKey('periode_potongan', $v(['periode_potongan' => '2028-03'])->json('errors') ?? []); // (refused only because an earlier P1 is active)
        $this->assertSame(['2026-12', null], $this->api('GET', 'transactions/hint?type=%2Ftrn_pelanggaran&employee_no=E1')->assertOk()->json('data.tp_months'));
    }

    public function test_the_first_month_of_a_warning_follows_the_cut_off_day(): void
    {
        $this->travelTo('2026-10-05'); // the running payroll month is October: the deduction may start in 2026-10 or 2026-11
        $first = fn (string $d) => app(ViolationModule::class)->firstMonth($d);
        $this->assertSame(['2026-10', '2026-10', '2026-11', '2026-11', '2027-01'], array_map($first, ['2026-10-01', '2026-10-15', '2026-10-16', '2026-10-31', '2026-12-20']));
        $this->master('/policy', 'pay', ['cutoff' => 21]);
        $this->assertSame(['2026-10', '2026-11'], array_map($first, ['2026-10-20', '2026-10-21']));
        $this->master('/policy', 'pay', ['sp_start' => 'Month of the issue date']);
        $this->assertSame('2026-10', $first('2026-10-31'));
        // issued on 20 October, two months: November and December
        $this->master('/policy', 'pay', []);
        $id = $this->posted('/trn_pelanggaran', ['tanggal_mulai' => '2026-10-20', 'periode_potongan' => '2026-11'] + self::VIOLATION);
        foreach (['2026-10' => 200, '2026-11' => 409, '2026-12' => 409, '2027-01' => 200] as $period => $status) {
            $this->payroll([$period]);
            $r = $this->act($id, 'unpost', (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version'), 'Test');
            $this->assertSame($status, $r->status(), $period);
            if ($status === 200) {
                $this->act($id, 'post', $r->json('data.version'))->assertOk();
            }
        }
    }

    public function test_the_payroll_check_reads_the_posted_salary_months(): void
    {
        $db = DB::connection('hris');
        $employee = (int) $db->table('employees')->value('id');
        foreach ([['Salary', '2026-09', 'Posted'], ['Salary', '2026-10', 'Posted'], ['Salary', '2026-11', 'Processed'], ['Salary', '2026-12', 'Replaced'], ['THR', '2026-12', 'Posted']] as [$type, $period, $status]) {
            $run = $db->table('payroll_runs')->insertGetId(['type' => $type, 'period' => $period, 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
            $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $employee, 'status' => $status, 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        }
        $lock = new PayrollLock;
        $this->assertSame(['2026-09', '2026-10'], $lock->posted($employee, '2026-01'));
        $this->assertSame(['2026-10'], $lock->posted($employee, '2026-10'));
        $this->assertSame(['2026-09'], $lock->posted($employee, '2026-01', '2026-09'));
        $this->assertSame([[], []], [$lock->posted($employee, '2026-11'), $lock->posted($employee + 1000, '2026-01')]);
    }

    public function test_approval_also_posts_when_the_policy_says_so(): void
    {
        $this->master('/policy', 'loan', ['post_loan' => 'Disburse on approval']);
        $id = $this->add('/employee_loan', self::LOAN)->json('data.id');
        $r = $this->act($id, 'approve', 1)->assertOk()->assertJsonPath('data.status', 'Posted')->assertJsonPath('data.version', 2);
        $this->assertNotNull($r->json('data.approved_at'));
        $this->assertNotNull($r->json('data.posted_at'));
        $this->assertSame([1, 1, 1], [DB::connection('hris')->table('employee_loans')->count(), $this->audit('Approve', 'Success'), $this->audit('Post', 'Success')]);
        $this->act($id, 'unpost', 2, 'x')->assertOk()->assertJsonPath('data.status', 'Approved');
    }

    public function test_the_rules_are_checked_again_when_posting_and_an_error_changes_nothing(): void
    {
        $id = $this->add('/employee_loan', self::LOAN)->json('data.id');
        $this->act($id, 'approve', 1)->assertOk();
        $still = function (string $status = 'Approved', int $version = 2) use ($id) {
            $r = DB::connection('hris')->table('transactions')->where('id', $id)->first();
            $this->assertSame([$status, $version, null], [$r->status, (int) $r->version, $r->posted_at]);
            $this->assertSame([0, 0], [DB::connection('hris')->table('employee_loans')->count(), $this->audit('Post', 'Success')]);
        };
        // another loan was made before the policy changed
        $other = $this->add('/employee_loan', ['effective_date' => '2026-11-02'] + self::LOAN)->json('data.id');
        $this->master('/policy', 'loan', ['multi' => 'No']);
        $this->act($id, 'post', 2)->assertStatus(422)->assertJsonPath('errors.loan_type.0', 'This employee already has an active loan (Loan Policy).');
        $still();
        $this->act($other, 'cancel', 1, 'x')->assertOk();
        DB::connection('hris')->table('employees')->update(['employment_status' => 'Inactive']);
        $this->act($id, 'post', 2)->assertStatus(422)->assertJsonPath('errors.employee_no.0', 'This employee is not active.');
        $still();
        DB::connection('hris')->table('employees')->update(['employment_status' => 'Active']);
        $this->master('/tipe_pinjaman', 'L01', [], 'Inactive');
        $this->act($id, 'post', 2)->assertStatus(422);
        $this->master('/tipe_pinjaman', 'L01', []);
        // a fault after the loan was made rolls back the loan, the status and the audit together
        $this->app->bind(LoanModule::class, fn ($app) => new class($app->make(\App\Services\Hris\PolicyService::class), $app->make(PayrollLock::class)) extends LoanModule
        {
            public function post(object $row, array $data, object $employee, object $user): array
            {
                parent::post($row, $data, $employee, $user);
                throw new RuntimeException('secret text');
            }
        });
        $r = $this->act($id, 'post', 2)->assertStatus(500);
        $this->assertStringNotContainsString('secret', $r->getContent());
        $still();
        $this->app->offsetUnset(LoanModule::class);
        $this->act($id, 'post', 2)->assertOk();
    }

    public function test_requests_at_the_same_time_post_once_and_follow_the_policy(): void
    {
        $id = $this->add('/employee_loan', self::LOAN)->json('data.id');
        $this->act($id, 'approve', 1)->assertOk();
        $this->assertSame([200, 409, 409, 409], $this->together(array_fill(0, 4, ["transactions/$id/post", ['version' => 2]])));
        $this->assertSame([1, 1], [DB::connection('hris')->table('employee_loans')->count(), $this->audit('Post', 'Success')]);
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ["transactions/$id/unpost", ['version' => 3, 'reason' => 'x']])));
        // four new loans for one employee that can have one loan: only one is saved
        $this->master('/policy', 'loan', ['multi' => 'No']);
        $this->employee('E2');
        $new = fn () => ['transactions', ['type' => '/employee_loan', 'employee_no' => 'E2', 'request_id' => (string) Str::uuid(), 'data' => self::LOAN]];
        $this->assertSame([201, 422, 422, 422], $this->together([$new(), $new(), $new(), $new()]));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_types_without_posting_rules_are_still_refused(): void
    {
        $this->master('/__terminasi', 'RSG', []);
        $id = $this->add('/employee_termination', ['tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'RSG', 'tanggal_efektif' => '2026-12-01', 'tanggal_kerja_terakhir' => '2026-11-30'])->assertStatus(201)->json('data.id');
        config(['hris_transactions./employee_termination.module' => null]);
        $this->master('/policy', 'trm', ['post_trm' => 'Post on approval']);
        $this->act($id, 'approve', 1)->assertStatus(501)->assertJson(['code' => 'NOT_READY']);
        $this->master('/policy', 'trm', []);
        $this->act($id, 'approve', 1)->assertOk();
        $this->act($id, 'post', 2)->assertStatus(501)->assertJson(['code' => 'NOT_READY']);
        $this->assertSame(['Approved', 'Active'], [DB::connection('hris')->table('transactions')->value('status'), DB::connection('hris')->table('employees')->value('employment_status')]);
    }

    public function test_with_the_policy_no_approval_a_saved_record_is_posted_at_once(): void
    {
        $this->master('/policy', 'pay', ['post_oi' => 'No approval (post on save)']);
        $r = $this->add('/ScreenSalaryAdjustment', ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '5'])->assertStatus(201);
        $this->assertSame('Posted', $r->json('data.status'));
        $this->assertNotNull($r->json('data.posted_at'));
        $this->assertSame(['Add', 'Approve', 'Post'], DB::connection('hris')->table('audit_logs')->where('route', '/ScreenSalaryAdjustment')->orderBy('id')->pluck('action')->all());
        // a wrong record is taken back by Unpost and Cancel, as before
        $id = $r->json('data.id');
        $this->act($id, 'unpost', (int) $r->json('data.version'), 'Wrong')->assertOk();
        $this->master('/policy', 'pay', ['post_oi' => 'Approve then Post']);
        $this->assertSame('Open', $this->add('/ScreenSalaryAdjustment', ['periode' => '2026-12', 'kode_komponen_gaji' => 'I12', 'upah' => '5'])->assertStatus(201)->json('data.status'));
    }
}
