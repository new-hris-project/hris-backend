<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\EssAttendancePull;
use App\Services\Hris\Bridge\EssLeavePull;
use App\Services\Hris\Bridge\EssMedicalPull;
use App\Services\Hris\Bridge\EssPermitPull;
use App\Services\Hris\Bridge\PullFromEss;
use App\Services\Hris\AuditService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Tracker U-20 (the user, 18-12-2026): the approved leave of ESS reaches HRIS automatically at an interval HR sets (default 15
 * minutes, 0 = off) and by the button "Take from ESS" of Schedule Leave & Absence. The four pulls are faked here (their own
 * work is tested in EssLeavePullTest); this tests the button, the setting, the interval, the lock and the log of runs.
 */
class PullFromEssTest extends HrisTestCase
{
    public static int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        self::$calls = 0;
        config(['hris_ess.enabled' => true]);
        $fake = fn (array $r) => new class($r) extends EssAttendancePull
        {
            public function __construct(private array $r) {}

            public function run(int $limit = 200): array
            {
                PullFromEssTest::$calls++;
                if (isset($this->r['throw'])) {
                    throw new RuntimeException('ESS cannot be reached');
                }

                return $this->r;
            }
        };
        // the leave pull and the permit pull extend each other, so each fake extends the class it stands for
        $this->app->instance(EssLeavePull::class, new class extends EssLeavePull
        {
            public function __construct() {}

            public function run(int $limit = 200): array
            {
                PullFromEssTest::$calls++;

                return ['taken' => 2, 'reversed' => 1, 'errors' => 0];
            }
        });
        $this->app->instance(EssPermitPull::class, new class extends EssPermitPull
        {
            public function __construct() {}

            public function run(int $limit = 200): array
            {
                PullFromEssTest::$calls++;

                return ['taken' => 1, 'reversed' => 0, 'errors' => 1];
            }
        });
        $this->app->instance(EssAttendancePull::class, $fake(['taken' => 0, 'reversed' => 0, 'errors' => 0]));
        $this->app->instance(EssMedicalPull::class, new class extends EssMedicalPull
        {
            public function __construct() {}

            public function run(int $limit = 200): array
            {
                PullFromEssTest::$calls++;
                throw new RuntimeException('ESS cannot be reached');
            }
        });
    }

    public function test_the_button_needs_edit_of_schedule_leave_and_shows_the_result_and_the_last_runs(): void
    {
        $this->account('view1', $this->group('VW', 'Ordinary', ['/leave_schedule' => []]));
        $this->account('edit1', $this->group('ED', 'Ordinary', ['/leave_schedule' => ['Edit']]));
        $this->account('none1', $this->group('NO', 'Ordinary', ['/employee' => []]));

        $this->signIn('none1')->assertOk();
        $this->api('GET', 'ess-pull')->assertStatus(403);
        $this->signIn('view1')->assertOk();
        $this->api('GET', 'ess-pull')->assertOk()->assertJsonPath('data.minutes', 15)->assertJsonPath('data.can_run', false)->assertJsonPath('data.runs', []);
        $this->api('POST', 'ess-pull')->assertStatus(403);
        $this->assertSame(0, self::$calls);

        $this->signIn('edit1')->assertOk();
        $r = $this->api('POST', 'ess-pull')->assertOk()->json('data');
        $this->assertSame([true, 'Button', 'edit1', 3, 1, 2], [$r['ran'], $r['by'], $r['user'], $r['taken'], $r['reversed'], $r['errors']]);
        $this->assertSame(['taken' => 2, 'reversed' => 1, 'errors' => 0], $r['kinds']['Leave']);
        $this->assertArrayHasKey('failed', $r['kinds']['Medical claims']);      // one kind failing does not stop the others
        $this->assertSame(4, self::$calls);
        $s = $this->api('GET', 'ess-pull')->assertOk()->assertJsonPath('data.can_run', true)->json('data');
        $this->assertCount(1, $s['runs']);
        $this->assertSame('Button', $s['runs'][0]['by']);
        $this->assertSame(1, DB::connection('hris')->table('audit_logs')->where('route', '/leave_schedule')->where('record', 'Take from ESS')->count());
        $this->assertNull(app(AuditService::class)->verify()['problem']);

        // ESS off: nothing is run, and the button says so
        config(['hris_ess.enabled' => false]);
        $this->api('POST', 'ess-pull')->assertStatus(422)->assertJsonPath('code', 'ESS_OFF');
        $this->assertSame(4, self::$calls);
    }

    public function test_the_interval_is_a_setting_of_schedule_leave_and_the_automatic_run_follows_it(): void
    {
        $this->account('view1', $this->group('VW', 'Ordinary', ['/leave_schedule' => []]));
        $this->account('edit1', $this->group('ED', 'Ordinary', ['/leave_schedule' => ['Edit']]));
        $put = fn (int $version, mixed $value) => $this->api('PUT', 'settings/values/essPull', ['version' => $version, 'value' => $value]);

        $this->signIn('view1')->assertOk();
        $this->api('GET', 'settings/values?keys=essPull')->assertOk();
        $put(0, ['minutes' => 5])->assertStatus(403);
        $this->signIn('edit1')->assertOk();
        $put(0, ['minutes' => 'x'])->assertStatus(422);
        $put(0, ['minutes' => -1])->assertStatus(422);
        $put(0, ['minutes' => 1441])->assertStatus(422);
        $put(0, ['minutes' => 2.5])->assertStatus(422);
        $put(0, ['minutes' => 30])->assertOk()->assertJsonPath('data.value', ['minutes' => 30]);
        $this->assertSame(1, DB::connection('hris')->table('audit_logs')->where('route', '/leave_schedule')->where('record', 'Setting essPull')->count());
        $this->api('GET', 'ess-pull')->assertOk()->assertJsonPath('data.minutes', 30)->assertJsonPath('data.version', 1);

        // the first automatic run is due at once, the next one only after the interval
        $this->artisan('hris:ess-pull --auto')->assertFailed();                   // the fakes report problems
        $this->assertSame(4, self::$calls);
        $this->artisan('hris:ess-pull --auto')->assertSuccessful();
        $this->assertSame(4, self::$calls);
        $this->assertSame('Automatic', app(PullFromEss::class)->runs()[0]['by']);
        $this->travel(31)->minutes();
        $this->artisan('hris:ess-pull --auto')->assertFailed();
        $this->assertSame(8, self::$calls);

        // 0 = the automatic run is off; the button and the command still work
        $this->signIn('edit1')->assertOk();                                    // the session ended in the 31 minutes
        $put(1, ['minutes' => 0])->assertOk();
        $this->travel(2)->days();
        $this->artisan('hris:ess-pull --auto')->assertSuccessful();
        $this->assertSame(8, self::$calls);
        $this->signIn('edit1')->assertOk();
        $this->api('GET', 'ess-pull')->assertOk()->assertJsonPath('data.next_at', null);
        $this->artisan('hris:ess-pull')->assertFailed();
        $this->assertSame(12, self::$calls);
        $this->assertSame(['Command', 'Automatic', 'Automatic'], array_column(app(PullFromEss::class)->runs(), 'by'));
    }

    public function test_one_run_at_a_time(): void
    {
        // another process holds the lock (another connection, as the server and the button would be)
        DB::purge('hris_lock_holder');
        config(['database.connections.hris_lock_holder' => config('database.connections.hris')]);
        DB::connection('hris_lock_holder')->selectOne("SELECT GET_LOCK('hris_ess_pull', 0) AS l");
        try {
            $r = app(PullFromEss::class)->run('Button');
            $this->assertSame([false, true], [$r['ran'], $r['busy']]);
            $this->assertSame(0, self::$calls);
        } finally {
            DB::connection('hris_lock_holder')->selectOne("SELECT RELEASE_LOCK('hris_ess_pull') AS l");
            DB::disconnect('hris_lock_holder');
        }
        $this->assertTrue(app(PullFromEss::class)->run('Button')['ran']);
    }
}
