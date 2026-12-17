<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PPh-21 Income Master and Last SPT (UAT 13-12-2026): only Active employees (B5, 14-12-2026), only months worked,
 * a later month has nothing to enter, the record has a KPP (USER DECISION B), a draft can be deleted (canceled).
 * All people, numbers and amounts in these tests are fictional.
 */
class PphIncomeTest extends HrisTestCase
{
    private int $active;

    private int $left;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/kpp' => ['K1' => 'Active', 'K2' => 'Active', 'K3' => 'Inactive'], '/komponen_pph' => ['01' => 'Active', '03' => 'Active']] as $collection => $rows) {
            foreach ($rows as $key => $status) {
                DB::connection('hris')->table('master_records')->insert(['collection' => $collection, 'record_key' => $key, 'name' => 'Name '.$key, 'status' => $status,
                    'data' => json_encode(['nama' => 'Name '.$key]), 'created_at' => HrisTime::now()]);
            }
        }
        $this->person('E1');
        $this->person('E2', '2026-03-15');
        $this->active = (int) DB::connection('hris')->table('employees')->where('employee_no', 'E1')->value('id');
        $this->left = (int) DB::connection('hris')->table('employees')->where('employee_no', 'E2')->value('id');
        foreach ([$this->active, $this->left] as $id) {
            DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $id, 'type' => 'KPP', 'code' => 'K1', 'is_active' => true, 'effective_from' => '2020-01-01', 'created_at' => HrisTime::now()]);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function save(string $no, string $year, array $months, array $more = [])
    {
        $row = array_fill(0, 12, null);
        foreach ($months as $m) {
            $row[$m - 1] = 5000000;
        }

        return $this->api('POST', 'pph/income', $more + ['employee' => $no, 'year' => $year, 'netto' => ['01' => $row], 'gross' => []]);
    }

    public function test_only_months_the_employee_worked_and_not_later_months(): void
    {
        $one = $this->api('GET', 'pph/income/one?employee=E2&year=2026')->assertOk();
        $this->assertSame(['01', '02', '03'], $one->json('data.open_months'));
        $this->assertSame(['K1', '2026-03-15'], [$one->json('data.kpp_default'), $one->json('data.employee.resign')]);
        // B5 (the user, 14-12-2026): only Active employees can have a record
        $this->save('E2', '2026', [1, 2, 3])->assertStatus(422)->assertJsonPath('code', 'EMPLOYEE')
            ->assertJsonPath('message', 'Only active employees can have a PPh-21 Income Master record.');
        // still Active with a resign date in March: April is refused, January to March are months worked
        DB::connection('hris')->table('employees')->where('id', $this->left)->update(['employment_status' => 'Active']);
        $this->save('E2', '2026', [3, 4])->assertStatus(422)->assertJsonPath('code', 'NOT_ACTIVE');
        $this->save('E2', '2026', [1, 2, 3])->assertOk();
        // a year after this one has nothing to enter
        $next = (string) ((int) substr(HrisTime::today(), 0, 4) + 1);
        $this->save('E1', $next, [1])->assertStatus(422)->assertJsonPath('code', 'FUTURE');
        $this->assertSame([], $this->api('GET', "pph/income/one?employee=E1&year=$next")->assertOk()->json('data.open_months'));
    }

    public function test_link_to_payroll_yes_uses_the_payroll_no_uses_the_income_master_and_no_record_is_yes(): void
    {
        // B4 (the user, 14-12-2026): Link to Payroll of PPh-21 Employee Define Yes = the month uses the Monthly Salary Process,
        // No = the month uses the PPh-21 Income Master (it replaces the payroll); no record = Yes (the old HRIS had Yes for all)
        $db = DB::connection('hris');
        $vault = app(\App\Services\Hris\SalaryVault::class);
        $this->person('E3');
        $yes = (int) $db->table('employees')->where('employee_no', 'E3')->value('id');
        $link = fn (int $id, string $code) => $db->table('employee_assignments')->insert(['employee_id' => $id, 'type' => 'LINK_PAYROLL', 'code' => $code, 'is_active' => true, 'effective_from' => '2025-01-01', 'created_at' => HrisTime::now()]);
        $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2025-01', 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        foreach ([$this->active, $yes] as $id) {
            $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $id, 'status' => 'Posted', 'created_at' => HrisTime::now(),
                'totals_encrypted' => $vault->seal(\App\Services\Hris\SalaryVault::purpose('payroll_results.totals', $id), json_encode(['bruto' => '6000000', 'tkE' => '0', 'pph' => '0']))]);
        }
        // no record (= Yes): the record is kept with a warning that the payroll is used for the paid month
        $r = $this->save('E1', '2025', [1, 2])->assertOk();
        $this->assertSame(['01'], $r->json('data.payroll_months'));
        $this->assertStringContainsString('uses the Monthly Salary Process', (string) $r->json('data.warning'));
        $this->assertSame(['01'], $this->api('GET', 'pph/income/one?employee=E1&year=2025')->assertOk()->json('data.payroll_used'));
        // Yes: the same
        $link($yes, 'Yes');
        $this->assertSame(['01'], $this->save('E3', '2025', [1])->assertOk()->json('data.payroll_months'));
        // No: the Income Master replaces the payroll, so a month already processed stays locked (stable data, the user 13-12-2026)
        $link($this->active, 'No');
        $this->save('E1', '2025', [1, 2], ['version' => 1])->assertStatus(409)->assertJsonPath('code', 'PAYROLL_PROCESSED');
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load([$this->active, $this->left, $yes], '2025');
        $this->assertSame([false, true, true], [$data->incomeLinked($this->active, '2025-01'), $data->incomeLinked($yes, '2025-01'), $data->incomeLinked($this->left, '2025-01')]);
        $this->assertSame([true, false, false], [$data->incomeReplacesPayroll($this->active, '2025-01'), $data->incomeReplacesPayroll($yes, '2025-01'), $data->incomeReplacesPayroll($this->left, '2025-01')]);
        $db->table('payroll_results')->where('run_id', $run)->where('employee_id', $this->active)->delete();
        $r = $this->save('E1', '2025', [1, 2], ['version' => 1])->assertOk();
        $this->assertNull($r->json('data.warning'));
    }
    public function test_the_kpp_of_the_record_and_delete_of_a_draft(): void
    {
        $this->save('E1', '2025', [1], ['kpp' => 'K9'])->assertStatus(422)->assertJsonPath('code', 'KPP');
        $this->save('E1', '2025', [1], ['kpp' => 'K3'])->assertStatus(422)->assertJsonPath('code', 'KPP');
        // no KPP chosen: the KPP of the employee in that year
        $id = $this->save('E1', '2025', [1, 2])->assertOk()->json('data.id');
        $list = $this->api('GET', 'pph/income?year=2025')->assertOk()->json('data');
        $this->assertSame(['E1', 'K1', 'Open'], [$list[0]['employee_no'], $list[0]['kpp'], $list[0]['status']]);
        $this->save('E1', '2025', [1, 2], ['kpp' => 'K2', 'version' => 1])->assertOk();
        $this->assertSame('K2', $this->api('GET', 'pph/income?year=2025')->json('data.0.kpp'));
        // Delete of the draft = Cancel with a reason
        $this->api('POST', "pph/income/$id/cancel", ['version' => 2])->assertStatus(422);
        $this->api('POST', "pph/income/$id/cancel", ['version' => 2, 'reason' => 'Entered twice'])->assertOk()->assertJsonPath('data.status', 'Canceled');
        $this->save('E1', '2025', [3])->assertOk();
        // Approve and Unapprove
        $new = (int) DB::connection('hris')->table('module_records')->where('collection', '/pph_income_monthly')->where('status', 'Open')->value('id');
        $this->api('POST', "pph/income/$new/approve", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'Approved');
        $this->api('POST', "pph/income/$new/unapprove", ['version' => 2])->assertOk()->assertJsonPath('data.status', 'Open');
    }

    public function test_income_of_months_before_the_payroll_is_allowed_while_later_ter_months_are_posted_but_not_after_december(): void
    {
        // December 2026: 33 employees came in May; January to April were paid by the old HRIS. Their income counts only in those
        // months and in the yearly tax of December, so a posted TER month in between does not refuse it (the user, 13-12-2026)
        $db = DB::connection('hris');
        $vault = app(\App\Services\Hris\SalaryVault::class);
        $post = function (string $period, array $totals, string $status = 'Posted') use ($db, $vault) {
            $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => $period, 'status' => $status, 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
            $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $this->active, 'status' => $status, 'created_at' => HrisTime::now(),
                'totals_encrypted' => $vault->seal(\App\Services\Hris\SalaryVault::purpose('payroll_results.totals', $this->active), json_encode($totals))]);

            return $run;
        };
        // A4-08 (the user, 17-12-2026): saved before the payroll of May; once May and June are processed, only July on can be entered
        // (a saved month that does not change stays)
        $this->save('E1', '2025', [1, 2, 3, 4])->assertOk();
        $post('2025-05', ['bruto' => '6000000', 'pph' => '0']);
        $post('2025-06', ['bruto' => '6000000', 'pph' => '0']);
        $this->save('E1', '2025', [1, 2, 3, 4], ['version' => 1])->assertOk();
        $this->save('E1', '2025', [1, 2, 3], ['version' => 2])->assertStatus(422)->assertJsonPath('code', 'PAYROLL_DONE');
        // a processed December (the yearly tax) refuses
        $dec = $post('2025-12', ['bruto' => '6000000', 'pph' => '0', 'final' => ['reason' => 'December']], 'Processed');
        $rec = $db->table('module_records')->where('collection', '/pph_income_monthly')->where('employee_id', $this->active)->first(['id', 'version']);
        $id = (int) $rec->id;
        $this->api('POST', "pph/income/$id/approve", ['version' => (int) $rec->version])->assertStatus(409)->assertJsonPath('code', 'PAYROLL_PROCESSED');
        $db->table('payroll_results')->where('run_id', $dec)->delete();
        // a posted month that closed the tax period (a move to another company) refuses too
        $post('2025-07', ['bruto' => '6000000', 'pph' => '0', 'final' => ['reason' => 'Move']]);
        $this->api('POST', "pph/income/$id/approve", ['version' => (int) $rec->version])->assertStatus(409)->assertJsonPath('code', 'PAYROLL_PROCESSED');
    }

    public function test_a_kpp_per_month_is_saved_and_shown_per_month_and_an_old_record_keeps_the_kpp_of_the_record(): void
    {
        // the user, 14-12-2026 (migration ANJ): months 1-2 under KPP K1, month 3 under KPP K2
        $id = $this->save('E1', '2025', [1, 2, 3], ['kpp' => 'K1', 'kpps' => ['01' => 'K1', '02' => 'K1', '03' => 'K2']])->assertOk()->json('data.id');
        $one = $this->api('GET', 'pph/income/one?employee=E1&year=2025')->assertOk();
        $this->assertSame(['01' => 'K1', '02' => 'K1', '03' => 'K2'], $one->json('data.record.kpps'));
        $this->assertSame('K1', $one->json('data.kpp_months.03'));
        // the month before the KPP change is final (KPP Change) in the calculated PPh 21
        $this->assertSame([true, 'KPP Change'], [$one->json('data.tax.02.final'), $one->json('data.tax.02.reason')]);
        $this->save('E1', '2025', [1], ['kpps' => ['01' => 'K3'], 'version' => 1])->assertStatus(422)->assertJsonValidationErrors(['kpps.01']);
        $this->api('POST', "pph/income/$id/approve", ['version' => 1])->assertOk();
        $d = $this->api('GET', 'pph/detail?employee=E1&year=2025')->assertOk();
        $this->assertSame(['2025-01' => 'K1', '2025-02' => 'K1', '2025-03' => 'K2'], array_column($d->json('data.months'), 'kpp', 'p'));
        $this->assertTrue($d->json('data.info.kpp_multi'));
        // a record saved before 14-12-2026 has only the KPP of the record: every month has that KPP
        $db = DB::connection('hris');
        $store = app(\App\Services\Hris\ModuleStore::class);
        $r = $db->table('module_records')->where('id', $id)->first();
        $f = $store->fields($r);
        $data = array_diff_key($f, ['netto' => 1, 'gross' => 1, 'kpps' => 1]);
        $data['kpp'] = 'K2';
        $db->table('module_records')->where('id', $id)->update($store->columns(\App\Services\Hris\Payroll\IncomeMaster::COLLECTION, $r->record_key, $data, ['netto' => $f['netto'], 'gross' => $f['gross']]));
        $d = $this->api('GET', 'pph/detail?employee=E1&year=2025')->assertOk();
        $this->assertSame(['2025-01' => 'K2', '2025-02' => 'K2', '2025-03' => 'K2'], array_column($d->json('data.months'), 'kpp', 'p'));
        $this->assertFalse($d->json('data.info.kpp_multi'));
    }

    public function test_a_kpp_change_after_a_processed_month_needs_the_pph21_final_of_the_old_kpp(): void
    {
        // UAT 14-12-2026: November processed under KPP K1 (TER); a December Income Master under another KPP is refused
        $db = DB::connection('hris');
        $vault = app(\App\Services\Hris\SalaryVault::class);
        $db->table('employee_assignments')->insert(['employee_id' => $this->active, 'type' => 'LINK_PAYROLL', 'code' => 'No', 'is_active' => true, 'effective_from' => '2025-12-01', 'created_at' => HrisTime::now()]);
        $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2025-11', 'status' => 'Processed', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $res = $db->table('payroll_results')->insertGetId(['run_id' => $run, 'employee_id' => $this->active, 'status' => 'Processed', 'created_at' => HrisTime::now(),
            'totals_encrypted' => $vault->seal(\App\Services\Hris\SalaryVault::purpose('payroll_results.totals', $this->active), json_encode(['bruto' => '6000000', 'pph' => '0', 'kpp' => 'K1']))]);
        $this->save('E1', '2025', [12], ['kpp' => 'K2'])->assertStatus(422)
            ->assertJsonPath('errors', ['kpps.12' => ['The KPP changes from K1 in December 2025: finalize the PPh 21 of K1 first (PPh21 Final).']]);
        // the same KPP is fine
        $id = $this->save('E1', '2025', [12], ['kpp' => 'K1'])->assertOk()->json('data.id');
        // and Approve checks it again: the record of December under K2 saved while November was not processed yet
        $db->table('payroll_results')->where('id', $res)->update(['status' => 'Replaced']);
        $this->save('E1', '2025', [12], ['kpp' => 'K2', 'version' => 1])->assertOk();
        $db->table('payroll_results')->where('id', $res)->update(['status' => 'Processed']);
        $this->api('POST', "pph/income/$id/approve", ['version' => 2])->assertStatus(422)->assertJsonValidationErrors(['kpps.12']);
        // a posted PPh21 Final of November finalizes K1
        $fin = $db->table('payroll_runs')->insertGetId(['type' => 'Final Tax', 'code' => '', 'period' => '2025-11', 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $db->table('payroll_results')->insert(['run_id' => $fin, 'employee_id' => $this->active, 'status' => 'Posted', 'created_at' => HrisTime::now(),
            'totals_encrypted' => $vault->seal(\App\Services\Hris\SalaryVault::purpose('payroll_results.totals', $this->active), json_encode(['reason' => 'KPP Change']))]);
        $this->api('POST', "pph/income/$id/approve", ['version' => 2])->assertOk();
    }

    public function test_link_to_payroll_yes_in_a_month_the_payroll_will_still_pay_warns_and_the_list_exports_with_the_tax(): void
    {
        // UAT 14-12-2026 (3a): an Income Master of December approved before the payroll of December, Link to Payroll still Yes:
        // the payroll of December then uses the payroll. Save and Approve say so; the screen shows Link to Payroll per month.
        $db = DB::connection('hris');
        $r = $this->save('E1', '2025', [11, 12])->assertOk();
        $this->assertSame(['11', '12'], $r->json('data.upcoming_months'));
        $this->assertStringContainsString('set Link to Payroll = No in PPh-21 Employee Define', (string) $r->json('data.warning'));
        $one = $this->api('GET', 'pph/income/one?employee=E1&year=2025')->assertOk();
        $this->assertSame(['Yes', ['11', '12'], null], [$one->json('data.link_months.12'), $one->json('data.payroll_upcoming'), $one->json('data.link_pending')]);
        // a month whose salary payroll is posted (for the others) will not be paid any more: no warning for it
        $db->table('payroll_runs')->insert(['type' => 'Salary', 'period' => '2025-11', 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        // a change of Link to Payroll that waits in a Personal Data Change counts only after it is posted
        $db->table('personal_data_changes')->insert(['number' => 'PDR/T/1', 'employee_id' => $this->active, 'status' => 'Open', 'request_date' => '2025-12-01', 'effective_date' => '2025-12-01', 'reason' => 'Test',
            'changes_encrypted' => app(\App\Services\Hris\PdcChange::class)->seal($this->active, [['field' => '__row', 'source' => 'record', 'kind' => 'LINK_PAYROLL', 'op' => 'add', 'data' => ['code' => 'No']]]),
            'version' => 1, 'created_at' => HrisTime::now()]);
        $one = $this->api('GET', 'pph/income/one?employee=E1&year=2025')->assertOk();
        $this->assertSame([['12'], 'PDR/T/1'], [$one->json('data.payroll_upcoming'), $one->json('data.link_pending')]);
        // Link to Payroll = No from December: no warning
        $db->table('employee_assignments')->insert(['employee_id' => $this->active, 'type' => 'LINK_PAYROLL', 'code' => 'No', 'is_active' => true, 'effective_from' => '2025-12-01', 'created_at' => HrisTime::now()]);
        $id = (int) $one->json('data.record.id');
        $a = $this->api('POST', "pph/income/$id/approve", ['version' => 1])->assertOk();
        $this->assertNull($a->json('data.warning'));
        $this->assertSame('No', $this->api('GET', 'pph/income/one?employee=E1&year=2025')->json('data.link_months.12'));
        // 3e: Save to Excel of the list, with the calculated PPh 21 of each month
        $x = $this->api('GET', 'pph/income/export?year=2025')->assertOk();
        $row = $x->json('data.rows.0');
        $this->assertSame(['E1', 'Approved', 'K1'], [$row['employee_no'], $row['status'], $row['kpp']]);
        $this->assertSame([['11', 'Yes', 'Income Master'], ['12', 'No', 'Income Master']], array_map(fn ($m) => [$m['month'], $m['link'], $m['uses']], $row['months']));
        $this->assertSame(5000000, $row['months'][1]['netto']['01']);
        $this->assertTrue($row['months'][1]['tax']['final']);
        $this->assertNotNull($row['months'][0]['tax']['pph']);
        $this->assertSame(1, $db->table('audit_logs')->where('action', 'Export')->where('route', '/pph_income_master')->count());
        // the Export right of the menu is needed
        $this->account('viewer1', $this->group('VW', 'Ordinary', ['/pph_income_master' => ['Open']]));
        $this->signIn('viewer1')->assertOk();
        $this->api('GET', 'pph/income/export?year=2025')->assertStatus(403);
    }

    public function test_a_last_spt_is_refused_for_a_resigned_employee(): void
    {
        $add = fn (string $no) => $this->api('POST', 'modules/records', ['collection' => '/employee_last_spt', 'request_id' => (string) Str::uuid(), 'employee_no' => $no,
            'data' => ['spt_process_date' => '2026-12-01', 'spt_13' => '1500000', 'spt_18' => '75000']]);
        $add('E2')->assertStatus(422)->assertJsonPath('code', 'RESIGNED');
        $r = $add('E1')->assertStatus(201);
        $this->assertSame(['1500000', '75000'], [(string) $r->json('data.data.spt_13'), (string) $r->json('data.data.spt_18')]);
    }
}
