<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** All people and amounts in these tests are fictional. */
class TransactionTest extends HrisTestCase
{
    private const LOAN = ['loan_type' => 'L01', 'effective_date' => '2026-11-01', 'total' => '12000000', 'tenor' => '12', 'amount_per_month' => '1000000'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([['/tipe_pinjaman', 'L01', 'Loan'], ['/komponen_gaji', 'I12', 'Item'], ['/komponen_gaji', 'I17', 'Schedule Item'], ['/pcn_type', 'PCN005', 'Promotion'], ['/pelanggaran', 'V1', 'Violation'],
            ['/tingkat_peringatan', 'P1', 'Warning'], ['/award_type', 'A1', 'Award'], ['/__terminasi', 'RSG', 'Resign'], ['/posisi', 'J2', 'Job Two']] as [$c, $k, $n]) {
            DB::connection('hris')->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $n, 'data' => $c === '/komponen_gaji' ? ($k === 'I17' ? '{"metode":"Items by Schedule"}' : '{"metode":"Editable"}') : '{}', 'created_at' => HrisTime::now()]);
        }
    }

    private function employee(string $no, array $more = []): int
    {
        return DB::connection('hris')->table('employees')->insertGetId($more + [
            'employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2026-01-01', 'created_at' => HrisTime::now(),
        ]);
    }

    private function admin(string $id = 'admin1'): void
    {
        if (! DB::connection('hris')->table('users')->where('user_id', $id)->exists()) {
            $g = DB::connection('hris')->table('access_groups')->where('code', 'ADM')->value('id') ?? $this->group('ADM', 'Administrator');
            $this->account($id, $g);
        }
        $this->signIn($id)->assertOk();
    }

    private function add(string $type, string $no, array $data, ?string $request = null)
    {
        return $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => $no, 'request_id' => $request ?? (string) Str::uuid(), 'data' => $data]);
    }

    private function act(int $id, string $action, int $version, array $more = [])
    {
        return $this->api('POST', "transactions/$id/$action", $more + ['version' => $version]);
    }

    private function policy(string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => '/policy', 'record_key' => $key], ['data' => json_encode($data), 'created_at' => HrisTime::now()]);
    }

    public function test_every_type_can_be_added_with_its_columns_number_and_line(): void
    {
        $this->employee('E1');
        $this->admin();
        $cases = [
            '/employee_movement' => [['tipe_pcn' => 'promotion', 'tanggal_efektif' => '2026-12-01', 'tanggal_awal_lokasi_fisik' => '2026-12-01', 'after' => 'J2'], 'PCN/2026/0001', '2026-12-01', 'Promotion'],
            '/employee_termination' => [['tanggal_pengajuan' => '2026-11-01', 'kode_terminasi' => 'RSG', 'tanggal_efektif' => '2026-12-01', 'tanggal_kerja_terakhir' => '2026-11-30', 'hitung_pesangon' => 'No'], 'TRM/2026/0001', '2026-12-01', 'RSG'],
            '/trn_pelanggaran' => [['kode_peringatan' => 'P1', 'kode_pelanggaran' => 'V1', 'tanggal_peringatan' => '2026-11-02', 'tanggal_mulai' => '2026-11-03', 'tanggal_akhir' => '2027-05-02'], 'VIO/2026/0001', '2026-11-02', 'P1'],
            '/award_entry' => [['tanggal_award' => '2027-01-05', 'kode_award' => 'A1'], 'AWD/2027/0001', '2027-01-05', 'A1'],
            '/ScreenSalaryAdjustment' => [['periode' => '2026-11', 'kode_komponen_gaji' => 'i12', 'upah' => '1500000.50'], null, '2026-11-01', null],
            '/salary_by_schedule' => [['kode_komponen_gaji' => 'I17', 'tanggal_awal' => '2026-11-01', 'tanggal_akhir' => '2027-10-31', 'interval_per_periode' => 3, 'upah_per_periode' => 250000], null, '2026-11-01', null],
            '/trn_personal_salary' => [['tanggal_efektif' => '2026-11-01', 'upah_baru' => '7000000'], 'PS/2026/0001', '2026-11-01', null],
            '/employee_loan' => [self::LOAN, 'LN/2026/0001', '2026-11-01', 'L01'],
        ];
        // leave and PTKP changes have their own tests, because they need a balance or a December payroll
        // the spare part loan needs a posted loan first (LoanSparepart); a Mantan Pegawai payment needs a leaver (PayrollTest)
        $this->assertSame(array_values(array_diff(array_keys(config('hris_transactions')), ['/leave_schedule', '/leave_adjust', '/ptkp_change', '/loan_sparepart', '/mantan_pegawai'])), array_keys($cases));
        foreach ($cases as $type => [$data, $number, $date, $reason]) {
            $r = $this->add($type, 'E1', $data)->assertStatus(201);
            $this->assertSame([$number, $date, $reason, 'Open', 'E1', 'O01', 'KP01', 'D1', 'C1'], array_map(fn ($k) => $r->json('data.'.$k),
                ['number', 'transaction_date', 'reason_code', 'status', 'employee_no', 'company_code', 'location_code', 'department_code', 'job_level_code']), $type);
            $this->api('GET', 'transactions?type='.urlencode($type))->assertOk()->assertJsonPath('data.total', 1);
        }
        $lines = DB::connection('hris')->table('transaction_lines')->orderBy('id')->get();
        $this->assertSame([['I12', '1500000.5', null], ['I17', '250000', '3.000000'], ['I01', '7000000', null]], $lines->map(fn ($l) => [$l->item_code,
            app(SalaryVault::class)->open('transaction_lines.amount|'.DB::connection('hris')->table('transactions')->where('id', $l->transaction_id)->value('employee_id'), $l->amount_encrypted), $l->quantity])->all());
        $this->assertSame(8, $this->audit('Add', 'Success'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
        // the spare part loan is the twelfth type (10-12-2026), Mantan Pegawai the thirteenth (12-12-2026)
        $this->assertCount(13, $this->api('GET', 'transactions/types')->assertOk()->json('data'));
    }

    public function test_wrong_values_are_refused_and_use_no_number(): void
    {
        $this->employee('E1');
        $this->employee('OLD', ['employment_status' => 'Inactive']);
        $this->admin();
        foreach ([['loan_type' => 'ZZ'], ['total' => '0'], ['total' => '-5'], ['total' => '0.00'], ['tenor' => '1.5'], ['tenor' => '-3'], ['effective_date' => ''], ['amount_per_month' => '1,000'], ['status' => 'Posted'], ['number' => 'X']] as $bad) {
            $this->add('/employee_loan', 'E1', $bad + self::LOAN)->assertStatus(422)->assertJson(['code' => 'INVALID']);
        }
        foreach (['2026-13', '11-2026', '2026-1', ''] as $period) {
            $this->add('/ScreenSalaryAdjustment', 'E1', ['periode' => $period, 'kode_komponen_gaji' => 'I12', 'upah' => '1'])->assertStatus(422);
        }
        $this->add('/trn_pelanggaran', 'E1', ['kode_peringatan' => 'P1', 'kode_pelanggaran' => 'V1', 'tanggal_peringatan' => '2026-11-02', 'tanggal_mulai' => '2026-11-03', 'tanggal_akhir' => '2026-11-01'])
            ->assertStatus(422)->assertJsonPath('errors.tanggal_akhir.0', 'This date is before the start date.');
        $this->add('/employee_loan', 'OLD', self::LOAN)->assertStatus(422)->assertJsonPath('errors.employee_no.0', 'This employee is not active.');
        $this->add('/employee_loan', 'NONE', self::LOAN)->assertStatus(422)->assertJsonPath('errors.employee_no.0', 'This employee is not found.');
        $this->add('/users', 'E1', ['a' => '1'])->assertStatus(404);
        $this->add('/employee_loan', 'E1', self::LOAN, 'not-a-uuid')->assertStatus(422);
        $this->assertSame([0, 0, 0], [DB::connection('hris')->table('transactions')->count(), DB::connection('hris')->table('number_sequences')->count(), $this->audit('Add', 'Success')]);
        $this->add('/ScreenSalaryAdjustment', 'OLD', ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '1'])->assertStatus(201);
        $this->add('/employee_loan', 'E1', self::LOAN)->assertStatus(201)->assertJsonPath('data.number', 'LN/2026/0001');
    }

    public function test_the_description_of_a_violation_and_the_notes_of_an_award_are_saved_and_have_a_limit(): void
    {
        // the upload templates have the column Description (Violation) and Notes (Award), as the forms (the user, 15-12-2026)
        $this->employee('E1');
        $this->admin();
        $vio = ['kode_peringatan' => 'P1', 'kode_pelanggaran' => 'V1', 'tanggal_peringatan' => '2026-11-02', 'tanggal_mulai' => '2026-11-03', 'tanggal_akhir' => '2027-05-02'];
        $this->add('/trn_pelanggaran', 'E1', $vio + ['catatan' => str_repeat('x', 20001)])->assertStatus(422)->assertJsonPath('errors.catatan.0', 'Use at most 20,000 characters.');
        $this->add('/award_entry', 'E1', ['tanggal_award' => '2026-11-02', 'kode_award' => 'A1', 'catatan' => str_repeat('x', 20001)])->assertStatus(422)->assertJsonPath('errors.catatan.0', 'Use at most 20,000 characters.');
        $v = $this->add('/trn_pelanggaran', 'E1', $vio + ['catatan' => 'Late three times'])->assertStatus(201)->json('data.id');
        $a = $this->add('/award_entry', 'E1', ['tanggal_award' => '2026-11-02', 'kode_award' => 'A1', 'catatan' => 'Best team'])->assertStatus(201)->json('data.id');
        $this->assertSame(['Late three times', 'Best team'], [$this->api('GET', "transactions/$v")->json('data.data.catatan'), $this->api('GET', "transactions/$a")->json('data.data.catatan')]);
    }

    public function test_a_second_click_returns_the_first_record(): void
    {
        $this->employee('E1');
        $this->employee('E2');
        $this->admin();
        $id = (string) Str::uuid();
        $first = $this->add('/employee_loan', 'E1', self::LOAN, $id)->assertStatus(201)->json('data');
        $this->assertSame($first, $this->add('/employee_loan', 'E1', self::LOAN, strtoupper($id))->assertStatus(200)->json('data'));
        $this->add('/employee_loan', 'E2', self::LOAN, $id)->assertStatus(409)->assertJson(['code' => 'REQUEST_USED']);
        $this->add('/award_entry', 'E1', ['tanggal_award' => '2026-01-01', 'kode_award' => 'A1'], $id)->assertStatus(409);
        $this->admin('admin2');
        $r = $this->add('/employee_loan', 'E1', self::LOAN, $id)->assertStatus(409);
        $this->assertStringNotContainsString('LN/', $r->getContent());
        $this->assertSame([1, 1], [DB::connection('hris')->table('transactions')->count(), $this->audit('Add', 'Success')]);
    }

    public function test_numbers_follow_the_policy_and_the_year_and_skip_used_numbers(): void
    {
        $e = $this->employee('E1');
        $this->admin();
        $number = fn (string $date) => $this->add('/employee_loan', 'E1', ['effective_date' => $date] + self::LOAN)->assertStatus(201)->json('data.number');
        $this->assertSame(['LN/2026/0001', 'LN/2026/0002', 'LN/2027/0001'], [$number('2026-01-01'), $number('2026-12-31'), $number('2027-01-01')]);
        DB::connection('hris')->table('transactions')->insert(['type' => '/employee_loan', 'number' => 'LN/2026/0003', 'employee_id' => $e, 'transaction_date' => '2026-01-01', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $this->assertSame('LN/2026/0004', $number('2026-06-01'));
        $this->policy('loan', ['num' => ['loan' => ['fmt' => 'P-{YY}{MM}-', 'dig' => 3]]]);
        $this->assertSame('P-2606-005', $number('2026-06-02'));
        $this->policy('loan', ['num' => ['loan' => ['fmt' => 'ALL-', 'dig' => 2, 'reset' => 'Never']]]);
        $this->assertSame(['ALL-01', 'ALL-02'], [$number('2026-06-03'), $number('2028-06-01')]);
    }

    public function test_the_screens_read_lists_employees_and_transactions_within_the_rights(): void
    {
        $this->employee('E1');
        $this->employee('E2', ['company_code' => 'J26']);
        DB::connection('hris')->table('master_records')->insert(['collection' => '/kriteria_gaji', 'record_key' => 'I12', 'name' => 'x', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $this->admin();
        $this->add('/employee_loan', 'E1', self::LOAN)->assertStatus(201);
        $this->add('/employee_loan', 'E2', self::LOAN)->assertStatus(201);
        $all = $this->api('GET', 'masters/bundle')->assertOk()->json('data');
        $this->assertTrue($all['/pcn_type']['full']);
        $this->assertSame('PCN005', $all['/pcn_type']['rows'][0]['record_key']);
        $this->assertArrayNotHasKey('/kriteria_gaji', $all);
        $this->assertCount(2, $this->api('GET', 'employees/options')->assertOk()->json('data'));
        $loans = 'transactions?type='.urlencode('/employee_loan');
        $rows = $this->api('GET', $loans.'&with_data=1')->assertOk()->json('data.rows');
        $this->assertCount(2, $rows);
        $this->assertSame(self::LOAN['total'], $rows[0]['data']['total']);
        $this->assertArrayNotHasKey('employee_id', $rows[0]);
        $this->assertArrayNotHasKey('data', $this->api('GET', $loans)->json('data.rows.0'));
        // a user of one menu and one company
        $this->scoped('loan1', ['O01'], ['Add']);
        $mine = $this->api('GET', 'masters/bundle')->assertOk()->json('data');
        $this->assertFalse($mine['/tipe_pinjaman']['full']);
        $this->assertSame(['record_key', 'name', 'parent_key'], array_keys($mine['/tipe_pinjaman']['rows'][0]));
        $options = $this->api('GET', 'employees/options')->assertOk();
        $this->assertSame(['E1'], array_column($options->json('data'), 'employee_no'));
        foreach (['salary', 'birth', 'address', 'phone', 'tax'] as $private) {
            $this->assertStringNotContainsString($private, $options->getContent());
        }
        $this->api('GET', 'employees')->assertStatus(403);
        $this->assertSame(['E1'], array_column($this->api('GET', $loans.'&with_data=1')->assertOk()->json('data.rows'), 'employee_no'));
        $this->api('GET', 'transactions?type='.urlencode('/award_entry').'&with_data=1')->assertStatus(403);
        $this->account('none1', $this->group('NO', 'Ordinary', ['/kota' => []]));
        $this->signIn('none1')->assertOk();
        $this->assertSame([], $this->api('GET', 'employees/options')->assertOk()->json('data'));
        $this->assertTrue($this->api('GET', 'masters/bundle')->assertOk()->json('data')['/kota']['full']);
    }

    public function test_a_choice_from_a_master_takes_the_code_or_the_name(): void
    {
        $this->employee('E1');
        $this->admin();
        $db = DB::connection('hris')->table('master_records');
        foreach ([['PCN000', 'New Hire', 'Active', '{"r_system":"Yes"}'], ['PCN003', 'Lulus Probation', 'Active', '{"r_system":null}'], ['PCN009', 'Old Type', 'Inactive', '{}']] as [$k, $n, $st, $d]) {
            (clone $db)->insert(['collection' => '/pcn_type', 'record_key' => $k, 'name' => $n, 'status' => $st, 'data' => $d, 'created_at' => HrisTime::now()]);
        }
        // one PCN per employee and date, so each try has its own date
        $day = 0;
        $add = function (string $type) use (&$day) {
            $d = sprintf('2026-12-%02d', ++$day);

            return $this->add('/employee_movement', 'E1', ['tipe_pcn' => $type, 'after' => 'J2', 'tanggal_efektif' => $d, 'tanggal_awal_lokasi_fisik' => $d]);
        };
        foreach (['PCN003', 'pcn003', 'Lulus Probation', ' lulus probation '] as $type) {
            $add($type)->assertStatus(201)->assertJsonPath('data.data.tipe_pcn', 'Lulus Probation')->assertJsonPath('data.reason_code', 'Lulus Probation');
        }
        foreach (['PCN000', 'New Hire', 'PCN009', 'Old Type', 'Rotation', 'PCN999', '%'] as $type) {
            $add($type)->assertStatus(422)->assertJsonPath('errors.tipe_pcn.0', 'Choose an active value from the master.');
        }
        // a new type of the master can be used at once
        (clone $db)->insert(['collection' => '/pcn_type', 'record_key' => 'PCN010', 'name' => 'New Type', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $add('PCN010')->assertStatus(201)->assertJsonPath('data.data.tipe_pcn', 'New Type');
    }

    public function test_two_connections_never_get_the_same_number(): void
    {
        // a second process takes numbers at the same time as this one
        $code = '$db=Illuminate\Support\Facades\DB::connection("hris");$out=[];for($i=0;$i<25;$i++){$out[]=$db->transaction(fn()=>app(App\Services\Hris\PolicyService::class)->nextNumber("loan","loan","/employee_loan","2026-01-01"),5);}echo json_encode($out);';
        $boot = 'require "vendor/autoload.php";$app=require "bootstrap/app.php";$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();';
        $all = [];
        for ($i = 0; $i < 3; $i++) {
            $process = proc_open([PHP_BINARY, '-r', $boot.$code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), ['APP_ENV' => 'hristest'] + getenv());
            $this->assertIsResource($process);
            $all[] = [$process, $pipes];
        }
        $numbers = [];
        $texts = [];
        foreach ($all as [$process, $pipes]) {
            // wait for every process before anything is checked
            $texts[] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
            proc_close($process);
        }
        foreach ($texts as [$text, $error]) {
            $this->assertIsArray(json_decode($text, true), $text.$error);
            $numbers = array_merge($numbers, json_decode($text, true));
        }
        sort($numbers);
        $this->assertSame(array_map(fn ($i) => 'LN/2026/'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), range(1, 75)), $numbers);
    }

    public function test_the_steps_follow_the_status(): void
    {
        $this->employee('E1');
        $this->admin();
        $id = $this->add('/employee_loan', 'E1', self::LOAN)->json('data.id');
        $put = fn (array $d, int $version) => $this->api('PUT', "transactions/$id", ['version' => $version, 'data' => $d]);
        $put(['total' => '6000000'], 1)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.data.tenor', '12')->assertJsonPath('data.number', 'LN/2026/0001');
        $put(['total' => '7000000'], 1)->assertStatus(409)->assertJson(['code' => 'CHANGED']);
        $this->act($id, 'unapprove', 2, ['reason' => 'x'])->assertStatus(409)->assertJson(['code' => 'STATUS']);
        $this->act($id, 'approve', 1)->assertStatus(409)->assertJson(['code' => 'CHANGED']);
        $this->act($id, 'approve', 2)->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->assertNotNull(DB::connection('hris')->table('transactions')->value('approved_by'));
        $put(['total' => '1'], 3)->assertStatus(409)->assertJson(['code' => 'STATUS']);
        $this->act($id, 'approve', 3)->assertStatus(409);
        $this->act($id, 'cancel', 3, ['reason' => 'x'])->assertStatus(409);
        $this->act($id, 'unapprove', 3)->assertStatus(422);
        $this->act($id, 'unapprove', 3, ['reason' => '  '])->assertStatus(422);
        $this->act($id, 'unapprove', 3, ['reason' => 'Wrong amount'])->assertOk()->assertJsonPath('data.status', 'Open')->assertJsonPath('data.approved_at', null);
        $this->act($id, 'cancel', 4, ['reason' => 'Not needed'])->assertOk()->assertJsonPath('data.status', 'Canceled')->assertJsonPath('data.cancel_reason', 'Not needed');
        foreach (['approve', 'post', 'unpost'] as $a) {
            $this->act($id, $a, 5, ['reason' => 'x'])->assertStatus(409);
        }
        $this->api('POST', "transactions/$id/delete", ['version' => 5])->assertStatus(409);
        $this->api('DELETE', "transactions/$id")->assertStatus(405);
        $log = DB::connection('hris')->table('audit_logs')->where('route', '/employee_loan')->orderBy('id')->pluck('detail', 'action')->all();
        $this->assertSame(['Add' => null, 'Edit' => null, 'Approve' => null, 'Unapprove' => 'Wrong amount', 'Cancel' => 'Not needed'], $log);
    }

    public function test_an_unknown_policy_value_posts_and_a_changed_master_is_refused(): void
    {
        $this->employee('E1');
        $this->admin();
        $id = $this->add('/employee_loan', 'E1', self::LOAN)->json('data.id');
        foreach (['Post on approval', 'Disburse on approval', 'Something new'] as $value) {
            $this->policy('loan', ['post_loan' => $value]);
            $this->assertFalse(app(PolicyService::class)->postsSeparately('loan', 'post_loan'));
        }
        $this->policy('loan', ['post_loan' => 'Approve then Disburse']);
        $this->assertTrue(app(PolicyService::class)->postsSeparately('loan', 'post_loan'));
        DB::connection('hris')->table('master_records')->where('record_key', 'L01')->update(['status' => 'Inactive']);
        $this->act($id, 'approve', 1)->assertStatus(422)->assertJsonPath('errors.loan_type.0', 'This code is not found or not active.');
        $this->assertSame(['Open', 1], [DB::connection('hris')->table('transactions')->value('status'), (int) DB::connection('hris')->table('transactions')->value('version')]);
        DB::connection('hris')->table('master_records')->where('record_key', 'L01')->update(['status' => 'Active']);
        $this->act($id, 'approve', 1)->assertOk();
    }

    public function test_historical_records_and_import_fields_are_kept(): void
    {
        $e = $this->employee('E1');
        $this->admin();
        $row = fn (array $x) => DB::connection('hris')->table('transactions')->insertGetId($x + ['type' => '/employee_loan', 'employee_id' => $e, 'company_code' => 'O01', 'location_code' => 'KP01',
            'department_code' => 'D1', 'job_level_code' => 'C1', 'transaction_date' => '2026-01-01', 'data' => json_encode(self::LOAN + ['from_import' => 'kept']), 'created_at' => HrisTime::now()]);
        $old = $row(['is_historical' => true, 'status' => 'Posted']);
        $this->act($old, 'unpost', 1, ['reason' => 'x'])->assertStatus(409)->assertJson(['code' => 'HISTORICAL']);
        $open = $row(['data' => json_encode(['effective_date' => '2026-02-01'] + self::LOAN + ['from_import' => 'kept'])]);
        $r = $this->api('PUT', "transactions/$open", ['version' => 1, 'data' => ['total' => '6000000']])->assertOk();
        $this->assertArrayNotHasKey('from_import', $r->json('data.data'));
        $this->assertSame('kept', json_decode(DB::connection('hris')->table('transactions')->where('id', $open)->value('data'), true)['from_import']);
    }

    private function scoped(string $user, array $companies, array $buttons, array $more = []): void
    {
        $menu = app(SchemaService::class)->transaction('/employee_loan')['menus']['edit'][0];
        $g = $this->group('G'.$user, 'Ordinary', [$menu => $buttons], $more + ['member_rule' => '{"trustee":"Selected"}']);
        foreach ($companies as $c) {
            DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => $c]);
        }
        $this->account($user, $g);
        $this->signIn($user)->assertOk();
    }

    public function test_both_the_employee_and_the_transaction_must_be_in_the_scope(): void
    {
        $same = $this->employee('SAME');
        $moved = $this->employee('MOVED');
        $came = $this->employee('CAME', ['company_code' => 'J26']);
        $this->admin();
        $ids = [];
        foreach (['SAME', 'MOVED', 'CAME'] as $no) {
            $ids[$no] = $this->add('/employee_loan', $no, self::LOAN)->assertStatus(201)->json('data.id');
        }
        // after the transactions were added, two employees moved to the other company
        DB::connection('hris')->table('employees')->where('id', $moved)->update(['company_code' => 'J26']);
        DB::connection('hris')->table('employees')->where('id', $came)->update(['company_code' => 'O01']);
        $this->scoped('u', ['O01'], ['Add', 'Edit', 'Approve', 'Post', 'Unpost']);
        $r = $this->api('GET', 'transactions?type=/employee_loan')->assertOk()->assertJsonPath('data.total', 1);
        $this->assertSame('SAME', $r->json('data.rows.0.employee_no'));
        foreach (['MOVED', 'CAME'] as $no) {
            $none = $this->api('GET', 'transactions/999999')->assertStatus(404)->json();
            $this->assertSame($none, $this->api('GET', 'transactions/'.$ids[$no])->assertStatus(404)->json());
            $this->api('PUT', 'transactions/'.$ids[$no], ['version' => 1, 'data' => ['total' => '1']])->assertStatus(404);
            foreach (['approve', 'cancel', 'post'] as $a) {
                $this->act($ids[$no], $a, 1, ['reason' => 'x'])->assertStatus(404);
            }
        }
        $this->api('GET', 'transactions?type=/employee_loan&search=MOVED')->assertOk()->assertJsonPath('data.total', 0);
        // an employee of another company is answered like one that does not exist
        $this->assertSame($this->add('/employee_loan', 'NONE', self::LOAN)->assertStatus(422)->json(), $this->add('/employee_loan', 'MOVED', self::LOAN)->assertStatus(422)->json());
        $this->act($ids['SAME'], 'approve', 1)->assertOk();
        $this->assertSame(2, DB::connection('hris')->table('transactions')->where('status', 'Open')->where('version', 1)->count());
        // a candidate without an employee record is only checked with the organization in the transaction
        foreach (['O01' => 'Mine', 'J26' => 'Theirs', '' => 'No company'] as $co => $name) {
            DB::connection('hris')->table('transactions')->insert(['type' => '/employee_loan', 'subject_name' => $name, 'company_code' => $co === '' ? null : $co, 'transaction_date' => '2026-01-01', 'data' => '{}', 'created_at' => HrisTime::now()]);
        }
        $this->assertSame(1, $this->api('GET', 'transactions?type=/employee_loan&search=mine')->json('data.total'));
        $this->assertSame(1, $this->api('GET', 'transactions?type=/employee_loan&search=mine&counts=1')->json('data.total'));
        $this->assertSame(0, $this->api('GET', 'transactions?type=/employee_loan&search=mine&counts=1&status=Canceled')->json('data.total'));
        $this->assertSame(2, $this->api('GET', 'transactions?type=/employee_loan')->json('data.total'));
    }

    public function test_every_button_is_checked(): void
    {
        $this->employee('E1');
        $this->admin();
        $id = $this->add('/employee_loan', 'E1', self::LOAN)->json('data.id');
        $try = fn () => [
            'Add' => $this->add('/employee_loan', 'E1', self::LOAN)->status(),
            'Edit' => $this->api('PUT', "transactions/$id", ['version' => 99, 'data' => ['total' => '5']])->status(),
            'cancel' => $this->act($id, 'cancel', 99, ['reason' => 'x'])->status(),
            'approve' => $this->act($id, 'approve', 99)->status(),
            'unapprove' => $this->act($id, 'unapprove', 99, ['reason' => 'x'])->status(),
            'post' => $this->act($id, 'post', 99)->status(),
            'unpost' => $this->act($id, 'unpost', 99, ['reason' => 'x'])->status(),
        ];
        $this->scoped('view', ['O01'], ['Export']);
        $this->assertSame(array_fill_keys(['Add', 'Edit', 'cancel', 'approve', 'unapprove', 'post', 'unpost'], 403), $try());
        $this->api('GET', "transactions/$id")->assertOk();
        $this->api('GET', 'transactions/types')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.buttons', []);
        $this->api('GET', 'transactions?type=/award_entry')->assertStatus(403);
        $this->scoped('post', ['O01'], ['Post']);
        $allowed = $try();
        $this->assertNotSame(403, $allowed['post']);
        $this->assertSame([403, 403, 403], [$allowed['unpost'], $allowed['approve'], $allowed['Edit']]);
        $this->assertContains('Unpost', config('hris.buttons'));
        $this->assertSame(1, DB::connection('hris')->table('transactions')->count());
    }

    public function test_the_settings_only_use_fields_that_exist(): void
    {
        $schema = app(SchemaService::class);
        foreach (config('hris_transactions') as $type => $t) {
            $s = $schema->transaction($type);
            $this->assertNotNull($s, $type);
            $names = array_merge(array_values(array_intersect_key($t, array_flip(['date', 'effective', 'to', 'period', 'reason', 'description']))),
                $t['positive'] ?? [], $t['whole'] ?? [], array_merge(...($t['order'] ?? [[]])), array_values($t['line'] ?? []));
            foreach ($names as $f) {
                $this->assertArrayHasKey($f, $s['fields'], $type);
            }
            $this->assertTrue($s['fields'][$t['date']]['required'], $type);
            $this->assertCount(2, $t['posting'], $type);
            if (isset($t['number'])) {
                $this->assertNotEmpty($schema->numbering(...$t['number'])['fmt'], $type);
            }
            foreach ($s['fields'] as $k => $f) {
                foreach (['ref', 'options_from'] as $x) {
                    if (isset($f[$x])) {
                        $this->assertNotNull($schema->collection($f[$x]), "$type.$k");
                    }
                }
            }
        }
    }

    public function test_a_ptkp_change_starts_in_january_once_a_year_and_is_posted_after_the_december_payroll(): void
    {
        $db = DB::connection('hris');
        $e = $this->employee('E1', ['join_date' => '2020-01-01']);
        $db->table('employee_assignments')->insert(['employee_id' => $e, 'type' => 'PTKP', 'code' => 'TK/0', 'effective_from' => '2020-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $this->admin();
        $this->add('/ptkp_change', 'E1', ['tahun' => '2027', 'tanggal' => '2027-01-01', 'kode_ptkp' => 'TK/0'])->assertStatus(422)
            ->assertJsonPath('errors.kode_ptkp.0', 'The employee already has PTKP TK/0 in 2027.');
        $r = $this->add('/ptkp_change', 'E1', ['tahun' => '2027', 'tanggal' => '2027-01-01', 'kode_ptkp' => 'K/0'])->assertStatus(201);
        $this->assertSame(['PTKP/2027/0001', '2027-01-01', 'K/0', 'Open'], [$r->json('data.number'), $r->json('data.transaction_date'), $r->json('data.reason_code'), $r->json('data.status')]);
        // once a year
        $this->add('/ptkp_change', 'E1', ['tahun' => '2027', 'tanggal' => '2027-01-01', 'kode_ptkp' => 'K/1'])->assertStatus(422)
            ->assertJsonPath('errors.tahun.0', 'A PTKP can change only once a year. This employee already has a PTKP change for 2027: PTKP/2027/0001 (In Progress). Cancel that record first.');
        $id = $r->json('data.id');
        $v = $this->act($id, 'approve', $r->json('data.version'))->assertOk()->json('data.version');
        // the December payroll of 2026 is not posted yet
        $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2026-12', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $res = $db->table('payroll_results')->insertGetId(['run_id' => $run, 'employee_id' => $e, 'status' => 'Processed', 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        $this->act($id, 'post', $v)->assertStatus(409)->assertJsonPath('code', 'NOT_CLOSED');
        $db->table('payroll_results')->where('id', $res)->update(['status' => 'Posted']);
        $v = $this->act($id, 'post', $v)->assertOk()->assertJsonPath('data.status', 'Posted')->json('data.version');
        $rows = fn () => $db->table('employee_assignments')->where('employee_id', $e)->where('type', 'PTKP')->where('is_active', true)->orderBy('effective_from')
            ->get(['code', 'effective_from', 'effective_to'])->map(fn ($x) => [$x->code, $x->effective_from, $x->effective_to])->all();
        $this->assertSame([['TK/0', '2020-01-01', '2026-12-31'], ['K/0', '2027-01-01', null]], $rows());
        // a posted January 2027 payroll used the new PTKP, so it stays
        $jan = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2027-01', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $janRes = $db->table('payroll_results')->insertGetId(['run_id' => $jan, 'employee_id' => $e, 'status' => 'Posted', 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        $this->act($id, 'unpost', $v, ['reason' => 'x'])->assertStatus(409);
        $db->table('payroll_results')->where('id', $janRes)->delete();
        $this->act($id, 'unpost', $v, ['reason' => 'x'])->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->assertSame([['TK/0', '2020-01-01', null]], $rows());
    }

    /** The user, 04-12-2026: an upload gives only the employee and the new PTKP; the Start Year is the year after the last payroll. */
    public function test_a_ptkp_change_takes_its_start_year_from_the_last_payroll_and_shows_the_existing_ptkp(): void
    {
        $db = DB::connection('hris');
        $e = $this->employee('E1', ['join_date' => '2020-01-01']);
        $this->employee('E2', ['join_date' => '2020-01-01']);
        foreach ([[$e, 'TK/0'], [$db->table('employees')->where('employee_no', 'E2')->value('id'), 'K/1']] as [$id, $code]) {
            $db->table('employee_assignments')->insert(['employee_id' => $id, 'type' => 'PTKP', 'code' => $code, 'effective_from' => '2020-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        }
        $db->table('payroll_runs')->insert(['type' => 'Salary', 'period' => '2026-11', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $this->admin();
        $this->assertSame(['tahun' => '2027'], collect($this->api('GET', 'transactions/types')->json('data'))->firstWhere('type', '/ptkp_change')['defaults']);
        $this->api('GET', 'transactions/hint?type=/ptkp_change&employee_no=E2')->assertOk()->assertJsonPath('data.ptkp_lama', 'K/1');
        // a year that was typed does not count
        $r = $this->add('/ptkp_change', 'E1', ['tahun' => '2030', 'kode_ptkp' => 'K/0'])->assertStatus(201);
        $this->assertSame(['2027-01-01', 'K/0'], [$r->json('data.transaction_date'), $r->json('data.reason_code')]);
        $saved = $this->api('GET', 'transactions/'.$r->json('data.id'))->json('data.data');
        $this->assertSame(['2027', 'TK/0'], [$saved['tahun'], $saved['ptkp_lama']]);
        $this->assertArrayNotHasKey('alasan', $saved);
        // the same PTKP is refused for this row only
        $this->add('/ptkp_change', 'E2', ['kode_ptkp' => 'K/1'])->assertStatus(422)->assertJsonPath('errors.kode_ptkp.0', 'The employee already has PTKP K/1 in 2027.');
    }

    /**
     * The user, 15-12-2026: the Reason is no longer asked, and a PTKP changes only once a tax year — in the form, in an
     * upload and at Approve/Post; a canceled change does not count, and the next year is allowed again.
     */
    public function test_a_ptkp_change_has_no_reason_and_is_once_a_tax_year(): void
    {
        $db = DB::connection('hris');
        $e = $this->employee('E1', ['join_date' => '2020-01-01']);
        $db->table('employee_assignments')->insert(['employee_id' => $e, 'type' => 'PTKP', 'code' => 'TK/0', 'effective_from' => '2020-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $db->table('payroll_runs')->insert(['type' => 'Salary', 'period' => '2026-11', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $this->admin();
        $this->assertArrayNotHasKey('alasan', app(\App\Services\Hris\SchemaService::class)->transaction('/ptkp_change')['fields']);
        $once = 'A PTKP can change only once a year. This employee already has a PTKP change for 2027: ';
        // the form: no reason
        $r = $this->add('/ptkp_change', 'E1', ['tahun' => '2027', 'tanggal' => '2027-01-01', 'kode_ptkp' => 'K/0'])->assertStatus(201);
        $this->assertNull($r->json('data.description'));
        // a second change in the same year: the form and an upload row (only the employee and the PTKP)
        $this->add('/ptkp_change', 'E1', ['tahun' => '2027', 'tanggal' => '2027-01-01', 'kode_ptkp' => 'K/1'])->assertStatus(422)
            ->assertJsonPath('errors.tahun.0', $once.'PTKP/2027/0001 (In Progress). Cancel that record first.');
        $this->add('/ptkp_change', 'E1', ['kode_ptkp' => 'K/2'])->assertStatus(422)->assertJsonPath('errors.tahun.0', $once.'PTKP/2027/0001 (In Progress). Cancel that record first.');
        // a canceled change does not count
        $this->act($r->json('data.id'), 'cancel', $r->json('data.version'), ['reason' => 'x'])->assertOk();
        $r = $this->add('/ptkp_change', 'E1', ['kode_ptkp' => 'K/1'])->assertStatus(201);
        // posted: still once in 2027
        $db->table('payroll_runs')->where('period', '2026-11')->update(['period' => '2026-12']);
        $run = $db->table('payroll_runs')->where('period', '2026-12')->value('id');
        $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $e, 'status' => 'Posted', 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        $v = $this->act($r->json('data.id'), 'approve', $r->json('data.version'))->assertOk()->json('data.version');
        $this->act($r->json('data.id'), 'post', $v)->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->add('/ptkp_change', 'E1', ['kode_ptkp' => 'K/2'])->assertStatus(422)->assertJsonPath('errors.tahun.0', $once.$r->json('data.number').' (Posted). Cancel that record first.');
        // the next tax year is allowed
        $db->table('payroll_runs')->insert(['type' => 'Salary', 'period' => '2027-12', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $n = $this->add('/ptkp_change', 'E1', ['kode_ptkp' => 'K/2', 'alasan' => 'x'])->assertStatus(201);
        $this->assertSame(['2028-01-01', 'K/2'], [$n->json('data.transaction_date'), $n->json('data.reason_code')]);
        // a reason sent by an old page is not kept
        $this->assertArrayNotHasKey('alasan', $this->api('GET', 'transactions/'.$n->json('data.id'))->json('data.data'));
    }
}
