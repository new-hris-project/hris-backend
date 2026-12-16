<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/** Salary by Schedule list filters (the user, 16-12-2026). All people and amounts in these tests are fictional. */
class SalaryScheduleListTest extends HrisTestCase
{
    private function employee(string $no, string $status): int
    {
        return DB::connection('hris')->table('employees')->insertGetId([
            'employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => $status, 'company_code' => 'O01', 'department_code' => 'D1',
            'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2020-01-01', 'created_at' => HrisTime::now(),
        ]);
    }

    private function schedule(int $employee, string $item, string $status, string $from, ?string $to): void
    {
        $db = DB::connection('hris');
        $id = $db->table('transactions')->insertGetId(['type' => '/salary_by_schedule', 'employee_id' => $employee, 'company_code' => 'O01', 'location_code' => 'KP01',
            'department_code' => 'D1', 'job_level_code' => 'C1', 'transaction_date' => $from, 'effective_date' => $from, 'effective_to' => $to, 'status' => $status,
            'data' => '{}', 'created_at' => HrisTime::now()]);
        $db->table('transaction_lines')->insert(['transaction_id' => $id, 'line_no' => 1, 'item_code' => $item, 'effective_from' => $from, 'effective_to' => $to]);
    }

    public function test_the_list_filters_by_item_employee_status_and_schedule_status_and_lists_the_items(): void
    {
        $db = DB::connection('hris');
        foreach ([['I10', 'Active', '{"metode":"Items by Schedule"}'], ['D55', 'Active', '{"metode":"Items by Schedule"}'], ['D52', 'Inactive', '{"metode":"Items by Schedule"}'],
            ['I12', 'Active', '{"metode":"Editable"}'], ['I99', 'Inactive', '{"metode":"Items by Schedule"}']] as [$k, $s, $d]) {
            $db->table('master_records')->insert(['collection' => '/komponen_gaji', 'record_key' => $k, 'name' => 'Item '.$k, 'status' => $s, 'data' => $d, 'created_at' => HrisTime::now()]);
        }
        $today = HrisTime::today();
        $past = date('Y-m-d', strtotime($today.' -1 year'));
        $yesterday = date('Y-m-d', strtotime($today.' -1 day'));
        $future = date('Y-m-d', strtotime($today.' +1 month'));
        $a = $this->employee('E1', 'Active');
        $b = $this->employee('E2', 'Inactive');
        $this->schedule($a, 'I10', 'Posted', $past, null);          // active, open end
        $this->schedule($a, 'I10', 'Posted', $past, $today);        // active, ends today
        $this->schedule($a, 'I10', 'Posted', $past, $yesterday);    // ended
        $this->schedule($a, 'I10', 'Posted', $future, null);        // not started yet
        $this->schedule($a, 'I10', 'Open', $past, null);            // not posted
        $this->schedule($b, 'I10', 'Posted', $past, null);          // active schedule of a leaver
        $this->schedule($a, 'D52', 'Posted', $past, null);          // another item
        $g = $this->group('ADM', 'Administrator');
        $this->account('admin1', $g);
        $this->signIn('admin1')->assertOk();

        $get = fn (string $q) => $this->api('GET', 'transactions?type=%2Fsalary_by_schedule&counts=1&limit=50'.$q)->assertOk();
        $this->assertSame(6, $get('&item_code=I10')->json('data.total'));
        $this->assertSame(5, $get('&item_code=I10&employee_status=Active')->json('data.total'));
        $this->assertSame(1, $get('&item_code=I10&employee_status=Inactive')->json('data.total'));
        $this->assertSame(2, $get('&item_code=I10&employee_status=Active&schedule_status=active')->json('data.total'));
        $this->assertSame(3, $get('&item_code=I10&employee_status=Active&schedule_status=inactive')->json('data.total'));
        $this->assertSame(3, $get('&item_code=I10&schedule_status=active')->json('data.total'));
        // the counts follow every filter except the record status; the record status picks one of them
        $r = $get('&item_code=I10&employee_status=Active&status=Open');
        $this->assertSame([1, ['Open' => 1, 'Posted' => 4]], [$r->json('data.total'), $r->json('data.counts')]);
        $this->assertSame(1, $get('&item_code=D52')->json('data.total'));
        $this->assertSame(1, $get('&item_code=I10&search=E2')->json('data.total'));
        // All types sorted by Employee ID (the default of the screen, the user 16-12-2026): E2 last, E2 first when descending
        $this->assertSame(['E1', 'E1', 'E1', 'E1', 'E1', 'E1', 'E2'], array_column($get('&sort=employee_no:asc,transaction_date:desc')->json('data.rows'), 'employee_no'));
        $this->assertSame('E2', $get('&sort=employee_no:desc')->json('data.rows.0.employee_no'));
        // the items: those used by records and the active items by schedule, in code order; not another method, not an unused inactive item
        $this->assertSame([['D52', 'Inactive'], ['D55', 'Active'], ['I10', 'Active']], array_map(fn ($x) => [$x['code'], $x['status']], $get('&items=1&limit=1')->json('data.items')));
        $this->api('GET', 'transactions?type=%2Fsalary_by_schedule&schedule_status=soon')->assertStatus(422);
        $this->api('GET', 'transactions?type=%2Fsalary_by_schedule&employee_status=Left')->assertStatus(422);
    }
}
