<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\PayrollService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A PCN posted before its effective date waits and changes the employee on that date (the user, 12-12-2026). All people,
 * numbers and amounts are fictional.
 */
class ScheduledPcnTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-11-15 10:00:00', new \DateTimeZone('Asia/Jakarta')));
        foreach (['I01' => ['Individual', 'Income']] as $k => [$m, $iod]) {
            $this->master('/komponen_gaji', $k, ['metode' => $m, 'iod' => $iod, 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        }
        foreach ([[0, 5400000, 0], [5400001, 20000000, 5], [20000001, 0, 10]] as [$a, $b, $r]) {
            $this->master('/pph_ter', "2026|A|$a", ['kode_ter' => 'TER A', 'pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
        }
        foreach ([[0, 60000000, 5], [60000001, 250000000, 15], [250000001, 0, 25]] as [$a, $b, $r]) {
            $this->master('/pph_pajak', "2026|$a", ['pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
        }
        $this->master('/ptkp', 'P', ['jenis_ptkp' => 'TK/0', 'ptkp' => '54000000']);
        $this->master('/biaya_jabatan', 'B', ['persentase' => '5', 'maximum_biaya' => '500000']);
        foreach (['/perusahaan' => ['O01', 'J26'], '/department' => ['D1', 'D2'], '/posisi' => ['J1', 'J2'], '/tingkat_jabatan' => ['C1'], '/lokasi' => ['KP01'], '/golongan' => ['C']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, []);
            }
        }
        $this->master('/tipe_karyawan', 'PMN', ['bulan' => 0]);
        $this->master('/pcn_type', 'P-Free', [], 'Free');
        $this->master('/pcn_type', 'P-Move', ['req_changes' => 'after_company'], 'Move');
        $this->master('/pph_template', 'T1', ['companies' => 'O01,J26']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data, ?string $name = null): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $name ?? 'Name '.$key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function employee(string $no): int
    {
        $id = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'grade_code' => 'C', 'join_date' => '2026-09-01', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
        $this->salary($id, '30000000');

        return $id;
    }

    private function pcn(array $data, string $date, string $no = 'E1')
    {
        return $this->api('POST', 'transactions', ['type' => '/employee_movement', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
            'data' => $data + ['tipe_pcn' => 'Free', 'tanggal_efektif' => $date, 'tanggal_awal_lokasi_fisik' => $date]]);
    }

    private function act(int $id, string $action, array $more = [])
    {
        return $this->api('POST', "transactions/$id/$action", ['version' => (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version')] + $more);
    }

    private function postPcn(int $id): void
    {
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');
    }

    private function company(string $no = 'E1'): string
    {
        return (string) DB::connection('hris')->table('employees')->where('employee_no', $no)->value('company_code');
    }

    private function generate(string $period, string $company)
    {
        return $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => $period, 'companies' => [$company]]);
    }

    private function runAct(int $run, string $action): void
    {
        $this->api('POST', "payroll/runs/$run/$action", ['version' => (int) DB::connection('hris')->table('payroll_runs')->where('id', $run)->value('version')])->assertOk();
    }

    public function test_a_pcn_posted_before_its_date_waits_and_is_applied_on_its_date(): void
    {
        $this->employee('E1');
        $id = $this->pcn(['tipe_pcn' => 'Move', 'after_company' => 'J26', 'after' => 'J2'], '2026-12-01')->assertStatus(201)->json('data.id');
        $this->postPcn($id);
        // the master and the dated rows stay until 01-12
        $this->assertSame(['O01', 'J1'], array_values((array) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->first(['company_code', 'job_title_code'])));
        $this->assertSame(0, DB::connection('hris')->table('employee_assignments')->where('source_transaction_id', $id)->count());
        // a PCN on or before the scheduled date is refused; a later one may wait too
        $this->assertStringContainsString('posted and scheduled', (string) $this->pcn(['after' => 'J2'], '2026-11-20')->assertStatus(422)->json('errors.tanggal_efektif.0'));
        $this->assertStringContainsString('posted and scheduled', (string) $this->pcn(['after_department' => 'D2'], '2026-12-01')->assertStatus(422)->json('errors.tanggal_efektif.0'));
        $later = $this->pcn(['after_department' => 'D2'], '2026-12-10')->assertStatus(201)->json('data.id');
        $this->postPcn($later);

        // a day that is not the effective date applies nothing
        $this->artisan('hris:pcn-apply-due')->assertSuccessful();
        $this->assertSame('O01', $this->company());
        // 01-12: the first one, with an audit row; 10-12: the second one (a missed day does no harm: both in date order)
        $this->travelTo(new \DateTimeImmutable('2026-12-11 08:00:00', new \DateTimeZone('Asia/Jakarta')));
        $this->signIn('admin1')->assertOk();
        $this->artisan('hris:pcn-apply-due')->expectsOutputToContain('2 scheduled PCN(s) applied.')->assertSuccessful();
        $e = DB::connection('hris')->table('employees')->where('employee_no', 'E1')->first();
        $this->assertSame(['J26', 'J2', 'D2'], [$e->company_code, $e->job_title_code, $e->department_code]);
        $this->assertSame(1, DB::connection('hris')->table('employee_assignments')->where('source_transaction_id', $id)->where('type', 'PPH_TEMPLATE')->count());
        $this->assertGreaterThan(0, DB::connection('hris')->table('audit_logs')->where('action', 'Apply')->count());
        // applied: Unpost works as for any posted PCN (the later one first)
        $this->act($later, 'unpost', ['reason' => 'Wrong'])->assertOk();
        $this->act($id, 'unpost', ['reason' => 'Wrong'])->assertOk();
        $this->assertSame('O01', $this->company());
    }

    public function test_unposting_a_scheduled_pcn_removes_only_the_schedule(): void
    {
        $this->employee('E1');
        $id = $this->pcn(['tipe_pcn' => 'Move', 'after_company' => 'J26'], '2026-12-01')->assertStatus(201)->json('data.id');
        $this->postPcn($id);
        $before = (array) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->first();
        $this->act($id, 'unpost', ['reason' => 'Wrong'])->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->assertEquals($before, (array) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->first());
        // nothing is applied on the date any more
        $this->travelTo(new \DateTimeImmutable('2026-12-02 08:00:00', new \DateTimeZone('Asia/Jakarta')));
        $this->signIn('admin1')->assertOk();
        $this->artisan('hris:pcn-apply-due')->expectsOutputToContain('0 scheduled PCN(s) applied.');
        $this->assertSame('O01', $this->company());
        // posted on or after its date it is applied at once, as before
        $this->act($id, 'post')->assertOk();
        $this->assertSame('J26', $this->company());
    }

    public function test_payroll_of_november_is_at_the_old_company_with_the_transfer_tax_and_december_at_the_new_one(): void
    {
        $emp = $this->employee('E1');
        foreach (['2026-09', '2026-10'] as $p) {
            $this->runAct($this->generate($p, 'O01')->assertOk()->json('data.id'), 'post');
        }
        $this->postPcn($this->pcn(['tipe_pcn' => 'Move', 'after_company' => 'J26'], '2026-12-01')->assertStatus(201)->json('data.id'));
        $this->assertSame('O01', $this->company());
        // November is generated while the PCN still waits: the old company, and the final Transfer tax there
        $nov = $this->generate('2026-11', 'O01')->assertOk()->json('data.id');
        $result = DB::connection('hris')->table('payroll_results')->where('run_id', $nov)->where('employee_id', $emp)->where('status', '<>', 'Replaced')->first();
        $this->assertSame('O01', $result->company_code);
        $this->assertSame('Transfer', app(PayrollService::class)->totals($result)['final']['reason'] ?? null);
        $this->runAct($nov, 'post');
        // December: Generate applies the PCN first (its date has come), and the employee is at J26
        $this->travelTo(new \DateTimeImmutable('2026-12-20 08:00:00', new \DateTimeZone('Asia/Jakarta')));
        $this->signIn('admin1')->assertOk();
        $dec = $this->generate('2026-12', 'J26')->assertOk()->json('data.id');
        $this->assertSame('J26', $this->company());
        $this->assertSame('J26', DB::connection('hris')->table('payroll_results')->where('run_id', $dec)->where('employee_id', $emp)->where('status', '<>', 'Replaced')->value('company_code'));
        $this->assertSame('J26', app(PayrollData::class)->load([$emp], '2026')->employee($emp, '2026-12')['company']);
    }
}
