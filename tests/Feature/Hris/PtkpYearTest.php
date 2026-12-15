<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The user, 15-12-2026: a PTKP changes only at the start of a year. HR may enter and post a PTKP change during the year
 * (PPh-21 Employee Define, PTKP Changes), but it counts from 1 January of the next year; once a tax year. The tax takes the
 * PTKP in force on 1 January (or on the join date of a new employee). All data is fictional.
 */
class PtkpYearTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function employee(string $no, string $join = '2025-01-01'): int
    {
        return DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01',
            'payroll_location_code' => 'KP01', 'grade_code' => 'C', 'join_date' => $join, 'created_at' => HrisTime::now()]);
    }

    private function record(int $emp, string $code, string $from = '2025-01-01'): int
    {
        return DB::connection('hris')->table('employee_assignments')->insertGetId(['employee_id' => $emp, 'type' => 'PTKP', 'code' => $code, 'effective_from' => $from,
            'is_active' => true, 'created_at' => HrisTime::now()]);
    }

    /** approves and posts the Personal Data Change that a save made */
    private function postChange(int $request): void
    {
        $v = (int) DB::connection('hris')->table('personal_data_changes')->where('id', $request)->value('version');
        $this->api('POST', "data-changes/$request/approve", ['version' => $v])->assertOk();
        $this->api('POST', "data-changes/$request/post", ['version' => $v + 1])->assertOk()->assertJsonPath('data.status', 'Posted');
    }

    private function rows(int $emp): array
    {
        return DB::connection('hris')->table('employee_assignments')->where('employee_id', $emp)->where('type', 'PTKP')->where('is_active', true)->orderBy('effective_from')
            ->get(['code', 'effective_from', 'effective_to'])->map(fn ($x) => [$x->code, $x->effective_from, $x->effective_to])->all();
    }

    public function test_a_ptkp_entered_during_the_year_counts_from_the_next_january_once_a_year(): void
    {
        $emp = $this->employee('P1');
        $this->record($emp, 'TK/0');
        $u = "employees/$emp/records/PTKP";
        // entered in July 2026: it is posted, and counts from 1 January 2027
        $r = $this->api('POST', $u, ['data' => ['code' => 'K/0', 'effective_from' => '2026-07-15']])->assertStatus(201)->json('data.id');
        $this->postChange($r);
        $this->assertSame([['TK/0', '2025-01-01', '2026-12-31'], ['K/0', '2027-01-01', null]], $this->rows($emp));
        // a second change in 2027 is refused, also when typed for 1 January 2027
        $once = 'A PTKP can change only once a year. This employee already has a PTKP from 2027-01-01.';
        $this->api('POST', $u, ['data' => ['code' => 'K/1', 'effective_from' => '2026-11-01']])->assertStatus(422)->assertJsonPath('errors.effective_from.0', $once);
        $this->api('POST', $u, ['data' => ['code' => 'K/1', 'effective_from' => '2027-01-01']])->assertStatus(422)->assertJsonPath('errors.effective_from.0', $once);
        // and in PTKP Changes for 2027
        DB::connection('hris')->table('payroll_runs')->insert(['type' => 'Salary', 'period' => '2026-11', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $this->api('POST', 'transactions', ['type' => '/ptkp_change', 'employee_no' => 'P1', 'request_id' => (string) Str::uuid(), 'data' => ['kode_ptkp' => 'K/1']])
            ->assertStatus(422)->assertJsonPath('errors.tahun.0', 'A PTKP can change only once a year. This employee already has a PTKP from 2027-01-01. Change or remove that record first.');
        // the next year is allowed
        $this->api('POST', $u, ['data' => ['code' => 'K/1', 'effective_from' => '2027-05-01']])->assertStatus(201);
        // a correction of the code keeps the start; the start of a record does not move into the year
        $id = DB::connection('hris')->table('employee_assignments')->where('employee_id', $emp)->where('code', 'K/0')->value('id');
        $this->api('PUT', "$u/$id", ['version' => 1, 'is_active' => true, 'data' => ['effective_from' => '2027-03-01']])->assertStatus(422)
            ->assertJsonPath('errors.effective_from.0', 'A PTKP starts on 1 January or on the join date.');
    }

    public function test_a_ptkp_change_waiting_in_ptkp_changes_blocks_the_same_year_and_a_first_ptkp_keeps_the_join_date(): void
    {
        $emp = $this->employee('P2');
        $this->record($emp, 'TK/0');
        DB::connection('hris')->table('payroll_runs')->insert(['type' => 'Salary', 'period' => '2026-11', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $t = $this->api('POST', 'transactions', ['type' => '/ptkp_change', 'employee_no' => 'P2', 'request_id' => (string) Str::uuid(), 'data' => ['kode_ptkp' => 'K/0']])->assertStatus(201);
        $this->api('POST', "employees/$emp/records/PTKP", ['data' => ['code' => 'K/1', 'effective_from' => '2026-08-01']])->assertStatus(422)
            ->assertJsonPath('errors.effective_from.0', 'A PTKP can change only once a year. This employee already has the PTKP change '.$t->json('data.number').' for 2027. Cancel that record first.');
        // a new employee of July: the first PTKP starts on the join date
        $new = $this->employee('P3', '2026-07-01');
        $this->api('POST', "employees/$new/records/PTKP", ['data' => ['code' => 'K/0', 'effective_from' => '2026-07-01']])->assertStatus(201)
            ->assertJsonPath('data.pending', true);
        $this->postChange((int) DB::connection('hris')->table('personal_data_changes')->where('employee_id', $new)->value('id'));
        $this->assertSame([['K/0', '2026-07-01', null]], $this->rows($new));
    }

    public function test_the_tax_takes_the_ptkp_in_force_on_1_january_or_the_join_date(): void
    {
        $data = (new \ReflectionClass(PayrollData::class))->newInstanceWithoutConstructor();
        $set = function (string $prop, array $value) use ($data) {
            $p = new \ReflectionProperty(PayrollData::class, $prop);
            $p->setValue($data, $value);
        };
        $set('employees', [1 => ['join' => '2020-01-01'], 2 => ['join' => '2026-07-01'], 3 => ['join' => '2026-03-01'], 4 => ['join' => '2020-01-01']]);
        $set('rows', ['PTKP' => [
            // an old record and one from July 2026 (entered before this rule): the July one counts from 2027
            1 => [['code' => 'TK/0', 'from' => '2020-01-01'], ['code' => 'K/0', 'from' => '2026-07-01'], ['code' => 'K/1', 'from' => '2027-01-01']],
            // a new employee of July 2026
            2 => [['code' => 'K/2', 'from' => '2026-07-01']],
            // the first PTKP was entered some days after the join date
            3 => [['code' => 'TK/1', 'from' => '2026-03-10']],
            4 => [['code' => 'TK/0', 'from' => '2020-01-01'], ['code' => 'K/0', 'from' => '2026-07-01']],
        ]]);
        $this->assertSame(['TK/0', 'TK/0', 'K/1', 'K/0'], [$data->taxStatus(1, '2026-06'), $data->taxStatus(1, '2026-12'), $data->taxStatus(1, '2027-01'), $data->taxStatus(4, '2027-01')]);
        $this->assertSame('TK/0', $data->taxStatus(4, '2026-12'));
        $this->assertSame(['K/2', 'K/2', 'TK/1'], [$data->taxStatus(2, '2026-07'), $data->taxStatus(2, '2026-12'), $data->taxStatus(3, '2026-12')]);
    }

    /** The user, 15-12-2026: a PTKP that waits as a Personal Data Change blocks PTKP Changes of that year. */
    public function test_a_ptkp_waiting_as_a_personal_data_change_blocks_ptkp_changes_of_the_year(): void
    {
        $emp = $this->employee('P4');
        $this->record($emp, 'TK/0');
        DB::connection('hris')->table('payroll_runs')->insert(['type' => 'Salary', 'period' => '2026-11', 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
        $no = $this->api('POST', "employees/$emp/records/PTKP", ['data' => ['code' => 'K/0', 'effective_from' => '2026-07-15']])->assertStatus(201)->json('data.number');
        $add = fn () => $this->api('POST', 'transactions', ['type' => '/ptkp_change', 'employee_no' => 'P4', 'request_id' => (string) Str::uuid(), 'data' => ['kode_ptkp' => 'K/1']]);
        $add()->assertStatus(422)->assertJsonPath('errors.tahun.0', "A PTKP can change only once a year. Personal Data Change $no already changes the PTKP for 2027. Post or cancel it first.");
        // canceled: free again
        $id = (int) DB::connection('hris')->table('personal_data_changes')->where('number', $no)->value('id');
        $v = (int) DB::connection('hris')->table('personal_data_changes')->where('id', $id)->value('version');
        $this->api('POST', "data-changes/$id/cancel", ['version' => $v, 'reason' => 'x'])->assertOk();
        $add()->assertStatus(201);
    }

    /** The user, 15-12-2026: joined 16 January 2026, first salary February; once February is posted the PTKP of 2026 cannot be corrected. */
    public function test_a_ptkp_code_is_corrected_only_until_a_salary_of_its_year_is_posted(): void
    {
        $db = DB::connection('hris');
        $put = fn (int $emp, int $rec) => $this->api('PUT', "employees/$emp/records/PTKP/$rec", ['version' => 1, 'is_active' => true, 'data' => ['code' => 'K/1']]);
        // not posted yet: the correction is allowed
        $a = $this->employee('P5', '2026-01-16');
        $put($a, $this->record($a, 'K/0', '2026-01-16'))->assertStatus(201);
        // the salary of February 2026 is posted, also a migrated month
        foreach ([['P6', 0, 'Posted'], ['P7', 1, 'Paid']] as [$no, $old, $status]) {
            $e = $this->employee($no, '2026-01-16');
            $rec = $this->record($e, 'K/0', '2026-01-16');
            $run = $db->table('payroll_runs')->insertGetId(['type' => 'Salary', 'code' => $no, 'period' => '2026-02', 'status' => $status, 'is_historical' => $old, 'engine_version' => 'x', 'created_at' => HrisTime::now()]);
            $db->table('payroll_results')->insert(['run_id' => $run, 'employee_id' => $e, 'status' => 'Posted', 'totals_encrypted' => 'x', 'created_at' => HrisTime::now()]);
            $put($e, $rec)->assertStatus(422)->assertJsonPath('errors.code.0', 'The PTKP of 2026 cannot be corrected: the salary of February 2026 is posted for this employee. A new PTKP counts from 1 January of the next year.');
        }
    }
}
