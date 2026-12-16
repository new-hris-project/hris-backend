<?php

namespace Tests\Feature\Hris;

class SystemTest extends HrisTestCase
{
    public function test_only_the_administrator_sees_the_environment_and_the_backups(): void
    {
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->account('user1', $this->group('USR'));
        $this->signIn('user1')->assertOk();
        $this->api('GET', 'system/info')->assertStatus(403);
        $this->api('POST', 'system/backup')->assertStatus(403);
        $this->signIn('admin1')->assertOk();
        $info = $this->api('GET', 'system/info')->assertOk()->json('data');
        $this->assertSame('hris_test', $info['database']);
        $this->assertArrayHasKey('employees', $info['counts']);
        $this->api('GET', 'system/backups/hris_backup_20260101_000000.sql')->assertStatus(404);
        $this->api('GET', 'system/backups/..%2F.env')->assertStatus(404);
    }

    public function test_on_a_server_it_makes_the_backups_and_the_page_shows_only_the_last_one(): void
    {
        config(['hris.local_only' => false]);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $this->api('POST', 'system/backup')->assertStatus(403)->assertJsonPath('code', 'IT_BACKUP');
        $this->api('GET', 'system/backups/hris_backup_20260101_000000.sql')->assertStatus(403);
        $dir = storage_path('hris-backups');
        is_dir($dir) || mkdir($dir, 0700, true);
        $f = $dir.DIRECTORY_SEPARATOR.'it_nightly_test.sql.gz';
        file_put_contents($f, 'x');
        touch($f, strtotime('2026-12-03 23:00:00'));
        try {
            $info = $this->api('GET', 'system/info')->assertOk()->json('data');
            $this->assertSame([false, [], '2026-12-03 23:00:00'], [$info['can_backup'], $info['backups'], $info['last_backup']]);
        } finally {
            @unlink($f);
        }
    }

    public function test_the_old_api_of_the_team_is_not_served(): void
    {
        $uris = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri());
        $this->assertSame([], $uris->filter(fn ($u) => str_starts_with($u, 'api/') || $u === '/')->values()->all());
        $this->assertTrue($uris->contains('hris-api/auth/login'));
        $this->get('/')->assertStatus(404);
        $this->postJson('/api/cron/generate_cuti')->assertStatus(404);
    }

    public function test_the_audit_trail_can_be_read_for_several_menus(): void
    {
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $this->api('GET', 'audit-logs?routes=/employee_movement,/ScreenSalaryAdjustment')->assertOk()->assertJsonCount(0, 'data');
    }

    /** one menu Audit Trail, two tabs: All Activity needs /audit_trail, C&B Diary needs /trn_cnb_diary (the user, 16-12-2026) */
    public function test_each_tab_of_the_audit_trail_has_its_own_right(): void
    {
        $this->account('cnb1', $this->group('CNB', 'Ordinary', ['/trn_cnb_diary' => []]));
        $this->account('aud1', $this->group('AUD', 'Ordinary', ['/audit_trail' => []]));
        $this->account('none1', $this->group('NONE', 'Ordinary', ['/new_employee' => []]));
        \Illuminate\Support\Facades\DB::connection('hris')->transaction(function () {
            $a = app(\App\Services\Hris\AuditService::class);
            $a->add(['action' => 'Post', 'route' => '/employee_movement', 'record' => 'PCN-T1']);
            $a->add(['action' => 'Edit', 'route' => '/employee_movement', 'record' => 'PCN-T2']);
            $a->add(['action' => 'Save', 'route' => '/user_access', 'record' => 'USER-T3']);
            $a->add(['action' => 'Approve', 'route' => '/trn_personal_salary', 'record' => 'PS-T4']);
        });
        $records = fn ($r) => collect($r->assertOk()->json('data.rows'))->pluck('record')->filter(fn ($x) => str_contains((string) $x, '-T'))->sort()->values()->all();

        // a C&B Diary user reads only the diary: its menus and actions, whatever the screen asks
        $this->signIn('cnb1')->assertOk();
        $this->api('GET', 'audit-logs')->assertStatus(403)->assertJsonPath('code', 'NO_ACCESS');
        $this->api('GET', 'audit-logs?tab=all&page=1')->assertStatus(403);
        $this->assertSame(['PCN-T1', 'PS-T4'], $records($this->api('GET', 'audit-logs?tab=cnb&page=1&limit=50')));
        $this->assertSame([], $records($this->api('GET', 'audit-logs?tab=cnb&page=1&routes=/user_access')));
        $this->assertSame(['PCN-T1'], $records($this->api('GET', 'audit-logs?tab=cnb&page=1&routes=/employee_movement,/user_access&actions=Edit,Save')));
        $this->assertSame(['PCN-T1', 'PS-T4'], $records($this->api('GET', 'audit-logs?tab=cnb&page=1&actions=Save')));

        // an Audit Trail user reads all activity, but not the C&B Diary tab without its right
        $this->signIn('aud1')->assertOk();
        $this->assertSame(['PCN-T1', 'PCN-T2', 'PS-T4', 'USER-T3'], $records($this->api('GET', 'audit-logs?page=1&limit=50')));
        $this->api('GET', 'audit-logs?tab=cnb&page=1')->assertStatus(403);
        $this->assertTrue(collect($this->api('GET', 'audit-logs?limit=50')->json('data'))->contains(fn ($x) => $x['action'] === 'Access' && $x['result'] === 'Denied' && $x['route'] === '/audit_trail'));

        // without either right both tabs are refused
        $this->signIn('none1')->assertOk();
        $this->api('GET', 'audit-logs')->assertStatus(403);
        $this->api('GET', 'audit-logs?tab=cnb')->assertStatus(403);
    }
}
