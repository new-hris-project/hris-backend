<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use Illuminate\Support\Facades\DB;

/**
 * Rekap & Detail Upah / Non Upah one page at a time from the server (the user, 15-12-2026). All people and amounts in
 * these tests are fictional.
 */
class WageReportTest extends HrisTestCase
{
    private function data(): void
    {
        $db = DB::connection('hris');
        $m = fn (string $c, string $k, array $d, string $status = 'Active') => $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $d['nama'] ?? $k,
            'status' => $status, 'data' => json_encode(['kode' => $k] + $d), 'created_at' => HrisTime::now()]);
        $m('/komponen_gaji', 'I01', ['nama' => 'Basic Salary', 'iod' => 'Income', 'type' => 'Upah']);
        $m('/komponen_gaji', 'I12', ['nama' => 'Tunjangan A', 'iod' => 'Income', 'type' => 'Upah']);
        $m('/komponen_gaji', 'I13', ['nama' => 'Insentif', 'iod' => 'Income', 'type' => 'Non Upah']);
        $m('/komponen_gaji', 'I56', ['nama' => 'JKK JKM', 'iod' => 'Income', 'type' => 'Upah']);
        $m('/komponen_gaji', 'D03', ['nama' => 'JHT', 'iod' => 'Deduction', 'type' => 'Upah']);
        $m('/komponen_gaji', 'D04', ['nama' => 'PPh-21', 'iod' => 'Deduction', 'type' => 'Upah']);
        $m('/komponen_gaji', 'D05', ['nama' => 'Pot. JKK JKM', 'iod' => 'Deduction', 'type' => 'Upah']);
        $m('/perusahaan', 'O01', ['nama' => 'Company One', 'kode_grup_bisnis' => 'G1']);
        $m('/perusahaan', 'J26', ['nama' => 'Company Two', 'kode_grup_bisnis' => 'G2']);
        $m('/lokasi', 'KP01', ['nama' => 'Office', 'kode_lokasi_grup' => 'R1']);
        $m('/lokasi', 'KP02', ['nama' => 'Site', 'kode_lokasi_grup' => 'R2']);
        $m('/report_category', 'CAT1', ['nama' => 'Group One', 'grp' => 'G1', 'reg' => '', 'jlg' => '']);
        $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '', 'period' => '2026-11', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        for ($i = 1; $i <= 30; $i++) {
            $no = sprintf('00%02d', $i);
            [$co, $loc] = $i <= 20 ? ['O01', $i <= 12 ? 'KP01' : 'KP02'] : ['J26', 'KP01'];
            $id = $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => "Person $no", 'employment_status' => 'Active', 'company_code' => $co, 'department_code' => 'D1',
                'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => $loc, 'payroll_location_code' => $loc, 'join_date' => '2025-01-01',
                'created_at' => HrisTime::now()]);
            $totals = ['basic' => (string) (5000000 + $i * 1000), 'comp' => [['I12', '200000'], ['I13', (string) ($i * 100)]], 'gross' => (string) (5200000 + $i * 1000), 'pph' => '1000', 'dt' => false,
                'kesE' => '0', 'kesC' => '0', 'tk' => ['jkk' => '28080', 'jkm' => '15600', 'jhtE' => '104000', 'jpE' => '0', 'jhtC' => '0', 'jpC' => '0'], 'loan' => '0', 'loans' => []];
            foreach (['Posted', 'Replaced'] as $k => $status) {
                $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $id, 'revision' => $k + 1, 'status' => $status, 'company_code' => $co, 'payroll_location_code' => $loc,
                    'job_level_code' => 'C1', 'join_date' => '2025-01-01', 'totals_encrypted' => app(PayrollService::class)->sealTotals($id, $totals), 'created_at' => HrisTime::now()]);
            }
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function wage(string $q): array
    {
        return $this->api('GET', 'reports/wage?menu=/rpt_upah&period=2026-11&'.$q)->assertOk()->json('data');
    }

    public function test_detail_is_paged_on_the_server_and_the_totals_are_of_the_whole_filter(): void
    {
        $this->data();
        $meta = $this->api('GET', 'reports/wage?menu=/rpt_upah&meta=1')->assertOk()->json('data');
        $this->assertSame(['2026-11'], $meta['periods']);
        $this->assertArrayNotHasKey('rows', $meta);

        $p1 = $this->wage('tab=detail&size=25');
        $this->assertSame([30, 30, 2, 25], [$p1['employees'], $p1['total'], $p1['pages'], count($p1['rows'])]);
        // the columns: the Upah components with an amount; Non Upah (I13) is not one of them
        $this->assertSame(['I01', 'I12', 'I56'], array_column($p1['inc'], 0));
        $this->assertSame(['D03', 'D04', 'D05'], array_column($p1['ded'], 0));
        $p2 = $this->wage('tab=detail&size=25&page=2');
        $this->assertCount(5, $p2['rows']);
        // the order of the report: company, location, Employee ID; subtotals where a group ends
        $rows = array_merge($p1['rows'], $p2['rows']);
        $this->assertSame(['J26', '0021'], [$rows[0]['co'], $rows[0]['nik']]);
        $this->assertSame(['O01', 'KP01', '0001'], [$rows[10]['co'], $rows[10]['loc'], $rows[10]['nik']]);
        $this->assertNotNull($rows[9]['subC']);
        $this->assertNotNull($rows[21]['subL']);
        $this->assertNull($rows[21]['subC']);
        // the total line is the sum of the rows of every page
        $sum = array_fill(0, count($p1['totals']), 0);
        foreach ($rows as $r) {
            foreach ($r['line'] as $k => $v) {
                $sum[$k] += $v;
            }
        }
        $this->assertEquals($p1['totals'], $sum);
        $this->assertEquals($p1['totals'], $p2['totals']);
        // I01 + I12 + I56 = total income; THP = income - deductions
        $r = $rows[10]['line'];
        $this->assertEquals([5001000, 200000, 43680, 5244680, 104000, 1000, 43680, 148680, 5096000], $r);

        $this->api('GET', 'reports/wage?menu=/rpt_upah&period=2026-11&tab=detail&size=10')->assertStatus(422);
        $this->api('GET', 'reports/wage?menu=/salary_slip&period=2026-11')->assertStatus(422);
    }

    public function test_search_sort_category_rekap_export_and_non_upah(): void
    {
        $this->data();
        $s = $this->wage('tab=detail&size=25&q=0007');
        $this->assertSame([30, 1, 1], [$s['employees'], $s['matched'], $s['total']]);
        $this->assertEquals($s['rows'][0]['line'], $s['totals']);
        $this->assertSame('0030', $this->wage('tab=detail&size=25&sort=nik&dir=desc')['rows'][0]['nik']);
        $this->assertSame('0021', $this->wage('tab=detail&size=25&sort=thp&dir=asc')['rows'][0]['nik']);

        // another order works inside the groups: the subtotals per company and location stay (the user, 16-12-2026)
        $grouped = $this->wage('tab=detail&size=100');
        foreach (['sort=nik&dir=desc', 'sort=nama&dir=asc', 'sort=thp&dir=desc', 'sort=group&dir=desc'] as $o) {
            $d = $this->wage('tab=detail&size=100&'.$o);
            $this->assertCount(30, $d['rows'], $o);
            $this->assertSame(3, count(array_filter(array_column($d['rows'], 'subL'))), $o);
            $this->assertSame(2, count(array_filter(array_column($d['rows'], 'subC'))), $o);
            $this->assertSame(3, count(array_filter(array_column($d['rows'], 'newL'))), $o);
            $this->assertEquals($grouped['totals'], $d['totals'], $o);
            $sub = array_values(array_filter(array_map(fn ($r) => $r['subC'] ? [$r['co'], $r['subC']] : null, $d['rows'])));
            usort($sub, fn ($a, $b) => strcmp($a[0], $b[0]));
            $this->assertEquals(array_values(array_filter(array_map(fn ($r) => $r['subC'] ? [$r['co'], $r['subC']] : null, $grouped['rows']))), $sub, $o);
        }
        $t = $this->wage('tab=detail&size=100&sort=thp&dir=desc')['rows'];
        $this->assertSame(['J26', 'KP01', '0030', 1], [$t[0]['co'], $t[0]['loc'], $t[0]['nik'], $t[0]['i']]);
        $this->assertSame(['O01', 'KP01', '0012'], [$t[10]['co'], $t[10]['loc'], $t[10]['nik']]);
        $this->assertNotNull($t[9]['subC']);
        $gd = $this->wage('tab=detail&size=100&sort=group&dir=desc')['rows'];
        $this->assertSame([['O01', 'KP02', '0020'], ['J26', 'KP01', '0021']], [[$gd[0]['co'], $gd[0]['loc'], $gd[0]['nik']], [$gd[29]['co'], $gd[29]['loc'], $gd[29]['nik']]]);
        $rt = $this->wage('tab=rekap&size=25&sort=thp&dir=desc')['rows'];
        $this->assertSame([['J26', 'KP01'], ['O01', 'KP01'], ['O01', 'KP02']], array_map(fn ($r) => [$r['co'], $r['loc']], $rt));
        $this->assertSame([true, false, true], [$rt[0]['subC'] !== null, $rt[1]['subC'] !== null, $rt[2]['subC'] !== null]);

        // Excel: Rekap and Detail of what the search shows (the search typed on Detail), every page of it
        $xd = $this->wage('tab=detail&size=5000&export=1&q=Person%20001&qby=detail');
        $xr = $this->wage('tab=rekap&size=5000&export=1&q=Person%20001&qby=detail');
        $this->assertSame([10, 10], [$xd['matched'], $xr['matched']]);
        $this->assertSame([['O01', 'KP01', 3], ['O01', 'KP02', 7]], array_map(fn ($r) => [$r['co'], $r['loc'], $r['n']], $xr['rows']));
        $this->assertEquals($xd['totals'], $xr['totals']);
        $this->assertSame(0, $this->wage('tab=rekap&size=25&q=Person%20001')['matched']);

        // the category: business group G1 = company O01 only
        $c = $this->wage('tab=detail&size=50&cat=CAT1');
        $this->assertSame([20, 'Group One'], [$c['employees'], $c['cat']['nama']]);

        // Rekap: one row per company and location, the same total
        $rk = $this->wage('tab=rekap&size=25');
        $this->assertSame([['J26', 'KP01', 10], ['O01', 'KP01', 12], ['O01', 'KP02', 8]], array_map(fn ($r) => [$r['co'], $r['loc'], $r['n']], $rk['rows']));
        $this->assertEquals($this->wage('tab=detail&size=25')['totals'], $rk['totals']);

        // Excel reads every row of the filter in pages of up to 5,000, written in the audit as Export
        $x = $this->wage('tab=detail&size=5000&export=1');
        $this->assertCount(30, $x['rows']);
        $this->assertSame(3, $this->audit('Export', 'Success'));

        $nu = $this->api('GET', 'reports/wage?menu=/rpt_nonupah&period=2026-11&tab=detail&size=100')->assertOk()->json('data');
        $this->assertSame([['I13', 'I13 - Insentif']], $nu['inc']);
        $this->assertSame([], $nu['ded']);
        $this->assertEquals([46500, 46500, 46500], $nu['totals']);
    }

    public function test_the_scope_and_the_menu_right(): void
    {
        $this->data();
        $g = $this->group('REP', 'Ordinary', ['/rpt_upah' => []], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'J26']);
        $this->account('rep1', $g);
        $this->signIn('rep1')->assertOk();
        $d = $this->wage('tab=detail&size=25');
        $this->assertSame(10, $d['employees']);
        $this->assertSame(['J26'], array_values(array_unique(array_column($d['rows'], 'co'))));
        $this->api('GET', 'reports/wage?menu=/rpt_nonupah&period=2026-11')->assertStatus(403);
    }
}
