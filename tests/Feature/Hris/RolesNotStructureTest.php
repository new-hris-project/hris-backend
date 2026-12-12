<?php

namespace Tests\Feature\Hris;

use App\Services\DinasHierarchyService;
use App\Services\Hris\RoleHolders;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Business Trip reads roles (User Group) and the employee data of HRIS, not the slots of the organization structure (the user,
 * 10-12-2026: the structure is read only for PTK and the recruiter list of Assign Recruiter).
 */
class RolesNotStructureTest extends HrisTestCase
{
    public function test_the_superiors_of_special_access_follow_the_direct_superiors_of_hris(): void
    {
        $db = DB::connection('hris');
        $now = now();
        foreach (['B1' => 'B', 'C1' => 'C', 'D1' => 'D', 'E1' => 'E', 'I1' => 'I'] as $k => $g) {
            $db->table('master_records')->insert(['collection' => '/tingkat_jabatan', 'record_key' => $k, 'status' => 'Active', 'data' => json_encode(['kode_jl_group' => $g]), 'created_at' => $now]);
        }
        $id = [];
        // Top (I) <- Boss (E) <- Peer (C, same group as the requester) <- Mid (D) ... chain: Req (C) -> Mid (D) -> Peer2 (C) -> Boss (E) -> Top (I)
        foreach ([['TOP', 'I1', null], ['BOSS', 'E1', 'TOP'], ['PEER2', 'C1', 'BOSS'], ['MID', 'D1', 'PEER2'], ['REQ', 'C1', 'MID'], ['LOW', 'B1', 'REQ'], ['GONE', 'D1', null]] as [$no, $lvl, $mgr]) {
            $id[$no] = $db->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'C1',
                'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => $lvl, 'employee_type_code' => 'PMN', 'physical_location_code' => 'OF1',
                'payroll_location_code' => 'OF1', 'join_date' => '2020-01-01', 'birth_date' => '1990-01-01', 'religion_code' => 'R1', 'created_at' => $now,
                'manager_employee_id' => $mgr ? $id[$mgr] : null, 'resign_date' => $no === 'GONE' ? '2020-06-01' : null]);
        }
        $service = new DinasHierarchyService();
        $today = now()->toDateString();

        // up the chain: higher groups C-H only (D, E), not the same group (C) and not above H (I)
        $this->assertSame(['MID', 'BOSS'], $service->superior_niks('REQ', $today));
        // a requester below C, or unknown to HRIS, gets no automatic access
        $this->assertSame([], $service->superior_niks('LOW', $today));
        $this->assertSame([], $service->superior_niks('NOPE', $today));
        // a superior who left is not in the chain: it stops there
        $db->table('employees')->where('employee_no', 'MID')->update(['manager_employee_id' => $id['GONE']]);
        $this->assertSame(['MID'], $service->superior_niks('REQ', $today));
        // the clean-up of the test case deletes the employees: drop the links first
        $db->table('employees')->update(['manager_employee_id' => null]);
    }

    public function test_office_management_is_a_working_button_of_accommodation_and_transport(): void
    {
        $this->account('om', $this->group('OM', 'Ordinary', ['/ess_transport_accommodation' => ['Edit']]), ['employee_no' => 'E301']);
        $this->account('view', $this->group('OMV', 'Ordinary', ['/ess_transport_accommodation' => []]), ['employee_no' => 'E302']);
        $this->account('other', $this->group('OT', 'Ordinary', ['/agama' => ['Edit']]), ['employee_no' => 'E303']);
        Cache::forget('access_holders:'.RoleHolders::OM_EMAIL_KEY);

        // the emails meant for OM go to the users who work in Accommodation & Transport, not to the holders of an OM slot
        $this->assertSame(['E301'], (new RoleHolders())->om());
    }

    public function test_ess_asks_hris_who_gets_the_om_emails_with_its_service_key(): void
    {
        $this->account('om', $this->group('OM', 'Ordinary', ['/ess_transport_accommodation' => ['Post']]), ['employee_no' => 'E311']);
        $this->account('med', $this->group('MED', 'Ordinary', ['/ess_medical_claim' => ['Approve']]), ['employee_no' => 'E312']);
        $this->account('medv', $this->group('MEDV', 'Ordinary', ['/ess_medical_claim' => ['Edit']]), ['employee_no' => 'E313']);
        config(['hris_bridge.enabled' => true, 'hris_bridge.service_key' => 'svc-secret']);
        $url = '/hris-ess/role-holders?key=';

        // no key, a wrong key: refused
        $this->getJson($url.RoleHolders::OM_EMAIL_KEY)->assertStatus(401);
        $this->getJson($url.RoleHolders::OM_EMAIL_KEY, ['X-Service-Key' => 'wrong'])->assertStatus(401);
        $ok = ['X-Service-Key' => 'svc-secret'];
        // Business Trip: a working button of Accommodation & Transport; Medical: Approve of Medical Process
        $this->getJson($url.RoleHolders::OM_EMAIL_KEY, $ok)->assertOk()->assertJsonPath('data.niks', ['E311']);
        $this->getJson($url.'hris_web.ess.ess_medical_claim.send_email', $ok)->assertOk()->assertJsonPath('data.niks', ['E312']);
        // only the listed send email keys
        $this->getJson($url.'hris_web.om.ess_transport_accommodation.view', $ok)->assertStatus(422);
        // without a secret set the route stays closed, and it is off with the bridge
        config(['hris_bridge.service_key' => '']);
        $this->getJson($url.RoleHolders::OM_EMAIL_KEY, ['X-Service-Key' => ''])->assertStatus(401);
        config(['hris_bridge.enabled' => false]);
        $this->getJson($url.RoleHolders::OM_EMAIL_KEY, $ok)->assertNotFound();
    }

    public function test_the_unpaid_leave_approvers_hold_the_right_and_see_the_employee(): void
    {
        $db = DB::connection('hris');
        $emp = fn (string $no, string $company, string $loc) => $db->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Person '.$no,
            'employment_status' => 'Active', 'company_code' => $company, 'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C2',
            'employee_type_code' => 'PMN', 'physical_location_code' => $loc, 'payroll_location_code' => $loc, 'join_date' => '2020-01-01', 'created_at' => now()]);
        $emp('PA1', 'O01', 'KP01');
        $emp('PB1', 'J05', 'SS09');
        $selected = ['member_rule' => json_encode(['member' => 'User', 'trustee' => 'Selected'])];
        $right = ['/unpaid_leave_approval' => ['Approve']];
        // company O01 only; company J05 only; every company; O01 without the button
        $ga = $this->group('UA', 'Ordinary', $right, $selected);
        $db->table('access_group_companies')->insert(['group_id' => $ga, 'company_code' => 'O01']);
        $gb = $this->group('UB', 'Ordinary', $right, $selected);
        $db->table('access_group_companies')->insert(['group_id' => $gb, 'company_code' => 'J05']);
        $gall = $this->group('UALL', 'Ordinary', $right);
        $gview = $this->group('UV', 'Ordinary', ['/unpaid_leave_approval' => []], $selected);
        $db->table('access_group_companies')->insert(['group_id' => $gview, 'company_code' => 'O01']);
        $this->account('ua', $ga, ['employee_no' => 'E321']);
        $this->account('ub', $gb, ['employee_no' => 'E322']);
        $this->account('uall', $gall, ['employee_no' => 'E323']);
        $this->account('uv', $gview, ['employee_no' => 'E324']);
        config(['hris_bridge.enabled' => true, 'hris_bridge.service_key' => 'svc-secret']);
        $ok = ['X-Service-Key' => 'svc-secret'];
        $url = '/hris-ess/role-holders?key='.RoleHolders::UNPAID_LEAVE_KEY;

        $niks = fn (string $q) => collect($this->getJson($url.$q, $ok)->assertOk()->json('data.niks'))->sort()->values()->all();
        // the button and a data scope with the employee's company: any position may hold it (not only VP HR)
        $this->assertSame(['E321', 'E323'], $niks('&employee_no=PA1'));
        $this->assertSame(['E322', 'E323'], $niks('&employee_no=PB1'));
        // without the employee nobody: an approver is always for one employee
        $this->assertSame([], $niks(''));
        $this->assertSame([], $niks('&employee_no=NOPE'));
    }
}
