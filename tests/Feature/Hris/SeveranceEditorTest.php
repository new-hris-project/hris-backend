<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;

/**
 * Severance Item, Severance Template and Severance Pay Editor (findings A4-31..A4-33, the user 17-12-2026; as Pro-Int).
 * All made up: one employee, basic salary 10,000,000, joined 2020-01-01, terminated 2026-12-31 (6 years 11 months) for a reason
 * with Severance Factor 2 and UPMK Factor 1; the default Severance Setup (UP 7 months from 6 years, UPMK 3 months from 6 years).
 */
class SeveranceEditorTest extends HrisTestCase
{
    private int $emp;

    private int $term;

    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection('hris');
        $now = HrisTime::now();
        $m = fn (string $c, string $k, array $d) => $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $d['nama'] ?? null, 'status' => 'Active', 'data' => json_encode($d), 'created_at' => $now]);
        $m('/template_gaji', 'SILVER', ['kode' => 'SILVER', 'nama' => 'Silver', 'tpl_items' => 'I01,I02']);
        $m('/komponen_gaji', 'I01', ['kode' => 'I01', 'nama' => 'Basic Salary', 'iod' => 'Income']);
        $m('/__terminasi', 'PHK', ['kode' => 'PHK', 'nama' => 'Dismissal', 'faktor' => '2', 'faktor_upmk' => '1']);
        $m('/pph_template', 'GU', ['kode' => 'GU', 'nama' => 'Gross Up', 'metode' => 'PPh Gross Up']);
        $m('/pph_template', 'GR', ['kode' => 'GR', 'nama' => 'Gross', 'metode' => 'PPh Gross']);
        $this->person('E1');
        $this->emp = (int) $db->table('employees')->where('employee_no', 'E1')->value('id');
        $this->salary($this->emp, '10000000');
        foreach ([['SALARY_TEMPLATE', 'SILVER'], ['PPH_TEMPLATE', 'GR']] as [$type, $code]) {
            $db->table('employee_assignments')->insert(['employee_id' => $this->emp, 'type' => $type, 'code' => $code, 'effective_from' => '2020-01-01', 'is_active' => true, 'created_at' => $now]);
        }
        $this->term = $db->table('transactions')->insertGetId(['type' => '/employee_termination', 'number' => 'TRM-1', 'employee_id' => $this->emp, 'transaction_date' => '2026-12-01',
            'effective_date' => '2026-12-31', 'reason_code' => 'PHK', 'status' => 'Posted', 'created_at' => $now,
            'data' => json_encode(['kode_terminasi' => 'PHK', 'tanggal_efektif' => '2026-12-31', 'hitung_pesangon' => 'Yes', 'bayar_pesangon' => 'Severance Process'])]);
        // 6 days of annual leave left
        foreach ([['Entitlement', '12'], ['Taken', '-6']] as [$kind, $days]) {
            $db->table('leave_entries')->insert(['employee_id' => $this->emp, 'leave_type_code' => 'Annual Leave', 'entitlement_year' => 2026, 'kind' => $kind, 'days' => $days, 'created_at' => $now]);
        }
        // a loan of 1,200,000 in 12 installments from July 2026: 600,000 left after December
        $vault = app(SalaryVault::class);
        $tx = $db->table('transactions')->insertGetId(['type' => '/employee_loan', 'employee_id' => $this->emp, 'transaction_date' => '2026-06-01', 'status' => 'Posted', 'data' => '{}', 'created_at' => $now]);
        $db->table('employee_loans')->insert(['transaction_id' => $tx, 'employee_id' => $this->emp, 'loan_type_code' => 'L01', 'first_installment_period' => '2026-07', 'original_tenor' => 12, 'tenor' => 12,
            'principal_amount_encrypted' => $vault->seal(SalaryVault::purpose('employee_loans.principal_amount', $this->emp), '1200000'),
            'installment_amount_encrypted' => $vault->seal(SalaryVault::purpose('employee_loans.installment_amount', $this->emp), '100000'), 'created_at' => $now]);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function item(string $code, string $name, string $type, array $more = [])
    {
        return $this->api('POST', 'masters', ['collection' => '/severance_item', 'data' => $more + ['kode' => $code, 'nama' => $name, 'tipe' => $type, 'thp' => 'Yes']]);
    }

    private function row(string $item, array $more = [])
    {
        return $this->api('POST', 'masters', ['collection' => '/severance_template', 'data' => $more + ['kode_template' => 'SILVER', 'kode_item' => $item, 'service_period' => 'None']]);
    }

    private function setUpItems(): void
    {
        $this->item('T11', 'Pesangon', 'Income')->assertStatus(201);
        $this->item('T12', 'Masa Kerja', 'Income')->assertStatus(201);
        $this->item('T14', 'Penggantian Hak', 'Income')->assertStatus(201);
        $this->item('T15', 'Kebijaksanaan', 'Income', ['editable' => 'Yes'])->assertStatus(201);
        $this->item('T21', 'Sisa Cuti (+)', 'Fixed Income', ['fixed_item' => 'Annual Leave (+)'])->assertStatus(201);
        $this->item('T23', 'Tunjangan PPh 21', 'Fixed Income', ['fixed_item' => 'PPh-21 Severance Allowance'])->assertStatus(201);
        $this->item('T31', 'Sisa Cuti (-)', 'Fixed Deduction', ['fixed_item' => 'Annual Leave (-)'])->assertStatus(201);
        $this->item('T32', 'Pinjaman', 'Fixed Deduction', ['fixed_item' => 'Loan'])->assertStatus(201);
        $this->item('T34', 'PPh-21', 'Fixed Deduction', ['fixed_item' => 'PPh-21 Severance'])->assertStatus(201);
        $this->row('T11', ['formula' => 'I01', 'service_period' => 'Severance Pay (UP)', 'pakai_faktor' => 'Yes', 'faktor' => 'Severance Factor'])->assertStatus(201);
        $this->row('T12', ['formula' => 'I01', 'service_period' => 'Long Service Pay (UPMK)', 'pakai_faktor' => 'Yes', 'faktor' => 'UPMK Factor'])->assertStatus(201);
        $this->row('T14', ['formula' => '(T11+T12)*0.15'])->assertStatus(201);
        $this->row('T15', ['formula' => 'I01'])->assertStatus(201);
        foreach (['T21', 'T23', 'T31', 'T32', 'T34'] as $c) {
            $this->row($c)->assertStatus(201);
        }
    }

    public function test_severance_item_rules(): void
    {
        // a Fixed item needs its fixed value, of its own side
        $this->item('T21', 'Sisa Cuti', 'Fixed Income')->assertStatus(422)->assertJsonValidationErrors('fixed_item');
        $this->item('T21', 'Sisa Cuti', 'Fixed Income', ['fixed_item' => 'Loan'])->assertStatus(422)->assertJsonValidationErrors('fixed_item');
        $this->item('T11', 'Pesangon', 'Income', ['fixed_item' => 'Loan'])->assertStatus(422)->assertJsonValidationErrors('fixed_item');
        // Editable Value only for Income / Deduction
        $this->item('T21', 'Sisa Cuti', 'Fixed Income', ['fixed_item' => 'Annual Leave (+)', 'editable' => 'Yes'])->assertStatus(422)->assertJsonValidationErrors('editable');
        $this->item('T21', 'Sisa Cuti', 'Fixed Income', ['fixed_item' => 'Annual Leave (+)'])->assertStatus(201);
        // one active item per fixed value
        $this->item('T29', 'Sisa Cuti 2', 'Fixed Income', ['fixed_item' => 'Annual Leave (+)'])->assertStatus(422)->assertJsonValidationErrors('fixed_item');
        // the code can be told apart from a salary item in a formula
        $this->item('I01', 'Basic', 'Income')->assertStatus(422)->assertJsonValidationErrors('kode');
        $this->item('t-1', 'Lower', 'Income')->assertStatus(422)->assertJsonValidationErrors('kode');
        $this->item('X01', 'Other', 'Free')->assertStatus(422)->assertJsonValidationErrors('tipe');
        $this->item('T15', 'Kebijaksanaan', 'Income', ['editable' => 'Yes'])->assertStatus(201);
    }

    public function test_severance_template_rules(): void
    {
        $this->item('T11', 'Pesangon', 'Income')->assertStatus(201);
        $this->item('T12', 'Masa Kerja', 'Income')->assertStatus(201);
        $this->item('T14', 'Penggantian Hak', 'Income')->assertStatus(201);
        $this->item('T32', 'Pinjaman', 'Fixed Deduction', ['fixed_item' => 'Loan'])->assertStatus(201);
        $this->item('T34', 'PPh-21', 'Fixed Deduction', ['fixed_item' => 'PPh-21 Severance'])->assertStatus(201);
        $this->row('T11')->assertStatus(422)->assertJsonValidationErrors('formula');
        $this->row('T11', ['formula' => 'I09'])->assertStatus(422)->assertJsonValidationErrors('formula');
        $this->row('T11', ['formula' => 'I01*(2'])->assertStatus(422)->assertJsonValidationErrors('formula');
        $this->row('T11', ['formula' => 'T11*2'])->assertStatus(422)->assertJsonValidationErrors('formula');
        $this->row('T11', ['formula' => 'I01', 'pakai_faktor' => 'Yes'])->assertStatus(422)->assertJsonValidationErrors('faktor');
        $this->row('T11', ['formula' => 'I01', 'faktor' => 'UPMK Factor'])->assertStatus(422)->assertJsonValidationErrors('faktor');
        $this->row('T11', ['formula' => 'I01', 'service_period' => 'Every year'])->assertStatus(422)->assertJsonValidationErrors('service_period');
        $this->row('T11', ['formula' => 'I01', 'service_period' => 'Severance Pay (UP)', 'pakai_faktor' => 'Yes', 'faktor' => 'Severance Factor'])->assertStatus(201);
        // a severance item of the formula must be in the template first
        $this->row('T14', ['formula' => '(T11+T12)*0.15'])->assertStatus(422)->assertJsonValidationErrors('formula');
        $t12 = $this->row('T12', ['formula' => 'I01'])->assertStatus(201)->json('data');
        $this->row('T14', ['formula' => '(T11+T12)*0.15'])->assertStatus(201);
        // no circle: T12 may not use T14, which uses T12
        $this->api('PUT', 'masters/'.$t12['id'], ['version' => $t12['version'], 'status' => 'Active', 'data' => ['kode_template' => 'SILVER', 'kode_item' => 'T12', 'service_period' => 'None', 'formula' => 'T14+I01']])
            ->assertStatus(422)->assertJsonValidationErrors('formula');
        // a Fixed item: no formula for Loan and PPh, no service period, no factor; a formula may not use the PPh 21 item
        $this->row('T32', ['formula' => 'I01'])->assertStatus(422)->assertJsonValidationErrors('formula');
        $this->row('T32', ['service_period' => 'Severance Pay (UP)'])->assertStatus(422)->assertJsonValidationErrors('service_period');
        $this->row('T32', ['pakai_faktor' => 'Yes', 'faktor' => 'Severance Factor'])->assertStatus(422)->assertJsonValidationErrors('pakai_faktor');
        $this->row('T32')->assertStatus(201);
        $this->row('T34')->assertStatus(201);
        $this->item('T15', 'Kebijaksanaan', 'Income')->assertStatus(201);
        $this->row('T15', ['formula' => 'T34*2'])->assertStatus(422)->assertJsonValidationErrors('formula');
        // the template and the item are choices of their masters
        $this->api('POST', 'masters', ['collection' => '/severance_template', 'data' => ['kode_template' => 'GOLD', 'kode_item' => 'T15', 'service_period' => 'None', 'formula' => 'I01']])
            ->assertStatus(422)->assertJsonValidationErrors('kode_template');
    }

    public function test_the_editor_computes_each_item_and_the_take_home_pay(): void
    {
        $this->setUpItems();
        $d = $this->api('GET', 'severance/editor/'.$this->term)->assertOk()->json('data');
        $this->assertNull($d['error']);
        $this->assertSame('SILVER', $d['template']);
        $paid = array_column($d['rows'], 'paid', 'code');
        // T11 = 10M × 7 months (UP) × 2; T12 = 10M × 3 months (UPMK) × 1; T14 = 15% of both; T15 the basic salary; T21 6 days × 10M / 25
        $this->assertSame(['T11' => '140000000', 'T12' => '30000000', 'T14' => '25500000', 'T15' => '10000000', 'T21' => '2400000', 'T23' => '0', 'T31' => '0', 'T32' => '600000',
            'T34' => '18685000'], $paid);
        // tax on 207,900,000: 0% to 50M, 5% to 100M, 15% after
        $this->assertSame(['207900000', '207900000', '19285000', '188615000'], [$d['totals']['income'], $d['totals']['income_thp'], $d['totals']['deduction'], $d['totals']['thp']]);
        $this->assertSame(['140000000', '30000000', '2400000'], [$d['totals']['up'], $d['totals']['upmk'], $d['totals']['leave']]);
        $this->assertSame([true, false], [array_column($d['rows'], 'editable', 'code')['T15'], array_column($d['rows'], 'editable', 'code')['T11']]);

        // an editable item is changed; the tax follows; another item cannot be changed
        $this->api('PUT', 'severance/editor/'.$this->term, ['version' => 0, 'values' => ['T11' => '1']])->assertStatus(422)->assertJsonValidationErrors('values.T11');
        $this->api('PUT', 'severance/editor/'.$this->term, ['version' => 0, 'values' => ['T15' => '-5']])->assertStatus(422)->assertJsonValidationErrors('values.T15');
        $d = $this->api('PUT', 'severance/editor/'.$this->term, ['version' => 0, 'values' => ['T15' => '5000000']])->assertOk()->json('data');
        $rows = array_column($d['rows'], null, 'code');
        $this->assertSame(['10000000', '5000000', '17935000', '184365000'], [$rows['T15']['original'], $rows['T15']['paid'], $rows['T34']['paid'], $d['totals']['thp']]);
        $this->assertSame(1, $d['version']);
        $this->api('PUT', 'severance/editor/'.$this->term, ['version' => 0, 'values' => ['T15' => '6000000']])->assertStatus(409);

        // a gross-up PPh template: the allowance is the tax of the severance with the allowance (17,935,000 / 0.85)
        DB::connection('hris')->table('employee_assignments')->where('employee_id', $this->emp)->where('type', 'PPH_TEMPLATE')->update(['code' => 'GU']);
        $d = $this->api('GET', 'severance/editor/'.$this->term)->assertOk()->json('data');
        $paid = array_column($d['rows'], 'paid', 'code');
        $this->assertSame(['21100000', '21100000', '202300000'], [$paid['T23'], $paid['T34'], $d['totals']['thp']]);

        // the list has the totals; a processed termination is not changed any more
        $list = $this->api('GET', 'severance/editor')->assertOk()->json('data');
        $this->assertSame([$this->term, '202300000', false], [$list[0]['id'], $list[0]['totals']['thp'], $list[0]['processed']]);
        $store = app(ModuleStore::class);
        DB::connection('hris')->table('module_records')->insert($store->columns('_setting', 'sev', [], ['value' => [['id' => $this->term]]])
            + ['collection' => '_setting', 'record_key' => 'sev', 'status' => 'Active', 'created_at' => HrisTime::now()]);
        $this->assertTrue($this->api('GET', 'severance/editor/'.$this->term)->assertOk()->json('data.processed'));
        $this->api('PUT', 'severance/editor/'.$this->term, ['version' => 1, 'values' => ['T15' => '6000000']])->assertStatus(409)->assertJsonPath('code', 'PROCESSED');
    }

    public function test_no_template_and_no_access(): void
    {
        $d = $this->api('GET', 'severance/editor/'.$this->term)->assertOk()->json('data');
        $this->assertSame([[], 'Severance Template has no item for salary template SILVER.'], [$d['rows'], $d['error']]);
        // a termination without Calculate Severance is not in the editor
        DB::connection('hris')->table('transactions')->where('id', $this->term)->update(['data' => json_encode(['hitung_pesangon' => 'No'])]);
        $this->api('GET', 'severance/editor/'.$this->term)->assertStatus(404);
        $this->account('user1', $this->group('PLAIN', 'Ordinary', ['/employee_termination' => []]));
        $this->signIn('user1')->assertOk();
        $this->api('GET', 'severance/editor')->assertStatus(403);
    }
}
