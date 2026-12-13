<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q as QQ;
use App\Services\Hris\SalaryStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** Files, performance allowance rates, loan eliminations and statutory payments. All data in these tests is fictional. */
class PayrollSetupTest extends HrisTestCase
{
    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath(sys_get_temp_dir().'/hris-test-'.getmypid());
        $this->employee = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => 'E1', 'full_name' => 'Person', 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2025-01-01', 'created_at' => HrisTime::now()]);
        $this->salary($this->employee, '10000000');
        foreach (['/perusahaan' => ['O01'], '/tipe_pinjaman' => ['L01']] as $c => $keys) {
            foreach ($keys as $k) {
                $this->master($c, $k, []);
            }
        }
        $this->master('/komponen_gaji', 'D01', ['iod' => 'Deduction', 'sistem' => 'Loan']);
        $this->master('/komponen_gaji', 'I01', ['iod' => 'Income', 'metode' => 'Individual']);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(sys_get_temp_dir().'/hris-test-'.getmypid());
        parent::tearDown();
    }

    private function master(string $collection, string $key, array $data): void
    {
        DB::connection('hris')->table('master_records')->insert(['collection' => $collection, 'record_key' => $key, 'name' => $key, 'status' => 'Active', 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function scopedUser(string $menu, array $buttons, string $company): void
    {
        $g = $this->group('G'.$company, 'Ordinary', [$menu => $buttons], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => $company]);
        $this->account('u'.$company, $g);
        $this->signIn('u'.$company)->assertOk();
    }

    public function test_files_are_checked_encrypted_and_follow_the_rights_of_their_record(): void
    {
        $pdf = "%PDF-1.4\nRAHASIA-FICTIONAL\n%%EOF\n";
        $send = fn (string $content, string $name = 'a.pdf', array $more = []) => $this->api('POST', 'attachments',
            $more + ['owner_type' => 'employee', 'owner_id' => $this->employee, 'name' => $name, 'content' => base64_encode($content)]);
        $a = $send($pdf, '../../KTP Budi"<>.pdf')->assertStatus(201)->json('data');
        $this->assertSame(['.. .. KTP Budi .pdf', 'application/pdf', strlen($pdf)], [$a['name'], $a['mime_type'], $a['size']]);
        // the content counts, not the name
        $send('<?php echo 1;', 'a.pdf')->assertStatus(422);
        $send('<html><script>1</script></html>', 'a.png')->assertStatus(422);
        $send($pdf.str_repeat('x', 2 * 1024 * 1024))->assertStatus(422);
        $send('')->assertStatus(422);
        $this->api('POST', 'attachments', ['owner_type' => 'employee', 'owner_id' => $this->employee, 'name' => 'x', 'content' => '***'])->assertStatus(422);
        $send($pdf, 'a.pdf', ['owner_id' => 999999])->assertStatus(404);
        $files = File::files(storage_path('hris-files'));
        $this->assertCount(1, $files);
        $stored = (string) file_get_contents($files[0]->getPathname());
        $this->assertStringNotContainsString('RAHASIA', $stored.base64_decode($stored));
        $this->assertStringNotContainsString('Budi', json_encode(DB::connection('hris')->table('attachments')->get()).json_encode(DB::connection('hris')->table('audit_logs')->get()));
        $this->assertSame($pdf, base64_decode($this->api('GET', 'attachments/'.$a['id'])->assertOk()->json('data.content')));
        $this->assertSame(1, $this->audit('Open', 'Success'));
        app(SalaryStore::class)->check(DB::connection('hris'));
        // a changed file is not opened
        file_put_contents($files[0]->getPathname(), substr($stored, 0, -8).'AAAAAAA=');
        $this->api('GET', 'attachments/'.$a['id'])->assertStatus(500);
        file_put_contents($files[0]->getPathname(), $stored);

        $this->scopedUser('/personal_data_center', [], 'J26');
        $this->api('GET', 'attachments/'.$a['id'])->assertStatus(404);
        $this->api('GET', "attachments?owner_type=employee&owner_id={$this->employee}")->assertStatus(404);
        $this->scopedUser('/personal_data_center', [], 'O01');
        $this->api('GET', "attachments?owner_type=employee&owner_id={$this->employee}")->assertOk()->assertJsonCount(1, 'data');
        $send($pdf)->assertStatus(403);
        $this->api('POST', "attachments/{$a['id']}/remove", ['version' => 1])->assertStatus(403);
        $this->signIn('admin1')->assertOk();
        $this->api('POST', "attachments/{$a['id']}/remove", ['version' => 9])->assertStatus(409);
        $this->api('POST', "attachments/{$a['id']}/remove", ['version' => 1])->assertOk();
        $this->api('GET', 'attachments/'.$a['id'])->assertStatus(404);
        $this->assertFileExists($files[0]->getPathname());
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_a_rate_is_for_one_individual_salary_item_and_payroll_uses_it(): void
    {
        $this->master('/komponen_gaji', 'I31', ['metode' => 'Individual', 'variabel' => 'Yes']);
        $this->master('/komponen_gaji', 'I32', ['metode' => 'Individual']);
        $this->master('/komponen_gaji', 'I40', ['metode' => 'Items by Criteria']);
        $body = fn (string $item, array $more = []) => $more + ['year' => 2026, 'scope' => 'Company', 'code' => 'O01', 'item' => $item, 'rate' => array_fill(0, 12, '7.5')];
        // the basic salary and an item of another method are not chosen (the user, 04-12-2026)
        $this->api('POST', 'payroll/rates', $body('I01'))->assertStatus(422)->assertJson(['code' => 'ITEM']);
        $this->api('POST', 'payroll/rates', $body('I40'))->assertStatus(422)->assertJson(['code' => 'ITEM']);
        // only an item marked Variable takes a rate (the user, 05-12-2026)
        $this->api('POST', 'payroll/rates', $body('I32'))->assertStatus(422)->assertJson(['code' => 'ITEM']);
        $this->api('POST', 'payroll/rates', $body('I31', ['rate' => [1]]))->assertStatus(422);
        // a draft can be deleted; it was never used by payroll (the user, 05-12-2026)
        $d = $this->api('POST', 'payroll/rates', $body('I31', ['year' => 2030]))->assertOk()->json('data');
        $this->api('POST', "payroll/rates/{$d['id']}/delete", ['version' => $d['version']])->assertOk()->assertJsonPath('data.status', 'Deleted');
        $this->api('POST', "payroll/rates/{$d['id']}/delete", ['version' => $d['version']])->assertStatus(409);
        $this->api('POST', 'payroll/rates', $body('I31', ['year' => 2030]))->assertOk()->assertJsonPath('data.number', 1);
        $r = $this->api('POST', 'payroll/rates', $body('I31'))->assertOk()->assertJsonPath('data.item', 'I31')->assertJsonPath('data.rate.0', '7.5')->json('data');
        // an older rate of TP and IK together is another version line
        $this->api('POST', 'payroll/rates', ['year' => 2026, 'scope' => 'Company', 'code' => 'O01', 'tp' => array_fill(0, 12, 3), 'ik' => array_fill(0, 12, 4)])->assertOk()->assertJsonPath('data.number', 1);
        $this->api('POST', "payroll/rates/{$r['id']}/approve", ['version' => 1])->assertOk();
        $this->api('POST', "payroll/rates/{$r['id']}/delete", ['version' => 2])->assertStatus(409)->assertJson(['code' => 'STATUS']);
        $this->api('POST', "payroll/rates/{$r['id']}/post", ['version' => 2])->assertOk();
        $d = app(PayrollData::class)->load([$this->employee], '2026');
        $e = $d->employee($this->employee, '2026-11');
        $this->assertSame(['7.5', '0'], [QQ::text($d->allowanceRate($e, '2026-11', 'tp')), QQ::text($d->allowanceRate($e, '2026-11', 'ik'))]);
    }

    public function test_a_rate_is_a_draft_first_and_paid_months_do_not_change(): void
    {
        $body = fn (array $tp, array $more = []) => $more + ['year' => 2026, 'scope' => 'Company', 'code' => 'O01', 'tp' => $tp, 'ik' => array_fill(0, 12, 0)];
        $flat = array_fill(0, 12, 5);
        $this->api('POST', 'payroll/rates', $body($flat, ['code' => 'NONE']))->assertStatus(422);
        $this->api('POST', 'payroll/rates', $body([1]))->assertStatus(422);
        $codes = $this->together(array_fill(0, 3, ['payroll/rates', $body($flat)]));
        $this->assertSame([200, 409, 409], $codes);
        $r = $this->api('GET', 'payroll/rates')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['Draft', 1, '5'], [$r['status'], $r['number'], $r['tp'][0]]);
        // Save → Approve → Post; an approved rate is not changed (the user, 04-12-2026)
        $this->api('POST', "payroll/rates/{$r['id']}/post", ['version' => 1])->assertStatus(409);
        $this->api('POST', "payroll/rates/{$r['id']}/approve", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->api('POST', 'payroll/rates', $body($flat))->assertStatus(409);
        $this->api('POST', "payroll/rates/{$r['id']}/unapprove", ['version' => 2])->assertOk()->assertJsonPath('data.status', 'Draft');
        $this->api('POST', "payroll/rates/{$r['id']}/approve", ['version' => 3])->assertOk();
        $this->api('POST', "payroll/rates/{$r['id']}/post", ['version' => 4])->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->api('POST', "payroll/rates/{$r['id']}/post", ['version' => 5])->assertStatus(409);
        $run = DB::connection('hris')->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2026-10', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        DB::connection('hris')->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $this->employee, 'status' => 'Posted', 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        $new = $flat;
        $new[9] = 0;
        $d = $this->api('POST', 'payroll/rates', $body($new))->assertOk()->assertJsonPath('data.number', 2)->json('data');
        $this->api('POST', "payroll/rates/{$d['id']}/approve", ['version' => 1])->assertOk();
        $this->api('POST', "payroll/rates/{$d['id']}/post", ['version' => 2])->assertStatus(409)->assertJson(['code' => 'PAYROLL_PROCESSED', 'message' => 'The payroll of 2026-10 is already processed or posted and uses this rate. Unpost and ungenerate it in Payroll Process first, or keep the rate of the months up to 2026-10. Nothing was changed.']);
        $new = $flat;
        $new[10] = '-2.5';
        $this->api('POST', "payroll/rates/{$d['id']}/unapprove", ['version' => 2])->assertOk();
        $this->api('POST', 'payroll/rates', $body($new, ['version' => 3]))->assertOk()->assertJsonPath('data.tp.10', '-2.5');
        $this->api('POST', "payroll/rates/{$d['id']}/approve", ['version' => 4])->assertOk();
        $this->api('POST', "payroll/rates/{$d['id']}/post", ['version' => 5])->assertOk();
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    /** pen test 13-12-2026: a rate changes the payroll of its whole scope, so the user must have all of it */
    public function test_a_rate_follows_the_companies_of_the_data_access(): void
    {
        $this->master('/perusahaan', 'O02', []);
        $body = fn (string $scope, string $code = '') => ['year' => 2026, 'scope' => $scope, 'code' => $code, 'tp' => array_fill(0, 12, 5), 'ik' => array_fill(0, 12, 0)];
        $other = $this->api('POST', 'payroll/rates', $body('Company', 'O02'))->assertOk()->json('data');
        $this->scopedUser('/tp_rate_annual', ['Edit', 'Approve', 'Post', 'Delete'], 'O01');
        $this->api('POST', 'payroll/rates', $body('All employees'))->assertStatus(403);
        $this->api('POST', 'payroll/rates', $body('Company', 'O02'))->assertStatus(403);
        $this->api('POST', "payroll/rates/{$other['id']}/approve", ['version' => 1])->assertStatus(403);
        $this->api('POST', "payroll/rates/{$other['id']}/delete", ['version' => 1])->assertStatus(403);
        $mine = $this->api('POST', 'payroll/rates', $body('Company', 'O01'))->assertOk()->json('data');
        $this->api('POST', "payroll/rates/{$mine['id']}/approve", ['version' => 1])->assertOk();
        $this->api('POST', "payroll/rates/{$mine['id']}/post", ['version' => 2])->assertOk();
    }

    public function test_a_loan_is_eliminated_with_one_deduction_and_can_be_put_back(): void
    {
        $t = $this->api('POST', 'transactions', ['type' => '/employee_loan', 'employee_no' => 'E1', 'request_id' => (string) Str::uuid(),
            'data' => ['loan_type' => 'L01', 'handover_date' => '2026-08-01', 'effective_date' => '2026-09-01', 'total' => '7319000', 'tenor' => '10', 'amount_per_month' => '731900']])->assertStatus(201)->json('data.id');
        foreach (['approve' => 1, 'post' => 2] as $action => $version) {
            $this->api('POST', "transactions/$t/$action", ['version' => $version])->assertOk();
        }
        $loan = fn (string $p) => $this->api('GET', "payroll/loans?period=$p")->assertOk()->json('data.0');
        $this->assertSame(['7319000', '5855200', '0'], array_map(fn ($p) => $loan($p)['outstanding'], ['2026-08', '2026-10', '2027-06']));
        $id = $loan('2026-10')['id'];
        $body = ['version' => 1, 'date' => '2026-11-10', 'type' => 'Deduct from salary (one time)', 'reason' => 'Lunas'];
        $this->api('POST', "payroll/loans/$id/eliminate", ['date' => '2026-08-01'] + $body)->assertStatus(409);
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ["payroll/loans/$id/eliminate", $body])));
        $l = $loan('2026-11');
        $this->assertSame(['0', '5855200', 2], [$l['outstanding'], $l['eliminated_amount'], $l['tenor']]);
        $deductions = fn () => DB::connection('hris')->table('transactions')->where('type', '/ScreenSalaryAdjustment')->orderBy('id')->pluck('status')->all();
        $this->assertSame(['Posted'], $deductions());
        // payroll: no installment in November, only the deduction
        $run = $this->api('POST', 'payroll/generate', ['type' => 'Salary', 'period' => '2026-11', 'companies' => ['O01']])->assertOk()->json('data');
        $result = $this->api('GET', "payroll/runs/{$run['id']}/results")->json('data.rows.0');
        $totals = $this->api('GET', "payroll/runs/{$run['id']}/results/{$result['id']}")->assertOk()->json('data.totals');
        $this->assertSame(['0', '5855200'], [$totals['loan'], $totals['ded']]);
        // it only changes together with the elimination
        $deduction = DB::connection('hris')->table('transactions')->where('type', '/ScreenSalaryAdjustment')->value('id');
        $this->api('POST', "transactions/$deduction/unpost", ['version' => 1, 'reason' => 'x'])->assertStatus(409);
        $this->api('POST', "payroll/runs/{$run['id']}/post", ['version' => $run['version']])->assertOk();
        $this->api('POST', "payroll/loans/$id/undo", ['version' => $l['version']])->assertStatus(409)->assertJson(['code' => 'PAID']);
        $this->api('POST', "payroll/runs/{$run['id']}/unpost", ['version' => $run['version'] + 1])->assertOk();
        // still processed: the loan it used stays locked until the month is ungenerated (payroll month lock, the user 11-12-2026)
        $this->api('POST', "payroll/loans/$id/undo", ['version' => $l['version']])->assertStatus(409)->assertJson(['code' => 'PAYROLL_PROCESSED']);
        $this->api('POST', "payroll/runs/{$run['id']}/ungenerate", ['version' => $run['version'] + 2])->assertOk();
        $this->api('POST', "payroll/loans/$id/undo", ['version' => $l['version']])->assertOk()->assertJsonPath('data.outstanding', '5123300');
        $this->assertSame(['Canceled'], $deductions());
        // again, with a new deduction
        $this->api('POST', "payroll/loans/$id/eliminate", ['version' => $l['version'] + 1] + $body)->assertOk();
        $this->assertSame(['Canceled', 'Posted'], $deductions());
        $this->assertStringNotContainsString('5855200', json_encode(DB::connection('hris')->table('employee_loans')->get()).json_encode(DB::connection('hris')->table('transactions')->get()).json_encode(DB::connection('hris')->table('audit_logs')->get()));
        app(SalaryStore::class)->check(DB::connection('hris'));
        $this->scopedUser('/loan_elimination', ['Edit'], 'J26');
        $this->api('GET', 'payroll/loans?period=2026-11')->assertOk()->assertJsonCount(0, 'data');
        $this->api('POST', "payroll/loans/$id/eliminate", $body)->assertStatus(404);
        $this->api('POST', "payroll/loans/$id/undo", ['version' => 1])->assertStatus(403);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_statutory_payments_have_one_row_and_are_encrypted(): void
    {
        $body = ['type' => 'BPJS_TK', 'period' => '2026-11', 'registration_code' => 'N1', 'reference_number' => 'R-1', 'payment_date' => '2026-12-10', 'amounts' => ['sipp' => '7319555', 'epay' => '7319556.50']];
        $this->assertSame([200, 409, 409], $this->together(array_fill(0, 3, ['payroll/statutory', $body])));
        $r = $this->api('GET', 'payroll/statutory?type=BPJS_TK&period=2026-11')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['sipp' => '7319555', 'epay' => '7319556.50'], $r['amounts']);
        $this->api('POST', 'payroll/statutory', ['version' => $r['version'], 'amounts' => ['sipp' => '1']] + $body)->assertOk()->assertJsonPath('data.amounts', ['sipp' => '1']);
        $this->api('POST', 'payroll/statutory', ['amounts' => ['a b' => '1']] + $body)->assertStatus(422);
        $this->api('POST', 'payroll/statutory', ['amounts' => ['sipp' => 'x']] + $body)->assertStatus(422);
        $this->api('POST', 'payroll/statutory', ['type' => 'EBUPOT', 'employee_no' => 'E1'] + $body)->assertOk()->assertJsonPath('data.employee_no', 'E1');
        $this->api('POST', 'payroll/statutory', ['type' => 'EBUPOT', 'employee_no' => 'NONE'] + $body)->assertStatus(422);
        $this->assertStringNotContainsString('7319555', json_encode(DB::connection('hris')->table('statutory_payments')->get()).json_encode(DB::connection('hris')->table('audit_logs')->get()));
        app(SalaryStore::class)->check(DB::connection('hris'));
        $this->scopedUser('/rpt_pph_rekap', [], 'J26');
        $this->api('GET', 'payroll/statutory?type=EBUPOT&period=2026-11')->assertOk()->assertJsonCount(0, 'data');
        $this->api('POST', 'payroll/statutory', ['type' => 'EBUPOT'] + $body)->assertStatus(403);
        $this->api('GET', 'payroll/statutory?type=BPJS_TK&period=2026-11')->assertStatus(403);
    }
}
