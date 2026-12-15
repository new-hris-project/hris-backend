<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\CnbOverride;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Server uploads through the forms (the user, 15-12-2026): Personal Data Center, BPJS TK and BPJS Kesehatan Membership,
 * Employee Bank Account, C&B Diary and PPh-21 Income Master. A good file is saved through the form (Personal Data Change
 * or Open, waiting for approval); one bad row refuses the whole file with its sheet, row and column; without the Upload
 * button of the menu the template and the upload are refused. All people, numbers and amounts are fictional.
 */
class UploadImportTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            '/bpjs_tk' => ['TK1' => 'Template TK One'], '/npp_bpjs_tk' => ['NPP1' => 'NPP One'],
            '/bpjs_kesehatan' => ['KS1' => 'Template Kes One', 'KS2' => 'Template Kes Two'], '/npp_bpjs_kes' => ['BU1' => 'BU One'], '/bpjs_kes_reason' => ['R1' => 'Other insurance'],
            '/bank' => ['B01' => 'Bank One'], '/bank_account_type' => ['TAB' => 'Tabungan', 'CASH' => 'Cash'],
            '/kpp' => ['K1' => 'KPP One', 'K2' => 'KPP Two'], '/komponen_pph' => ['01' => 'Gaji', '03' => 'Tunjangan'],
            '/family_relation' => ['SPS' => 'Spouse', 'CHD' => 'Child'],
        ] as $collection => $rows) {
            foreach ($rows as $key => $name) {
                DB::connection('hris')->table('master_records')->insert(['collection' => $collection, 'record_key' => $key, 'name' => $name, 'status' => 'Active',
                    'data' => json_encode(['nama' => $name]), 'created_at' => HrisTime::now()]);
            }
        }
        DB::connection('hris')->table('master_records')->insert(['collection' => '/komponen_gaji', 'record_key' => 'I12', 'name' => 'Allowance', 'status' => 'Active',
            'data' => json_encode(['nama' => 'Allowance', 'metode' => 'Items by Criteria']), 'created_at' => HrisTime::now()]);
        foreach (['E1', 'E2'] as $no) {
            $this->person($no);
            DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $this->id($no), 'type' => 'KPP', 'code' => 'K1', 'is_active' => true,
                'effective_from' => '2020-01-01', 'created_at' => HrisTime::now()]);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function id(string $no): int
    {
        return (int) DB::connection('hris')->table('employees')->where('employee_no', $no)->value('id');
    }

    /** @param  array<string, array<int, array>>  $sheets  sheet => [row number => values] */
    private function upload(string $target, array $sheets)
    {
        $body = [];
        foreach ($sheets as $name => $rows) {
            foreach ($rows as $n => $values) {
                $body[$name][] = ['row' => $n, 'values' => $values];
            }
        }

        return $this->api('POST', "uploads/$target", ['sheets' => $body]);
    }

    private function changes(): int
    {
        return DB::connection('hris')->table('personal_data_changes')->count();
    }

    public function test_bpjs_tk_upload_saves_every_row_as_a_personal_data_change_and_a_bad_row_saves_nothing(): void
    {
        $t = $this->api('GET', 'uploads/bpjs-tk/template')->assertOk();
        $this->assertSame(['employee_no', 'is_member', 'code', 'registration_code', 'member_no', 'effective_from', 'effective_to'], array_column($t->json('data.sheets.0.columns'), 'key'));
        $this->assertContains(['TK1', 'Template TK One'], collect($t->json('data.lists'))->firstWhere('master', '/bpjs_tk')['rows']);

        $good = [2 => ['employee_no' => 'E1', 'is_member' => 'yes', 'code' => 'Template TK One', 'registration_code' => 'NPP1', 'member_no' => '12345678901', 'effective_from' => '01-02-2026'],
            3 => ['employee_no' => 'E2', 'is_member' => 'Yes', 'code' => 'TK1', 'registration_code' => 'NPP One', 'effective_from' => '2026-03-01']];
        // one bad row: an unknown employee, a date that is not a date, an unknown template; nothing is saved
        $bad = $this->upload('bpjs-tk', ['Upload' => $good + [4 => ['employee_no' => 'E9', 'is_member' => 'Yes', 'effective_from' => '01-01-2026'],
            5 => ['employee_no' => 'E1', 'is_member' => 'Yes', 'code' => 'NOPE', 'registration_code' => 'NPP1', 'effective_from' => '31-02-2026']]])
            ->assertStatus(422)->assertJsonPath('code', 'UPLOAD_REFUSED');
        $p = collect($bad->json('problems'));
        $this->assertSame([4, 'Employee ID', 'Employee E9 is not found.'], [$p[0]['row'], $p[0]['column'], $p[0]['message']]);
        $this->assertSame('Start of Membership', $p->firstWhere('row', 5)['column']);
        $this->assertSame(0, $this->changes());
        $this->assertSame(0, DB::connection('hris')->table('employee_assignments')->where('type', 'BPJS_EMPLOYMENT')->count());

        $this->upload('bpjs-tk', ['Upload' => $good])->assertOk()->assertJsonPath('data.saved', 2);
        // as the form: Personal Data Changes waiting for approval, the membership itself only after posting
        $this->assertSame(2, DB::connection('hris')->table('personal_data_changes')->where('status', 'Open')->count());
        $this->assertSame(0, DB::connection('hris')->table('employee_assignments')->where('type', 'BPJS_EMPLOYMENT')->count());
        $this->assertSame(1, DB::connection('hris')->table('audit_logs')->where('action', 'Upload')->where('route', '/employee_bpjs_tk')->count());
    }

    public function test_bpjs_kesehatan_and_bank_account_run_the_rules_of_their_forms(): void
    {
        // the form: not a member needs the reason; a member has no reason
        $this->upload('bpjs-kes', ['Upload' => [2 => ['employee_no' => 'E1', 'is_member' => 'No', 'code' => 'KS1', 'effective_from' => '01-01-2026']]])
            ->assertStatus(422)->assertJsonPath('problems.0.column', 'Reason when not a member');
        $this->upload('bpjs-kes', ['Upload' => [2 => ['employee_no' => 'E1', 'is_member' => 'No', 'code' => 'KS1', 'effective_from' => '01-01-2026', 'reason_code' => 'Other insurance'],
            3 => ['employee_no' => 'E2', 'is_member' => 'Yes', 'code' => 'KS1', 'registration_code' => 'BU1', 'member_no' => '0001234567890', 'effective_from' => '01-01-2026']]])->assertOk();
        $this->assertSame(2, $this->changes());

        // a savings account needs bank, number and holder (rule of the server form)
        $this->upload('bank', ['Upload' => [2 => ['employee_no' => 'E1', 'account_type' => 'TAB', 'effective_from' => '01-01-2026']]])
            ->assertStatus(422)->assertJsonPath('code', 'UPLOAD_REFUSED');
        $this->upload('bank', ['Upload' => [2 => ['employee_no' => 'E1', 'bank_code' => 'Bank One', 'account' => '1234567890', 'account_holder' => 'Person E1', 'account_type' => 'TAB', 'effective_from' => '01-01-2026']]])
            ->assertOk();
        // the bank account of E1 is added to the waiting Personal Data Change of E1
        $this->assertSame(2, $this->changes());
        $this->assertSame(0, DB::connection('hris')->table('employee_bank_accounts')->count());
    }

    public function test_cnb_diary_upload_reason_is_required_and_overlaps_are_refused(): void
    {
        $row = ['employee_no' => 'E1', 'type' => 'fixed amount', 'code' => 'I12', 'amount' => '250,000', 'from' => '01-11-2026', 'to' => '31-12-2026', 'reason' => 'Site work'];
        // Reason is mandatory (the user, 15-12-2026): in the upload and in the form
        $this->upload('cnb-diary', ['Upload' => [2 => ['reason' => ''] + $row]])->assertStatus(422)->assertJsonPath('problems.0.column', 'Reason');
        $this->api('POST', 'modules/records', ['collection' => '/cnb_exception', 'request_id' => (string) Str::uuid(), 'employee_no' => 'E1',
            'data' => array_diff_key(['type' => 'Fixed amount', 'amount' => '250000', 'from' => '2026-11-01'] + $row, ['employee_no' => 1, 'reason' => 1])])
            ->assertStatus(422)->assertJsonValidationErrors(['reason']);
        // the new type BPJS Kesehatan Template takes a value of its master, by code or name
        $kes = ['employee_no' => 'E1', 'type' => 'BPJS Kesehatan Template', 'value' => 'Template Kes Two', 'from' => '01-03-2026', 'to' => '30-04-2026', 'reason' => 'Other site'];
        $this->upload('cnb-diary', ['Upload' => [2 => $row, 3 => $kes, 4 => ['employee_no' => 'E2', 'type' => 'KPP', 'value' => 'K2', 'from' => '01-01-2026', 'reason' => 'Site']]])
            ->assertOk()->assertJsonPath('data.saved', 3);
        $recs = DB::connection('hris')->table('module_records')->where('collection', '/cnb_exception')->get();
        $this->assertSame(['Open'], $recs->pluck('status')->unique()->values()->all());
        $f = $recs->map(fn ($r) => app(\App\Services\Hris\ModuleStore::class)->fields($r))->keyBy('type');
        $this->assertSame(['KS2', '250000', 'K2'], [$f['BPJS Kesehatan Template']['value'], $f['Fixed amount']['amount'], $f['KPP']['value']]);
        // the same type that overlaps: the old row must be ended first
        $p = $this->upload('cnb-diary', ['Upload' => [7 => ['from' => '01-04-2026', 'to' => ''] + $kes]])->assertStatus(422)->json('problems.0');
        $this->assertSame([7, 'From'], [$p['row'], $p['column']]);
        $this->assertStringEndsWith('End that record first: set its To before the From of this one, or cancel it.', $p['message']);
    }

    public function test_bpjs_kesehatan_template_exception_replaces_the_template_in_its_months(): void
    {
        $ex = CnbOverride::load([7], [7 => [['type' => 'BPJS Kesehatan Template', 'value' => 'KS2', 'from' => '2026-03-10', 'to' => '2026-04-02']]]);
        $this->assertSame([['field' => 'code', 'value' => 'KS2', 'from' => '2026-03-01', 'to' => '2026-04-30']], $ex[7]['BPJS_HEALTH']);
        $rows = CnbOverride::apply([['code' => 'KS1', 'npp' => 'BU1', 'from' => '2026-01-01', 'to' => null]], $ex[7]['BPJS_HEALTH'], 'from', ['code' => 'code', 'registration_code' => 'npp']);
        $this->assertSame([['2026-01-01', 'KS1'], ['2026-03-01', 'KS2'], ['2026-05-01', 'KS1']], array_map(fn ($r) => [$r['from'], $r['code']], $rows));
        // the payroll reads it from an Active C&B Diary row
        $e = $this->id('E1');
        DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $e, 'type' => 'BPJS_HEALTH', 'code' => 'KS1', 'registration_code' => 'BU1', 'is_member' => true,
            'effective_from' => '2026-01-01', 'created_at' => HrisTime::now()]);
        $r = $this->api('POST', 'modules/records', ['collection' => '/cnb_exception', 'request_id' => (string) Str::uuid(), 'employee_no' => 'E1',
            'data' => ['type' => 'BPJS Kesehatan Template', 'value' => 'KS2', 'from' => '2026-03-01', 'to' => '2026-04-30', 'reason' => 'Other site']])->assertStatus(201)->json('data');
        DB::connection('hris')->table('module_records')->where('id', $r['id'])->update(['status' => 'Active']);
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load([$e], '2026');
        $this->assertSame(['KS1', 'KS2', 'KS2', 'KS1'], array_map(fn ($p) => $data->assigned($e, 'BPJS_HEALTH', $p), ['2026-02', '2026-03', '2026-04', '2026-05']));
    }

    public function test_pph_income_upload_makes_one_open_record_per_employee_and_year(): void
    {
        $rows = [2 => ['employee_no' => 'E1', 'year' => '2026', 'month' => '1', 'method' => 'netto', 'item' => '01', 'amount' => '5000000', 'reason' => 'Before go-live'],
            3 => ['employee_no' => 'E1', 'year' => '2026', 'month' => '2', 'method' => 'Netto', 'item' => 'Gaji', 'amount' => '5000000', 'kpp' => 'KPP Two']];
        // the same cell twice, and an amount with decimals (the form takes whole amounts): nothing is saved
        $this->upload('pph-income', ['Upload' => $rows + [4 => ['month' => '2'] + $rows[3]]])->assertStatus(422)->assertJsonPath('problems.0.row', 4);
        $this->upload('pph-income', ['Upload' => [2 => ['amount' => '10.5'] + $rows[2]]])->assertStatus(422)->assertJsonPath('code', 'UPLOAD_REFUSED');
        $this->assertSame(0, DB::connection('hris')->table('module_records')->where('collection', '/pph_income_monthly')->count());
        $this->upload('pph-income', ['Upload' => $rows])->assertOk()->assertJsonPath('data.saved', 1);
        $one = $this->api('GET', 'pph/income/one?employee=E1&year=2026')->assertOk()->json('data.record');
        $this->assertSame(['Open', 'K2'], [$one['status'], $one['kpps']['02']]);
        $this->assertSame([5000000, 5000000], array_slice($one['netto']['01'], 0, 2));
    }

    public function test_personal_data_center_upload_is_one_personal_data_change_per_employee(): void
    {
        // the fields that the form of the employee always needs
        foreach (['/status_pernikahan' => 'K', '/agama' => 'ISL'] as $c => $k) {
            DB::connection('hris')->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $k, 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
        }
        DB::connection('hris')->table('employees')->update(['gender' => 'Male', 'birth_date' => '1990-01-01', 'marital_status_code' => 'K', 'religion_code' => 'ISL']);
        $sheets = ['Contact & Address' => [2 => ['employee_no' => 'E1', 'phone_1' => '081234567890', 'physical.tinggi' => '170']],
            'Family' => [2 => ['employee_no' => 'E1', 'rel' => 'Spouse', 'nama' => 'Family One', 'jk' => 'female', 'tgl' => '01-05-1990']]];
        // a family member without a name: the whole file is refused, with the sheet and column
        $p = $this->upload('pdc', $sheets + ['Emergency Contact' => [2 => ['employee_no' => 'E2', 'nama' => '', 'telp' => '12']]])->assertStatus(422)->json('problems');
        $this->assertSame(['Emergency Contact', 2, 'Name'], [$p[0]['sheet'], $p[0]['row'], $p[0]['column']]);
        $this->upload('pdc', ['Contact & Address' => [2 => ['employee_no' => 'E1', 'phone_1' => '12']]])->assertStatus(422)->assertJsonPath('problems.0.column', 'Phone 1');
        $this->assertSame(0, $this->changes());
        $this->upload('pdc', $sheets)->assertOk()->assertJsonPath('data.saved', 1);
        $this->assertSame(1, $this->changes());
        // nothing changes before the approval
        $this->assertSame(0, DB::connection('hris')->table('employee_details')->where('employee_id', $this->id('E1'))->count());
    }

    public function test_no_upload_button_no_template_and_no_upload(): void
    {
        $this->account('clerk', $this->group('CLK', 'Ordinary', ['/employee_bpjs_tk' => ['Add', 'Edit'], '/cnb_exception' => ['Add'], '/personal_data_center' => ['Edit', 'Upload']]));
        $this->signIn('clerk')->assertOk();
        $this->api('GET', 'uploads/bpjs-tk/template')->assertStatus(403);
        $this->upload('bpjs-tk', ['Upload' => [2 => ['employee_no' => 'E1', 'is_member' => 'Yes', 'effective_from' => '01-01-2026']]])->assertStatus(403);
        $this->upload('cnb-diary', ['Upload' => [2 => ['employee_no' => 'E1']]])->assertStatus(403);
        $this->api('GET', 'uploads/pdc/template')->assertOk();
        $this->api('GET', 'uploads/nothing/template')->assertStatus(404);
        $this->assertSame(0, $this->changes());
        $this->upload('tp-ik-rate', ['Upload' => [2 => ['employee_no' => 'E1', 'period' => '2026-11', 'tp_rate' => '1', 'ik_rate' => '1']]])->assertStatus(403);
    }

    public function test_performance_allowance_rate_exceptions_upload_runs_the_rules_of_the_form(): void
    {
        $this->assertSame(['employee_no', 'period', 'tp_rate', 'ik_rate'], array_column($this->api('GET', 'uploads/tp-ik-rate/template')->assertOk()->json('data.sheets.0.columns'), 'key'));
        $rows = [2 => ['employee_no' => 'E1', 'period' => '11-2026', 'tp_rate' => '2.5', 'ik_rate' => '1'], 3 => ['employee_no' => 'E2', 'period' => '2026-12', 'tp_rate' => '3', 'ik_rate' => '0']];
        // the same employee and month twice (rule of the form), and a rate that is not a number: nothing is saved
        $p = collect($this->upload('tp-ik-rate', ['Upload' => $rows + [4 => ['period' => '2026-11'] + $rows[2], 5 => ['ik_rate' => 'abc'] + $rows[3]]])->assertStatus(422)->json('problems'));
        $this->assertSame([[4, 'Period (yyyy-mm)'], [5, 'IK Rate (%)']], $p->map(fn ($x) => [$x['row'], $x['column']])->all());
        $this->assertSame(0, DB::connection('hris')->table('module_records')->where('collection', '/tp_ik_rate')->count());
        $this->upload('tp-ik-rate', ['Upload' => $rows])->assertOk()->assertJsonPath('data.saved', 2);
        $recs = DB::connection('hris')->table('module_records')->where('collection', '/tp_ik_rate')->get();
        $this->assertSame(['Open'], $recs->pluck('status')->unique()->values()->all());
        $this->assertSame(['2026-11', '2026-12'], $recs->map(fn ($r) => app(\App\Services\Hris\ModuleStore::class)->fields($r)['period'])->sort()->values()->all());
    }
}
