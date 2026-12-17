<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;

/**
 * UAT 16-12-2026 (HRIS A2): the payroll reads the end of a BPJS Kesehatan / TK membership and the End Date of a BPJS TK Template;
 * the End Date of a template may be filled now for a later day; an End Date of a membership is not refused for an overlap that
 * the migrated records already had; a bank account is free while the salary of the month is processed and not transferred.
 * All people, numbers and amounts are fictional.
 */
class BpjsEndBankLockTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->master('/komponen_gaji', 'I12', ['metode' => 'Editable', 'iod' => 'Income', 'pph21' => 'Taxable', 'bpjs_base' => 'No']);
        $tk = ['start_date' => '2026-01-01', 'effective_date' => '2026-01-01', 'jkk' => '0.54', 'jk' => '0.3', 'jpk' => '0', 'jht_p' => '3.7', 'jht_tk' => '2', 'jp_p' => '2', 'jp_tk' => '1',
            'maks_gaji_jp' => '11086300', 'maks_umur_jp' => '59', 'min_gaji' => '1000000'];
        $this->master('/bpjs_tk', 'TK', $tk + ['kode' => 'TK']);
        $this->master('/bpjs_tk', 'TK2', $tk + ['kode' => 'TK2', 'end_date' => '2026-10-31'], '2026-10-31');
        $this->master('/bpjs_kesehatan', 'KS', ['perusahaan' => '4', 'karyawan' => '1', 'premi_maks' => '12000000', 'tipe_bpjs' => 'by Current Salary']);
        $this->master('/pph_ter', '2026|A|0', ['kode_ter' => 'TER A', 'pendapatan_mulai' => '0', 'pendapatan_akhir' => '0', 'persentase' => '5']);
        $this->master('/pph_pajak', '2026|0', ['pendapatan_mulai' => '0', 'pendapatan_akhir' => '0', 'persentase' => '5']);
        $this->master('/ptkp', 'P', ['jenis_ptkp' => 'TK/0', 'ptkp' => '54000000']);
        $this->master('/biaya_jabatan', 'B', ['persentase' => '5', 'maximum_biaya' => '500000']);
        $this->master('/bank', 'BK1', []);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, array $data, ?string $to = null): int
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name '.$key, 'status' => 'Active', 'data' => json_encode((object) $data), 'effective_from' => $data['start_date'] ?? null, 'effective_to' => $to, 'created_at' => HrisTime::now()]);

        return (int) DB::connection('hris')->table('master_records')->where('collection', $collection)->where('record_key', $key)->value('id');
    }

    private function employee(string $no, array $tk = [], array $kes = []): int
    {
        $db = DB::connection('hris');
        $id = $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2025-01-01', 'birth_date' => '1990-01-01', 'created_at' => HrisTime::now()]);
        $this->salary($id, '10000000');
        foreach (['BPJS_EMPLOYMENT' => $tk + ['code' => 'TK'], 'BPJS_HEALTH' => $kes + ['code' => 'KS']] as $type => $more) {
            $db->table('employee_assignments')->insert($more + ['employee_id' => $id, 'type' => $type, 'is_member' => true, 'effective_from' => '2000-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        }
        $sealed = app(SensitiveData::class)->seal('employee:bank_account', '70012345'.$id);
        $db->table('employee_bank_accounts')->insert(['employee_id' => $id, 'bank_code' => 'BK1', 'account_holder' => 'Person', 'account_type' => 'TAB', 'effective_from' => '2025-01-01',
            'is_active' => true, 'account_encrypted' => $sealed['encrypted'], 'account_hash' => $sealed['hash'], 'account_last4' => $sealed['last4'], 'created_at' => HrisTime::now()]);

        return $id;
    }

    private function generate(string $period = '2026-11'): int
    {
        return (int) $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => $period, 'companies' => ['O01']])->assertOk()->json('data.id');
    }

    private function act(int $run, string $action, array $more = [])
    {
        $version = (int) DB::connection('hris')->table('payroll_runs')->where('id', $run)->value('version');

        return $this->api('POST', "payroll/runs/$run/$action", $more + ['version' => $version]);
    }

    private function totals(int $run, int $employee): array
    {
        return app(PayrollService::class)->totals(DB::connection('hris')->table('payroll_results')->where('run_id', $run)->where('employee_id', $employee)->where('status', '<>', 'Replaced')->first());
    }

    public function test_the_payroll_reads_the_end_of_a_membership_and_of_a_bpjs_tk_template(): void
    {
        $all = $this->employee('E1');
        $tkEnded = $this->employee('E2', ['effective_to' => '2026-10-31']);
        $kesEnded = $this->employee('E3', [], ['effective_to' => '2026-10-31']);
        $endsInMonth = $this->employee('E4', ['effective_to' => '2026-11-15'], ['effective_to' => '2026-11-15']);
        $oldTemplate = $this->employee('E5', ['code' => 'TK2']);
        $run = $this->generate();
        $tk = fn (int $id) => Q::pos($this->totals($run, $id)['tkE']) && Q::pos($this->totals($run, $id)['tkC']);
        $kes = fn (int $id) => Q::pos($this->totals($run, $id)['kesE']) && Q::pos($this->totals($run, $id)['kesC']);
        $this->assertTrue($tk($all) && $kes($all));
        // a membership that ended before the month: no BPJS TK (JHT, JKK/JKM, JP) or no BPJS Kesehatan; the other program stays
        $this->assertFalse($tk($tkEnded));
        $this->assertTrue($kes($tkEnded));
        $this->assertFalse($kes($kesEnded));
        $this->assertTrue($tk($kesEnded));
        // ended in the month: the month is still charged
        $this->assertTrue($tk($endsInMonth) && $kes($endsInMonth));
        // the BPJS TK Template ended on 31-10: no BPJS TK in November, BPJS Kesehatan stays
        $this->assertFalse($tk($oldTemplate));
        $this->assertTrue($kes($oldTemplate));
        // October: the template was in force
        $oct = $this->generate('2026-10');
        $this->assertTrue(Q::pos($this->totals($oct, $oldTemplate)['tkE']));
    }

    public function test_the_end_date_of_a_bpjs_tk_template_may_be_filled_now_for_a_later_day(): void
    {
        $this->employee('E1');
        $this->generate();
        $id = (int) DB::connection('hris')->table('master_records')->where('collection', '/bpjs_tk')->where('record_key', 'TK')->value('id');
        $put = fn (string $status, array $data) => $this->api('PUT', "masters/$id", ['version' => (int) DB::connection('hris')->table('master_records')->where('id', $id)->value('version'), 'status' => $status, 'data' => $data + (json_decode((string) DB::connection('hris')->table('master_records')->where('id', $id)->value('data'), true) ?: [])]);
        // Inactive needs the End Date
        $put('Inactive', [])->assertStatus(422)->assertJsonValidationErrors(['end_date']);
        // not in the processed month November
        $put('Active', ['end_date' => '2026-11-15'])->assertStatus(409)->assertJsonPath('code', 'PAYROLL_PROCESSED');
        // a later day: saved now, Active up to that day
        $put('Inactive', ['end_date' => '2099-01-31'])->assertOk()->assertJsonPath('data.status', 'Active')->assertJsonPath('data.effective_to', '2099-01-31');
        // the end of the processed month: Inactive from the day after (today is later)
        $put('Active', ['end_date' => '2026-11-30'])->assertOk()->assertJsonPath('data.status', 'Inactive');
        $this->assertSame([], array_column($this->api('GET', 'masters/lookup', ['collection' => '/bpjs_tk', 'search' => 'TK'])->assertOk()->json('data'), 'record_key'));
        $this->assertContains('TK', array_column($this->api('GET', 'masters', ['collection' => '/bpjs_tk', 'status' => 'Inactive'])->assertOk()->json('data.rows'), 'record_key'));
        // a membership from after the End Date cannot take the template
        $e = $this->employee('E9', ['effective_to' => '2026-12-31']);
        $this->api('POST', "employees/$e/records/BPJS_EMPLOYMENT", ['data' => ['is_member' => 'Yes', 'code' => 'TK2', 'effective_from' => '2027-01-01']])
            ->assertStatus(422)->assertJsonValidationErrors(['code']);
    }

    public function test_an_end_date_of_a_membership_is_not_refused_for_an_overlap_of_migrated_records(): void
    {
        $e = $this->employee('E1', [], ['effective_from' => '2023-10-01']);
        // a migrated second record that overlaps the first one
        $rec = DB::connection('hris')->table('employee_assignments')->insertGetId(['employee_id' => $e, 'type' => 'BPJS_HEALTH', 'code' => 'KS', 'is_member' => true,
            'effective_from' => '2024-01-01', 'effective_to' => '2999-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $this->api('PUT', "employees/$e/records/BPJS_HEALTH/$rec", ['version' => 1, 'is_active' => true, 'data' => ['effective_to' => '2027-08-01']])
            ->assertStatus(201)->assertJsonPath('data.pending', true);
        // a period that grows into another record is still refused
        $other = $this->employee('E2', [], ['effective_to' => '2023-12-31']);
        $rec2 = DB::connection('hris')->table('employee_assignments')->insertGetId(['employee_id' => $other, 'type' => 'BPJS_HEALTH', 'code' => 'KS', 'is_member' => true,
            'effective_from' => '2024-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $this->api('PUT', "employees/$other/records/BPJS_HEALTH/$rec2", ['version' => 1, 'is_active' => true, 'data' => ['effective_from' => '2023-06-01']])
            ->assertStatus(422)->assertJsonValidationErrors(['effective_from']);
    }

    public function test_a_bank_account_changes_until_the_transfer_of_the_month_is_prepared(): void
    {
        $ids = [];
        foreach (['B1', 'B2', 'B3', 'B4', 'B5'] as $no) {
            $ids[$no] = $this->employee($no);
        }
        $acc = fn (string $no) => (int) DB::connection('hris')->table('employee_bank_accounts')->where('employee_id', $ids[$no])->value('id');
        $put = fn (string $no, bool $active, array $data = []) => $this->api('PUT', "employees/{$ids[$no]}/records/BANK/".$acc($no), ['version' => 1, 'is_active' => $active, 'data' => $data]);
        $run = $this->generate();
        // December-like: processed, not paid - Inactive and an End Date are taken (as a Personal Data Change)
        $put('B1', false)->assertStatus(201)->assertJsonPath('data.pending', true);
        $put('B2', true, ['effective_to' => '2026-11-20'])->assertStatus(201);
        $this->act($run, 'post')->assertOk();
        $this->act($run, 'transfer', ['date' => '2026-11-25'])->assertOk();
        // the transfer is prepared with the account and not paid: refused
        $put('B3', false)->assertStatus(409)->assertJsonPath('code', 'PAYMENT_PREPARED');
        $this->act($run, 'pay', ['date' => '2026-11-26'])->assertOk();
        // paid: the period keeps the payment day; Inactive is free (the payment keeps its own copy of the account)
        $put('B4', true, ['effective_to' => '2026-11-20'])->assertStatus(409)->assertJsonPath('code', 'PAID');
        $put('B4', true, ['effective_to' => '2026-11-30'])->assertStatus(201);
        $put('B5', false)->assertStatus(201);
    }
}
