<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\CnbDiary;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The C&B Diary concept of the user (UAT notes 16-12-2026). All people and amounts are fictional. */
class CnbDiaryTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['I01' => ['Individual', 'Income'], 'I58' => [CnbDiary::CRITERIA, 'Income'], 'I10' => ['Items by Schedule', 'Income'], 'D03' => ['Calculated by system', 'Deduction']] as $k => [$m, $iod]) {
            $this->master('/komponen_gaji', $k, ['metode' => $m, 'iod' => $iod, 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        }
        // I58 by position (job title): J1 600,000, J2 800,000
        $this->master('/kriteria_gaji', 'I58', ['kode' => 'I58', 'kriteria' => 'Position', 'start_date' => '2026-01-01', 'end_date' => '2999-12-31',
            'amounts' => json_encode([['v' => ['J1'], 'upah' => 600000], ['v' => ['J2'], 'upah' => 800000]])]);
        foreach (['/department' => ['D1'], '/posisi' => ['J1', 'J2'], '/lokasi' => ['KP01', 'KP02'], '/tingkat_jabatan' => ['C1'], '/tipe_karyawan' => ['PMN'], '/__terminasi' => ['T1'], '/kpp' => ['K1', 'K2'], '/bank' => ['BK1']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, []);
            }
        }
        $this->master('/perusahaan', 'O01', []);
        $this->master('/detail_perusahaan', 'DP0', ['kode_perusahaan' => 'O01', 'kode_lokasi' => 'KP01']);
        $this->master('/detail_perusahaan', 'DP1', ['kode_perusahaan' => 'O01', 'kode_lokasi' => 'KP02']);
        $this->master('/pcn_type', 'P-Free', []);
        $this->master('/bpjs_tk', 'TK', ['jkk' => '0.54', 'jk' => '0.3', 'jht_p' => '3.7', 'jht_tk' => '2', 'jp_p' => '2', 'jp_tk' => '1', 'maks_gaji_jp' => '11086300', 'maks_umur_jp' => '59', 'min_gaji' => '1000000']);
        $this->master('/bpjs_kesehatan', 'KS', ['perusahaan' => '4', 'karyawan' => '1', 'premi_maks' => '12000000', 'tipe_bpjs' => 'by Current Salary']);
        foreach ([[0, 5400000, 0], [5400001, 20000000, 5], [20000001, 0, 10]] as [$a, $b, $r]) {
            $this->master('/pph_ter', "2026|A|$a", ['kode_ter' => 'TER A', 'pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
        }
        foreach ([[0, 60000000, 5], [60000001, 250000000, 15], [250000001, 0, 25]] as [$a, $b, $r]) {
            $this->master('/pph_pajak', "2026|$a", ['pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
        }
        $this->master('/ptkp', 'P', ['jenis_ptkp' => 'TK/0', 'ptkp' => '54000000']);
        $this->master('/biaya_jabatan', 'B', ['persentase' => '5', 'maximum_biaya' => '500000']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name '.$key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function employee(string $no, array $more = []): int
    {
        $id = DB::connection('hris')->table('employees')->insertGetId($more + ['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2025-01-01', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
        $this->salary($id, '10000000');
        $sealed = app(SensitiveData::class)->seal('employee:bank_account', '70012345'.$id);
        DB::connection('hris')->table('employee_bank_accounts')->insert(['employee_id' => $id, 'bank_code' => 'BK1', 'account_holder' => 'Person', 'account_type' => 'TAB', 'effective_from' => '2025-01-01',
            'is_active' => true, 'account_encrypted' => $sealed['encrypted'], 'account_hash' => $sealed['hash'], 'account_last4' => $sealed['last4'], 'created_at' => HrisTime::now()]);

        return $id;
    }

    private function add(array $data, string $no = 'E1')
    {
        return $this->api('POST', 'modules/records', ['collection' => CnbDiary::COLLECTION, 'request_id' => (string) Str::uuid(), 'employee_no' => $no,
            'data' => $data + ['reason' => 'Test']]);
    }

    /** Saved, approved and posted (Active). */
    private function posted(array $data, string $no = 'E1'): array
    {
        $r = $this->add($data, $no)->assertStatus(201)->json('data');
        foreach (['Approved', 'Active'] as $to) {
            $r = $this->api('POST', "modules/records/{$r['id']}/status", ['version' => $r['version'], 'status' => $to])->assertOk()->json('data');
        }

        return $r;
    }

    private function fields(int $id): array
    {
        $r = DB::connection('hris')->table('module_records')->find($id);

        return ['status' => $r->status, 'version' => (int) $r->version] + app(\App\Services\Hris\ModuleStore::class)->fields($r);
    }

    private function act(int $id, string $action, array $more = [])
    {
        $version = (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version');

        return $this->api('POST', "transactions/$id/$action", $more + ['version' => $version]);
    }

    public function test_the_form_rules_of_items_prorate_and_dates(): void
    {
        $id = $this->employee('E1', ['join_date' => '2026-01-01', 'start_date' => '2026-03-01']);
        $base = ['code' => 'I58', 'type' => 'Fixed amount', 'amount' => '300000', 'from' => '2026-12-01'];
        // only salary items by criteria, Not paid or Fixed amount (the user, 17-12-2026)
        foreach (['I10', 'D03'] as $other) {
            $this->add(['code' => $other, 'type' => 'Not paid', 'from' => '2026-12-01'])->assertStatus(422)
                ->assertJsonPath('errors.code.0', 'Salary Item: choose an active salary item by criteria (method Items by Criteria).');
        }
        $this->add(['type' => 'Earning interval', 'code' => 'I58', 'from' => '2026-12-01'])->assertStatus(422)
            ->assertJsonValidationErrors(['type']);
        // the other types: BPJS TK / Kesehatan template or NPP, PPh 21 template or KPP; Prorate only for a salary item
        $this->add(['type' => 'KPP', 'value' => 'K2', 'prorate' => 'Yes', 'from' => '2026-12-01', 'code' => ''])->assertStatus(422)->assertJsonPath('errors.prorate.0', 'Prorate: only for a salary item.');
        $this->add(['type' => 'KPP', 'value' => 'K2', 'from' => '2026-12-01', 'code' => ''])->assertStatus(201);
        $this->add(['prorate' => 'Maybe'] + $base)->assertStatus(422)->assertJsonValidationErrors(['prorate']);
        $this->add(['amount' => ''] + $base)->assertStatus(422)->assertJsonPath('errors.amount.0', 'Amount: enter the amount (0 or more).');
        // dates: To not before From; From not before the start date of the employee
        $this->add(['to' => '2026-11-30'] + $base)->assertStatus(422)->assertJsonPath('errors.to.0', 'To: not before From.');
        // To is the last day of a month (the user, 17-12-2026)
        $this->add(['to' => '2027-01-15'] + $base)->assertStatus(422)->assertJsonPath('errors.to.0', 'To: the last day of a month (31-01-2027).');
        $this->add(['from' => '2026-02-01'] + $base)->assertStatus(422)->assertJsonPath('errors.from.0', 'From: not before the start date of the employee (01-03-2026).');
        // and not before the last payroll month processed for the employee
        $run = DB::connection('hris')->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2026-11', 'status' => 'Processed', 'engine_version' => 'test', 'created_at' => HrisTime::now()]);
        DB::connection('hris')->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $id, 'status' => 'Processed', 'totals_encrypted' => '', 'created_at' => HrisTime::now()]);
        $this->add(['from' => '2026-10-31'] + $base)->assertStatus(422)->assertJsonPath('errors.from.0', 'From: not before the last payroll month processed for the employee (11-2026).');
        $ok = $this->add(['prorate' => 'Yes'] + $base)->assertStatus(201)->json('data');
        $this->assertSame('Yes', $ok['data']['prorate']);
        // an edit that keeps the start is not refused by the payroll month
        $this->api('PUT', 'modules/records/'.$ok['id'], ['version' => $ok['version'], 'data' => ['amount' => '350000']])->assertOk();
    }

    public function test_a_posted_diary_can_be_closed_and_extended(): void
    {
        $this->employee('E1');
        $open = $this->add(['code' => 'I58', 'type' => 'Not paid', 'from' => '2026-12-01', 'to' => '2027-03-31'])->assertStatus(201)->json('data');
        $end = fn (array $r, string $action, string $to) => $this->api('POST', "payroll/cnb-diary/{$r['id']}/end", ['version' => $this->fields($r['id'])['version'], 'action' => $action, 'to' => $to, 'reason' => 'Test']);
        $end($open, 'close', '2027-01-31')->assertStatus(409)->assertJsonPath('code', 'STATUS');
        $this->api('POST', "modules/records/{$open['id']}/status", ['version' => $open['version'], 'status' => 'Canceled', 'reason' => 'x'])->assertOk();
        $r = $this->posted(['code' => 'I58', 'type' => 'Not paid', 'from' => '2026-12-01', 'to' => '2027-03-31']);
        $end($r, 'close', '2026-11-30')->assertStatus(422)->assertJsonPath('errors.to.0', 'Close on: not before From (01-12-2026).');
        $end($r, 'close', '2027-04-30')->assertStatus(422);
        // the last day of a month only; Extend needs a date (no open end) (the user, 17-12-2026)
        $end($r, 'close', '2027-01-20')->assertStatus(422)->assertJsonPath('errors.to.0', 'Close on: the last day of a month (31-01-2027).');
        $end($r, 'extend', '')->assertStatus(422)->assertJsonValidationErrors(['to']);
        $end($r, 'close', '2027-01-31')->assertOk()->assertJsonPath('data.was', '2027-03-31');
        $this->assertSame('2027-01-31', $this->fields($r['id'])['to']);
        $end($r, 'extend', '2027-01-15')->assertStatus(422)->assertJsonPath('errors.to.0', 'Extend to: the last day of a month (31-01-2027).');
        $end($r, 'extend', '2026-12-31')->assertStatus(422)->assertJsonPath('errors.to.0', 'Extend to: after the current To (31-01-2027).');
        $end($r, 'extend', '2027-06-30')->assertOk();
        $this->assertSame(['2027-06-30', 'Active'], [$this->fields($r['id'])['to'], $this->fields($r['id'])['status']]);
        $this->assertSame(2, DB::connection('hris')->table('audit_logs')->where('route', CnbDiary::COLLECTION)->whereIn('action', ['Close', 'Extend'])->count());
    }

    public function test_a_termination_ends_the_diary_on_the_resign_date(): void
    {
        $this->employee('E1', ['join_date' => '2026-01-01']);
        $a = $this->posted(['code' => 'I58', 'type' => 'Not paid', 'from' => '2026-12-01']);
        $b = $this->posted(['code' => 'I58', 'type' => 'Fixed amount', 'amount' => '1', 'from' => '2027-02-01']);
        $c = $this->posted(['code' => 'I58', 'type' => 'Fixed amount', 'amount' => '1', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        $t = $this->api('POST', 'transactions', ['type' => '/employee_termination', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(), 'data' => [
            'tanggal_pengajuan' => '2026-12-01', 'kode_terminasi' => 'T1', 'tanggal_efektif' => '2026-12-31', 'tanggal_kerja_terakhir' => '2026-12-30']])->assertStatus(201)->json('data.id');
        $this->act($t, 'approve')->assertOk();
        $this->act($t, 'post')->assertOk();
        $this->assertSame(['2026-12-31', 'Active'], [$this->fields($a['id'])['to'], $this->fields($a['id'])['status']]);
        // it starts after the resign date: Inactive; one that ends before stays
        $this->assertSame(['2026-12-31', 'Inactive'], [$this->fields($b['id'])['to'], $this->fields($b['id'])['status']]);
        $this->assertSame('2026-11-30', $this->fields($c['id'])['to']);
        $this->act($t, 'unpost', ['reason' => 'Mistake'])->assertOk();
        $this->assertSame(['', 'Active'], [$this->fields($a['id'])['to'], $this->fields($a['id'])['status']]);
        $this->assertSame(['', 'Active'], [$this->fields($b['id'])['to'], $this->fields($b['id'])['status']]);
    }

    public function test_a_pcn_that_changes_a_diary_item_asks_replace_or_not(): void
    {
        $this->employee('E1');
        $r = $this->posted(['code' => 'I58', 'type' => 'Fixed amount', 'amount' => '100000', 'from' => '2026-11-01']);
        $pcn = fn (string $choice, string $place = '2026-12-01') => $this->api('POST', 'transactions', ['type' => '/employee_movement', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['tipe_pcn' => 'P-Free', 'after' => 'J2', 'tanggal_efektif' => '2026-12-01', 'tanggal_awal_lokasi_fisik' => $place, 'cnb_replace' => $choice]
                // another Work Location Start Date needs another work location (A4-13, 17-12-2026)
                + ($place !== '2026-12-01' ? ['after_location' => 'KP02'] : [])]);
        // the form shows the exception of the C&B Diary that the PCN changes
        $fx = $this->api('POST', 'transactions/effects', ['type' => '/employee_movement', 'employee_no' => 'E1', 'data' => ['tipe_pcn' => 'P-Free', 'after' => 'J2', 'tanggal_efektif' => '2026-12-01']])
            ->assertOk()->json('data.cnb');
        $this->assertSame([[$r['id'], 'I58', 'Fixed amount', '2026-11-01']], array_map(fn ($x) => [$x['id'], $x['code'], $x['type'], $x['from']], $fx));
        $this->assertStringStartsWith('The employee has a C&B Diary exception that this PCN changes (#'.$r['id'].' Fixed amount I58 from 01-11-2026)',
            $pcn('')->assertStatus(422)->json('errors.cnb_replace.0'));
        // No: the C&B Diary stays (it wins over the PCN)
        $no = $pcn($r['id'].':No')->assertStatus(201)->json('data.id');
        $this->act($no, 'approve')->assertOk();
        $this->act($no, 'post')->assertOk();
        $this->assertSame(['', 'Active'], [$this->fields($r['id'])['to'], $this->fields($r['id'])['status']]);
        $this->act($no, 'unpost', ['reason' => 'x'])->assertOk();
        $this->act($no, 'unapprove', ['reason' => 'x'])->assertOk();
        $this->act($no, 'cancel', ['reason' => 'x'])->assertOk();
        // Yes: it ends the day before the work location date of the PCN; unposting puts it back
        $yes = $pcn($r['id'].':Yes', '2026-11-20')->assertStatus(201)->json('data.id');
        $this->act($yes, 'approve')->assertOk();
        $this->act($yes, 'post')->assertOk();
        $this->assertSame(['2026-11-19', 'Active'], [$this->fields($r['id'])['to'], $this->fields($r['id'])['status']]);
        $this->act($yes, 'unpost', ['reason' => 'x'])->assertOk();
        $this->assertSame('', $this->fields($r['id'])['to']);
        $this->assertSame([12 => 'Yes', 15 => 'No'], CnbDiary::choices('12:Yes; #15=no'));
    }

    public function test_the_payroll_prorates_by_the_effective_date(): void
    {
        $yes = $this->employee('E1');
        $no = $this->employee('E2');
        $plain = $this->employee('E3');
        $this->posted(['code' => 'I58', 'type' => 'Fixed amount', 'amount' => '300000', 'from' => '2026-11-16', 'prorate' => 'Yes'], 'E1');
        $this->posted(['code' => 'I58', 'type' => 'Fixed amount', 'amount' => '300000', 'from' => '2026-11-16', 'prorate' => 'No'], 'E2');
        $run = $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => '2026-11', 'companies' => ['O01']])->assertOk()->json('data.id');
        $item = function (int $id) use ($run) {
            $t = app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
            foreach ($t['comp'] as $c) {
                if (($c[2] ?? $c[0]) === 'I58') {
                    return (string) Q::n($c[1]);
                }
            }

            return null;
        };
        $in = app(PayrollData::class)->load([$yes], '2026')->rules->share('2026-11-16', null, '2026-11');
        $this->assertSame((string) Q::round(Q::add(Q::mul(600000, Q::sub(1, $in)), Q::mul(300000, $in))), $item($yes));
        $this->assertSame(['300000', '600000'], [$item($no), $item($plain)]);
    }

    public function test_the_current_data_shows_the_diary(): void
    {
        $id = $this->employee('E1');
        DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $id, 'type' => 'KPP', 'code' => 'K1', 'is_active' => true, 'effective_from' => '2025-01-01', 'created_at' => HrisTime::now()]);
        $this->posted(['type' => 'KPP', 'value' => 'K2', 'from' => substr(HrisTime::today(), 0, 7).'-01', 'code' => '']);
        $r = ['id' => (int) DB::connection('hris')->table('module_records')->where('collection', CnbDiary::COLLECTION)->max('id')];
        $rec = $this->api('GET', "employees/$id/records/KPP")->assertOk()->json('data.0');
        $this->assertSame(['K1', 'K2', 'K1', $r['id']], [$rec['code'], $rec['cnb']['value'], $rec['cnb']['mapped'], $rec['cnb']['id']]);
        $this->assertSame('K2', $this->api('GET', 'employees/assignments?kinds=KPP')->assertOk()->json('data.KPP.E1.cnb.value'));
        // Current Salary: Not paid takes the item out (only with cnb=1; the salary decision forms keep the mapped amount)
        $this->posted(['code' => 'I58', 'type' => 'Not paid', 'from' => '2026-12-01']);
        $period = '2026-12';
        $this->assertSame('600000', $this->api('GET', "employees/$id/salary-package?period=$period")->assertOk()->json('data.items.I58'));
        $p = $this->api('GET', "employees/$id/salary-package?period=$period&cnb=1")->assertOk()->json('data');
        $this->assertArrayNotHasKey('I58', $p['items']);
        $this->assertSame('Not paid', $p['cnb']['I58']['type']);
        $this->assertSame(2, count($this->api('GET', 'payroll/cnb-diary/in-force?employee_no=E1')->assertOk()->json('data')));
    }
}
