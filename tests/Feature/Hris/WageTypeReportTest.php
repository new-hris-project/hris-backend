<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use Illuminate\Support\Facades\DB;

/**
 * The payroll reports per wage type (the user, 16-12-2026): Payroll Recap & Detail, Fund Request and Employee Movement.
 * All people and amounts in these tests are fictional.
 */
class WageTypeReportTest extends HrisTestCase
{
    private array $ids = [];

    private function data(): void
    {
        $db = DB::connection('hris');
        $m = fn (string $c, string $k, array $d) => $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $d['nama'] ?? $k,
            'status' => 'Active', 'data' => json_encode(['kode' => $k] + $d), 'created_at' => HrisTime::now()]);
        foreach ([['FIN', 'Basic Salary', 10], ['JAM', 'Jamsostek', 40], ['DTA', 'Pot Pajak', 130], ['JSD', 'Pot Jamstk', 140], ['I08', 'Biaya Lokasi Gross', 190]] as [$k, $n, $o]) {
            $m('/group_komponen_gaji', $k, ['nama' => $n, 'rpt_order' => (string) $o]);
        }
        foreach ([['I01', 'Basic Salary', 'Income', 'Upah', 'FIN'], ['I56', 'JKK JKM', 'Income', 'Upah', 'JAM'], ['D03', 'JHT', 'Deduction', 'Upah', 'JSD'],
            ['D04', 'PPh-21', 'Deduction', 'Upah', 'DTA'], ['D05', 'Pot. JKK JKM', 'Deduction', 'Upah', 'JSD'], ['I08', 'Biaya Lokasi', 'Income', 'Non Upah', 'I08'],
            ['I92', 'Add. Biaya Lokasi', 'Income', 'Non Upah', 'I08'], ['D97', 'Pot. Biaya Lokasi', 'Deduction', 'Non Upah', 'I08'], ['I30', 'Insentif Kinerja', 'Income', 'IK', '']] as [$k, $n, $iod, $t, $g]) {
            $m('/komponen_gaji', $k, ['nama' => $n, 'iod' => $iod, 'type' => $t, 'kode_grup_komponen_gaji' => $g]);
        }
        $m('/group_bisnis', 'G1', ['nama' => 'Group One']);
        $m('/group_bisnis', 'G2', ['nama' => 'Group Two']);
        $m('/lokasi_group', 'R1', ['nama' => 'Region One']);
        $m('/lokasi_group', 'R2', ['nama' => 'Region Two']);
        $m('/perusahaan', 'O01', ['nama' => 'Company One', 'kode_grup_bisnis' => 'G1']);
        $m('/perusahaan', 'J26', ['nama' => 'Company Two', 'kode_grup_bisnis' => 'G2']);
        $m('/lokasi', 'KP01', ['nama' => 'Office', 'kode_lokasi_grup' => 'R1']);
        $m('/lokasi', 'KP02', ['nama' => 'Site', 'kode_lokasi_grup' => 'R2']);
        $m('/pcn_type', 'PCN011', ['nama' => 'Transfer Company']);
        $runs = [];
        foreach (['2026-10', '2026-11'] as $p) {
            $runs[$p] = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '', 'period' => $p, 'status' => 'Paid', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        }
        // [no, company/location per month (null = not paid), basic Oct, basic Nov, comp of Nov, join, resign]
        $people = [
            ['E01', ['O01', 'KP01'], ['O01', 'KP01'], 5000000, 5500000, [], '2020-01-01', null],
            ['E02', ['O01', 'KP02'], ['O01', 'KP02'], 6000000, 6000000, [['I08', '200000'], ['D97', '-50000']], '2020-01-01', null],
            ['E03', ['O01', 'KP01'], ['J26', 'KP01'], 7000000, 7000000, [], '2020-01-01', null],
            ['E04', null, ['J26', 'KP01'], 0, 4000000, [], '2026-11-10', null],
            ['E05', ['O01', 'KP01'], null, 4500000, 0, [], '2019-01-01', '2026-10-31'],
            ['E06', ['J26', 'KP01'], ['J26', 'KP01'], 3000000, 3000000, [['I30', '300000']], '2020-01-01', null],
        ];
        for ($i = 1; $i <= 26; $i++) {
            $people[] = [sprintf('F%02d', $i), ['O01', 'KP01'], ['O01', 'KP01'], 3000000 + $i, 3000000 + $i, [], '2021-01-01', null];
        }
        foreach ($people as [$no, $oct, $nov, $bo, $bn, $comp, $join, $resign]) {
            $now = $nov ?? $oct;
            $id = $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => "Person $no", 'employment_status' => $nov ? 'Active' : 'Inactive', 'company_code' => $now[0],
                'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => $now[1],
                'payroll_location_code' => $now[1], 'join_date' => $join, 'resign_date' => $resign, 'created_at' => HrisTime::now()]);
            $this->ids[$no] = $id;
            foreach (['2026-10' => [$oct, $bo, $no === 'E02' ? [['I08', '200000'], ['D97', '-50000']] : []], '2026-11' => [$nov, $bn, $comp]] as $p => [$at, $basic, $c]) {
                if (! $at) {
                    continue;
                }
                $totals = ['basic' => (string) $basic, 'comp' => $c, 'gross' => (string) $basic, 'pph' => '0', 'dt' => false, 'kesE' => '0', 'kesC' => '0',
                    'tk' => ['jkk' => '0', 'jkm' => '0', 'jhtE' => '0', 'jpE' => '0', 'jhtC' => '0', 'jpC' => '0'], 'loan' => '0', 'loans' => []];
                $db->table('payroll_results')->insert(['run_id' => $runs[$p], 'employee_id' => $id, 'revision' => 1, 'status' => 'Posted', 'company_code' => $at[0], 'payroll_location_code' => $at[1],
                    'job_level_code' => 'C1', 'join_date' => $join, 'resign_date' => $resign, 'totals_encrypted' => app(PayrollService::class)->sealTotals($id, $totals), 'created_at' => HrisTime::now()]);
            }
        }
        $t = fn (string $no, string $type, string $date, array $data) => $db->table('transactions')->insert(['type' => $type, 'employee_id' => $this->ids[$no], 'transaction_date' => $date,
            'effective_date' => $date, 'status' => 'Posted', 'data' => json_encode($data), 'created_at' => HrisTime::now()]);
        $t('E01', '/trn_personal_salary', '2026-11-01', ['deskripsi' => 'x']);
        $t('E03', '/employee_movement', '2026-11-01', ['tipe_pcn' => 'PCN011']);
        // outside the two months: not an Action
        $t('E06', '/trn_personal_salary', '2026-08-01', ['deskripsi' => 'x']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function rep(string $q): array
    {
        return $this->api('GET', 'reports/wage-type?period=2026-11&'.$q)->assertOk()->json('data');
    }

    /** the type code of a name (the Wage Type master or its stand-in) */
    private function type(string $name): string
    {
        $types = $this->rep('menu=/rpt_wage_recap&meta=1')['types'];
        foreach ($types as $t) {
            if ($t['nama'] === $name) {
                return $t['kode'];
            }
        }
        $this->fail("no type $name");
    }

    public function test_recap_and_detail_columns_by_item_group_filters_and_totals_of_all_pages(): void
    {
        $this->data();
        $meta = $this->rep('menu=/rpt_wage_recap&meta=1');
        $this->assertSame(['Upah', 'Non Upah', 'Insentif Kinerja'], array_column($meta['types'], 'nama'));
        $this->assertSame(['G1', 'G2'], array_column($meta['business'], 'kode'));
        $upah = $this->type('Upah');
        $p1 = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$upah.'&size=25&page=1');
        // every active group of the type, in the Report Order; deduction groups apart
        $this->assertSame(['FIN', 'JAM'], array_column($p1['inc'], 0));
        $this->assertSame(['DTA', 'JSD'], array_column($p1['ded'], 0));
        $this->assertSame([31, 31, 2, 25], [$p1['employees'], $p1['total'], $p1['pages'], count($p1['rows'])]);
        $p2 = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$upah.'&size=25&page=2');
        $sum = array_fill(0, count($p1['totals']), 0);
        foreach (array_merge($p1['rows'], $p2['rows']) as $r) {
            foreach ($r['line'] as $i => $v) {
                $sum[$i] += $v;
            }
        }
        $this->assertEquals($p1['totals'], $sum);
        $basics = 5500000 + 6000000 + 7000000 + 4000000 + 3000000 + array_sum(array_map(fn ($i) => 3000000 + $i, range(1, 26)));
        $this->assertEquals($basics, $p1['totals'][0]);
        // the recap has the same totals; one row per company and payroll location
        $rk = $this->rep('menu=/rpt_wage_recap&tab=rekap&type='.$upah.'&size=25');
        $this->assertSame([['J26', 'KP01'], ['O01', 'KP01'], ['O01', 'KP02']], array_map(fn ($r) => [$r['co'], $r['loc']], $rk['rows']));
        $this->assertEquals($p1['totals'], $rk['totals']);
        // another order works inside the groups: the subtotals per company and location stay (the user, 16-12-2026)
        $base = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$upah.'&size=100');
        $subs = fn (array $rows) => array_values(array_filter(array_map(fn ($r) => $r['subC'] ? [$r['co'], $r['subC']] : null, $rows)));
        foreach (['sort=thp&dir=desc', 'sort=nama&dir=asc', 'sort=nik&dir=desc'] as $o) {
            $d = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$upah.'&size=100&'.$o);
            $this->assertSame(31, count($d['rows']), $o);
            $this->assertEquals($subs($base['rows']), $subs($d['rows']), $o);
            $this->assertSame(3, count(array_filter(array_column($d['rows'], 'subL'))), $o);
            $this->assertEquals($base['totals'], $d['totals'], $o);
        }
        $t = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$upah.'&size=100&sort=thp&dir=desc')['rows'];
        foreach ($t as $k => $r) {
            // THP (the last amount) goes down inside every location
            if ($k > 0 && ! $r['newL']) {
                $this->assertLessThanOrEqual(end($t[$k - 1]['line']), end($r['line']));
            }
        }
        // Excel: Recap and Detail of what the search typed on Detail shows
        $one = $base['rows'][0]['nik'];
        $xd = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$upah.'&size=5000&export=1&qby=detail&q='.$one);
        $xr = $this->rep('menu=/rpt_wage_recap&tab=rekap&type='.$upah.'&size=5000&export=1&qby=detail&q='.$one);
        $this->assertSame([1, 1, 1], [$xd['matched'], $xr['matched'], $xr['rows'][0]['n']]);
        $this->assertEquals($xd['totals'], $xr['totals']);
        // Business Group and Region
        $g = $this->rep('menu=/rpt_wage_recap&tab=rekap&type='.$upah.'&grp=G1&size=25');
        $this->assertSame(['O01'], array_values(array_unique(array_column($g['rows'], 'co'))));
        $r = $this->rep('menu=/rpt_wage_recap&tab=rekap&type='.$upah.'&reg=R2&size=25');
        $this->assertSame([['O01', 'KP02']], array_map(fn ($x) => [$x['co'], $x['loc']], $r['rows']));
        // Non Upah: the I08 group is I08 + I92 - D97 in one income column; IK is its own type
        $nu = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$this->type('Non Upah').'&size=25');
        $this->assertSame(['I08'], array_column($nu['inc'], 0));
        $this->assertSame([], $nu['ded']);
        $this->assertEquals([150000, 150000, 150000], $nu['totals']);
        $this->assertSame(1, $nu['employees']);
        $ik = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$this->type('Insentif Kinerja').'&size=25');
        $this->assertSame(['i:I30'], array_column($ik['inc'], 0));
        $this->assertEquals([300000, 300000, 300000], $ik['totals']);
        $this->api('GET', 'reports/wage-type?menu=/rpt_wage_recap&period=2026-11&type=XX')->assertStatus(422);
        $this->api('GET', 'reports/wage-type?menu=/rpt_wage_recap&period=2026-11&size=10')->assertStatus(422);
        $this->assertSame(1, DB::connection('hris')->table('audit_logs')->where('route', '/rpt_wage_recap')->where('record', 'like', '2026-11 % detail page 1 of 2%')->count());
    }

    public function test_fund_request_per_section_with_last_month(): void
    {
        $this->data();
        $d = $this->rep('menu=/rpt_fund_request&type='.$this->type('Upah'));
        $this->assertSame('2026-10', $d['last']);
        $this->assertSame(['sec', 'co', 'tot', 'sec', 'co', 'tot', 'gtot', 'sec', 'co', 'tot'], array_column($d['rows'], 'kind'));
        $this->assertSame(['G1 Region One', 'G1 Region Two', 'G2 Region One'], array_column(array_values(array_filter($d['rows'], fn ($r) => $r['kind'] === 'sec')), 'label'));
        $o01 = $d['rows'][1];
        // O01 KP01: Oct = E01, E03, E05 + 26; Nov = E01 + 26
        $this->assertSame(['O01', 29, 27], [$o01['co'], $o01['bl'][0], $o01['bi'][0]]);
        $this->assertSame(-2, $o01['d'][0]);
        $this->assertEquals(5500000 - 5000000 - 7000000 - 4500000, $o01['d'][1]);
        $hc = fn (string $k) => array_sum(array_map(fn ($r) => $r[$k][0], array_filter($d['rows'], fn ($r) => $r['kind'] === 'co')));
        $this->assertSame([$hc('bl'), $hc('bi')], [$d['total']['bl'][0], $d['total']['bi'][0]]);
        $this->assertSame([31, 31], [$d['total']['bl'][0], $d['total']['bi'][0]]);
        // a business group filter keeps its sections only
        $g = $this->rep('menu=/rpt_fund_request&grp=G2&type='.$this->type('Upah'));
        $this->assertSame(['G2 Region One'], array_column(array_values(array_filter($g['rows'], fn ($r) => $r['kind'] === 'sec')), 'label'));
    }

    public function test_employee_movement_rows_explain_the_change_of_each_company(): void
    {
        $this->data();
        $meta = $this->api('GET', 'reports/employee-movement?meta=1')->assertOk()->json('data');
        $this->assertSame(['i:I01', 'g:I08'], $meta['default_items']);
        $d = $this->api('GET', 'reports/employee-movement?period=2026-11&size=25')->assertOk()->json('data');
        $this->assertSame(['Basic Salary', 'Biaya Lokasi Gross'], array_column($d['columns'], 'label'));
        $rows = array_values(array_filter($d['rows'], fn ($r) => empty($r['empty'])));
        $by = [];
        foreach ($rows as $r) {
            $by[$r['co'].' '.$r['nik']] = $r;
        }
        $this->assertEqualsCanonicalizing(['J26 E03', 'J26 E04', 'O01 E01', 'O01 E03', 'O01 E05'], array_keys($by));
        $this->assertSame(5, $d['employees']);
        $this->assertSame(['Salary Change', '2026-11-01'], [$by['O01 E01']['action'], $by['O01 E01']['eff']]);
        $this->assertEquals([500000, 0], $by['O01 E01']['diff']);
        // a transfer of company: a row in both companies
        $this->assertSame(['Transfer Company', ['O01', 'J26']], [$by['O01 E03']['action'], $by['O01 E03']['pt']]);
        $this->assertEquals([-7000000, 0], $by['O01 E03']['diff']);
        $this->assertEquals([7000000, 0], $by['J26 E03']['diff']);
        // a hire and a leaver without their transaction: by the join and the end date
        $this->assertSame(['New Hire', 'Not paid last month'], [$by['J26 E04']['action'], $by['J26 E04']['note']]);
        $this->assertSame(['Termination', 'Not paid this month'], [$by['O01 E05']['action'], $by['O01 E05']['note']]);
        // per company: the differences of the rows = the change of the company, nothing unexplained
        foreach (array_filter($d['rows'], fn ($r) => $r['subC'] !== null) as $r) {
            $s = $r['subC'];
            $this->assertEquals($s['change'], $s['rowsDiff']);
            $this->assertEquals([0, 0], $s['rest']);
        }
        $this->assertEquals($d['total']['change'], $d['total']['rowsDiff']);
        $this->assertEquals(5500000 + 7000000 + 4000000 + 3000000 - 5000000 - 7000000 - 4500000 - 3000000, $d['total']['change'][0]);
        // EM Recap: per company and Action
        $rc = $this->api('GET', 'reports/employee-movement?period=2026-11&tab=recap')->assertOk()->json('data');
        $o = collect($rc['companies'])->firstWhere('co', 'O01');
        $this->assertSame([['Salary Change', 1], ['Termination', 1], ['Transfer Company', 1]], array_map(fn ($a) => [$a['action'], $a['n']], $o['actions']));
        $this->assertSame(3, $o['n']);
        // other items: the I08 group alone, and a region filter
        $b = $this->api('GET', 'reports/employee-movement?period=2026-11&items=g:I08&size=25')->assertOk()->json('data');
        $this->assertSame(0, $b['employees']);
        $r = $this->api('GET', 'reports/employee-movement?period=2026-11&reg=R2&size=25')->assertOk()->json('data');
        $this->assertSame(0, $r['employees']);
        $this->api('GET', 'reports/employee-movement?period=2026-11&items=i:ZZZ')->assertStatus(422);
    }

    public function test_the_right_of_the_old_menu_and_the_scope(): void
    {
        $this->data();
        $g = $this->group('REP', 'Ordinary', ['/rpt_upah' => []], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'J26']);
        $this->account('rep1', $g);
        $this->signIn('rep1')->assertOk();
        $d = $this->rep('menu=/rpt_wage_recap&tab=detail&type='.$this->type('Upah').'&size=25');
        $this->assertSame(['J26'], array_values(array_unique(array_column($d['rows'], 'co'))));
        $this->api('GET', 'reports/employee-movement?period=2026-11&size=25')->assertOk();
        $this->account('none1', $this->group('NONE', 'Ordinary', ['/salary_slip' => []]));
        $this->signIn('none1')->assertOk();
        $this->api('GET', 'reports/wage-type?menu=/rpt_fund_request&period=2026-11')->assertStatus(403);
    }
}
