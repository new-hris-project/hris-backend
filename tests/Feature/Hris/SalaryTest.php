<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SalaryStore;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** All people, amounts and keys in these tests are fictional. */
class SalaryTest extends HrisTestCase
{
    private function fails(callable $work): void
    {
        try {
            $work();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('salary', strtolower($e->getMessage()));

            return;
        }
        $this->fail('The value was opened.');
    }

    /** an employee with a posted loan, an income record and a salary by criteria; every amount starts with 7319 */
    private function data(): int
    {
        $id = DB::connection('hris')->table('employees')->insertGetId([
            'employee_no' => 'E1', 'full_name' => 'Person', 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1', 'job_title_code' => 'J1',
            'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2026-01-01', 'created_at' => HrisTime::now(),
        ]);
        $this->salary($id, '7319000.5');
        foreach ([['/tipe_pinjaman', 'L01', '{}'], ['/komponen_gaji', 'I12', '{"metode":"Editable"}']] as [$c, $k, $d]) {
            DB::connection('hris')->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $k, 'data' => $d, 'created_at' => HrisTime::now()]);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $add = fn (string $type, array $data) => $this->api('POST', 'transactions', ['type' => $type, 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(), 'data' => $data])->assertStatus(201)->json('data.id');
        $loan = $add('/employee_loan', ['loan_type' => 'L01', 'effective_date' => '2026-11-01', 'total' => '73190000.75', 'tenor' => '10', 'amount_per_month' => '7319000.07']);
        $this->api('PUT', "transactions/$loan", ['version' => 1, 'data' => ['total' => '73191111']])->assertOk()->assertJsonPath('data.data.amount_per_month', '7319111');
        $this->api('POST', "transactions/$loan/approve", ['version' => 2])->assertOk();
        $this->api('POST', "transactions/$loan/post", ['version' => 3])->assertOk()->assertJsonPath('data.data.total', '73191111');
        $oid = $add('/ScreenSalaryAdjustment', ['periode' => '2026-11', 'kode_komponen_gaji' => 'I12', 'upah' => '7319222.25']);
        $this->api('GET', "transactions/$oid")->assertJsonPath('data.lines.0.amount', '7319222.25')->assertJsonPath('data.data.upah', '7319222.25');
        $l = DB::connection('hris')->table('employee_loans')->first();
        $vault = app(SalaryVault::class);
        // the installment is always the loan / tenor rounded down (UAT 09-12 and 10-12-2026)
        $this->assertSame(['73191111', '7319111'], [$vault->open("employee_loans.principal_amount|$id", $l->principal_amount_encrypted), $vault->open("employee_loans.installment_amount|$id", $l->installment_amount_encrypted)]);
        DB::connection('hris')->table('employee_loan_changes')->insert(['loan_id' => $l->id, 'type' => 'Payment', 'change_date' => '2026-12-01',
            'amount_encrypted' => $vault->seal("employee_loan_changes.amount|$id", '73195'), 'created_at' => HrisTime::now()]);
        $m = $this->api('POST', 'masters', ['collection' => '/kriteria_gaji', 'data' => ['kode' => 'I12', 'start_date' => '2026-01-01', 'kriteria' => 'C1', 'amounts' => '{"C1":7319333}']])->assertStatus(201);
        $this->assertSame('{"C1":7319333}', $m->json('data.data.amounts'));
        $this->api('PUT', 'masters/'.$m->json('data.id'), ['version' => 1, 'status' => 'Active', 'data' => ['prorate' => 'Yes']])->assertOk()->assertJsonPath('data.data.amounts', '{"C1":7319333}');

