<?php

namespace Tests\Feature\Hris;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Transactions\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * UAT 11-12-2026: KPP, BU BPJS TK and BU BPJS Kesehatan are mapped by any combination of company, work location, payroll
 * location and job level; the PPh 21 template is the one that has the company as a member. All data is fictional.
 */
class UatMappingTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/perusahaan' => ['O01', 'J26'], '/lokasi' => ['KP01', 'OF01'], '/tingkat_jabatan' => ['C1', 'C2'], '/department' => ['D1'], '/posisi' => ['J1'],
            '/golongan' => ['C'], '/kpp' => ['KA', 'KB', 'KC']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, 'Name '.$k);
            }
        }
        $this->master('/npp_bpjs_tk', 'NT1', 'BU NT1', ['kode_perusahaan' => 'O01']);
        $this->master('/npp_bpjs_tk', 'NT2', 'BU NT2', ['kode_perusahaan' => 'J26']);
        $this->master('/npp_bpjs_kes', 'NK1', 'BU NK1', ['kode_perusahaan' => 'O01']);
        $this->master('/tipe_karyawan', 'PMN', 'Permanent', ['bulan' => 0]);
        $this->master('/pcn_type', 'P-Free', 'Free');
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function master(string $collection, string $key, string $name, array $data = [], string $status = 'Active'): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => $name, 'status' => $status, 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function setting(string $key, array $rows): void
    {
        $this->api('PUT', "settings/values/$key", ['version' => 0, 'value' => $rows])->assertOk();
    }

    private function stop(callable $f): string
    {
        try {
            $f();
        } catch (HrisStop $x) {
            return $x->getMessage();
        }
        $this->fail('Not refused.');
    }

    public function test_the_row_with_the_most_matching_dimensions_wins_and_the_payroll_location_counts(): void
    {
        $this->setting('kppMem', [
            ['kpp' => 'KA', 'co' => ['O01'], 'loc' => [], 'lvl' => []],                              // old row: no payroll location list
            ['kpp' => 'KB', 'co' => ['O01'], 'ploc' => ['OF01']],
            ['kpp' => 'KC', 'co' => ['O01'], 'loc' => ['KP01'], 'ploc' => ['OF01'], 'lvl' => ['C1']],
        ]);
        $e = ['company' => 'O01', 'location' => 'KP01', 'payroll_location' => 'OF01', 'level' => 'C1'];
        $this->assertSame('KC', Membership::resolve($e, ['KPP'])['KPP']);
        $this->assertSame('KB', Membership::resolve(['level' => 'C2'] + $e, ['KPP'])['KPP']);
        // another payroll location, or none (a caller that does not know it): the rows of a payroll location do not match
        $this->assertSame('KA', Membership::resolve(['payroll_location' => 'KP01'] + $e, ['KPP'])['KPP']);
        $this->assertSame('KA', Membership::resolve(['company' => 'O01', 'location' => 'KP01', 'level' => 'C1'], ['KPP'])['KPP']);
        $this->assertStringContainsString('payroll location OF01', $this->stop(fn () => Membership::resolve(['company' => 'J26'] + $e, ['KPP'])));
    }

    public function test_a_bu_bpjs_takes_any_combination_but_belongs_to_the_company_of_the_bu(): void
    {
        $this->setting('nppTkMem', [
            ['npp' => 'NT1', 'ploc' => ['OF01']],
            // more filled lists, but the BU is of another company
            ['npp' => 'NT2', 'co' => ['O01'], 'loc' => ['KP01'], 'ploc' => ['OF01'], 'lvl' => ['C1']],
        ]);
        $this->setting('nppKesMem', [['npp' => 'NK1', 'co' => ['O01'], 'loc' => ['KP01'], 'lvl' => ['C1']]]);
        $e = ['company' => 'O01', 'location' => 'KP01', 'payroll_location' => 'OF01', 'level' => 'C1'];
        $this->assertSame(['BPJS_EMPLOYMENT' => 'NT1', 'BPJS_HEALTH' => 'NK1'], Membership::resolve($e, ['BPJS_EMPLOYMENT', 'BPJS_HEALTH']));
        $this->stop(fn () => Membership::resolve(['payroll_location' => 'KP01'] + $e, ['BPJS_EMPLOYMENT']));
        $this->stop(fn () => Membership::resolve(['level' => 'C2'] + $e, ['BPJS_HEALTH']));
        // the settings keep the payroll location list
        $this->assertSame(['OF01'], $this->api('GET', 'settings/values?keys=nppTkMem')->assertOk()->json('data.nppTkMem.value.0.ploc'));
    }

    public function test_the_pph_template_is_the_one_that_has_the_company_as_a_member(): void
    {
        $this->assertStringContainsString('No PPh 21 template has company O01', $this->stop(fn () => Membership::pphTemplate('O01')));
        $this->master('/pph_template', 'GEN', 'General', ['is_default' => 'Yes']);
        $this->master('/pph_template', 'GRP', 'Group', ['companies' => 'O01,J26']);
        $this->assertSame('GRP', Membership::pphTemplate('O01'));
        $this->assertSame('GRP', Membership::pphTemplate('J26'));
        // an inactive template does not count; a company in two templates is refused
        $this->master('/pph_template', 'OLD', 'Old', ['companies' => 'O01'], 'Inactive');
        $this->assertSame('GRP', Membership::pphTemplate('O01'));
        $this->master('/pph_template', 'TWO', 'Two', ['companies' => 'O01']);
        $this->assertStringContainsString('more than one PPh 21 template (GRP, TWO)', $this->stop(fn () => Membership::pphTemplate('O01')));
        // an employee who does not use it: a C&B Diary exception PPh 21 Template (the old name PPh Template stays readable)
        $o = \App\Services\Hris\Payroll\CnbOverride::load([7, 8], [7 => [['type' => 'PPh 21 Template', 'value' => 'GEN', 'from' => '2026-11-01', 'to' => '2026-12-31']], 8 => [['type' => 'PPh Template', 'value' => 'GEN', 'from' => '2026-11-01']]]);
        $this->assertSame(['field' => 'code', 'value' => 'GEN', 'from' => '2026-11-01', 'to' => '2026-12-31'], $o[7]['PPH_TEMPLATE'][0]);
        $this->assertSame('GEN', $o[8]['PPH_TEMPLATE'][0]['value']);
        // the members are saved as company codes of the master
        $id = DB::connection('hris')->table('master_records')->where('collection', '/pph_template')->where('record_key', 'GEN')->value('id');
        $this->api('PUT', "masters/$id", ['version' => 0, 'status' => 'Active', 'data' => ['kode' => 'GEN', 'nama' => 'General', 'start_date' => '2026-01-01', 'metode' => 'PPh Gross', 'companies' => 'O01,XX9']])
            ->assertStatus(422);
    }

    public function test_template_members_by_company_location_and_type_come_first_as_the_old_hris(): void
    {
        $this->master('/pph_template', 'GRP', 'Group', ['companies' => 'O01']);
        // without member rows: the companies of the template, and no BPJS TK template from members
        $this->assertSame('GRP', Membership::pphTemplate('O01', 'KP01', 'PMN'));
        $this->assertNull(Membership::bpjsTkTemplate('O01', 'KP01', 'PMN'));
        $this->setting('pphTplMem', [['tpl' => 'UMUM', 'co' => ['O01'], 'loc' => ['KP01'], 'typ' => ['PMN']], ['tpl' => 'TRAINEE', 'co' => ['O01'], 'loc' => ['KP01'], 'typ' => ['TRN']]]);
        $this->setting('bpjsTkTplMem', [['tpl' => 'ESTATE', 'co' => ['O01'], 'loc' => [], 'typ' => []], ['tpl' => 'AVIATION', 'co' => ['O01'], 'loc' => ['KP01'], 'typ' => []]]);
        $this->assertSame('UMUM', Membership::pphTemplate('O01', 'KP01', 'PMN'));
        $this->assertSame('TRAINEE', Membership::pphTemplate('O01', 'KP01', 'TRN'));
        $this->assertStringContainsString('No PPh 21 template matches company O01, work location KP02', $this->stop(fn () => Membership::pphTemplate('O01', 'KP02', 'PMN')));
        // the row that matches the most parts wins; an empty list means any
        $this->assertSame('AVIATION', Membership::bpjsTkTemplate('O01', 'KP01', 'PMN'));
        $this->assertSame('ESTATE', Membership::bpjsTkTemplate('O01', 'KP09', 'CON'));
    }

    public function test_a_pcn_to_another_company_takes_the_pph_template_of_that_company_and_unpost_puts_it_back(): void
    {
        $this->master('/pph_template', 'TO1', 'Of O01', ['companies' => 'O01']);
        $this->master('/pph_template', 'TJ2', 'Of J26', ['companies' => 'J26']);
        $db = DB::connection('hris');
        $emp = $db->table('employees')->insertGetId(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'grade_code' => 'C',
            'join_date' => '2026-01-01', 'created_at' => HrisTime::now()]);
        $db->table('employee_assignments')->insert(['employee_id' => $emp, 'type' => 'PPH_TEMPLATE', 'code' => 'TO1', 'effective_from' => '2026-01-01', 'is_active' => true, 'created_at' => HrisTime::now()]);
        $pcn = fn (array $d, string $no = 'E1') => $this->api('POST', 'transactions', ['type' => '/employee_movement', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
            'data' => $d + ['tipe_pcn' => 'Free', 'tanggal_efektif' => '2026-11-15', 'tanggal_awal_lokasi_fisik' => '2026-11-15']]);
        $act = function (int $id, string $action, array $more = []) use ($db) {
            return $this->api('POST', "transactions/$id/$action", ['version' => (int) $db->table('transactions')->where('id', $id)->value('version')] + $more);
        };
        $now = fn () => $db->table('employee_assignments')->where('employee_id', $emp)->where('type', 'PPH_TEMPLATE')->where('is_active', true)
            ->where('effective_from', '<=', '2026-11-15')->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', '2026-11-15'))->orderByDesc('effective_from')->value('code');

        $id = $pcn(['after_company' => 'J26'])->assertStatus(201)->json('data.id');
        $act($id, 'approve')->assertOk();
        $act($id, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame('TJ2', $now());
        $this->assertSame('2026-11-14', $db->table('employee_assignments')->where('employee_id', $emp)->where('code', 'TO1')->value('effective_to'));
        $act($id, 'unpost', ['reason' => 'Wrong'])->assertOk();
        $this->assertSame('TO1', $now());

        // a company without a PPh 21 template: the approval is refused (another employee: E1 has an approved PCN waiting)
        $db->table('employees')->insert(['employee_no' => 'E2', 'full_name' => 'Person E2', 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'grade_code' => 'C',
            'join_date' => '2026-01-01', 'created_at' => HrisTime::now()]);
        $db->table('master_records')->where('collection', '/pph_template')->where('record_key', 'TJ2')->update(['status' => 'Inactive']);
        $r = $pcn(['after_company' => 'J26', 'tanggal_efektif' => '2026-11-20'], 'E2');
        // refused when it is saved, or else when it is approved
        ($r->status() === 201 ? $act($r->json('data.id'), 'approve') : $r)->assertStatus(422)->assertJsonPath('errors.after_company.0', 'No PPh 21 template has company J26 as a member. Add the company in PPh 21 Template › Members first.');
    }

    public function test_the_first_members_put_every_company_in_umum_and_the_others_get_a_cnb_diary_exception(): void
    {
        $this->master('/pph_template', 'UMUM', 'Umum');
        $this->master('/pph_template', 'EXPAT', 'Expat');
        $db = DB::connection('hris');
        $person = fn (string $no, string $tpl) => $db->table('employee_assignments')->insert(['type' => 'PPH_TEMPLATE', 'code' => $tpl, 'effective_from' => '2026-02-01', 'is_active' => true, 'created_at' => HrisTime::now(),
            'employee_id' => $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person', 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1', 'job_title_code' => 'J1',
                'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'grade_code' => 'C', 'join_date' => '2026-01-01', 'created_at' => HrisTime::now()])]);
        $person('E1', 'UMUM');
        $person('E2', 'EXPAT');
        $dir = sys_get_temp_dir().'/hris-test-backup-'.getmypid();
        $this->artisan('hris:pph-template-members', ['--dry' => true])->assertSuccessful();
        $this->assertSame(0, $db->table('module_records')->where('collection', '/cnb_exception')->count());
        $this->artisan('hris:pph-template-members', ['--backup' => $dir])->assertSuccessful();
        $this->assertSame('UMUM', Membership::pphTemplate('O01'));
        $this->assertSame('UMUM', Membership::pphTemplate('J26'));
        $o = \App\Services\Hris\Payroll\CnbOverride::load($db->table('employees')->pluck('id')->all());
        $e2 = (int) $db->table('employees')->where('employee_no', 'E2')->value('id');
        $this->assertSame([$e2], array_keys($o));
        $this->assertSame(['EXPAT', '2026-02-01'], [$o[$e2]['PPH_TEMPLATE'][0]['value'], $o[$e2]['PPH_TEMPLATE'][0]['from']]);
        $this->assertCount(1, glob($dir.'/pph-template-members-*.tsv'));
        $this->assertSame(1, $db->table('audit_logs')->where('detail', 'like', 'hris:pph-template-members%')->count());
        // again: nothing more
        $this->artisan('hris:pph-template-members', ['--backup' => $dir])->assertSuccessful();
        $this->assertSame(1, $db->table('module_records')->where('collection', '/cnb_exception')->count());
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }

    public function test_the_minimum_wage_is_found_by_the_code_or_the_name_of_the_city(): void
    {
        // a location with the name of the city (as 3388 had for Pekanbaru and Balikpapan) and one with its code
        $this->master('/lokasi', 'PKU1', 'Office', ['kode_kota' => 'Pekanbaru']);
        $this->master('/lokasi', 'PKU2', 'Mill', ['kode_kota' => 'PEKANBARU']);
        $this->master('/lokasi', 'NONE', 'Site', ['kode_kota' => '']);
        $this->master('/umr', 'PEKANBARU|2026', 'UMR', ['kode_kota' => 'PEKANBARU', 'start_date' => '2026-01-01', 'upah' => '3500000']);
        $d = app(\App\Services\Hris\Payroll\PayrollData::class);
        $d->load([], '2026');
        $this->assertSame('3500000', \App\Services\Hris\Payroll\Q::text($d->minimumWage('PKU1', '2026-12')));
        $this->assertSame('3500000', \App\Services\Hris\Payroll\Q::text($d->minimumWage('PKU2', '2026-12')));
        $this->assertSame('0', \App\Services\Hris\Payroll\Q::text($d->minimumWage('NONE', '2026-12')));
    }
}
