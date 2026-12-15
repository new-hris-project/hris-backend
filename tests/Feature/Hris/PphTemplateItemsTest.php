<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/**
 * PPh Template · PPh Items (the user, 15-12-2026, as "PPh-21 Components" of the old HRIS): the only place where the salary items
 * of a PPh Template are added, edited and deleted, per PPh item and Netto / Gross Up. The Salary Item master has no PPh item
 * anymore. All codes are fictional.
 */
class PphTemplateItemsTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['01' => 'Gaji', '03' => 'Tunjangan Lainnya', '07' => 'Bonus'] as $k => $n) {
            $this->rec('/komponen_pph', $k, ['kode' => $k, 'nama' => $n]);
        }
        foreach (['I01' => 'Income', 'I03' => 'Income', 'D98' => 'Deduction'] as $k => $iod) {
            $this->rec('/komponen_gaji', $k, ['kode' => $k, 'nama' => 'Item '.$k, 'iod' => $iod, 'type' => 'Upah', 'metode' => 'Individual', 'pph21' => 'Taxable']);
        }
        $this->rec('/komponen_gaji', 'I09', ['kode' => 'I09', 'nama' => 'Old item', 'iod' => 'Income'], 'Inactive');
        $this->rec('/pph_template', 'MIX', ['kode' => 'MIX', 'nama' => 'Mix', 'start_date' => '2026-01-01', 'metode' => 'PPh Mix', 'pph_items' => 'I01:01', 'gu_comp' => '']);
        $this->rec('/pph_template', 'GR', ['kode' => 'GR', 'nama' => 'Gross', 'start_date' => '2026-01-01', 'metode' => 'PPh Gross', 'pph_items' => 'NONE', 'gu_comp' => '']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function rec(string $c, string $key, array $data, string $status = 'Active'): int
    {
        return (int) DB::connection('hris')->table('master_records')->insertGetId(['collection' => $c, 'record_key' => $key, 'name' => $data['nama'] ?? $key,
            'effective_from' => $data['start_date'] ?? null, 'status' => $status, 'data' => json_encode($data), 'created_at' => HrisTime::now()]);
    }

    private function tpl(string $code): array
    {
        return $this->api('GET', 'pph/template/'.$code)->assertOk()->json('data');
    }

    private function change(string $code, array $body)
    {
        $t = $this->tpl($code);

        return $this->api('POST', 'masters/'.$t['id'].'/pph-items', $body + ['version' => $t['version']]);
    }

    public function test_add_edit_delete_per_pph_item_netto_and_gross_up(): void
    {
        $this->change('MIX', ['op' => 'add', 'items' => ['I03', 'D98'], 'pph' => '03', 'part' => 'Netto'])->assertOk();
        $rows = collect($this->tpl('MIX')['rows'])->keyBy('code');
        $this->assertSame(['03', 'Netto', 'Monthly', 'Individual', 'Payroll'], [$rows['D98']['pph'], $rows['D98']['part'], $rows['D98']['method'], $rows['D98']['type'], $rows['D98']['source']]);

        // one salary item is once in a template
        $this->change('MIX', ['op' => 'add', 'items' => ['I03'], 'pph' => '07', 'part' => 'Gross Up'])->assertStatus(422)->assertJsonPath('errors.items.0', 'I03 is already in PPh item 03 of this template (Netto).');
        // only active salary items of the master
        $this->change('MIX', ['op' => 'add', 'items' => ['I09'], 'pph' => '03', 'part' => 'Netto'])->assertStatus(422)->assertJsonPath('errors.items.0', 'I09 is not an active salary item.');
        $this->change('MIX', ['op' => 'add', 'items' => ['X1'], 'pph' => '03', 'part' => 'Netto'])->assertStatus(422);
        // a PPh item of the list (01-07, 10) that is active in PPh Component
        $this->change('MIX', ['op' => 'add', 'items' => ['I01'], 'pph' => '15', 'part' => 'Netto'])->assertStatus(422);
        $this->change('MIX', ['op' => 'edit', 'items' => ['I03'], 'pph' => '05', 'part' => 'Netto'])->assertStatus(422)->assertJsonPath('errors.pph.0', 'This PPh item is not active in PPh Component.');

        // the basic salary to Gross Up of PPh item 07: BASIC in the Gross Up list
        $r = $this->change('MIX', ['op' => 'edit', 'items' => ['I01'], 'pph' => '07', 'part' => 'Gross Up'])->assertOk();
        $this->assertSame(['I01:07,I03:03,D98:03', 'BASIC'], [$r->json('data.pph_items'), $r->json('data.gu_comp')]);
        $this->assertSame(['07', 'Gross Up'], [collect($this->tpl('MIX')['rows'])->firstWhere('code', 'I01')['pph'], collect($this->tpl('MIX')['rows'])->firstWhere('code', 'I01')['part']]);

        $r = $this->change('MIX', ['op' => 'delete', 'items' => ['I01', 'I03']])->assertOk();
        $this->assertSame(['D98:03', ''], [$r->json('data.pph_items'), $r->json('data.gu_comp')]);
        // the last item out: the template taxes nothing (NONE), never "every item"
        $this->assertSame('NONE', $this->change('MIX', ['op' => 'delete', 'items' => ['D98']])->assertOk()->json('data.pph_items'));
        $this->change('MIX', ['op' => 'delete', 'items' => ['D98']])->assertStatus(422)->assertJsonPath('errors.items.0', 'D98 is not in this template.');
        $this->assertSame(4, DB::connection('hris')->table('audit_logs')->where('route', '/pph_template_items')->count());
    }

    public function test_netto_or_gross_up_follow_the_method_and_a_stale_version_is_refused(): void
    {
        $this->change('GR', ['op' => 'add', 'items' => ['I01'], 'pph' => '01', 'part' => 'Gross Up'])->assertStatus(422)->assertJsonPath('errors.part.0', 'This template is PPh Gross: its items are Netto. Only a PPh Mix template has Netto and Gross Up.');
        $t = $this->tpl('GR');
        $this->change('GR', ['op' => 'add', 'items' => ['I01'], 'pph' => '01', 'part' => 'Netto'])->assertOk()->assertJsonPath('data.pph_items', 'I01:01');
        $this->api('POST', 'masters/'.$t['id'].'/pph-items', ['op' => 'add', 'items' => ['I03'], 'pph' => '03', 'part' => 'Netto', 'version' => $t['version']])->assertStatus(409);
    }

    public function test_the_items_change_only_in_pph_items_and_the_salary_item_has_no_pph_component(): void
    {
        $t = $this->tpl('MIX');
        $row = DB::connection('hris')->table('master_records')->where('id', $t['id'])->first();
        $this->api('PUT', 'masters/'.$t['id'], ['version' => $row->version, 'status' => 'Active', 'data' => ['nama' => 'Mix', 'pph_items' => 'I01:01,I03:03']])
            ->assertStatus(422)->assertJsonPath('errors.pph_items.0', 'Change the salary items of a PPh Template in PPh Template · PPh Items.');
        // the other fields still change in PPh Template, the items stay
        $this->api('PUT', 'masters/'.$t['id'], ['version' => $row->version, 'status' => 'Active', 'data' => ['nama' => 'Mix 2', 'pph_items' => 'I01:01']])->assertOk();
        $this->assertSame('I01:01', $this->tpl('MIX')['rows'][0]['code'].':'.$this->tpl('MIX')['rows'][0]['pph']);

        // a new template starts without items
        $this->api('POST', 'masters', ['collection' => '/pph_template', 'data' => ['kode' => 'NEW', 'nama' => 'New', 'start_date' => '2027-01-01', 'metode' => 'PPh Mix', 'pph_items' => 'I01:01']])->assertStatus(422);
        $this->api('POST', 'masters', ['collection' => '/pph_template', 'data' => ['kode' => 'NEW', 'nama' => 'New', 'start_date' => '2027-01-01', 'metode' => 'PPh Mix']])->assertCreated();
        $this->assertSame([true, []], [$this->tpl('NEW')['none'], $this->tpl('NEW')['rows']]);

        // Salary Item: the PPh item is no field of the master anymore
        $i = DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->where('record_key', 'I03')->first();
        $this->api('PUT', 'masters/'.$i->id, ['version' => $i->version, 'status' => 'Active', 'data' => ['nama' => 'Item I03', 'kode_komponen_pph' => '07']])
            ->assertStatus(422)->assertJsonPath('errors.kode_komponen_pph.0', 'This field is not known.');
    }
}
