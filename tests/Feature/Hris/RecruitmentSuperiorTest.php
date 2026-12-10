<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\RecruitmentNewEmployee;

/**
 * Pass Onboarding sends the superior of the offer (Report To, nik_atasan). New Employee takes it as manager_employee_no only
 * once Core HR has added that field; before, it is left out without an error (the user, 10-12-2026).
 */
class RecruitmentSuperiorTest extends HrisTestCase
{
    public function test_the_superior_of_the_offer_reaches_new_employee_only_when_it_has_the_field(): void
    {
        $in = ['employee_profile' => ['tipe_rekrut' => 'new_hire', 'nik_manual' => 'N1', 'nama' => 'Calon', 'nik_atasan' => '9969863458']];

        config(['hris_new_employee.profile' => array_diff_key((array) config('hris_new_employee.profile'), ['manager_employee_no' => 1])]);
        $this->assertArrayNotHasKey('manager_employee_no', app(RecruitmentNewEmployee::class)->map($in)['profile']);

        config(['hris_new_employee.profile' => (array) config('hris_new_employee.profile') + ['manager_employee_no' => ['type' => 'text']]]);
        $this->assertSame('9969863458', app(RecruitmentNewEmployee::class)->map($in)['profile']['manager_employee_no']);

        $in['employee_profile']['nik_atasan'] = null;
        $this->assertArrayNotHasKey('manager_employee_no', app(RecruitmentNewEmployee::class)->map($in)['profile']);
    }
}
