<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\SalaryService;
use App\Services\Hris\SalaryStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** All people and amounts in these tests are fictional. */
class SalaryDecisionTest extends HrisTestCase
{
    private int $e1;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['I01' => ['metode' => 'Individual'], 'I31' => ['metode' => 'Items by Schedule'], 'I13' => ['metode' => 'Individual'], 'I16' => ['metode' => 'individual'], 'D99' => ['metode' => 'Individual', 'iod' => 'Deduction'],
            'I12' => ['metode' => 'Editable'], 'I52' => ['metode' => 'Individual', 'sistem' => 'PPh 21']] as $k => $d) {
            $this->master('/komponen_gaji', $k, $d);
        }
        $this->master('/template_gaji', 'TPL1', []);
        $this->e1 = $this->employee('E1', '5000000');
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    public function test_a_mass_salary_change_keeps_the_decision_date_of_the_upload(): void
    {
        // the upload has the column Decision Date, as the form (the user, 15-12-2026); before, the upload used the day of the upload
        $body = fn (string $date) => ['request_id' => (string) Str::uuid(), 'decision_date' => $date, 'effective_date' => '2026-11-01', 'description' => 'Yearly increase',
            'employees' => [['employee_no' => 'E1', 'items' => ['I01' => '5500000']]]];
        $this->api('POST', 'payroll/mass-salary', $body('25-10-2026'))->assertStatus(422)->assertJsonValidationErrors('decision_date');
        $this->api('POST', 'payroll/mass-salary', $body(''))->assertStatus(422)->assertJsonValidationErrors('decision_date');
        $id = $this->api('POST', 'payroll/mass-salary', $body('2026-10-25'))->assertOk()->json('data.id');
        $this->assertSame('2026-10-25', (string) DB::connection('hris')->table('transactions')->where('id', $id)->value('transaction_date'));
        $this->assertSame('2026-10-25', $this->api('GET', "payroll/mass-salary/$id")->json('data.decision_date'));
    }
    public function test_the_salary_in_force_opens_only_the_last_line_of_each_item_with_the_same_result(): void
    {
        // U-05 (18-12-2026): SalaryService::all opens only the last line of each item instead of sorting and opening every line;
        // the answer must be that of the old way (every line in the order of date, SK and line, the later one replaces the earlier)
        $e2 = $this->employee('E2', '3000000');
        $this->posted(['tanggal_efektif' => '2026-06-01', 'upah_baru' => '6000000', 'sk_items' => $this->items(['I13' => 250000, 'I31' => 900000])]);
        $this->posted(['tanggal_efektif' => '2026-09-01', 'sk_items' => $this->items(['I13' => 0, 'I31' => 950000, 'D99' => 10000])]);
        $this->posted(['tanggal_efektif' => '2026-03-01', 'upah_baru' => '5500000', 'sk_items' => $this->items(['I16' => 125000])]);
        $this->posted(['tanggal_efektif' => '2026-05-01', 'upah_baru' => '3200000', 'sk_items' => $this->items(['I13' => 70000])], 'E2');
        $mass = $this->api('POST', 'payroll/mass-salary', ['request_id' => (string) Str::uuid(), 'decision_date' => '2026-07-20', 'effective_date' => '2026-08-01', 'description' => 'Yearly increase',
            'employees' => [['employee_no' => 'E1', 'items' => ['I01' => '6500000', 'I13' => '300000']], ['employee_no' => 'E2', 'items' => ['I16' => '80000']]]])->assertOk()->json('data.id');
        foreach (['approve', 'post'] as $step) {
            $version = (int) DB::connection('hris')->table('transactions')->where('id', $mass)->value('version');
            $this->api('POST', "payroll/mass-salary/$mass/$step", ['version' => $version])->assertOk();
        }
        foreach (['2026-02-28', '2026-03-01', '2026-06-15', '2026-08-01', '2026-09-01', '2026-12-31'] as $date) {
            $this->assertSame($this->allTheOldWay([$this->e1, $e2], $date), app(SalaryService::class)->all([$this->e1, $e2], $date), $date);
        }
        $this->assertSame(['6500000', ['D99' => '10000', 'I16' => '125000', 'I31' => '950000']], $this->at('2026-12-31'));
    }

    /** SalaryService::all before U-05: every line sorted and opened. */
    private function allTheOldWay(array $ids, string $date): array
    {
        $db = DB::connection('hris');
        $vault = app(\App\Services\Hris\SalaryVault::class);
        $out = [];
        foreach ($db->table('employees')->whereIn('id', $ids)->get(['id', 'base_salary_encrypted']) as $e) {
            $out[$e->id] = ['basic' => $vault->open(\App\Services\Hris\SalaryVault::purpose('employees.base_salary', $e->id), $e->base_salary_encrypted), 'items' => []];
        }
        $lines = array_merge($db->table('transaction_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->whereIn('t.type', [SalaryService::TYPE, '/new_employee'])->where('t.status', 'Posted')
            ->whereIn('t.employee_id', $ids)->where('t.effective_date', '<=', $date)->get(['t.employee_id', 't.effective_date', 't.id', 'l.line_no', 'l.item_code', 'l.amount_encrypted'])->all(),
            $db->table('transaction_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->where('t.type', SalaryService::MASS)->where('t.status', 'Posted')
                ->whereIn('l.employee_id', $ids)->where('t.effective_date', '<=', $date)->get(['l.employee_id', 't.effective_date', 't.id', 'l.line_no', 'l.item_code', 'l.amount_encrypted'])->all());
        usort($lines, fn ($a, $b) => [(string) $a->effective_date, (int) $a->id, (int) $a->line_no] <=> [(string) $b->effective_date, (int) $b->id, (int) $b->line_no]);
        foreach ($lines as $l) {
            $amount = $vault->open(\App\Services\Hris\SalaryVault::purpose('transaction_lines.amount', $l->employee_id), $l->amount_encrypted);
            if (in_array($l->item_code, config('hris.basic_items'), true)) {
                $out[$l->employee_id]['basic'] = $amount;
            } else {
                $out[$l->employee_id]['items'][$l->item_code] = $amount;
            }
        }
        foreach ($out as &$e) {
            $e['items'] = array_filter($e['items'], fn ($v) => $v !== null && bccomp($v, '0', 2) !== 0);
            ksort($e['items']);
        }

        return $out;
    }

    private function master(string $collection, string $key, array $data, string $status = 'Active'): void
    {
        DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $collection, 'record_key' => $key],
            ['name' => 'Name of '.$key, 'status' => $status, 'data' => json_encode((object) $data), 'created_at' => HrisTime::now()]);
    }

    private function employee(string $no, ?string $salary, string $company = 'O01'): int
    {
        $id = DB::connection('hris')->table('employees')->insertGetId([
            'employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => $company, 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1',
            'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2026-01-01', 'created_at' => HrisTime::now(),
        ]);
        if ($salary !== null) {
            $this->salary($id, $salary);
        }

        return $id;
    }

    private function sk(array $data, string $no = 'E1')
    {
        return $this->api('POST', 'transactions', ['type' => SalaryService::TYPE, 'employee_no' => $no, 'request_id' => (string) Str::uuid(), 'data' => $data + ['tanggal_efektif' => '2026-11-01']]);
    }

    private function items(array $items): string
    {
        return json_encode((object) $items);
    }

    private function act(int $id, string $action, ?string $reason = null)
    {
        $version = (int) DB::connection('hris')->table('transactions')->where('id', $id)->value('version');

        return $this->api('POST', "transactions/$id/$action", ['version' => $version] + ($reason ? ['reason' => $reason] : []));
    }

    private function posted(array $data, string $no = 'E1'): int
    {
        $id = $this->sk($data, $no)->assertStatus(201)->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk()->assertJsonPath('data.status', 'Posted');

        return $id;
    }

    private function at(string $date, ?int $id = null): array
    {
        $s = app(SalaryService::class)->at($id ?? $this->e1, $date);

        return [$s['basic'], $s['items']];
    }

    public function test_amounts_count_from_the_effective_date_and_never_before(): void
    {
        $before = (array) DB::connection('hris')->table('employees')->first();
        $r = $this->sk(['tanggal_efektif' => '2026-06-01', 'upah_baru' => '6000000.50', 'sk_items' => $this->items(['I31' => 900000, 'I13' => '250000.75', 'D99' => 10000])])->assertStatus(201);
        $this->assertSame('PS/2026/0001', $r->json('data.number'));
        $this->assertSame([['I01', '5000000', '6000000.5'], ['D99', null, '10000'], ['I13', null, '250000.75'], ['I31', null, '900000']],
            array_map(fn ($l) => [$l['item_code'], $l['previous_amount'], $l['amount']], $r->json('data.lines')));
        $id = $r->json('data.id');
        $this->assertSame(['5000000', []], $this->at('2026-08-01'), 'an open SK is not in force');
        $this->act($id, 'approve')->assertOk();
        $this->assertSame(['5000000', []], $this->at('2026-08-01'), 'an approved SK is not in force');
        $this->act($id, 'post')->assertOk();
        $this->assertSame(['5000000', []], $this->at('2026-05-31'));
        $new = ['6000000.5', ['D99' => '10000', 'I13' => '250000.75', 'I31' => '900000']];
        $this->assertSame($new, $this->at('2026-06-01'));
        $this->assertSame($before, (array) DB::connection('hris')->table('employees')->first(), 'the employee does not change');
        // the next SK only changes its own item; 0 stops an item
        $two = $this->posted(['tanggal_efektif' => '2026-07-01', 'sk_items' => $this->items(['I13' => 0, 'I31' => 950000])]);
        $this->assertSame(['6000000.5', ['D99' => '10000', 'I31' => '950000']], $this->at('2026-07-01'));
        $this->assertSame($new, $this->at('2026-06-30'));
        $this->assertSame(['250000.75', '900000'], array_column($this->api('GET', "transactions/$two")->json('data.lines'), 'previous_amount'));
        $this->act($two, 'unpost', 'Wrong')->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->assertSame($new, $this->at('2026-11-30'));
        $this->act($two, 'post')->assertOk();
        // the earlier SK can be unposted too: the later one stays in force
        $this->act($id, 'unpost', 'Wrong')->assertOk();
        $this->assertSame(['5000000', ['I31' => '950000']], $this->at('2026-11-30'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_the_newest_sk_of_the_same_date_wins_and_a_backdated_one_stays_in_its_place(): void
    {
        $this->posted(['upah_baru' => '6000000']);
        // a second SK of the same employee and date is refused (the user, 04-12-2026); the newest of an imported pair still wins
        $this->sk(['upah_baru' => '7000000'])->assertStatus(422);
        $this->posted(['tanggal_efektif' => '2026-09-01', 'upah_baru' => '5500000']);
        $this->assertSame(['5000000', '5500000', '5500000', '6000000'], array_map(fn ($d) => $this->at($d)[0], ['2026-08-31', '2026-09-01', '2026-10-31', '2026-11-01']));
        $other = $this->employee('E2', null);
        $this->assertSame([null, []], $this->at('2026-12-31', $other));
        $this->posted(['upah_baru' => '4000000'], 'E2');
        $all = app(SalaryService::class)->all([$this->e1, $other], '2026-12-31');
        $this->assertSame(['6000000', '4000000'], [$all[$this->e1]['basic'], $all[$other]['basic']]);
    }

    public function test_only_individual_items_and_correct_amounts_are_accepted(): void
    {
        $bad = fn (array $data, string $field) => $this->sk($data)->assertStatus(422)->json("errors.$field.0");
        $this->assertSame('Nothing changes: fill the basic salary, the template or at least one salary item.', $bad([], 'sk_items'));
        $this->assertNotNull($bad(['sk_items' => '{}'], 'sk_items'));
        foreach (['I12' => 'I12 is not an Individual item or an item by criteria paid from the salary decision.', 'I52' => 'I52 is not an Individual item or an item by criteria paid from the salary decision.', 'I01' => 'I01 is the basic salary, which has its own field.', 'X99' => 'X99 is not an active salary item.', 'i13' => 'i13 is not an active salary item.'] as $code => $text) {
            $this->assertSame($text, $bad(['sk_items' => $this->items([$code => 5])], 'sk_items'));
        }
        foreach (['[1,2]', '"x"', '5', '{"I13":-5}', '{"I13":"abc"}', '{"I13":1.234}', '{"I13":[1]}', '{"I13":null}', '{"I13":true}', '{bad', '{"":5}', '{"I13":"12345678901234567"}', '{"I13":1e3}'] as $text) {
            $this->assertNotNull($bad(['sk_items' => $text], 'sk_items'), $text);
        }
        // a basic salary of 0 is allowed: trainees and interns have only an allowance (the user, 12-12-2026)
        $this->sk(['upah_baru' => '0', 'tanggal_efektif' => '2026-12-01'])->assertCreated();
        foreach (['-1', '1.234'] as $amount) {
            $this->assertNotNull($bad(['upah_baru' => $amount], 'upah_baru'), $amount);
        }
        $this->assertSame('The effective date is before the join date.', $bad(['tanggal_efektif' => '2025-12-31', 'upah_baru' => '5'], 'tanggal_efektif'));
        $this->assertNotNull($bad(['salary_tpl' => 'NONE'], 'salary_tpl'));
        // an item that became inactive stops the posting
        $id = $this->sk(['sk_items' => $this->items(['I13' => 5, 'I16' => '0'])])->assertStatus(201)->assertJsonPath('data.data.sk_items', '{"I13":"5","I16":"0"}')->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->master('/komponen_gaji', 'I13', ['metode' => 'Individual'], 'Inactive');
        $this->act($id, 'post')->assertStatus(422);
        $this->assertSame(['5000000', []], $this->at('2026-12-31'));
    }

    public function test_an_edit_replaces_all_lines_and_a_template_is_kept_with_its_date(): void
    {
        $id = $this->sk(['upah_baru' => '6000000', 'sk_items' => $this->items(['I13' => 1, 'I16' => 2])])->json('data.id');
        $this->api('PUT', "transactions/$id", ['version' => 1, 'data' => ['upah_baru' => '', 'sk_items' => $this->items(['I16' => 3]), 'salary_tpl' => 'TPL1']])->assertOk()
            ->assertJsonCount(1, 'data.lines')->assertJsonPath('data.lines.0.item_code', 'I16')->assertJsonPath('data.lines.0.amount', '3');
        $this->act($id, 'approve')->assertOk();
        $this->act($id, 'post')->assertOk();
        $row = fn () => DB::connection('hris')->table('employee_assignments')->get(['type', 'code', 'effective_from', 'is_active'])->map(fn ($r) => array_values((array) $r))->all();
        $this->assertEquals([['SALARY_TEMPLATE', 'TPL1', '2026-11-01', 1]], $row());
        $this->act($id, 'unpost', 'x')->assertOk();
        $this->assertEquals([['SALARY_TEMPLATE', 'TPL1', '2026-11-01', 0]], $row());
        $this->act($id, 'post')->assertOk();
        $this->assertEquals([['SALARY_TEMPLATE', 'TPL1', '2026-11-01', 1]], $row());
    }

    public function test_opening_data_and_paid_months_cannot_be_unposted(): void
    {
        $id = $this->posted(['upah_baru' => '6000000']);
        $this->app->instance(PayrollLock::class, new class extends PayrollLock
        {
            public function posted(int $employeeId, string $from, ?string $to = null): array
            {
                return $from <= '2026-11' && $to === null ? ['2026-11'] : [];
            }
        });
        $this->act($id, 'unpost', 'x')->assertStatus(409)->assertJson(['message' => 'Payroll 2026-11 is already posted. Unpost that payroll first.']);
        $this->app->forgetInstance(PayrollLock::class);
        DB::connection('hris')->table('transactions')->where('id', $id)->update(['legacy_table' => 'trn_personal_salary', 'legacy_id' => '1']);
        $this->act($id, 'unpost', 'x')->assertStatus(409)->assertJson(['message' => 'This is opening salary data. Change it with a new salary decision.']);
        $this->assertSame('6000000', $this->at('2026-11-01')[0]);
    }

    public function test_the_salary_is_only_shown_with_the_right_and_never_stored_as_text(): void
    {
        $this->posted(['upah_baru' => '7319001', 'sk_items' => $this->items(['I31' => 7319002])]);
        $this->sk(['tanggal_efektif' => '2099-01-01', 'upah_baru' => '7319999'])->assertStatus(201);
        $this->employee('E2', '7319003', 'J26');
        $this->api('GET', "employees/{$this->e1}")->assertJsonPath('data.employee.base_salary', '7319001')->assertJsonPath('data.employee.salary_items.I31', '7319002');
        $this->api('GET', 'salaries?date=2026-11-01')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0', ['employee_no' => 'E1', 'basic' => '7319001', 'items' => ['I31' => '7319002'], 'template' => null]);
        $this->api('GET', 'salaries?date=2026-10-31')->assertOk()->assertJsonPath('data.0.basic', '5000000');
        // one employee only (the Individual Salary Changes form)
        $this->api('GET', 'salaries?date=2026-11-01&employee_no=E1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee_no', 'E1');
        $this->api('GET', 'salaries')->assertStatus(422);
        foreach (['transactions', 'transaction_lines', 'employees', 'audit_logs', 'employee_assignments'] as $table) {
            foreach (DB::connection('hris')->table($table)->get() as $row) {
                $this->assertStringNotContainsString('7319', preg_replace('/s1:[0-9a-f]{8}:[A-Za-z0-9+\/=]+/', '', stripslashes(json_encode($row))), $table);
            }
        }
        $this->assertGreaterThan(5, app(SalaryStore::class)->check(DB::connection('hris')));
        // one company, only the SK menu
        $g = $this->group('SK', 'Ordinary', [SalaryService::TYPE => ['Add']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('sk1', $g);
        $this->account('loan1', $this->group('LN', 'Ordinary', ['/employee_loan' => ['Add']]));
        $this->signIn('sk1')->assertOk();
        $this->assertSame(['E1'], array_column($this->api('GET', 'salaries?date=2026-11-01')->assertOk()->json('data'), 'employee_no'));
        $this->signIn('loan1')->assertOk();
        $this->assertStringNotContainsString('7319', $this->api('GET', 'salaries?date=2026-11-01')->assertStatus(403)->getContent());
        $this->api('GET', 'transactions?type='.urlencode(SalaryService::TYPE).'&with_data=1')->assertStatus(403);
    }

    public function test_an_sk_is_entered_early_but_not_approved_or_posted_before_its_effective_date(): void
    {
        $day = fn (string $change) => now('Asia/Jakarta')->modify($change)->format('Y-m-d');
        $text = 'This salary decision is effective on '.$day('+1 day').'. It can be approved and posted from that date on.';
        foreach (['Approve then Post', 'Post on approval'] as $policy) {
            $this->master('/policy', 'pay', ['post_sk' => $policy]);
            $id = $this->sk(['tanggal_efektif' => $day('+1 day'), 'upah_baru' => '6000000'])->assertStatus(201)->json('data.id');
            $this->act($id, 'approve')->assertStatus(409)->assertJson(['code' => 'NOT_DUE', 'message' => $text]);
            $this->assertSame('Open', DB::connection('hris')->table('transactions')->where('id', $id)->value('status'));
            $this->api('PUT', "transactions/$id", ['version' => 1, 'data' => ['upah_baru' => '6100000']])->assertOk();
            // one SK per employee and date
            if ($policy === 'Approve then Post') {
                $this->act($id, 'cancel', 'Again')->assertOk();
            }
        }
        // approved before this rule existed
        DB::connection('hris')->table('transactions')->where('id', $id)->update(['status' => 'Approved']);
        $this->act($id, 'post')->assertStatus(409)->assertJson(['code' => 'NOT_DUE']);
        $this->act($id, 'unapprove', 'Later')->assertOk();
        $this->assertSame([0, 0], [$this->audit('Approve', 'Success'), $this->audit('Post', 'Success')]);
        $this->assertSame('5000000', $this->at($day('+1 day'))[0]);
        // from the day itself it works
        $due = $this->sk(['tanggal_efektif' => $day('now'), 'upah_baru' => '6600000'])->json('data.id');
        $this->act($due, 'approve')->assertOk()->assertJsonPath('data.status', 'Posted');
        $this->assertSame(['5000000', '6600000'], [$this->at($day('-1 day'))[0], $this->at($day('now'))[0]]);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_requests_at_the_same_time_post_one_sk_once(): void
    {
        $id = $this->sk(['upah_baru' => '6000000', 'salary_tpl' => 'TPL1'])->json('data.id');
        $this->act($id, 'approve')->assertOk();
        $this->assertSame([200, 409, 409, 409], $this->together(array_fill(0, 4, ["transactions/$id/post", ['version' => 2]])));
        $this->assertSame([1, 1, 1], [$this->audit('Post', 'Success'), DB::connection('hris')->table('transaction_lines')->count(), DB::connection('hris')->table('employee_assignments')->count()]);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }
}
