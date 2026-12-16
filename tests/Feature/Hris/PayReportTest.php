<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;

/**
 * Salary Payment, Payroll Report TER and Payroll Report Final one page at a time from the server, with the filters of
 * business group, company, payroll location and employment type (several values each) and the search of one employee
 * of the month (the user, 16-12-2026). All people and amounts in these tests are fictional.
 */
class PayReportTest extends HrisTestCase
{
    private function data(): void
    {
        $db = DB::connection('hris');
        $m = fn (string $c, string $k, array $d) => $db->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $d['nama'] ?? $k,
            'status' => 'Active', 'data' => json_encode(['kode' => $k] + $d), 'created_at' => HrisTime::now()]);
        $m('/group_bisnis', 'G1', ['nama' => 'Group One']);
        $m('/group_bisnis', 'G2', ['nama' => 'Group Two']);
        $m('/perusahaan', 'O01', ['nama' => 'Company One', 'kode_grup_bisnis' => 'G1']);
        $m('/perusahaan', 'K10', ['nama' => 'Company Ten', 'kode_grup_bisnis' => 'G1']);
        $m('/perusahaan', 'J26', ['nama' => 'Company Two', 'kode_grup_bisnis' => 'G2']);
        $m('/lokasi', 'KP01', ['nama' => 'Office']);
        $m('/lokasi', 'KP02', ['nama' => 'Site']);
        $m('/tipe_karyawan', 'PMN', ['nama' => 'Permanent']);
        $m('/tipe_karyawan', 'KON', ['nama' => 'Contract']);
        $now = HrisTime::now();
        $nov = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '', 'period' => '2026-11', 'status' => 'Paid', 'payment_date' => '2026-11-25',
            'nu_payment_date' => '2026-12-01', 'engine_version' => 'x', 'created_at' => $now]);
        // the Non Upah payment of the month, as the migration of the wage types keeps it (payroll_run_parts, the user 16-12-2026)
        $db->table('payroll_run_parts')->insert(['run_id' => $nov, 'wage_type' => 'NU', 'payment_date' => '2026-12-01', 'items' => '[]', 'created_at' => $now]);
        $oct = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => '', 'period' => '2026-10', 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => $now]);
        $pay = app(PayrollService::class);
        $vault = app(SalaryVault::class);
        $acct = app(SensitiveData::class)->seal('employee:bank_account', '1234567890');
        for ($i = 1; $i <= 31; $i++) {
            $no = sprintf('00%02d', $i);
            // 1-12 O01 KP01, 13-20 K10 KP02, 21-30 J26 KP01; the even ones are contract staff; 31 is paid in October only
            [$co, $loc] = $i <= 12 ? ['O01', 'KP01'] : ($i <= 20 ? ['K10', 'KP02'] : ['J26', 'KP01']);
            $type = $i % 2 ? 'PMN' : 'KON';
            $id = $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => "Person $no", 'employment_status' => 'Active', 'company_code' => $co, 'department_code' => 'D1',
                'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => $type, 'physical_location_code' => 'PHY', 'payroll_location_code' => 'KPX', 'join_date' => '2025-01-01',
                'created_at' => $now]);
            $db->table('employee_assignments')->insert(['employee_id' => $id, 'type' => 'KPP', 'code' => $i <= 15 ? 'K1' : 'K2', 'effective_from' => '2025-01-01', 'is_active' => true, 'created_at' => $now]);
            $totals = ['basic' => (string) (5000000 + $i * 1000), 'allow' => '200000', 'gross' => (string) (5200000 + $i * 1000), 'bruto' => (string) (5300000 + $i * 1000),
                'ptkp' => 'TK/0', 'cat' => 'A', 'rate' => '1.5', 'pph' => (string) (10000 + $i), 'dt' => $i === 5, 'kesE' => '50000', 'tkE' => (string) (100000 + $i), 'loan' => $i === 3 ? '250000' : '0',
                'thp' => (string) (4900000 + $i * 1000), 'comp' => [], 'tk' => [], 'loans' => []];
            foreach ($i === 31 ? [$oct] : [$nov, $oct] as $run) {
                foreach (['Posted', 'Replaced'] as $k => $status) {
                    $r = $db->table('payroll_results')->insertGetId(['run_id' => $run, 'employee_id' => $id, 'revision' => $k + 1, 'status' => $status, 'company_code' => $co,
                        // the physical location and today's payroll location of the employee differ: the reports take the payroll location of the month
                        'payroll_location_code' => $loc, 'physical_location_code' => 'PHY', 'employee_type_code' => $type, 'job_level_code' => 'C1', 'join_date' => '2025-01-01',
                        'totals_encrypted' => $pay->sealTotals($id, $totals), 'created_at' => $now]);
                    if ($run !== $nov || $status !== 'Posted') {
                        continue;
                    }
                    foreach ($i % 2 ? ['Upah'] : ['Upah', 'Non Upah'] as $s => $part) {
                        $db->table('payroll_payments')->insert(['run_id' => $run, 'result_id' => $r, 'sequence' => $s + 1, 'part' => $part, 'method' => 'Transfer', 'bank_code' => 'BCA',
                            'account_holder' => "Person $no", 'account_encrypted' => $acct['encrypted'], 'account_hash' => $acct['hash'],
                            'amount_encrypted' => $vault->seal(SalaryVault::purpose('payroll_payments.amount', $id), (string) ($part === 'Upah' ? 1000000 + $i : 500000 + $i)),
                            'status' => 'Paid', 'payment_date' => $part === 'Upah' ? '2026-11-25' : '2026-12-01', 'created_at' => $now]);
                    }
                }
            }
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function rep(string $menu, string $q, string $period = '2026-11'): array
    {
        return $this->api('GET', 'reports/pay?menu='.$menu.'&period='.$period.'&'.$q)->assertOk()->json('data');
    }

    public function test_ter_and_final_are_paged_with_the_totals_of_the_whole_filter(): void
    {
        $this->data();
        $meta = $this->api('GET', 'reports/pay?menu=/report_ter&meta=1')->assertOk()->json('data');
        $this->assertSame(['2026-11', '2026-10'], $meta['periods']);
        $this->assertSame('2026-11', $meta['period']);
        $this->assertArrayNotHasKey('rows', $meta);
        $pairs = $meta['pairs'];
        sort($pairs);
        $this->assertSame([['J26', 'KP01'], ['K10', 'KP02'], ['O01', 'KP01']], $pairs);

        $p1 = $this->rep('/report_ter', 'size=25');
        $p2 = $this->rep('/report_ter', 'size=25&page=2');
        $this->assertSame([30, 30, 2, 25, 5], [$p1['month'], $p1['total'], $p1['pages'], count($p1['rows']), count($p2['rows'])]);
        // the order of reports/payroll (the results), the Replaced revision left out
        $rows = array_merge($p1['rows'], $p2['rows']);
        $this->assertSame(['0001', '0030'], [$rows[0]['nik'], $rows[29]['nik']]);
        $this->assertSame(['TK/0', 'A', 5301000, 1.5, 10001], [$rows[0]['calc']['ptkp'], $rows[0]['calc']['cat'], $rows[0]['calc']['bruto'], $rows[0]['calc']['rate'], $rows[0]['calc']['pph']]);
        // the totals are the sum of the rows of every page, the same on each page
        $this->assertEquals(['bruto' => array_sum(array_map(fn ($r) => $r['calc']['bruto'], $rows)), 'pph' => array_sum(array_map(fn ($r) => $r['calc']['pph'], $rows))], $p1['totals']);
        $this->assertEquals($p1['totals'], $p2['totals']);

        // Final: BPJS = Kes + TK of the employee; PPh 21 borne by the government (employee 5) counts as 0
        $f = $this->rep('/report_final', 'size=100');
        $this->assertCount(30, $f['rows']);
        $sum = ['basic' => 0, 'allow' => 0, 'gross' => 0, 'bpjs' => 0, 'pph' => 0, 'loan' => 0, 'thp' => 0];
        foreach ($f['rows'] as $r) {
            $c = $r['calc'];
            foreach (['basic', 'allow', 'gross', 'loan', 'thp'] as $k) {
                $sum[$k] += $c[$k];
            }
            $sum['bpjs'] += $c['kesE'] + $c['tkE'];
            $sum['pph'] += $c['dt'] ? 0 : $c['pph'];
        }
        $this->assertEquals($sum, $f['totals']);
        $this->assertSame(250000, $f['totals']['loan']);
        $this->assertSame('Company One', $f['rows'][0]['nama_perusahaan']);

        $this->api('GET', 'reports/pay?menu=/report_ter&period=2026-11&size=10')->assertStatus(422);
        $this->api('GET', 'reports/pay?menu=/salary_slip&period=2026-11')->assertStatus(422);
        // Excel reads every row of the filter in pages of up to 5,000, written in the audit as Export
        $this->assertCount(30, $this->rep('/report_final', 'size=5000&export=1')['rows']);
        $this->assertSame(1, $this->audit('Export', 'Success'));
    }

    public function test_the_filters_take_several_values_and_one_employee_of_the_month(): void
    {
        $this->data();
        $n = fn (string $q) => $this->rep('/report_ter', 'size=100&'.$q)['total'];
        $this->assertSame(22, $n('cos=O01,J26'));
        // business group G1 = companies O01 and K10
        $this->assertSame(20, $n('bgs=G1'));
        $this->assertSame(30, $n('bgs=G1,G2'));
        $this->assertSame(8, $n('bgs=G1&locs=KP02'));
        $this->assertSame(22, $n('locs=KP01'));
        $this->assertSame(15, $n('types=KON'));
        $this->assertSame(15, $n('types=KON,PMN&locs=KP02,KP01&cos=O01,K10,J26&kpp=K1'));
        $this->assertSame(6, $n('cos=O01&types=PMN'));
        $this->assertSame(0, $n('cos=J26&locs=KP02'));
        // never the physical location nor today's payroll location of the employee (the user, 16-12-2026)
        $this->assertSame(0, $n('locs=PHY'));
        $this->assertSame(0, $n('locs=KPX'));
        $this->assertSame(0, $this->rep('/rpt_salary_payment', 'part=Upah&size=25&locs=PHY')['total']);
        $this->assertSame(8, $this->rep('/rpt_salary_payment', 'part=Upah&size=25&locs=KP02')['total']);
        $one = $this->rep('/report_ter', 'size=25&cos=O01&emp=0007');
        $this->assertSame([1, '0007'], [$one['total'], $one['rows'][0]['nik']]);
        $this->assertEquals(['bruto' => 5307000, 'pph' => 10007], $one['totals']);

        // the employee search: only the employees of the chosen month (31 is in October only), at most 20
        $s = fn (string $q, string $period = '2026-11', string $menu = '/report_ter') => array_column($this->rep($menu, 'suggest='.urlencode($q), $period), 'employee_no');
        $this->assertSame([], $s('0031'));
        $this->assertSame(['0031'], $s('0031', '2026-10'));
        $this->assertSame(['0030', '0031'], $s('Person 003', '2026-10'));
        $this->assertCount(20, $s('Person'));
        // and of the chosen filters
        $this->assertSame(['0021', '0022', '0023', '0024', '0025', '0026', '0027', '0028', '0029'], array_column($this->rep('/report_final', 'suggest=002&cos=J26'), 'employee_no'));
        $this->assertSame(['0016', '0018'], array_column($this->rep('/report_ter', 'suggest=001&kpp=K2&types=KON'), 'employee_no'));
        // Salary Payment: the employees of the payment part
        $this->assertSame(['0010', '0012'], array_column($this->rep('/rpt_salary_payment', 'part=Non%20Upah&suggest=001&cos=O01'), 'employee_no'));
    }

    public function test_salary_payment_pages_the_bank_file_of_the_part(): void
    {
        $this->data();
        $meta = $this->api('GET', 'reports/pay?menu=/rpt_salary_payment&meta=1')->assertOk()->json('data');
        // only the months with a confirmed payment
        $this->assertSame(['2026-11'], $meta['periods']);
        $u = $this->rep('/rpt_salary_payment', 'part=Upah&size=25');
        $this->assertSame([true, 30, 30, 2, 25], [$u['paid'], $u['month'], $u['total'], $u['pages'], count($u['rows'])]);
        $this->assertEquals(['amount' => 30 * 1000000 + 465], $u['totals']);
        $r = $u['rows'][0];
        $this->assertSame(['0001', '1234567890', 'Upah', 'O01', 'KP01'], [$r['employee_no'], $r['account'], $r['part'], $r['company_code'], $r['location_code']]);
        $u2 = $this->rep('/rpt_salary_payment', 'part=Upah&size=25&page=2');
        $this->assertEquals($u['totals']['amount'], array_sum(array_column(array_merge($u['rows'], $u2['rows']), 'amount')));

        $nu = $this->rep('/rpt_salary_payment', 'part=Non%20Upah&size=50');
        $this->assertSame(15, $nu['total']);
        $this->assertEquals(['amount' => 15 * 500000 + 240], $nu['totals']);
        $f = $this->rep('/rpt_salary_payment', 'part=Non%20Upah&size=50&bgs=G1&locs=KP02&types=KON');
        $this->assertSame(['0014', '0016', '0018', '0020'], array_column($f['rows'], 'employee_no'));
        $this->assertSame(['0007'], array_column($this->rep('/rpt_salary_payment', 'part=Upah&emp=0007')['rows'], 'employee_no'));
        // the same rows as the bank file of Monthly Salary
        $run = DB::connection('hris')->table('payroll_runs')->where('period', '2026-11')->value('id');
        $file = $this->api('GET', "payroll/runs/$run/bank-file?part=Non%20Upah")->assertOk()->json('data');
        $this->assertEquals($file, $this->rep('/rpt_salary_payment', 'part=Non%20Upah&size=5000&export=1')['rows']);

        // a month whose payment is not confirmed has no rows
        $oct = $this->rep('/rpt_salary_payment', 'part=Upah', '2026-10');
        $this->assertSame([false, 0, []], [$oct['paid'], $oct['total'], $oct['rows']]);
    }

    public function test_the_scope_and_the_rights(): void
    {
        $this->data();
        $g = $this->group('REP', 'Ordinary', ['/report_ter' => [], '/rpt_salary_payment' => []], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'J26']);
        $this->account('rep1', $g);
        $this->signIn('rep1')->assertOk();
        $d = $this->rep('/report_ter', 'size=25');
        $this->assertSame([10, 10], [$d['month'], $d['total']]);
        $this->assertSame([], $this->rep('/report_ter', 'suggest=0001'));
        $this->assertSame(0, $this->rep('/report_ter', 'emp=0001')['total']);
        $this->api('GET', 'reports/pay?menu=/report_final&period=2026-11')->assertStatus(403);
        // Salary Payment needs the Export button of Monthly Salary, as the bank file did
        $this->api('GET', 'reports/pay?menu=/rpt_salary_payment&period=2026-11')->assertStatus(403);

        $g2 = $this->group('PAY', 'Ordinary', ['/rpt_salary_payment' => [], '/payroll_process' => ['Export']]);
        $this->account('pay1', $g2);
        $this->signIn('pay1')->assertOk();
        $this->assertSame(30, $this->rep('/rpt_salary_payment', 'part=Upah')['total']);
        $this->api('GET', 'reports/pay?menu=/report_ter&period=2026-11')->assertStatus(403);
    }
}