        return $id;
    }

    public function test_an_amount_is_exact_and_only_opens_for_its_own_employee(): void
    {
        $v = app(SalaryVault::class);
        foreach (['0', '0.00', '5', '-5.25', '441979.1666666667', '9999999999999999.99', str_repeat('x', 63), str_repeat('é', 500)] as $x) {
            $this->assertSame($x, $v->open('a|1', $v->seal('a|1', $x)));
        }
        $this->assertSame([null, null, null], [$v->seal('a|1', null), $v->seal('a|1', ''), $v->open('a|1', null)]);
        $one = $v->seal('a|1', '1');
        $this->assertNotSame($one, $v->seal('a|1', '1'));
        $this->assertSame(strlen($one), strlen($v->seal('a|1', '9999999999999999.99')));
        $raw = base64_decode(explode(':', $one)[2]);
        $raw[40] = chr(ord($raw[40]) ^ 1);
        foreach ([['a|2', $one], ['b|1', $one], ['a|1', ''], ['a|1', '5000'], ['a|1', substr($one, 0, 12).base64_encode($raw)], ['a|1', substr($one, 0, 30)]] as [$purpose, $bad]) {
            $this->fails(fn () => $v->open($purpose, $bad));
        }
        $data = ['upah' => 1.5, 'name' => 'x', 'empty' => '', 'lines' => [['amount' => '7'], ['amount' => null]], 'amounts' => ['C1' => 3]];
        $sealed = $v->sealJson($data, 'p', ['upah', 'amount', 'amounts', 'empty']);
        $this->assertSame($data, $v->openJson($sealed, 'p'));
        $this->assertSame(['upah' => '••••', 'name' => 'x', 'empty' => '', 'lines' => [['amount' => '••••'], ['amount' => null]], 'amounts' => '••••'], $v->maskJson($sealed));
        $this->fails(fn () => $v->openJson($sealed, 'other'));
        foreach ([base64_encode(random_bytes(32)), '', base64_encode('short')] as $key) {
            config(['hris.salary_key' => $key]);
            $this->fails(fn () => $v->open('a|1', $one));
        }
    }

    public function test_every_money_field_of_a_transaction_is_encrypted(): void
    {
        $schema = app(SchemaService::class);
        foreach (array_keys(config('hris_transactions')) as $type) {
            foreach ($schema->transaction($type)['fields'] as $k => $f) {
                if ($f['type'] === 'money') {
                    $this->assertContains($k, app(SalaryVault::class)->names($type), "$type $k");
                }
            }
        }
        $this->assertSame([], app(SalaryVault::class)->names('/umr'));
        $this->assertContains('amounts', app(SalaryVault::class)->names('/kriteria_gaji'));
    }

    public function test_no_amount_can_be_read_in_any_table(): void
    {
        $this->data();
        $db = DB::connection('hris');
        $found = [];
        foreach (array_map(fn ($r) => array_values((array) $r)[0], DB::connection('hris_owner')->select('SHOW TABLES')) as $table) {
            foreach (DB::connection('hris_owner')->table($table)->get() as $row) {
                foreach ((array) $row as $column => $value) {
                    // the hash chain of the audit can contain any digits by chance
                    if (in_array($column, ['row_hash', 'previous_hash'], true)) {
                        continue;
                    }
                    // an encrypted text can contain any digits by chance
                    if (str_contains(preg_replace('/s1:[0-9a-f]{8}:[A-Za-z0-9+\/=]+/', '', (string) $value), '7319')) {
                        $found[] = "$table.$column";
                    }
                }
            }
        }
        $this->assertSame([], $found);
        $this->assertGreaterThan(10, app(SalaryStore::class)->check($db));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_salary_change_form_gets_the_items_by_criteria_only_with_access(): void
    {
        $this->data();
        DB::connection('hris')->table('master_records')->insert(['collection' => '/komponen_gaji', 'record_key' => 'I13', 'name' => 'I13', 'data' => '{"metode":"Criteria"}', 'created_at' => HrisTime::now()]);
        $m = $this->api('POST', 'masters', ['collection' => '/kriteria_gaji', 'data' => ['kode' => 'I13', 'start_date' => '2026-01-01', 'kriteria' => 'Job Level', 'amounts' => '[{"v":["C1"],"upah":"7319444"},{"v":["D1"],"upah":"7319555"}]']]);
        $m->assertStatus(201);
        $this->api('PUT', 'masters/'.$m->json('data.id'), ['version' => 1, 'status' => 'Active', 'data' => []])->assertOk();
        $this->api('GET', 'payroll/criteria?employee_no=E1&date=2026-12-01')->assertOk()->assertJsonPath('data.items.I13', '7319444')->assertJsonPath('data.new.I13', '7319444');
        // a promotion not posted yet: the current salary reads the old level, the new salary the new one
        DB::connection('hris')->table('transactions')->insert(['type' => '/employee_movement', 'employee_id' => DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('id'),
            'company_code' => 'O01', 'transaction_date' => '2026-12-01', 'effective_date' => '2026-12-01', 'status' => 'Approved', 'is_historical' => false, 'data' => '{"after_level":"D1"}', 'created_at' => HrisTime::now()]);
        $this->api('GET', 'payroll/criteria?employee_no=E1&date=2026-12-01')->assertOk()->assertJsonPath('data.items.I13', '7319444')->assertJsonPath('data.new.I13', '7319555');
        $this->api('GET', 'payroll/criteria?employee_no=NOBODY&date=2026-12-01')->assertStatus(404);
        $this->account('auditor', $this->group('AUD', 'Ordinary', ['/audit_trail' => ['Export']]));
        $this->signIn('auditor')->assertOk();
        $this->assertStringNotContainsString('7319', $this->api('GET', 'payroll/criteria?employee_no=E1&date=2026-12-01')->assertStatus(403)->getContent());
    }

    public function test_a_criteria_reads_the_work_location_or_the_payroll_location_as_set(): void
    {
        $this->data();
        $db = DB::connection('hris');
        $db->table('employees')->where('employee_no', 'E1')->update(['physical_location_code' => 'KP01', 'payroll_location_code' => 'ST02']);
        foreach (['KP01' => 'HO', 'ST02' => 'SITE'] as $k => $g) {
            $db->table('master_records')->insert(['collection' => '/lokasi', 'record_key' => $k, 'name' => $k, 'data' => json_encode(['kode_lokasi_grup' => $g]), 'created_at' => HrisTime::now()]);
        }
        foreach (['I13', 'I14', 'I15'] as $c) {
            $db->table('master_records')->insert(['collection' => '/komponen_gaji', 'record_key' => $c, 'name' => $c, 'data' => '{"metode":"Criteria"}', 'created_at' => HrisTime::now()]);
        }
        $add = function (string $code, string $by, ?string $basis) {
            $m = $this->api('POST', 'masters', ['collection' => '/kriteria_gaji', 'data' => array_filter(['kode' => $code, 'start_date' => '2026-01-01', 'kriteria' => $by, 'lokasi_dasar' => $basis,
                'amounts' => $by === 'Location' ? '[{"v":["KP01"],"upah":"100"},{"v":["ST02"],"upah":"200"}]' : '[{"v":["HO"],"upah":"300"},{"v":["SITE"],"upah":"400"}]'])])->assertStatus(201);
            $this->api('PUT', 'masters/'.$m->json('data.id'), ['version' => 1, 'status' => 'Active', 'data' => []])->assertOk();
        };
        $add('I13', 'Location', null);
        $add('I14', 'Location', 'Payroll Location');
        $add('I15', 'Location Group', 'Payroll Location');
        $this->api('GET', 'payroll/criteria?employee_no=E1&date=2026-12-01')->assertOk()
            ->assertJsonPath('data.items.I13', '100')->assertJsonPath('data.items.I14', '200')->assertJsonPath('data.items.I15', '400');
        $this->api('POST', 'masters', ['collection' => '/kriteria_gaji', 'data' => ['kode' => 'I13', 'start_date' => '2026-02-01', 'kriteria' => 'Location', 'lokasi_dasar' => 'Home']])->assertStatus(422);
    }

    public function test_the_audit_shows_amounts_only_with_salary_access(): void
    {
        $this->data();
        $this->assertStringContainsString('73190000.75', $this->api('GET', 'audit-logs')->assertOk()->getContent());
        $this->account('auditor', $this->group('AUD', 'Ordinary', ['/audit_trail' => ['Export']]));
        $this->signIn('auditor')->assertOk();
        $text = $this->api('GET', 'audit-logs?limit=200')->assertOk()->getContent();
        $this->assertStringNotContainsString('7319', $text);
        $this->assertStringNotContainsString('s1:', $text);
        $this->assertStringContainsString('••••', json_encode(json_decode($text), JSON_UNESCAPED_UNICODE));
    }

    public function test_an_amount_copied_to_another_employee_is_an_error_without_details(): void
    {
        $id = $this->data();
        $db = DB::connection('hris');
        $other = (array) $db->table('employees')->where('id', $id)->first();
        $two = $db->table('employees')->insertGetId(array_merge(array_diff_key($other, ['id' => 1]), ['employee_no' => 'E2']));
        $this->api('GET', "employees/$id")->assertOk()->assertJsonPath('data.employee.base_salary', '7319000.5');
        $r = $this->api('GET', "employees/$two")->assertStatus(500);
        $this->assertStringNotContainsString('s1:', $r->getContent());
        $this->fails(fn () => app(SalaryStore::class)->check($db));
    }

    public function test_the_key_is_replaced_completely_or_not_at_all(): void
    {
        $id = $this->data();
        $db = DB::connection('hris');
        $store = app(SalaryStore::class);
        $old = config('hris.salary_key');
        $all = fn () => array_map(fn ($x) => $x['value'], iterator_to_array($store->all($db), false));
        $before = $all();
        config(['hris.salary_key' => base64_encode(random_bytes(32))]);
        $this->fails(fn () => $store->reseal());
        config(['hris.salary_old_keys' => $old]);
        // one changed amount stops everything, and nothing is replaced
        $good = $db->table('employees')->where('id', $id)->value('base_salary_encrypted');
        $loan = $db->table('employee_loans')->value('installment_amount_encrypted');
        $db->table('employee_loans')->update(['installment_amount_encrypted' => $good]);
        $this->fails(fn () => $store->reseal());
        $this->assertSame($good, $db->table('employees')->where('id', $id)->value('base_salary_encrypted'));
        $db->table('employee_loans')->update(['installment_amount_encrypted' => $loan]);
        $this->assertSame($before, $all());
        $this->assertSame(0, $this->artisanCode(['--reseal' => true]));
        $new = app(SalaryVault::class)->keyIds()[0];
        $n = 0;
        foreach ($store->all($db) as $x) {
            if ($x['table'] !== 'audit_logs' && preg_match_all('/s1:([0-9a-f]{8}):/', $x['value'], $m)) {
                $this->assertSame([$new], array_values(array_unique($m[1])), $x['table']);
                $n++;
            }
        }
        $this->assertGreaterThan(7, $n);
        $this->api('GET', "employees/$id")->assertOk()->assertJsonPath('data.employee.base_salary', '7319000.5');
        // only the audit still needs the old key
        $this->assertNull(app(AuditService::class)->verify()['problem']);
        config(['hris.salary_old_keys' => '']);
        $this->api('GET', "employees/$id")->assertOk();
        $this->fails(fn () => $store->check($db));
    }

    public function test_the_owner_of_the_key_can_export_the_amounts(): void
    {
        $this->data();
        $dir = sys_get_temp_dir().'/hris-'.bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            file_put_contents("$dir/key.txt", "Salary key\r\nHRIS_SALARY_KEY=".config('hris.salary_key')."\r\nHRIS_SALARY_OLD_KEYS=\r\n");
            file_put_contents("$dir/wrong.txt", 'HRIS_SALARY_KEY='.base64_encode(random_bytes(32)));
            $this->assertSame(1, $this->artisanCode(['--export' => "$dir/a.csv"]));
            $this->assertSame(1, $this->artisanCode(['--key-file' => "$dir/wrong.txt", '--export' => "$dir/a.csv"]));
            $this->assertFileDoesNotExist("$dir/a.csv");
            $this->assertSame(0, $this->artisanCode(['--key-file' => "$dir/key.txt", '--export' => "$dir/a.csv"]));
            $csv = file_get_contents("$dir/a.csv");
            foreach (['7319000.5', '73191111', '7319222.25', '7319333', 'E1'] as $x) {
                $this->assertStringContainsString($x, $csv);
            }
            $this->assertSame(1, $this->artisanCode(['--key-file' => "$dir/key.txt", '--export' => "$dir/a.csv"]), 'a file is never replaced');
            $this->assertSame($csv, file_get_contents("$dir/a.csv"));
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    private function artisanCode(array $options): int
    {
        $code = \Illuminate\Support\Facades\Artisan::call('hris:salary-keys', $options);
        $this->assertStringNotContainsString('7319', \Illuminate\Support\Facades\Artisan::output());

        return $code;
    }
}
