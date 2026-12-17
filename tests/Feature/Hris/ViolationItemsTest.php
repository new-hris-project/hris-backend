<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Q;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Violation Level › Deducted Salary Items (the user, 16-12-2026): a level deducts its % from the chosen salary items; a level
 * without items keeps the Payroll Policy (the performance allowance). All people and amounts are fictional.
 */
class ViolationItemsTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-05');
        foreach (['I01' => ['Individual', 'Income'], 'I13' => ['Individual', 'Income'], 'I14' => ['Individual', 'Income'], 'I31' => ['Individual', 'Income'], 'D62' => ['Editable', 'Deduction']] as $k => [$m, $iod]) {
            $this->master('/komponen_gaji', $k, ['metode' => $m, 'iod' => $iod, 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'sistem' => '']);
        }
        $this->master('/bpjs_tk', 'TK', ['jkk' => '0.54', 'jk' => '0.3', 'jht_p' => '3.7', 'jht_tk' => '2', 'jp_p' => '2', 'jp_tk' => '1', 'maks_gaji_jp' => '11086300', 'maks_umur_jp' => '59', 'min_gaji' => '1000000']);
        $this->master('/bpjs_kesehatan', 'KS', ['perusahaan' => '4', 'karyawan' => '1', 'premi_maks' => '12000000', 'tipe_bpjs' => 'by Current Salary']);
        foreach ([[0, 5400000, 0], [5400001, 20000000, 5], [20000001, 0, 10]] as [$a, $b, $r]) {
            $this->master('/pph_ter', "2026|A|$a", ['kode_ter' => 'TER A', 'pendapatan_mulai' => (string) $a, 'pendapatan_akhir' => (string) $b, 'persentase' => (string) $r]);
        }
        $this->master('/pph_pajak', '2026|0', ['pendapatan_mulai' => '0', 'pendapatan_akhir' => '0', 'persentase' => '5']);
        $this->master('/ptkp', 'P', ['jenis_ptkp' => 'TK/0', 'ptkp' => '54000000']);
        $this->master('/biaya_jabatan', 'B', ['persentase' => '5', 'maximum_biaya' => '500000']);
        $this->master('/pelanggaran', 'V1', ['kode' => 'V1', 'nama' => 'Violation 1']);
        $this->master('/tingkat_peringatan', 'P1', ['kode' => 'P1', 'nama' => 'Warning 1', 'level' => 4, 'period_month' => 6, 'potongan_tp' => 50, 'potongan_bulan' => 1]);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name '.$key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function level(array $data)
    {
        $row = DB::connection('hris')->table('master_records')->where('collection', '/tingkat_peringatan')->where('record_key', 'P1')->first();

        return $this->api('PUT', "masters/{$row->id}", ['version' => (int) $row->version, 'status' => 'Active', 'data' => $data]);
    }

    private function posted(string $type, array $data, string $no = 'E1'): int
    {
        $id = $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => $no, 'request_id' => (string) Str::uuid(), 'data' => $data])->assertStatus(201)->json('data.id');
        $this->api('POST', "transactions/$id/approve", ['version' => 1])->assertOk();
        $this->api('POST', "transactions/$id/post", ['version' => 2])->assertOk();

        return $id;
    }

    /** the totals of the employee in a fresh payroll of November 2026 */
    private function totals(int $id): array
    {
        $db = DB::connection('hris');
        $run = $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => '2026-11', 'companies' => ['O01']])->assertOk()->json('data.id');
        $t = app(PayrollService::class)->totals($db->table('payroll_results')->where('run_id', $run)->where('employee_id', $id)->where('status', '<>', 'Replaced')->first());
        // taken back, so the next step can post or change the level
        $this->api('POST', "payroll/runs/{$run}/ungenerate", ['version' => (int) $db->table('payroll_runs')->where('id', $run)->value('version')])->assertOk();

        return $t;
    }

    private function amount(array $t, string $code): string
    {
        foreach ($t['comp'] ?? [] as [$c, $a]) {
            if ($c === $code) {
                return (string) Q::n($a);
            }
        }

        return '0';
    }

    public function test_a_level_deducts_its_salary_items_and_without_items_the_performance_allowance(): void
    {
        $id = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2025-01-01', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
        $this->salary($id, '10000000');
        $this->posted('/trn_personal_salary', ['tanggal_efektif' => '2025-01-01', 'upah_baru' => '10000000', 'sk_items' => '{"I13":"2000000","I14":"3000000","I31":"1000000"}']);
        $before = $this->totals($id);
        $this->assertSame('1000000', $this->amount($before, 'I31'));
        $this->posted('/trn_pelanggaran', ['kode_peringatan' => 'P1', 'kode_pelanggaran' => 'V1', 'tanggal_peringatan' => '2026-11-02', 'tanggal_mulai' => '2026-11-02', 'periode_potongan' => '2026-11']);

        // no Deducted Salary Items: as before, 50 % of the performance allowance only
        $t = $this->totals($id);
        $this->assertSame('500000', $this->amount($t, 'I31'));
        $this->assertSame(['2000000', '3000000'], [$this->amount($t, 'I13'), $this->amount($t, 'I14')]);
        $this->assertSame((string) Q::n($before['basic']), (string) Q::n($t['basic']));

        // the server refuses a deduction item, an unknown item and items without a percentage
        $this->level(['potongan_items' => 'I13,D62'])->assertStatus(422)->assertJsonPath('errors.potongan_items.0', 'D62 is a deduction item: choose income items only.');
        $this->level(['potongan_items' => 'I13,X99'])->assertStatus(422)->assertJsonValidationErrors('potongan_items');
        $this->level(['potongan_tp' => 0, 'potongan_items' => 'I13'])->assertStatus(422)->assertJsonPath('errors.potongan_items.0', 'Fill Allowance Deduction (%) first: the deducted salary items use that percentage.');

        // basic salary + allowance I13: those are lowered by 50 %, the performance allowance and I14 are not
        $this->level(['potongan_items' => 'I01,I13'])->assertOk();
        $t = $this->totals($id);
        $this->assertSame((string) Q::round(Q::div($before['basic'], 2)), (string) Q::n($t['basic']));
        $this->assertSame(['1000000', '3000000', '1000000'], [$this->amount($t, 'I13'), $this->amount($t, 'I14'), $this->amount($t, 'I31')]);

        // the performance allowance chosen with another item
        $this->level(['potongan_items' => 'I31,I14'])->assertOk();
        $t = $this->totals($id);
        $this->assertSame(['2000000', '1500000', '500000'], [$this->amount($t, 'I13'), $this->amount($t, 'I14'), $this->amount($t, 'I31')]);
        $this->assertSame((string) Q::n($before['basic']), (string) Q::n($t['basic']));
    }
}
