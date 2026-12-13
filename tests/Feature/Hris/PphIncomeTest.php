<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PPh-21 Income Master and Last SPT (UAT 13-12-2026): a resigned employee is refused unless the months are months worked,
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
        // resigned in March: April is refused, January to March are months worked
        $this->save('E2', '2026', [3, 4])->assertStatus(422)->assertJsonPath('code', 'NOT_ACTIVE');
        $this->save('E2', '2026', [1, 2, 3])->assertOk();
        // a year after this one has nothing to enter
        $next = (string) ((int) substr(HrisTime::today(), 0, 4) + 1);
        $this->save('E1', $next, [1])->assertStatus(422)->assertJsonPath('code', 'FUTURE');
        $this->assertSame([], $this->api('GET', "pph/income/one?employee=E1&year=$next")->assertOk()->json('data.open_months'));
    }

    public function test_link_to_payroll_takes_the_months_of_the_income_master_also_when_the_payroll_paid_them(): void
    {
        // UAT 09-12-2026 of the user's colleague, the user 13-12-2026: Link to Payroll of PPh-21 Employee Define ticked = the bruto
        // and the rest of a month come from the PPh-21 Income Master, not from the salary process
        $run = DB::connection('hris')->table('payroll_runs')->insertGetId(['type' => 'Salary', 'period' => '2025-01', 'status' => 'Posted', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        DB::connection('hris')->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $this->active, 'status' => 'Posted', 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
        $this->save('E1', '2025', [1])->assertStatus(422)->assertJsonPath('code', 'PAID');
        DB::connection('hris')->table('employee_assignments')->insert(['employee_id' => $this->active, 'type' => 'LINK_PAYROLL', 'code' => 'Yes', 'is_active' => true, 'effective_from' => '2025-01-01', 'created_at' => HrisTime::now()]);
        // a month already processed stays locked (stable data, the user 13-12-2026): enter the Income Master before the payroll
        $this->save('E1', '2025', [1])->assertStatus(409)->assertJsonPath('code', 'PAYROLL_PROCESSED');
        DB::connection('hris')->table('payroll_results')->where('run_id', $run)->delete();
        $this->save('E1', '2025', [1])->assertOk();
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load([$this->active, $this->left], '2025');
        $this->assertTrue($data->incomeLinked($this->active, '2025-01'));
        $this->assertFalse($data->incomeLinked($this->left, '2025-01'));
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
        $post('2025-05', ['bruto' => '6000000', 'pph' => '0']);
        $post('2025-06', ['bruto' => '6000000', 'pph' => '0']);
        $this->save('E1', '2025', [1, 2, 3, 4])->assertOk();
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

    public function test_a_last_spt_is_refused_for_a_resigned_employee(): void
    {
        $add = fn (string $no) => $this->api('POST', 'modules/records', ['collection' => '/employee_last_spt', 'request_id' => (string) Str::uuid(), 'employee_no' => $no,
            'data' => ['spt_process_date' => '2026-12-01', 'spt_13' => '1500000', 'spt_18' => '75000']]);
        $add('E2')->assertStatus(422)->assertJsonPath('code', 'RESIGNED');
        $r = $add('E1')->assertStatus(201);
        $this->assertSame(['1500000', '75000'], [(string) $r->json('data.data.spt_13'), (string) $r->json('data.data.spt_18')]);
    }
}
