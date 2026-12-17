<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\SalaryService;
use App\Services\Hris\SalaryStore;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** All people, numbers and amounts in these tests are fictional. */
class NewEmployeeTest extends HrisTestCase
{
    private const CARD = '3171999900001111';

    private const TAX = '998877665544332';

    private const ACCOUNT = '7001234567';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/perusahaan' => ['O01', 'J26'], '/department' => ['D1', 'D2'], '/posisi' => ['J2'], '/tingkat_jabatan' => ['B2', 'C1', 'C2', 'D1'], '/lokasi' => ['KP01', 'OF01'],
            '/golongan' => ['C'], '/kota' => ['JKT'], '/provinsi' => ['DKI'], '/negara' => ['ID'], '/agama' => ['R1'], '/status_pernikahan' => ['M1'], '/bank' => ['BK1'], '/kpp' => ['K1'],
            '/pph_template' => ['T1'], '/bpjs_kesehatan' => ['KES1'], '/bpjs_tk' => ['TK1', 'TK2'], '/npp_bpjs_kes' => ['NK1'], '/npp_bpjs_tk' => ['NT1'], '/bpjs_kes_reason' => ['RS1'],
            '/family_relation' => ['Child'], '/jenjang_pendidikan' => ['BACHELOR'], '/id_card_type' => ['KTP', 'Kartu Keluarga', 'Paspor'], '/bank_account_type' => ['TAB', 'CASH']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, in_array($c, ['/family_relation', '/jenjang_pendidikan', '/id_card_type'], true) ? $k : 'Name '.$k);
            }
        }
        $this->master('/posisi', 'J1', 'Title', ['level_start' => 'C1', 'level_end' => 'C2']);
        $this->master('/tipe_karyawan', 'PMN', 'Permanent', ['bulan' => 0]);
        $this->master('/tipe_karyawan', 'PRB', 'Probation', ['bulan' => 3]);
        foreach (['I01' => ['System', 'Income'], 'I13' => ['Individual', 'Income'], 'I31' => ['System', 'Income'], 'I50' => ['Editable', 'Income'], 'I51' => ['Items by Criteria', 'Income'], 'D01' => ['Individual', 'Deduction']] as $k => [$m, $iod]) {
            $this->master('/komponen_gaji', $k, 'Item '.$k, ['metode' => $m, 'iod' => $iod]);
        }
        $this->master('/template_gaji', 'SIL', 'Silver', ['tpl_items' => 'I01,I13,I31,I50,I51,D01', 'kode_perusahaan' => '']);
        // the PPh 21 template of the companies (members, 11-12-2026)
        $this->master('/pph_template', 'T1', 'Name T1', ['companies' => 'O01,J26']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        // these tests give their own employee IDs: Personnel Policy › Numbering Manual (an automatic ID refuses a manual one, 10-12-2026)
        $this->manualIds();
    }

    /** Employee ID manual (Manual) or by the system (Automatic) in Personnel Policy › Numbering; other settings of the policy go in $more */
    private function manualIds(string $method = 'Manual', array $more = []): void
    {
        $this->master('/policy', 'emp', 'emp', $more + ['num' => ['empid' => ['method' => $method]]]);
    }

    private function master(string $collection, string $key, string $name, array $data = [], string $status = 'Active'): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $name, 'status' => $status, 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function data(array $change = []): array
    {
        return array_replace_recursive([
            'profile' => ['recruitment_type' => 'New Hire', 'employee_no' => 'N100', 'full_name' => '  budi   contoh ', 'gender' => 'Male', 'birth_date' => '1990-05-05', 'birth_city_code' => 'jkt',
                'marital_status_code' => 'M1', 'religion_code' => 'R1', 'nationality_code' => 'ID', 'is_foreign_worker' => 'No', 'id_card_address' => 'Jalan Contoh 1', 'domicile_address' => 'Jalan Contoh 2',
                'phone_1' => '0811222333', 'company_code' => 'O01', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1',
                'employee_type_code' => 'PRB', 'join_date' => '2026-11-03', 'point_of_hire_code' => 'DKI', 'is_fresh_graduate' => 'No'],
            'salary' => ['salary_items' => '{"I01":"7319001","I13":250000.5,"I31":"7319002","I50":"0"}'],
            'bank' => ['bank_code' => 'BK1', 'account' => self::ACCOUNT],
            'tax' => ['ptkp' => 'K/1', 'pph_template' => 'T1', 'kpp' => 'K1', 'tax_number' => self::TAX, 'effective_from' => '2026-12-01'],
            'bpjs_health' => ['registration_code' => 'NK1', 'member_no' => '0001112223334', 'effective_from' => '2026-11-10'],
            'bpjs_employment' => ['template' => 'TK2', 'registration_code' => 'NT1', 'member_no' => '99001122'],
            'lists' => [
                'id_card' => [['tipe' => 'KTP', 'no' => self::CARD, 'seumur' => 'Yes'], ['tipe' => 'Kartu Keluarga', 'no' => '3171000000009999']],
                'family' => [['rel' => 'Child', 'nama' => 'Anak Contoh', 'jk' => 'Male', 'tgl' => '2020-01-01', 'hidup' => 'Yes', 'kawin' => 'M1', 'kes' => 'No', 'tanggungan' => 'Yes']],
                'education' => [['jenjang' => 'BACHELOR', 'inst' => 'Kampus Contoh', 'lulus' => '2012', 'terakhir' => 'Yes']],
                'job_experience' => [['pers' => 'PT Lama', 'mulai' => '2013-01-01', 'akhir' => '2026-10-31']],
                'emergency' => [['nama' => 'Kontak', 'rel' => 'Child', 'telp' => '0811999888']],
            ],
        ], $change);
    }

    private function add(array $change = [], ?string $request = null)
    {
        return $this->api('POST', 'new-employees', ['request_id' => $request ?? (string) Str::uuid(), 'data' => $this->data($change)]);
    }

    /** another person, with other numbers */
    private function newPerson(string $no, array $change = []): array
    {
        return array_replace_recursive(['profile' => ['employee_no' => $no, 'full_name' => 'Person '.strtr($no, '0123456789', 'abcdefghij')], 'bank' => ['account' => '8'.crc32($no)],
            'lists' => ['id_card' => [['no' => self::ktp($no)]]]], $change);
    }

    /** a KTP number of 16 digits of its own for a person */
    private static function ktp(string $seed): string
    {
        return '32'.str_pad((string) (crc32('ktp'.$seed) % 100000000000000), 14, '0', STR_PAD_LEFT);
    }

    private function act(int $id, string $action, ?string $reason = null)
    {
        $version = (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version');

        return $this->api('POST', "new-employees/$id/$action", ['version' => $version] + ($reason ? ['reason' => $reason] : []));
    }

    private function posted(array $change = []): array
    {
        $id = $this->add($change)->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $r = $this->act($id, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');

        return [$id, $r->json('data.employee_no')];
    }

    private function bad(array $change, string $field, string $text): void
    {
        $r = $this->add($change);
        $this->assertSame([422, $text], [$r->status(), $r->json('errors')[$field][0] ?? json_encode($r->json('errors'))], $field);
    }

    public function test_a_new_employee_is_posted_with_all_data_and_the_numbers_stay_encrypted(): void
    {
        $r = $this->add()->assertStatus(201);
        $id = $r->json('data.id');
        $this->assertSame(['BUDI CONTOH', 'JKT', '2026-11-03', '2026-11-03', '2027-02-02'], array_map(fn ($k) => $r->json("data.data.profile.$k"), ['full_name', 'birth_city_code', 'start_date', 'contract_start', 'contract_end']));
        $this->assertSame(['SIL', 'TAB', 'BUDI CONTOH', '••••4567', '••••1111', '••••4332', null], array_map(fn ($k) => $r->json("data.data.$k"),
            ['salary.template', 'bank.account_type', 'bank.account_holder', 'bank.account', 'lists.id_card.0.no', 'tax.tax_number', 'profile.tax_number']));
        $this->assertSame('{"I01":"7319001","I13":"250000.5","I31":"7319002"}', $r->json('data.data.salary.salary_items'));
        $this->assertSame(0, DB::connection('hris')->table('employees')->count());
        app(SalaryStore::class)->check(DB::connection('hris'));

        $this->act($id, 'approve')->assertOk()->assertJsonPath('data.employee_no', null);
        $this->act($id, 'post')->assertOk()->assertJsonPath('data.employee_no', 'N100');
        $e = DB::connection('hris')->table('employees')->first();
        $this->assertSame(['N100', 'BUDI CONTOH', 'Active', 'Name JKT', 'C', 'KP01', 'DKI', null, '2027-02-02'], [$e->employee_no, $e->full_name, $e->employment_status, $e->birth_place, $e->grade_code,
            $e->homebase_code, $e->point_of_hire_code, $e->cost_center_code, $e->contract_end]);
        $open = app(SensitiveData::class);
        $this->assertSame(self::TAX, $open->open('employee:tax_number', $e->tax_number_encrypted));
        $card = DB::connection('hris')->table('employee_details')->where('section', 'id_card')->where('sequence', 1)->first();
        $this->assertSame([self::CARD, 'KTP'], [$open->open('employee:id_card', $card->number_encrypted), $card->type_code]);
        $this->assertSame(['education' => 1, 'emergency' => 1, 'family' => 1, 'id_card' => 2, 'job_experience' => 1],
            DB::connection('hris')->table('employee_details')->selectRaw('section, COUNT(*) n')->groupBy('section')->orderBy('section')->pluck('n', 'section')->all());
        $this->assertSame(self::ACCOUNT, $open->open('employee:bank_account', DB::connection('hris')->table('employee_bank_accounts')->value('account_encrypted')));
        $a = DB::connection('hris')->table('employee_assignments')->orderBy('id')->get()->map(fn ($x) => [$x->type, $x->code, $x->registration_code, $x->is_member, $x->effective_from, $x->source_transaction_id])->all();
        $this->assertEquals([['SALARY_TEMPLATE', 'SIL', null, null, '2026-11-03', $id], ['PTKP', 'K/1', null, null, '2026-11-03', $id], ['PPH_TEMPLATE', 'T1', null, null, '2026-12-01', $id],
            ['KPP', 'K1', null, null, '2026-12-01', $id], ['BPJS_HEALTH', 'KES1', 'NK1', 1, '2026-11-10', $id], ['BPJS_EMPLOYMENT', 'TK2', 'NT1', 1, '2026-11-03', $id]], $a);
        $this->assertSame(['basic' => '7319001', 'items' => ['I13' => '250000.5', 'I31' => '7319002']], app(SalaryService::class)->at($e->id, '2026-11-03'));

        $raw = '';
        foreach (['employees', 'employee_details', 'employee_assignments', 'employee_bank_accounts', 'transactions', 'transaction_lines', 'audit_logs'] as $t) {
            $raw .= json_encode(DB::connection('hris')->table($t)->get());
        }
        foreach ([self::CARD, self::TAX, self::ACCOUNT, '0001112223334', '99001122', '7319001', '7319002', '250000.5'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        $this->assertGreaterThan(4, app(SalaryStore::class)->check(DB::connection('hris')));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
        // the employee is in Personal Data Center and can have other transactions
        $this->api('GET', 'employees/'.$e->id)->assertOk()->assertJsonPath('data.employee.full_name', 'BUDI CONTOH')->assertJsonPath('data.base_salary', null)
            ->assertJsonPath('data.employee.base_salary', '7319001');
    }

    public function test_an_item_paid_from_the_salary_decision_that_the_criteria_map_to_the_job_goes_into_the_first_salary_decision(): void
    {
        // Biaya Lokasi (Items by Criteria, Paid from Salary Decision = Yes): 16 hires of 12-12-2026 had none, so the payroll never paid it
        $this->master('/kriteria_gaji', 'I51', 'I51', ['kode' => 'I51', 'kriteria' => 'Job Level', 'start_date' => '2026-01-01', 'end_date' => '2999-12-31', 'dari_sk' => 'Yes',
            'amounts' => json_encode([['v' => ['C1'], 'upah' => 350000], ['v' => ['C2'], 'upah' => 500000]])]);
        $id = $this->add()->assertStatus(201)->json('data.id');
        $this->api('GET', 'new-employees/'.$id)->assertOk()->assertJsonPath('data.criteria_items.I51', '350000');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk();
        $e = DB::connection('hris')->table('employees')->first();
        $this->assertSame(['basic' => '7319001', 'items' => ['I13' => '250000.5', 'I31' => '7319002', 'I51' => '350000']], app(SalaryService::class)->at($e->id, '2026-11-03'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_unpost_takes_everything_back_and_posting_again_makes_a_new_employee(): void
    {
        // before the first request: the controller keeps its services
        $lock = new class extends PayrollLock
        {
            public array $months = [];

            public function posted(int $employeeId, string $from, ?string $to = null): array
            {
                return $from === '2026-11' ? $this->months : [];
            }
        };
        $this->app->instance(PayrollLock::class, $lock);
        $this->manualIds('Automatic');
        [$id, $no] = $this->posted(['profile' => ['employee_no' => '']]);
        $this->assertSame('2026110001', $no);
        $first = (int) DB::connection('hris')->table('employees')->value('id');
        $this->act($id, 'unpost')->assertStatus(422);
        // another transaction of this employee comes first
        DB::connection('hris')->table('transactions')->insert(['type' => '/award_entry', 'number' => 'AWD/1', 'employee_id' => $first, 'transaction_date' => '2026-11-05', 'status' => 'Open', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $this->act($id, 'unpost', 'Wrong')->assertStatus(409)->assertJson(['message' => 'This employee has other transactions (AWD/1). Unpost and cancel those first.']);
        DB::connection('hris')->table('transactions')->where('number', 'AWD/1')->update(['status' => 'Canceled']);
        // a processed payroll of the month blocks too, not only a posted one (the user, 13-12-2026)
        $run = DB::connection('hris')->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2026-11', 'status' => 'Processed', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        DB::connection('hris')->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $first, 'status' => 'Processed', 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        $this->act($id, 'unpost', 'Wrong')->assertStatus(409)->assertJsonPath('message', fn ($m) => str_starts_with($m, 'The payroll of 2026-11 is already processed for this employee'));
        DB::connection('hris')->table('payroll_results')->where('run_id', $run)->delete();

        $this->act($id, 'unpost', 'Wrong')->assertOk()->assertJsonPath('data.status', 'Approved')->assertJsonPath('data.employee_no', null);
        $this->api('GET', 'employees')->assertOk()->assertJsonPath('data.total', 0);
        $this->api('GET', "employees/$first")->assertStatus(404);
        $this->api('GET', 'employees/options')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, DB::connection('hris')->table('employee_assignments')->where('is_active', true)->count() + DB::connection('hris')->table('employee_details')->where('is_active', true)->count()
            + DB::connection('hris')->table('employee_bank_accounts')->where('is_active', true)->count());
        $this->assertSame([], app(SalaryService::class)->at($first, '2026-12-31')['items']);
        app(SalaryStore::class)->check(DB::connection('hris'));

        // the number stays with this person, the data can be changed, and posting makes a new record
        $this->act($id, 'unapprove', 'Change')->assertOk();
        $version = (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version');
        $data = $this->api('GET', "new-employees/$id")->json('data.data');
        $this->assertSame('2026110001', $data['profile']['employee_no']);
        unset($data['bank']['account'], $data['tax']['tax_number'], $data['bpjs_health']['member_no'], $data['bpjs_employment']['member_no']);
        foreach ($data['lists']['id_card'] as &$c) {
            unset($c['no']);
        }
        unset($c);
        $data['salary']['salary_items'] = '{"I01":"8000000"}';
        $this->api('PUT', "new-employees/$id", ['version' => $version, 'data' => $data])->assertOk()->assertJsonPath('data.data.lists.id_card.0.no', '••••1111');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk()->assertJsonPath('data.employee_no', '2026110001');
        $new = DB::connection('hris')->table('employees')->where('employee_no', '2026110001')->first();
        $this->assertNotSame($first, (int) $new->id);
        $this->assertSame(['basic' => '8000000', 'items' => []], app(SalaryService::class)->at($new->id, '2026-11-30'));
        $this->assertSame([self::TAX, self::ACCOUNT], [app(SensitiveData::class)->open('employee:tax_number', $new->tax_number_encrypted),
            app(SensitiveData::class)->open('employee:bank_account', DB::connection('hris')->table('employee_bank_accounts')->where('employee_id', $new->id)->value('account_encrypted'))]);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_rules_come_from_the_masters_and_the_policies(): void
    {
        $this->bad(['profile' => ['job_level_code' => 'D1']], 'profile.job_level_code', 'Choose a job level of this job title: C1, C2.');
        $this->bad(['profile' => ['start_date' => '2026-11-02']], 'profile.start_date', 'The start date is before the join date.');
        // payroll November closed: a late hire who started in November is taken (December pays those days too, Engine::plan;
        // the user, 12-12-2026), an older start is refused
        $run = DB::connection('hris')->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2026-11', 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $r = $this->add(['profile' => ['start_date' => '2026-11-03'], 'lists' => ['id_card' => [['tipe' => 'Paspor']]]])->assertStatus(422);
        $this->assertArrayNotHasKey('profile.start_date', $r->json('errors'));
        DB::connection('hris')->table('payroll_runs')->where('id', $run)->update(['period' => '2026-12']);
        $this->bad([], 'profile.start_date', 'Payroll 2026-12 is closed. The start date must be in 2027-01 or later.');
        DB::connection('hris')->table('payroll_runs')->where('id', $run)->delete();
        $this->bad(['profile' => ['contract_end' => '2026-11-01']], 'profile.contract_end', 'The contract ends before it starts.');
        $this->bad(['profile' => ['point_of_hire_code' => 'JKT']], 'profile.point_of_hire_code', 'Choose the point of hire from the Province master.');
        $this->master('/policy', 'pay', 'pay', ['bpc_basis' => 'City']);
        $this->bad([], 'profile.point_of_hire_code', 'Choose the point of hire from the City master.');
        DB::connection('hris')->table('master_records')->where('collection', '/policy')->delete();
        $this->manualIds();
        // Job Title by Organization only counts when the policy says so
        $this->master('/trn_posisi', 'x', 'x', ['kode_department' => 'D1', 'kode_posisi' => 'J2', 'kode_lokasi' => 'KP01']);
        $this->bad(['profile' => ['contract_end' => '2026-11-01']], 'profile.contract_end', 'The contract ends before it starts.');
        $this->manualIds('Manual', ['jt_org' => 'Yes']);
        $this->bad([], 'profile.job_title_code', 'This job title is not linked to the organization.');
        $this->master('/trn_posisi', 'y', 'y', ['kode_department' => 'D1', 'kode_posisi' => 'J1', 'kode_lokasi' => '']);
        DB::connection('hris')->table('master_records')->where('collection', '/policy')->delete();
        $this->manualIds();
        $this->master('/detail_perusahaan', 'O01|OF01', 'x', ['kode_perusahaan' => 'O01', 'kode_lokasi' => 'OF01']);
        // only the payroll location follows Company Location; the work location may be any location (the user, 05-12-2026)
        $this->bad([], 'profile.payroll_location_code', 'This is not a location of the company (Company Location).');
        $this->assertArrayNotHasKey('profile.physical_location_code', $this->add([])->json('errors') ?? []);
        DB::connection('hris')->table('master_records')->where('collection', '/detail_perusahaan')->delete();

        $this->bad(['salary' => ['salary_items' => '{"I13":"1"}']], 'salary.salary_items', 'Enter the basic salary.');
        // an employment type may allow a basic salary of 0 (Magang paid only JKK JKM; the user, 12-12-2026)
        $this->master('/tipe_karyawan', 'PRB', 'Probation', ['bulan' => 3, 'zero_basic' => 'Yes']);
        $r = $this->add(['salary' => ['salary_items' => '{}'], 'lists' => ['id_card' => [['tipe' => 'Paspor']]]])->assertStatus(422);
        $this->assertSame(['lists.id_card.0.exp'], array_keys($r->json('errors')));
        $this->master('/tipe_karyawan', 'PRB', 'Probation', ['bulan' => 3]);
        // an Editable item is taken, as the old New Employee did (api-hris: Individual, Editable, Tunjangan Prestasi)
        $this->bad(['salary' => ['salary_items' => '{"I01":"1","I50":"1","I51":"2","I99":"3"}']], 'salary.salary_items',
            'I51 is not an Individual or Editable item; I99 is not in the salary template.');
        $this->master('/template_gaji', 'GLD', 'Gold', ['tpl_items' => 'I01', 'kode_perusahaan' => 'J26']);
        $this->bad(['salary' => ['template' => 'GLD']], 'salary.template', 'This is not a salary template of the company.');
        $this->bad(['salary' => ['salary_items' => '{"I01":-5}']], 'salary.salary_items', 'Use salary item codes with amounts of 0 or more, with at most 2 decimals.');

        $none = $this->data();
        $none['lists']['job_experience'] = $none['lists']['id_card'] = [];
        $r = $this->api('POST', 'new-employees', ['request_id' => (string) Str::uuid(), 'data' => $none])->assertStatus(422);
        $this->assertEqualsCanonicalizing(['lists.job_experience', 'lists.id_card'], array_keys($r->json('errors')));
        $this->bad(['lists' => ['id_card' => [['tipe' => 'Paspor']]]], 'lists.id_card.0.exp', 'Paspor: fill the date until which it is valid.');
        $this->bad(['profile' => ['id_card_address' => '']], 'profile.id_card_address', 'Fill the address of the KTP.');
        $this->bad(['lists' => ['education' => [['terakhir' => 'No']]]], 'lists.education', 'Mark one education as the highest.');
        $this->bad(['lists' => ['family' => [['rel' => 'Alien']]]], 'lists.family.0.rel', 'Choose an active value from the master.');
        $this->bad(['lists' => ['family' => [['key' => 5]]]], 'lists.family.0', 'This row is not known. Reload the page and try again.');
        $this->bad(['lists' => ['pets' => []]], 'lists.pets', 'This field is not known.');
        $this->bad(['bpjs_health' => ['is_member' => 'No']], 'bpjs_health.reason_code', 'Choose why the employee is not registered.');
        $this->bad(['bank' => ['bank_code' => '']], 'bank.bank_code', 'Choose the bank.');
        $this->bad(['profile' => ['previous_employee_no' => 'OLD1']], 'profile.previous_employee_no', 'Only for a rehire.');
        $this->bad(['profile' => ['recruitment_type' => 'Rehire', 'previous_employee_no' => 'OLD1']], 'profile.previous_employee_no', 'Choose the former employee.');
        $this->bad(['profile' => ['employee_no' => '~5']], 'profile.employee_no', 'Use letters, digits, dots, dashes or underscores.');
        $this->bad(['profile' => ['employee_no' => '']], 'profile.employee_no', 'Enter the employee ID: it is manual in the Personnel Policy.');
        $this->manualIds('Automatic');
        $this->bad([], 'profile.employee_no', 'The employee ID is generated by the system (Personnel Policy > Numbering): leave Manual NIK empty.');
        $this->manualIds();
        $this->assertSame(0, DB::connection('hris')->table('transactions')->count());

        // a permanent employee has no contract, and everything is checked again when it is approved
        $r = $this->add(['profile' => ['employee_type_code' => 'PMN', 'contract_start' => '2026-11-03']])->assertStatus(201);
        $this->assertSame('', $r->json('data.data.profile.contract_start'));
        $this->master('/religion', 'x', 'x');
        DB::connection('hris')->table('master_records')->where('collection', '/agama')->update(['status' => 'Inactive']);
        $this->act($r->json('data.id'), 'approve')->assertStatus(422)->assertJsonValidationErrorFor('profile.religion_code');
    }

    public function test_numbers_are_unique_and_are_free_again_after_cancel(): void
    {
        $id = $this->add()->json('data.id');
        $this->bad($this->newPerson('N100'), 'profile.employee_no', 'This employee ID is already reserved by another new employee.');
        $this->bad($this->newPerson('N101', ['lists' => ['id_card' => [['no' => self::CARD]]]]), 'lists.id_card.0.no', 'KTP: this number is already used by another new employee.');
        $this->bad($this->newPerson('N101', ['bank' => ['account' => self::ACCOUNT]]), 'bank.account', 'This account is already used by another new employee.');
        // a family card is shared
        $this->add($this->newPerson('N101'))->assertStatus(201);
        $this->act($id, 'cancel', 'Not coming')->assertOk();
        [, $no] = $this->posted();
        $this->assertSame('N100', $no);
        $this->bad($this->newPerson('N100'), 'profile.employee_no', 'This employee ID is already used.');
        // the card of an active employee is refused (UAT New Employee, 11-12-2026; before: only a warning of the upload check)
        $this->bad($this->newPerson('N102', ['lists' => ['id_card' => [['no' => self::CARD]]]]), 'lists.id_card.0.no', 'KTP: this number is used by an active employee.');
        // the upload check reads the same rule before saving, without saying who has the number
        $this->api('POST', 'new-employees/check-cards', ['cards' => [['tipe' => 'KTP', 'no' => '1234'], ['tipe' => 'ktp', 'no' => '3171-9999-0000-1111'], ['tipe' => 'Kartu Keluarga', 'no' => self::CARD]]])
            ->assertOk()->assertExactJson(['success' => true, 'data' => ['taken' => [], 'active' => [1], 'blocked' => []]]);
        // an automatic ID skips IDs that are used or reserved
        $this->add($this->newPerson('2026110001'))->assertStatus(201);
        $this->manualIds('Automatic');
        [, $auto] = $this->posted($this->newPerson('', ['profile' => ['full_name' => 'Auto']]));
        $this->assertSame('2026110002', $auto);
        // the same click twice
        $this->manualIds();
        $request = (string) Str::uuid();
        $a = $this->add($this->newPerson('N103'), $request)->assertStatus(201)->json('data.id');
        $this->assertSame($a, $this->add($this->newPerson('N103'), $request)->assertStatus(200)->json('data.id'));
    }

    public function test_requests_at_the_same_time_never_use_one_id_or_post_twice(): void
    {
        $add = fn (array $change) => ['new-employees', ['request_id' => (string) Str::uuid(), 'data' => $this->data($change)]];
        $this->assertSame([201, 422, 422, 422], $this->together(array_map(fn ($i) => $add($this->newPerson('SAME', ['bank' => ['account' => "90$i"], 'lists' => ['id_card' => [['no' => self::ktp("Z$i")]]]])), range(1, 4))));
        $this->assertSame([201, 422, 422], $this->together(array_map(fn ($i) => $add($this->newPerson("K$i", ['lists' => ['id_card' => [['no' => self::CARD]]]])), range(1, 3))));
        $id = $this->add($this->newPerson('P1'))->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->assertSame([200, 409, 409, 409], $this->together(array_fill(0, 4, ["new-employees/$id/post", ['version' => 2]])));
        $this->assertSame([1, 1], [DB::connection('hris')->table('employees')->count(), $this->audit('Post', 'Success')]);
        // automatic IDs of two people
        $this->manualIds('Automatic');
        $ids = [];
        foreach ([1, 2] as $i) {
            $ids[] = $x = $this->add($this->newPerson('', ['profile' => ['full_name' => 'Auto '.['', 'One', 'Two'][$i]], 'bank' => ['account' => "70$i"], 'lists' => ['id_card' => [['no' => self::ktp("Q$i")]]]]))->assertStatus(201)->json('data.id');
            $this->act($x, 'approve')->assertOk();
        }
        $this->assertSame([200, 200], $this->together(array_map(fn ($x) => ["new-employees/$x/post", ['version' => 2]], $ids)));
        $this->assertSame(['2026110001', '2026110002'], DB::connection('hris')->table('employees')->where('full_name', 'like', 'AUTO%')->orderBy('employee_no')->pluck('employee_no')->all());
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_a_user_only_works_with_candidates_in_the_scope_and_needs_the_buttons(): void
    {
        $id = $this->add()->json('data.id');
        $other = $this->add($this->newPerson('N200', ['profile' => ['company_code' => 'J26']]))->assertStatus(201)->json('data.id');
        $g = $this->group('HR', 'Ordinary', ['/new_employee' => ['Add', 'Edit']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('hr1', $g);
        $this->signIn('hr1')->assertOk();
        $this->api('GET', 'new-employees')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.id', $id);
        // the period filter reads the join date (2026-11-03)
        $this->api('GET', 'new-employees?date_from=2026-12-01&date_to=2026-12-31&counts=1')->assertOk()->assertJsonPath('data.total', 0)->assertJsonPath('data.counts', []);
        $this->api('GET', 'new-employees?date_from=2026-11-01&date_to=2026-11-30')->assertOk()->assertJsonPath('data.total', 1);
        $this->api('GET', "new-employees/$other")->assertStatus(404);
        $this->act($other, 'cancel', 'x')->assertStatus(404);
        $this->act($id, 'approve')->assertStatus(403);
        $this->bad($this->newPerson('N300', ['profile' => ['company_code' => 'J26']]), 'profile.company_code', 'This company, location, organization or job level is outside your data access.');
        // a candidate cannot be moved out of the scope either
        $data = $this->data($this->newPerson('N100', ['profile' => ['company_code' => 'J26']]));
        $this->api('PUT', "new-employees/$id", ['version' => 1, 'data' => $data])->assertStatus(422);
        $this->api('PUT', "new-employees/$id", ['version' => 9, 'data' => $this->data()])->assertStatus(409);
        // not through the general transactions
        $this->api('GET', "transactions/$id")->assertStatus(404);
        $this->account('none', $this->group('NO', 'Ordinary', ['/award_entry' => ['Add']]));
        $this->signIn('none')->assertOk();
        $this->api('GET', 'new-employees')->assertStatus(403);
    }

    public function test_bank_tax_and_bpjs_records_have_periods_that_do_not_overlap(): void
    {
        $this->posted();
        $e = (int) DB::connection('hris')->table('employees')->value('id');
        $url = fn (string $kind) => "employees/$e/records/$kind";
        $first = $this->api('GET', $url('PTKP'))->assertOk()->json('data.0');
        $this->assertSame(['K/1', '2026-11-03', null], [$first['code'], $first['effective_from'], $first['effective_to']]);
        $new = ['data' => ['code' => 'K/2', 'effective_from' => '2027-01-01']];
        $edit = fn (string $kind, array $r, array $data, bool $active = true) => $this->api('PUT', $url($kind).'/'.$r['id'], ['version' => $r['version'], 'is_active' => $active, 'data' => $data]);
        // a save is a Personal Data Change (the user, 11-12-2026): HR approves and posts it
        $pdc = function ($saved) {
            $r = $saved->assertStatus(201)->assertJsonPath('data.pending', true)->json('data.id');
            $v = (int) DB::connection('hris')->table('personal_data_changes')->where('id', $r)->value('version');
            $this->api('POST', "data-changes/$r/approve", ['version' => $v])->assertOk();
            $this->api('POST', "data-changes/$r/post", ['version' => $v + 1])->assertOk()->assertJsonPath('data.status', 'Posted');
        };
        $find = fn (string $kind, string $col, string $value) => collect($this->api('GET', $url($kind))->assertOk()->json('data'))->firstWhere($col, $value);
        // a new record ends the one that runs on the day before by itself (the user, 05-12-2026)
        $pdc($this->api('POST', $url('PTKP'), $new));
        $second = $find('PTKP', 'code', 'K/2');
        $first = $find('PTKP', 'code', 'K/1');
        $this->assertSame(['K/1', '2026-12-31'], [$first['code'], $first['effective_to']]);
        $edit('PTKP', $first, ['effective_to' => '2026-11-01'])->assertStatus(422);
        $this->assertSame('This period overlaps the record from 2027-01-01. Fill the end date of that record first.',
            $edit('PTKP', $first, ['effective_to' => '2027-01-05'])->assertStatus(422)->json('errors.effective_from.0'));
        $this->api('POST', $url('PTKP'), ['data' => ['code' => 'X', 'effective_from' => '2030-01-01']])->assertStatus(422);
        $pdc($edit('PTKP', $second, [], false));
        $this->assertFalse($find('PTKP', 'code', 'K/2')['is_active']);
        $pdc($this->api('POST', $url('PTKP'), $new));

        $bank = $this->api('GET', $url('BANK'))->assertOk()->json('data.0');
        $this->assertSame(['BK1', '7001234567', 'TAB'], [$bank['bank_code'], $bank['account'], $bank['account_type']]);
        $edit('BANK', $bank, ['account' => ''])->assertStatus(422);
        $edit('BANK', $bank, ['account' => '12ab'])->assertStatus(422);
        $pdc($edit('BANK', $bank, ['account_holder' => 'Lain']));
        $bank = $this->api('GET', $url('BANK'))->assertOk()->json('data.0');
        // the list shows the number to this user (as above); the change keeps it
        $this->assertSame('7001234567', $bank['account']);
        $this->api('POST', $url('BANK').'/'.$bank['id'].'/reveal')->assertOk()->assertJsonPath('data.value', self::ACCOUNT);
        $health = $this->api('GET', $url('BPJS_HEALTH'))->json('data.0');
        $this->assertSame(['Yes', '0001112223334', 'NK1'], [$health['is_member'], $health['member_no'], $health['registration_code']]);
        $edit('BPJS_HEALTH', $health, ['is_member' => 'No', 'reason_code' => 'RS1'])->assertStatus(422);
        $pdc($edit('BPJS_HEALTH', $health, ['is_member' => 'No', 'reason_code' => 'RS1', 'member_no' => '', 'registration_code' => '']));
        $this->assertNull($this->api('GET', $url('BPJS_HEALTH'))->json('data.0.member_no'));

        $this->api('GET', $url('SALARY_TEMPLATE'))->assertOk()->assertJsonPath('data.0.code', 'SIL');
        $this->api('POST', $url('SALARY_TEMPLATE'), $new)->assertStatus(409);
        // the KPP history is read-only (the user, 12-12-2026): only a PCN, a New Employee or the KPP mapping change it
        $this->api('POST', $url('KPP'), ['data' => ['code' => 'KPP1', 'effective_from' => '2027-01-01']])->assertStatus(409);
        foreach ($this->api('GET', $url('KPP'))->assertOk()->json('data') as $k) {
            $edit('KPP', $k, ['effective_to' => '2027-12-31'])->assertStatus(409);
            $edit('KPP', $k, [], false)->assertStatus(409);
        }
        $this->api('GET', $url('OTHER'))->assertStatus(404);
        $this->api('GET', 'employees/999999/records/PTKP')->assertStatus(404);
        // the records in force of all employees at once (PPh-21 Employee Define)
        $now = $this->api('GET', 'employees/assignments?kinds=PTKP,KPP')->assertOk()->json('data');
        $this->assertSame(['PTKP', 'KPP'], array_keys($now));
        $this->api('GET', 'employees/assignments?kinds=BANK')->assertStatus(422);
        // each kind has its own menu, and the employee must be in the scope
        $g = $this->group('TX', 'Ordinary', ['/employee_ptkp' => []], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('tx1', $g);
        $this->signIn('tx1')->assertOk();
        $this->api('GET', $url('PTKP'))->assertOk();
        $this->api('POST', $url('PTKP'), $new)->assertStatus(403);
        $this->api('GET', 'employees/assignments?kinds=PTKP')->assertOk();
        $this->api('GET', 'employees/assignments?kinds=PTKP,BPJS_HEALTH')->assertStatus(403);
        foreach (['BANK', 'BPJS_HEALTH', 'SALARY_TEMPLATE'] as $kind) {
            $this->api('GET', $url($kind))->assertStatus(403);
        }
        DB::connection('hris')->table('employees')->where('id', $e)->update(['company_code' => 'J26']);
        $this->api('GET', $url('PTKP'))->assertStatus(404);
        $raw = json_encode(DB::connection('hris')->table('audit_logs')->get());
        $this->assertStringNotContainsString(self::ACCOUNT, $raw);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_with_the_policy_no_approval_a_new_employee_is_posted_when_saved(): void
    {
        $this->manualIds('Manual', ['post_ne' => 'No approval (post on save)']);
        $r = $this->add()->assertStatus(201);
        $this->assertSame('Posted', $r->json('data.status'));
        $this->assertTrue(DB::connection('hris')->table('employees')->where('employee_no', $r->json('data.employee_no'))->exists());
    }

    public function test_a_new_employee_gets_the_kpp_and_the_bpjs_business_units_of_the_combinations(): void
    {
        $this->master('/kpp', 'K2', 'KPP 2');
        $this->master('/npp_bpjs_tk', 'NT2', 'BU NT2', ['kode_perusahaan' => 'O01']);
        $this->master('/npp_bpjs_kes', 'NK2', 'BU NK2', ['kode_perusahaan' => 'O01']);
        $put = fn (string $key, array $value) => $this->api('PUT', "settings/values/$key", ['version' => 0, 'value' => $value])->assertOk();
        $put('kppMem', [['kpp' => 'K2', 'co' => ['O01'], 'loc' => ['KP01'], 'lvl' => []]]);
        $put('nppTkMem', [['npp' => 'NT2', 'loc' => ['KP01'], 'lvl' => ['C1']]]);
        $put('nppKesMem', [['npp' => 'NK2', 'lvl' => ['C1']]]);
        $this->posted();
        $codes = DB::connection('hris')->table('employee_assignments')->whereIn('type', ['KPP', 'BPJS_HEALTH', 'BPJS_EMPLOYMENT'])->orderBy('id')->get(['type', 'code', 'registration_code'])
            ->map(fn ($a) => $a->type.' '.($a->type === 'KPP' ? $a->code : $a->registration_code))->all();
        $this->assertSame(['KPP K2', 'BPJS_HEALTH NK2', 'BPJS_EMPLOYMENT NT2'], $codes);
    }

    public function test_new_hire_notes_of_15_12_2026_single_without_spouse_ktp_as_npwp_and_no_bu_for_a_non_member(): void
    {
        // a Belum Nikah employee has no spouse
        $this->master('/status_pernikahan', 'MS1', 'Belum Nikah', ['nama' => 'Belum Nikah']);
        $this->master('/family_relation', 'Spouse', 'Spouse');
        $spouse = ['rel' => 'Spouse', 'nama' => 'Istri Contoh', 'jk' => 'Female', 'tgl' => '1992-01-01', 'hidup' => 'Yes', 'kawin' => 'M1', 'kes' => 'No'];
        $this->bad(['profile' => ['marital_status_code' => 'MS1'], 'lists' => ['family' => [$spouse]]], 'lists.family.0.rel', 'The employee is Belum Nikah: remove the spouse or change the Marital Status.');
        // KTP as NPWP: the NPWP is the KTP number; without a KTP it is refused
        $this->bad(['tax' => ['ktp_as_npwp' => 'Yes'], 'lists' => ['id_card' => [['tipe' => 'Paspor', 'no' => 'A1234567', 'exp' => '2030-01-01'], ['tipe' => 'Kartu Keluarga', 'no' => '3171000000009999']]]],
            'tax.ktp_as_npwp', 'Add a KTP of 16 digits in Identity Card first.');
        // not a member of BPJS Kesehatan (Magang): posted although no BU BPJS Kesehatan matches the combination
        $this->master('/npp_bpjs_kes', 'NK9', 'BU NK9', ['kode_perusahaan' => 'O01']);
        $this->master('/bpjs_kes_reason', 'R1', 'Magang');
        $this->api('PUT', 'settings/values/nppKesMem', ['version' => 0, 'value' => [['npp' => 'NK9', 'lvl' => ['C9']]]])->assertOk();
        [, $no] = $this->posted(['tax' => ['ktp_as_npwp' => 'Yes', 'tax_number' => ''], 'bpjs_health' => ['is_member' => 'No', 'reason_code' => 'R1', 'registration_code' => '', 'member_no' => '', 'effective_from' => '']]);
        $e = DB::connection('hris')->table('employees')->where('employee_no', $no)->first();
        $this->assertSame(substr(self::CARD, -4), (string) $e->tax_number_last4);
        $this->assertSame(0, (int) DB::connection('hris')->table('employee_assignments')->where('employee_id', $e->id)->where('type', 'BPJS_HEALTH')->value('is_member'));
    }

    public function test_a_not_registered_combination_of_bu_bpjs_kesehatan_makes_every_magang_a_non_member(): void
    {
        // the user, 15-12-2026: BU BPJS Kesehatan › Members "Not registered" by Employee Type; it wins over a BU that matches more lists
        $this->master('/npp_bpjs_kes', 'NK2', 'BU NK2', ['kode_perusahaan' => 'O01']);
        $this->master('/bpjs_kes_reason', 'MAG', 'Magang');
        $this->api('PUT', 'settings/values/nppKesMem', ['version' => 0, 'value' => [['npp' => 'NK2', 'co' => ['O01'], 'lvl' => ['C1']],
            ['npp' => '', 'none' => 'Yes', 'reason' => 'MAG', 'typ' => ['MGG']]]])->assertOk();
        $this->master('/tipe_karyawan', 'MGG', 'Magang');
        [, $no] = $this->posted(['profile' => ['employee_type_code' => 'MGG'], 'bpjs_health' => ['registration_code' => '', 'member_no' => '', 'effective_from' => '']]);
        $id = DB::connection('hris')->table('employees')->where('employee_no', $no)->value('id');
        $a = DB::connection('hris')->table('employee_assignments')->where('employee_id', $id)->where('type', 'BPJS_HEALTH')->first();
        $this->assertSame([0, 'MAG', ''], [(int) $a->is_member, (string) $a->reason_code, (string) $a->registration_code]);
        // another employment type gets the BU
        [, $no2] = $this->posted($this->newPerson('N201'));
        $id2 = DB::connection('hris')->table('employees')->where('employee_no', $no2)->value('id');
        $this->assertSame('NK2', DB::connection('hris')->table('employee_assignments')->where('employee_id', $id2)->where('type', 'BPJS_HEALTH')->value('registration_code'));
    }

    public function test_the_employment_status_of_a_family_member_takes_the_master_and_the_yes_of_the_migrated_rows(): void
    {
        // BPC counts a child who is Belum Nikah and Not Working (the user, 12-12-2026); the migrated rows have Yes for working
        $this->master('/family_work_status', 'WRK', 'Working');
        $this->master('/family_work_status', 'NWRK', 'Not Working');
        $fam = fn (string $kerja) => ['lists' => ['family' => [['rel' => 'Child', 'nama' => 'Anak Contoh', 'jk' => 'Male', 'tgl' => '2020-01-01', 'hidup' => 'Yes', 'kawin' => 'M1', 'kes' => 'No', 'kerja' => $kerja]]]];
        $this->bad($fam('Maybe'), 'lists.family.0.kerja', 'Choose an active value from the master.');
        $id = $this->add($fam('Yes'))->assertStatus(201)->json('data.id');
        $this->assertSame('Working', $this->api('GET', "new-employees/$id")->json('data.data.lists.family.0.kerja'));
    }

    public function test_the_student_of_a_family_member_is_saved_and_only_yes_or_no(): void
    {
        // the upload has the column pelajar = Student of the family table of the form (the user, 15-12-2026)
        $this->master('/family_work_status', 'NWRK', 'Not Working');
        $fam = fn (string $siswa) => ['lists' => ['family' => [['rel' => 'Child', 'nama' => 'Anak Contoh', 'jk' => 'Female', 'tgl' => '2015-01-01', 'hidup' => 'Yes', 'kawin' => 'M1', 'kes' => 'No', 'kerja' => 'NWRK', 'siswa' => $siswa]]]];
        $this->bad($fam('Maybe'), 'lists.family.0.siswa', 'Use Yes or No.');
        $id = $this->add($fam('Yes'))->assertStatus(201)->json('data.id');
        $this->assertSame('Yes', $this->api('GET', "new-employees/$id")->json('data.data.lists.family.0.siswa'));
    }

    public function test_the_salary_template_follows_the_members_of_company_location_and_employment_type(): void
    {
        // Salary Template › Members (the user, 12-12-2026): every template chooses its combination; one code of each part per
        // member row; the row that matches the most parts wins
        $this->master('/template_gaji', 'SIL', 'Silver', ['tpl_items' => 'I01,I13,I31,I50,I51,D01', 'kode_perusahaan' => '', 'mem_dims' => 'Company']);
        $this->master('/template_gaji', 'GEN', 'General', ['tpl_items' => 'I01,I13,I31,I50,I51,D01', 'kode_perusahaan' => '', 'mem_dims' => 'Company + Employment Type']);
        $this->master('/template_gaji', 'NOC', 'No combination', ['tpl_items' => 'I01', 'kode_perusahaan' => '']);
        $this->master('/perusahaan', 'O09', 'Other company');
        $refused = fn (array $value, string $text) => $this->api('PUT', 'settings/values/salTplMem', ['version' => 0, 'value' => $value])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, $text));
        $refused([['tpl' => 'NOC', 'co' => ['O01']]], 'set the member combination of salary template NOC first');
        $refused([['tpl' => 'SIL', 'co' => ['O01', 'O09']]], 'Member row 1: choose one Company');
        $refused([['tpl' => 'SIL', 'co' => ['O01'], 'typ' => ['PRB']]], 'does not combine Employment Type');
        $refused([['tpl' => 'GEN', 'co' => ['O01'], 'typ' => ['ZZZ']]], 'Employment Type ZZZ is not an active code');
        $refused([['tpl' => 'SIL', 'co' => ['O01']], ['tpl' => 'SIL', 'co' => ['O01']]], 'Member row 2: the same combination');
        $put = fn (array $value, int $version) => $this->api('PUT', 'settings/values/salTplMem', ['version' => $version, 'value' => $value])->assertOk();
        $put([['tpl' => 'SIL', 'co' => ['O09'], 'loc' => [], 'typ' => []]], 0);
        $this->add()->assertStatus(422)->assertJsonPath('errors', fn ($e) => str_contains(json_encode($e), 'No salary template matches company'));
        $put([['tpl' => 'SIL', 'co' => ['O01'], 'loc' => [], 'typ' => []], ['tpl' => 'GEN', 'co' => ['O01'], 'loc' => [], 'typ' => ['PRB']]], 1);
        $this->posted();
        $this->assertSame('GEN', DB::connection('hris')->table('employee_assignments')->where('type', 'SALARY_TEMPLATE')->value('code'));
        // a row with a start date counts from that date (the five templates start on 2027-01-01; SILVER until then)
        $put([['tpl' => 'GEN', 'co' => ['O01'], 'loc' => [], 'typ' => ['PRB'], 'from' => '2027-01-01']], 2);
        $e = ['company' => 'O01', 'location' => 'KP01', 'type' => 'PRB'];
        $this->assertNull(\App\Services\Hris\Transactions\Membership::salaryTemplate($e, '2026-12-31'));
        $this->assertSame('GEN', \App\Services\Hris\Transactions\Membership::salaryTemplate($e, '2027-01-01'));
    }

    public function test_the_salary_effective_date_is_the_join_date_or_later_and_the_salary_counts_from_it(): void
    {
        // the user, 17-12-2026: empty = the join date; not before it; later is allowed (an employee of 2020 new in HRIS)
        $this->assertSame('2026-11-03', $this->add()->assertStatus(201)->json('data.data.salary.effective_from'));
        DB::connection('hris')->table('transactions')->where('type', '/new_employee')->update(['status' => 'Canceled']);
        $this->bad(['salary' => ['effective_from' => '2026-11-02']], 'salary.effective_from', 'The salary effective date is before the join date.');
        [$id] = $this->posted($this->newPerson('N200', ['salary' => ['effective_from' => '2026-12-01']]));
        $this->assertSame(['2026-12-01'], DB::connection('hris')->table('transaction_lines')->where('transaction_id', $id)->distinct()->pluck('effective_from')->map(fn ($d) => substr((string) $d, 0, 10))->all());
        $employee = (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('employee_id');
        $this->assertSame('2026-12-01', app(\App\Services\Hris\Payroll\PayrollData::class)->load([$employee], '2026')->newHireFrom($employee));
    }
}
