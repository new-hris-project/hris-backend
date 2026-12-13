<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/** Save as Draft on the server: shared by everyone with the same access, within their data access. All data are fictional. */
class DraftTest extends HrisTestCase
{
    private const SK = '/trn_personal_salary';

    private function people(): void
    {
        foreach ([['E1', 'KP01'], ['E2', 'KP02']] as [$no, $loc]) {
            DB::connection('hris')->table('employees')->insert(['employee_no' => $no, 'full_name' => 'Person '.$no, 'employment_status' => 'Active', 'company_code' => 'O01',
                'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => $loc,
                'payroll_location_code' => $loc, 'join_date' => '2026-01-01', 'created_at' => HrisTime::now()]);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->account('admin2', $this->group('ADM2', 'Administrator'));
        $k2 = $this->group('K2', 'Ordinary', [self::SK => ['Add', 'Edit']], ['member_rule' => '{"trustee":"Selected"}',
            'criteria' => '{"loc":true,"jl":false,"dep":false}', 'data_scope' => '{"loc":["KP02"]}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $k2, 'company_code' => 'O01']);
        $this->account('kp02only', $k2);
        $this->account('nobody', $this->group('NO', 'Ordinary', ['/audit_trail' => ['Export']]));
    }

    public function test_a_draft_is_kept_on_the_server_and_another_user_with_the_same_access_goes_on_with_it(): void
    {
        $this->people();
        $this->signIn('admin1')->assertOk();
        $id = $this->api('POST', 'drafts', ['route' => self::SK, 'data' => ['nik' => 'E1', 'tanggal_efektif' => '2026-11-01', 'upah_baru' => '7319777']])->assertOk()->json('data.id');
        $this->assertStringNotContainsString('7319777', (string) DB::connection('hris_owner')->table('form_drafts')->where('id', $id)->value('data_encrypted'));

        $this->signIn('admin2')->assertOk();
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.data.upah_baru', '7319777');
        $this->api('POST', 'drafts', ['route' => self::SK, 'id' => $id, 'data' => ['nik' => 'E1', 'tanggal_efektif' => '2026-11-01', 'upah_baru' => '7319888']])->assertOk();
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertJsonPath('data.0.data.upah_baru', '7319888')->assertJsonCount(1, 'data');

        // only within the data access: KP02 only does not see the draft of E1 and cannot keep one for E1
        $this->signIn('kp02only')->assertOk();
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertOk()->assertJsonCount(0, 'data');
        $this->api('POST', 'drafts', ['route' => self::SK, 'data' => ['nik' => 'E1']])->assertStatus(422);
        $this->api('POST', 'drafts', ['route' => self::SK, 'id' => $id, 'data' => ['nik' => 'E2']])->assertStatus(404);
        $this->api('DELETE', "drafts/$id")->assertStatus(404);
        $this->api('POST', 'drafts', ['route' => self::SK, 'data' => ['nik' => 'E2']])->assertOk();

        // no access to the menu, no drafts
        $this->signIn('nobody')->assertOk();
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertStatus(403);

        $this->signIn('admin1')->assertOk();
        $this->api('DELETE', "drafts/$id")->assertOk();
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee_no', 'E2');
        $this->assertSame(2, DB::connection('hris')->table('audit_logs')->where('action', 'Save draft')->where('record', 'like', "Draft #$id%")->count());
    }

    /** pen test 13-12-2026: a draft without an employee stays with its maker; saving or deleting needs Add or Edit */
    public function test_a_draft_without_an_employee_is_only_for_its_maker_and_saving_needs_add_or_edit(): void
    {
        $this->people();
        $view = $this->group('VIEW', 'Ordinary', [self::SK => []]);
        $this->account('viewer', $view);
        $this->signIn('kp02only')->assertOk();
        $own = $this->api('POST', 'drafts', ['route' => self::SK, 'data' => ['tanggal_efektif' => '2026-11-01', 'upah_baru' => '7319555']])->assertOk()->json('data.id');
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertOk()->assertJsonPath('data.0.id', $own);

        // another user with the menu does not see, change or delete it; the Administrator does
        $this->signIn('viewer')->assertOk();
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertOk()->assertJsonCount(0, 'data');
        $this->api('POST', 'drafts', ['route' => self::SK, 'data' => ['tanggal_efektif' => '2026-11-01']])->assertStatus(403);
        $this->api('DELETE', "drafts/$own")->assertStatus(403);
        $this->signIn('admin1')->assertOk();
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertOk()->assertJsonPath('data.0.id', $own);
        $this->api('POST', 'drafts', ['route' => self::SK, 'data' => ['tanggal_efektif' => '2026-12-01']])->assertOk();
        $this->signIn('kp02only')->assertOk();
        $this->api('GET', 'drafts?route='.urlencode(self::SK))->assertOk()->assertJsonCount(1, 'data');
        $this->api('DELETE', "drafts/$own")->assertOk();
    }
}
