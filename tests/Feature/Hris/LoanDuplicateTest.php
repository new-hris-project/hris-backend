<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Employee Loan duplicates (the user, 17-12-2026): the same employee + loan type + loan amount + effective date is refused;
 * another amount or another effective date of the same type is a new loan. Cancelled records do not count. All data is fictional.
 */
class LoanDuplicateTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['E1', 'E2', 'E3'] as $no) {
            $id = DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D1',
                'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01', 'join_date' => '2025-01-01', 'created_at' => HrisTime::now()]);
            $this->salary($id, '10000000');
        }
        foreach ([['/perusahaan', 'O01', []], ['/tipe_pinjaman', 'L01', []], ['/policy', 'loan', ['multi' => 'Yes']]] as [$c, $k, $d]) {
            DB::connection('hris')->table('master_records')->insert(['collection' => $c, 'record_key' => $k, 'name' => $k, 'status' => 'Active', 'data' => json_encode((object) $d), 'created_at' => HrisTime::now()]);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function add(string $no, string $total, string $effective = '2026-12-01', array $more = [])
    {
        return $this->api('POST', 'transactions', ['type' => '/employee_loan', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
            'data' => ['loan_type' => 'L01', 'handover_date' => '2026-12-01', 'effective_date' => $effective, 'loan_by' => 'By Tenor', 'total' => $total, 'tenor' => '1'] + $more]);
    }

    public function test_an_upload_of_many_employees_with_one_type_and_date_and_other_amounts_is_saved(): void
    {
        // an upload saves row by row: E1, E2, E3 with one type, one date, tenor 1 and other amounts
        foreach (['E1' => '1500000', 'E2' => '2500000', 'E3' => '1500000'] as $no => $total) {
            $this->add($no, $total)->assertStatus(201);
        }
        // the same file again: every row is an exact copy and is refused with its amount
        $again = $this->add('E2', '2500000')->assertStatus(422);
        $this->assertStringContainsString('same loan type, loan amount and effective date', $again->json('errors.loan_type.0'));
        $this->assertStringContainsString('2,500,000', $again->json('errors.loan_type.0'));
        // the amount as typed with decimals or separators is still the same amount
        $this->add('E2', '2500000.00')->assertStatus(422);
    }

    public function test_the_same_type_and_date_with_another_amount_or_another_date_is_a_new_loan(): void
    {
        $first = $this->add('E1', '1000000')->assertStatus(201)->json('data.id');
        $this->add('E1', '2000000')->assertStatus(201);
        $this->add('E1', '1000000', '2027-01-01')->assertStatus(201);
        $this->add('E1', '1000000')->assertStatus(422);
        // amounts of 10 digits and more are compared whole (not only their first 10 characters)
        $this->add('E1', '12345678901')->assertStatus(201);
        $this->add('E1', '12345678902')->assertStatus(201);
        $this->add('E1', '12345678902')->assertStatus(422);
        // a cancelled loan does not count
        $this->api('POST', "transactions/$first/cancel", ['version' => 1, 'reason' => 'Wrong amount'])->assertOk();
        $this->add('E1', '1000000')->assertStatus(201);
    }

    public function test_changing_a_loan_into_an_exact_copy_is_refused(): void
    {
        $this->add('E1', '1000000')->assertStatus(201);
        $second = $this->add('E1', '3000000')->assertStatus(201)->json('data.id');
        $this->api('PUT', "transactions/$second", ['version' => 1, 'data' => ['total' => '1000000']])->assertStatus(422);
        $this->api('PUT', "transactions/$second", ['version' => 1, 'data' => ['total' => '4000000']])->assertOk();
    }
}
