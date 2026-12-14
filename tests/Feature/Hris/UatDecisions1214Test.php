<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * UAT decisions of 14-12-2026 (the user):
 * - B1: a BPJS membership whose BPJS was processed in a payroll keeps its provider, template and start date;
 * - B3: a PCN schedules the repeating row of a Non Upah item one month earlier (paid on the 1st of the next month).
 * All people, numbers and amounts are fictional.
 */
class UatDecisions1214Test extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-11-15 10:00:00', new \DateTimeZone('Asia/Jakarta')));
        foreach (['/perusahaan' => ['O01'], '/department' => ['D1'], '/posisi' => ['J1', 'J2'], '/tingkat_jabatan' => ['C1'], '/lokasi' => ['KP01'], '/golongan' => ['C'],
            '/bpjs_kesehatan' => ['BK1', 'BK2'], '/npp_bpjs_kes' => ['R1', 'R2'], '/pph_template' => ['T1']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, []);
            }
        }
        $this->master('/tipe_karyawan', 'PMN', ['bulan' => 0]);
        $this->master('/pcn_type', 'P-Free', [], 'Free');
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
        return DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'grade_code' => 'C', 'join_date' => '2026-09-01', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
    }

    public function test_b1_a_processed_bpjs_keeps_its_provider_template_and_start(): void
    {
        $db = DB::connection('hris');
        $emp = $this->employee('E1');
        $rec = fn (int $e) => $db->table('employee_assignments')->insertGetId(['employee_id' => $e, 'type' => 'BPJS_HEALTH', 'is_member' => true, 'code' => 'BK1',
            'registration_code' => 'R1', 'effective_from' => '2026-09-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $id = $rec($emp);
        $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '', 'period' => '2026-10', 'status' => 'Processed', 'engine_version' => 'test', 'created_at' => HrisTime::now()]);
        $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $emp, 'status' => 'Processed', 'company_code' => 'O01', 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        $u = "employees/$emp/records/BPJS_HEALTH/$id";
        $msg = 'The BPJS of 2026-10 is already processed with this membership: the provider, template and start date cannot change. Change it with a PCN or a new membership from the next month.';
        foreach ([['code' => 'BK2'], ['registration_code' => 'R2'], ['effective_from' => '2026-10-01']] as $change) {
            $this->api('PUT', $u, ['version' => 1, 'is_active' => true, 'data' => ['is_member' => 'Yes'] + $change])->assertStatus(409)
                ->assertJsonPath('code', 'PAYROLL_PROCESSED')->assertJsonPath('message', $msg);
        }
        // the form reads why (and disables the three fields)
        $this->api('GET', "employees/$emp/records/BPJS_HEALTH/mapping?record=$id")->assertOk()->assertJsonPath('data.locked', $msg);
        // the end date stays editable under the existing rules (after the processed month)
        $this->api('PUT', $u, ['version' => 1, 'is_active' => true, 'data' => ['effective_to' => '2026-12-31']])->assertStatus(201)->assertJsonPath('data.pending', true);
        // without a processed payroll the template may change
        $free = $this->employee('E2');
        $fid = $rec($free);
        $this->api('GET', "employees/$free/records/BPJS_HEALTH/mapping?record=$fid")->assertOk()->assertJsonPath('data.locked', null);
        $this->api('PUT', "employees/$free/records/BPJS_HEALTH/$fid", ['version' => 1, 'is_active' => true, 'data' => ['is_member' => 'Yes', 'code' => 'BK2']])->assertStatus(201);
    }

    public function test_b3_a_pcn_starts_the_repeating_row_of_a_non_upah_item_one_month_earlier(): void
    {
        $db = DB::connection('hris');
        foreach (['I21' => 'Non Upah', 'I22' => 'Upah'] as $k => $type) {
            $this->master('/komponen_gaji', $k, ['metode' => 'Individual', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No', 'type' => $type]);
            $this->master('/kriteria_gaji', $k, ['start_date' => '2026-01-01', 'jadwal' => 'Yes', 'pcn' => 'Yes', 'kriteria' => 'Position', 'jadwal_interval' => '12;24',
                'amounts' => [['v' => ['J2'], 'upah' => '500000', 'from' => '']]]);
        }
        $emp = $this->employee('E1');
        $id = $this->api('POST', 'transactions', ['type' => '/employee_movement', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['tipe_pcn' => 'Free', 'tanggal_efektif' => '2026-11-15', 'tanggal_awal_lokasi_fisik' => '2026-11-15', 'after' => 'J2']])->assertStatus(201)->json('data.id');
        foreach (['approve', 'post'] as $a) {
            $this->api('POST', "transactions/$id/$a", ['version' => (int) $db->table('transactions')->where('id', $id)->value('version')])->assertOk();
        }
        $rows = $db->table('transactions as t')->join('transaction_lines as l', 'l.transaction_id', '=', 't.id')->where('t.employee_id', $emp)->where('t.type', '/salary_by_schedule')
            ->where('t.status', 'Posted')->orderBy('l.item_code')->orderBy('t.effective_date')->get(['l.item_code', 't.effective_date', 't.effective_to', 'l.quantity'])
            ->map(fn ($r) => [$r->item_code, substr($r->effective_date, 0, 10), substr($r->effective_to, 0, 10), (int) $r->quantity])->all();
        $this->assertSame([
            // Non Upah: once on the PCN date, then from 12 - 1 = 11 months later every 24 months
            ['I21', '2026-11-15', '2026-11-15', 1], ['I21', '2027-10-15', '2999-12-31', 24],
            // Upah unchanged: 12 months later
            ['I22', '2026-11-15', '2026-11-15', 1], ['I22', '2027-11-15', '2999-12-31', 24],
        ], $rows);
    }
}
