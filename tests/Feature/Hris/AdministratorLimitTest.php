<?php

namespace Tests\Feature\Hris;

use Illuminate\Support\Facades\DB;

/** At most 3 active users in all Administrator and Company Administrator groups together; the maximum is a Sign-in Rules setting (the user, 16-12-2026). */
class AdministratorLimitTest extends HrisTestCase
{
    private const FULL = 'Administrator and Company Administrator groups can have at most 3 active users in total (now 3: ADM 2, SUP 1). Make another user inactive or move them to another group first.';

    private int $adm;

    private int $sup;

    private int $ord;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adm = $this->group('ADM', 'Administrator', [], ['is_core' => true]);
        $this->sup = $this->group('SUP', 'Administrator');
        $this->ord = $this->group('ORD', 'Ordinary', ['/agama' => []]);
        $this->account('admin1', $this->adm);
        $this->account('admin2', $this->adm, ['expires_on' => '2020-01-31']); // an expired user ID still holds the role
        $this->account('admin3', $this->sup);
        $this->signIn('admin1')->assertOk();
    }

    private function body(int $id, int $group, string $status, array $more = []): array
    {
        return $more + ['version' => (int) DB::connection('hris')->table('users')->where('id', $id)->value('version'), 'name' => 'Test Person',
            'employee_no' => $this->person('E'.$id), 'group_id' => $group, 'is_admin_view' => false, 'status' => $status];
    }

    private function groupBody(int $id, string $status): array
    {
        return ['version' => (int) DB::connection('hris')->table('access_groups')->where('id', $id)->value('version'), 'name' => 'SUP2',
            'member_rule' => ['member' => 'User', 'trustee' => 'All'], 'criteria' => ['org' => false, 'jl' => false, 'loc' => false, 'dep' => false],
            'data_scope' => ['loc' => [], 'jl' => [], 'org' => []], 'companies' => [], 'menus' => [], 'status' => $status];
    }

    public function test_a_fourth_administrator_is_refused_on_every_path(): void
    {
        // a new user is Open (cannot sign in); it is refused when it is activated
        $new = $this->api('POST', 'users', ['user_id' => 'admin4', 'name' => 'New', 'employee_no' => $this->person('N4'), 'group_id' => $this->sup,
            'is_admin_view' => false, 'status' => 'Active'])->assertStatus(201)->json('data.user.id');
        $this->api('PUT', "users/$new", $this->body($new, $this->sup, 'Active'))->assertStatus(422)->assertJsonPath('errors.group_id.0', self::FULL);
        $this->assertSame('Open', DB::connection('hris')->table('users')->where('id', $new)->value('status'));

        // moving an ordinary user into an Administrator group
        $u = $this->account('user1', $this->ord);
        $this->api('PUT', "users/$u", $this->body($u, $this->adm, 'Active'))->assertStatus(422)->assertJsonPath('errors.group_id.0', self::FULL);
        $this->assertSame($this->ord, (int) DB::connection('hris')->table('users')->where('id', $u)->value('group_id'));

        // reactivating an inactive Administrator user
        $old = $this->account('admin5', $this->sup, ['status' => 'Inactive', 'inactive_reason' => 'Moved away']);
        $this->api('PUT', "users/$old", $this->body($old, $this->sup, 'Active'))->assertStatus(422)->assertJsonPath('errors.group_id.0', self::FULL);

        // an inactive Administrator group with an active user made active again
        $g = $this->group('SUP2', 'Administrator', [], ['status' => 'Inactive']);
        $this->account('admin6', $g);
        $this->api('PUT', "access-groups/$g", $this->groupBody($g, 'Active'))->assertStatus(422)->assertJsonPath('errors.status.0', self::FULL);
        $this->assertSame('Inactive', DB::connection('hris')->table('access_groups')->where('id', $g)->value('status'));

        // other changes of a full set of Administrators still save
        $this->api('PUT', "users/$new", $this->body($new, $this->sup, 'Open', ['email' => 'a@example.com']))->assertOk();

        // a Company Administrator group counts too (the user, 16-12-2026)
        $ca = $this->group('CA', 'Company Administrator');
        $c = $this->account('cadmin', $this->ord);
        $this->api('PUT', "users/$c", $this->body($c, $ca, 'Active'))->assertStatus(422)->assertJsonPath('errors.group_id.0', self::FULL);
        $this->assertSame($this->ord, (int) DB::connection('hris')->table('users')->where('id', $c)->value('group_id'));
    }

    public function test_company_administrators_share_the_places_and_more_than_the_maximum_stay(): void
    {
        $a3 = (int) DB::connection('hris')->table('users')->where('user_id', 'admin3')->value('id');
        $this->api('PUT', "users/$a3", $this->body($a3, $this->ord, 'Active'))->assertOk();
        $ca = $this->group('CA', 'Company Administrator');
        $c = $this->account('cadmin', $this->ord);
        $this->api('PUT', "users/$c", $this->body($c, $ca, 'Active'))->assertOk();
        $this->api('GET', 'settings/security')->assertOk()->assertJsonPath('data.admins_now', ['ADM' => 2, 'CA' => 1]);
        $this->api('PUT', "users/$a3", $this->body($a3, $this->sup, 'Active'))->assertStatus(422)
            ->assertJsonPath('errors.group_id.0', 'Administrator and Company Administrator groups can have at most 3 active users in total (now 3: ADM 2, CA 1). Make another user inactive or move them to another group first.');

        // more than the maximum from before the rule: nothing changes for those users, their other edits still save
        $c2 = $this->account('cadmin2', $ca);
        $this->api('PUT', "users/$c2", $this->body($c2, $ca, 'Active', ['email' => 'b@example.com']))->assertOk();
        $this->api('PUT', "users/$c", $this->body($c, $this->adm, 'Active'))->assertOk(); // a move between counted groups does not raise it
        $this->api('PUT', "users/$a3", $this->body($a3, $ca, 'Active'))->assertStatus(422);
    }

    public function test_inactivating_or_moving_frees_a_place(): void
    {
        $u = $this->account('user1', $this->ord);
        $a3 = (int) DB::connection('hris')->table('users')->where('user_id', 'admin3')->value('id');
        $this->api('PUT', "users/$a3", $this->body($a3, $this->ord, 'Active'))->assertOk();
        $this->api('PUT', "users/$u", $this->body($u, $this->adm, 'Active'))->assertOk();
        $this->api('PUT', "users/$a3", $this->body($a3, $this->sup, 'Active'))->assertStatus(422);

        $a2 = (int) DB::connection('hris')->table('users')->where('user_id', 'admin2')->value('id');
        $this->api('PUT', "users/$a2", $this->body($a2, $this->adm, 'Inactive', ['reason' => 'Left the HR team']))->assertOk();
        $this->api('PUT', "users/$a3", $this->body($a3, $this->sup, 'Active'))->assertOk();
        $this->assertSame(3, DB::connection('hris')->table('users as u')->join('access_groups as g', 'g.id', '=', 'u.group_id')
            ->whereIn('g.type', ['Administrator', 'Company Administrator'])->where('u.status', 'Active')->count());
    }

    public function test_the_maximum_is_a_setting_not_below_the_count_and_only_for_an_administrator(): void
    {
        $this->api('GET', 'settings/security')->assertOk()->assertJsonPath('data.value.admins', 3)->assertJsonPath('data.admins_now', ['ADM' => 2, 'SUP' => 1]);
        $v = ['min' => 8, 'complex' => 'Yes', 'lock' => 5, 'exp' => 90, 'sess' => 30];
        $this->api('PUT', 'settings/security', $v + ['version' => 1, 'admins' => 2])->assertStatus(422)
            ->assertJsonPath('errors.admins.0', 'The maximum cannot be below the 3 active Administrator and Company Administrator users now. Make users inactive or move them to another group first.');
        // a screen without the field keeps the value
        $this->api('PUT', 'settings/security', $v + ['version' => 1])->assertOk()->assertJsonPath('data.value.admins', 3);
        $this->api('PUT', 'settings/security', $v + ['version' => 2, 'admins' => 4])->assertOk()->assertJsonPath('data.value.admins', 4);
        $u = $this->account('user1', $this->ord);
        $this->api('PUT', "users/$u", $this->body($u, $this->adm, 'Active'))->assertOk();
        $this->api('PUT', 'settings/security', $v + ['version' => 3, 'admins' => 3])->assertStatus(422);

        // neither an ordinary user nor a Company Administrator changes it
        $this->account('ord1', $this->group('ORD2', 'Ordinary', ['/user_manager' => ['Edit'], '/policy' => ['Edit']]));
        $this->signIn('ord1')->assertOk();
        $this->api('PUT', 'settings/security', $v + ['version' => 3, 'admins' => 10])->assertStatus(403);
        $this->account('ca1', $this->group('CA', 'Company Administrator'));
        $this->signIn('ca1')->assertOk();
        $this->api('PUT', 'settings/security', $v + ['version' => 3, 'admins' => 10])->assertStatus(403);
        $this->assertSame(4, json_decode(DB::connection('hris')->table('settings')->where('setting_key', 'security')->value('value'), true)['admins']);
    }
}
