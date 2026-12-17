<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * UAT notes of 17-12-2026 (A4-11..A4-21): the payroll order per employee, the PCN Type before proposed changes, the Work Location
 * Start Date, the allowances from that date, the payroll location and the allowances of a PCN posted before its date, and the
 * table of what the posting changed kept after posting. All people, numbers and amounts are fictional.
 */
class PcnLocationDateTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-11-15 10:00:00', new \DateTimeZone('Asia/Jakarta')));
        $this->master('/komponen_gaji', 'I01', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $this->master('/komponen_gaji', 'I51', ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        foreach ([[0, 5400000, 0], [5400001, 20000000, 5], [20000001, 0, 10]] as [$a, $b, $r]) {
            foreach (['2026', '2027'] as $y) {
                $this->master('/pph_ter', "$y|A|$a", ['kode_ter' => 'TER A', 'pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
            }
        }
        foreach ([[0, 60000000, 5], [60000001, 250000000, 15], [250000001, 0, 25]] as [$a, $b, $r]) {
            $this->master('/pph_pajak', "2026|$a", ['pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
        }
        $this->master('/ptkp', 'P', ['jenis_ptkp' => 'TK/0', 'ptkp' => '54000000']);
        $this->master('/biaya_jabatan', 'B', ['persentase' => '5', 'maximum_biaya' => '500000']);
        foreach (['/perusahaan' => ['O01'], '/department' => ['D1'], '/posisi' => ['J1'], '/tingkat_jabatan' => ['C1', 'C2'], '/lokasi' => ['KP01', 'KP02'], '/golongan' => ['C']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, []);
            }
        }
        $this->master('/tipe_karyawan', 'PMN', ['bulan' => 0]);
        $this->master('/pcn_type', 'P-Free', [], 'Free');
        $this->master('/pph_template', 'T1', ['companies' => 'O01']);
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
        $this->salary($id, '10000000');

        return $id;
    }

    private function pcn(array $data, string $date, ?string $loc = null)
    {
        return $this->api('POST', 'transactions', ['type' => '/employee_movement', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => $data + ['tipe_pcn' => 'Free', 'tanggal_efektif' => $date, 'tanggal_awal_lokasi_fisik' => $loc ?? $date]]);
    }

    private function act(int $id, string $action, array $more = [])
    {
        return $this->api('POST', "transactions/$id/$action", ['version' => (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version')] + $more);
    }

    private function runAct(int $run, string $action, array $more = [])
    {
        return $this->api('POST', "payroll/runs/$run/$action", ['version' => (int) DB::connection('hris')->table('payroll_runs')->where('id', $run)->value('version')] + $more);
    }

    private function generate(string $period, ?array $numbers = null)
    {
        return $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => $period, 'companies' => ['O01']] + ($numbers ? ['employees' => $numbers] : []));
    }

    public function test_the_payroll_goes_back_month_by_month_per_employee(): void
    {
        // A4-11: 2026121322 (last month December) could not be unprocessed because another employee had February
        config(['hris.payroll_in_order' => true]);
        $a = $this->employee('E1');
        $b = $this->employee('E2');
        foreach (['2026-11', '2026-12'] as $p) {
            $run = $this->generate($p)->assertOk()->json('data.id');
            $this->runAct($run, 'post')->assertOk();
            $this->runAct($run, 'transfer', ['date' => $p.'-25'])->assertOk();
        }
        $dec = (int) DB::connection('hris')->table('payroll_runs')->where('period', '2026-12')->value('id');
        $this->generate('2027-01', ['E2'])->assertOk();
        // E2 has January: his December waits; the whole month too
        $this->runAct($dec, 'cancel-transfer', ['employees' => [$b]])->assertStatus(409)->assertJsonPath('code', 'LATER_MONTH');
        $this->runAct($dec, 'cancel-transfer')->assertStatus(409)->assertJsonPath('code', 'LATER_MONTH');
        // E1 has no later month: his December goes back
        $this->runAct($dec, 'cancel-transfer', ['employees' => [$a]])->assertOk();
        $this->runAct($dec, 'unpost', ['employees' => [$a]])->assertOk();
        $this->runAct($dec, 'ungenerate', ['employees' => [$a]])->assertOk();
        // and is generated again
        $this->assertSame([], $this->generate('2026-12', ['E1'])->assertOk()->json('data.errors'));
        $this->assertSame(1, DB::connection('hris')->table('payroll_results')->where('run_id', $dec)->where('employee_id', $a)->where('status', 'Processed')->count());
    }

    public function test_proposed_changes_need_the_pcn_type_first(): void
    {
        // A4-12
        $this->employee('E1');
        $r = $this->pcn(['tipe_pcn' => '', 'after_level' => 'C2'], '2026-12-01')->assertStatus(422);
        $this->assertNotEmpty($r->json('errors.tipe_pcn'));
        $this->assertSame(0, DB::connection('hris')->table('transactions')->where('type', '/employee_movement')->count());
    }

    public function test_the_work_location_start_date(): void
    {
        $id = $this->employee('E1');
        // A4-13: no other work location - the same date as the Effective Date
        $this->assertStringContainsString('does not change', (string) $this->pcn(['after_level' => 'C2'], '2026-12-01', '2027-01-01')->assertStatus(422)->json('errors.tanggal_awal_lokasi_fisik.0'));
        // A4-14: another work location may start before the Effective Date, in a month after the last processed salary
        $this->generate('2026-10')->assertOk();
        $this->assertStringContainsString('already processed', (string) $this->pcn(['after_location' => 'KP02'], '2026-12-01', '2026-10-01')->assertStatus(422)->json('errors.tanggal_awal_lokasi_fisik.0'));
        $this->pcn(['after_location' => 'KP02'], '2026-12-01', '2026-11-01')->assertStatus(201);
        $this->assertSame(1, DB::connection('hris')->table('transactions')->where('employee_id', $id)->where('type', '/employee_movement')->count());
    }

    public function test_a_pcn_posted_before_its_date_reaches_the_payroll_and_keeps_its_table(): void
    {
        $emp = $this->employee('E1');
        // I51 by Job Level, paid from the salary decision: 350,000 at C1, 500,000 at C2
        $this->master('/kriteria_gaji', 'I51', ['kode' => 'I51', 'kriteria' => 'Job Level', 'start_date' => '2026-01-01', 'end_date' => '2999-12-31', 'dari_sk' => 'Yes',
            'amounts' => json_encode([['v' => ['C1'], 'upah' => 350000], ['v' => ['C2'], 'upah' => 500000]])]);
        $sk = $this->api('POST', 'transactions', ['type' => '/trn_personal_salary', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['tanggal_efektif' => '2026-11-01', 'upah_baru' => '10000000', 'sk_items' => '{"I51":"350000"}']])->assertStatus(201)->json('data.id');
        $this->act($sk, 'approve')->assertOk();
        $this->act($sk, 'post')->assertOk();
        // effective 01-12-2026, the new work location from 01-01-2027, payroll location KP02
        $id = $this->pcn(['after_level' => 'C2', 'after_location' => 'KP02', 'after_payroll_location' => 'KP02'], '2026-12-01', '2027-01-01')->assertStatus(201)->json('data.id');
        // A4-16: the allowance changes from the Work Location Start Date
        $fx = $this->api('POST', 'transactions/effects', ['type' => '/employee_movement', 'id' => $id])->assertOk()->json('data');
        $this->assertSame(['I51', '2027-01-01'], [$fx['criteria'][0]['code'], $fx['criteria'][0]['date']]);
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame('KP01', DB::connection('hris')->table('employees')->where('id', $emp)->value('payroll_location_code'));
        // A4-18: the table stays after posting
        $fx = $this->api('POST', 'transactions/effects', ['type' => '/employee_movement', 'id' => $id])->assertOk()->json('data');
        $this->assertTrue($fx['posted']);
        $this->assertSame('I51', $fx['criteria'][0]['code']);
        // A4-19 / A4-21: the payroll reads the scheduled PCN from its dates
        $pd = app(PayrollData::class)->load([$emp], '2026');
        $e = $pd->employee($emp, '2026-12');
        $this->assertSame(['KP02', 'KP01', 'C2'], [$e['payroll_location'], $e['location'], $e['level']]);
        $this->assertSame('350000', Q::text($pd->individual($emp, '2026-12-31')['I51']));
        $pd = app(PayrollData::class)->load([$emp], '2027');
        $this->assertSame('KP02', $pd->employee($emp, '2027-01')['location']);
        $this->assertSame('500000', Q::text($pd->individual($emp, '2027-01-01')['I51']));

        // applied on its date: the same allowance from the same date, the table is still there
        $this->travelTo(new \DateTimeImmutable('2026-12-02 08:00:00', new \DateTimeZone('Asia/Jakarta')));
        $this->signIn('admin1')->assertOk();
        $this->artisan('hris:pcn-apply-due')->expectsOutputToContain('1 scheduled PCN(s) applied.')->assertSuccessful();
        $this->assertSame('KP02', DB::connection('hris')->table('employees')->where('id', $emp)->value('payroll_location_code'));
        $pd = app(PayrollData::class)->load([$emp], '2027');
        $this->assertSame('500000', Q::text($pd->individual($emp, '2027-01-01')['I51']));
        $this->assertSame('350000', Q::text($pd->individual($emp, '2026-12-31')['I51']));
        $fx = $this->api('POST', 'transactions/effects', ['type' => '/employee_movement', 'id' => $id])->assertOk()->json('data');
        $this->assertTrue($fx['posted']);
        $this->assertSame('2027-01-01', $fx['criteria'][0]['date']);
    }
}
