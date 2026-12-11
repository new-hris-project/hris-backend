<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/** All people in these tests are fictional. */
class MassLeaveTest extends HrisTestCase
{
    private function employee(string $no, array $more = []): int
    {
        return DB::connection('hris')->table('employees')->insertGetId($more + ['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active',
            'company_code' => 'O01', 'department_code' => 'D01', 'job_title_code' => 'J01', 'job_level_code' => 'L01', 'employee_type_code' => 'PERM',
            'physical_location_code' => 'JKT', 'payroll_location_code' => 'JKT', 'join_date' => '2020-01-01', 'created_at' => HrisTime::now()]);
    }

    public function test_a_new_mass_leave_is_refused_because_it_is_set_up_in_ess(): void
    {
        $this->employee('A');
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        foreach (['mass-leaves/check', 'mass-leaves'] as $path) {
            $this->api('POST', $path, ['leave_date' => '2026-12-24', 'description' => 'Cuti bersama Natal', 'short' => 'Deduct'])->assertStatus(410)
                ->assertJsonPath('code', 'MASS_LEAVE_ESS');
        }
        $this->assertSame([], $this->api('GET', 'mass-leaves')->assertOk()->json('data'));
    }

    public function test_a_user_without_the_menu_cannot_post_a_mass_leave(): void
    {
        $this->employee('A');
        $this->account('u1', $this->group('ORD', 'Ordinary', ['/ess_mass_leave' => []]));
        $this->signIn('u1')->assertOk();
        $this->api('GET', 'mass-leaves')->assertOk();
        $this->api('POST', 'mass-leaves', ['leave_date' => '2026-12-24', 'description' => 'X', 'short' => 'Deduct'])->assertStatus(403);
    }
}
