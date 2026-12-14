<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/**
 * UAT 14-12-2026: PPh-21 Employee Define and BPJS Kesehatan / TK Membership refuse a change for an inactive employee (only the
 * PPh Method End Date may change); an additional member chosen from the family data takes the name and relation of that row;
 * a new additional member that waits for approval is listed with its request. All data is fictional.
 */
class UatMembership1214Test extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/pph_template' => ['T1', 'T2'], '/family_relation' => ['SP', 'CH'], '/bpjs_kesehatan' => ['BK1']] as $c => $keys) {
            foreach ($keys as $k) {
                DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $c, 'record_key' => $k],
                    ['name' => ['SP' => 'Spouse', 'CH' => 'Child'][$k] ?? 'Name '.$k, 'status' => 'Active', 'data' => json_encode((object) []), 'created_at' => HrisTime::now()]);
            }
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function employee(string $no, string $status): int
    {
        return DB::connection('hris')->table('employees')->insertGetId(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => $status, 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01',
            'payroll_location_code' => 'KP01', 'grade_code' => 'C', 'join_date' => '2025-01-01', 'created_at' => HrisTime::now()]);
    }

    private function record(int $emp, string $type, array $cols): int
    {
        return DB::connection('hris')->table('employee_assignments')->insertGetId($cols + ['employee_id' => $emp, 'type' => $type, 'effective_from' => '2025-01-01',
            'is_active' => true, 'created_at' => HrisTime::now()]);
    }

    public function test_an_inactive_employee_changes_only_the_end_date_of_the_pph_method(): void
    {
        $emp = $this->employee('X1', 'Inactive');
        $tpl = $this->record($emp, 'PPH_TEMPLATE', ['code' => 'T1', 'effective_to' => '2026-11-30']);
        $ptkp = $this->record($emp, 'PTKP', ['code' => 'TK/0', 'effective_to' => '2026-11-30']);
        $health = $this->record($emp, 'BPJS_HEALTH', ['is_member' => true, 'code' => 'BK1', 'effective_to' => '2026-11-30']);
        $tk = $this->record($emp, 'BPJS_EMPLOYMENT', ['is_member' => true, 'effective_to' => '2026-11-30']);
        $u = "employees/$emp/records";
        $msg = 'This employee is inactive. Only the PPh Method End Date can be changed.';
        $this->api('POST', "$u/PTKP", ['data' => ['code' => 'K/0', 'effective_from' => '2026-12-01']])->assertStatus(409)->assertJsonPath('code', 'INACTIVE')->assertJsonPath('message', $msg);
        $this->api('PUT', "$u/PTKP/$ptkp", ['version' => 1, 'is_active' => true, 'data' => ['code' => 'K/0']])->assertStatus(409)->assertJsonPath('code', 'INACTIVE');
        $this->api('POST', "$u/LINK_PAYROLL", ['data' => ['code' => 'Yes', 'effective_from' => '2026-12-01']])->assertStatus(409)->assertJsonPath('code', 'INACTIVE');
        $this->api('POST', "$u/PPH_TEMPLATE", ['data' => ['code' => 'T2', 'effective_from' => '2026-12-01']])->assertStatus(409)->assertJsonPath('code', 'INACTIVE');
        $this->api('PUT', "$u/PPH_TEMPLATE/$tpl", ['version' => 1, 'is_active' => true, 'data' => ['code' => 'T2']])->assertStatus(409)->assertJsonPath('code', 'INACTIVE');
        // the end date alone (a THR paid after leaving), also with the code unchanged
        $this->api('PUT', "$u/PPH_TEMPLATE/$tpl", ['version' => 1, 'is_active' => true, 'data' => ['code' => 'T1', 'effective_to' => '2026-12-31']])->assertStatus(201)->assertJsonPath('data.pending', true);
        // BPJS Kesehatan and TK
        foreach ([['BPJS_HEALTH', $health], ['BPJS_EMPLOYMENT', $tk]] as [$kind, $id]) {
            $this->api('PUT', "$u/$kind/$id", ['version' => 1, 'is_active' => true, 'data' => ['effective_to' => '2026-12-31']])->assertStatus(409)->assertJsonPath('code', 'INACTIVE');
            $this->api('POST', "$u/$kind", ['data' => ['is_member' => 'Yes', 'effective_from' => '2026-12-01']])->assertStatus(409)->assertJsonPath('code', 'INACTIVE');
        }
        // an active employee is not refused for being inactive
        $act = $this->employee('A1', 'Active');
        $this->record($act, 'PTKP', ['code' => 'TK/0']);
        $this->api('POST', "employees/$act/records/PTKP", ['data' => ['code' => 'K/0', 'effective_from' => '2026-12-01']])->assertStatus(201);
    }

    public function test_a_member_from_the_family_data_and_a_waiting_member_in_the_list(): void
    {
        $db = DB::connection('hris');
        $emp = $this->employee('F1', 'Active');
        $fam = $db->table('employee_details')->insertGetId(['employee_id' => $emp, 'section' => 'family', 'sequence' => 1, 'name' => 'Member One', 'type_code' => 'Istri',
            'data' => json_encode(['nama' => 'Member One', 'rel' => 'Istri']), 'is_active' => true, 'created_at' => HrisTime::now()]);
        $other = $this->employee('F2', 'Active');
        $alien = $db->table('employee_details')->insertGetId(['employee_id' => $other, 'section' => 'family', 'sequence' => 1, 'name' => 'Member Two', 'type_code' => 'CH',
            'data' => json_encode(['nama' => 'Member Two', 'rel' => 'CH']), 'is_active' => true, 'created_at' => HrisTime::now()]);
        $u = "employees/$emp/bpjs-family";
        // a typed name or relation that differs from the family row is refused; a row of another employee is not found
        $this->api('POST', $u, ['data' => ['family_id' => $fam, 'name' => 'Someone Else', 'effective_from' => '2026-12-01']])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->api('POST', $u, ['data' => ['family_id' => $fam, 'relation_code' => 'CH', 'effective_from' => '2026-12-01']])->assertStatus(422)->assertJsonValidationErrors(['relation_code']);
        $this->api('POST', $u, ['data' => ['family_id' => $alien, 'effective_from' => '2026-12-01']])->assertStatus(422)->assertJsonValidationErrors(['family_id']);
        $this->assertSame([], $this->api('GET', $u)->assertOk()->json('data'));
        // the name and relation come from the family row (the old word Istri = the master Spouse)
        $r = $this->api('POST', $u, ['data' => ['family_id' => $fam, 'effective_from' => '2026-12-01']])->assertStatus(201)->json('data');
        $list = $this->api('GET', $u)->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame([true, 'Open', $r['number'], 'Member One', 'SP', null], [$list[0]['pending'], $list[0]['status'], $list[0]['request_number'], $list[0]['name'], $list[0]['relation_code'], $list[0]['id']]);
        // posted counts as a member, no longer waiting
        $v = (int) $db->table('personal_data_changes')->where('id', $r['id'])->value('version');
        $this->api('POST', "data-changes/{$r['id']}/approve", ['version' => $v])->assertOk();
        $this->api('POST', "data-changes/{$r['id']}/post", ['version' => $v + 1])->assertOk()->assertJsonPath('data.status', 'Posted');
        $list = $this->api('GET', $u)->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertArrayNotHasKey('pending', $list[0]);
        $this->assertSame(['Member One', 'SP'], [$list[0]['name'], $list[0]['relation_code']]);
        $this->assertSame(['F1' => 1], $this->api('GET', 'employees/bpjs-family-counts')->assertOk()->json('data'));
    }
}
