<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\EssPullRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Take from ESS" (the user, 18-12-2026): the button of Schedule Leave & Absence and ESS Medical Claims runs the job hris:ess-pull
 * now. The pulls themselves are tested in Ess*PullTest; here the rights, the settings, the shared lock and the answer.
 */
class EssPullButtonTest extends HrisTestCase
{
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['hris_ess.enabled' => true, 'hris_ess.user' => 'ess', 'hris_bridge.ess_api_url' => 'http://ess.test/api', 'hris_bridge.service_key' => 'k-test']);
        $test = $this;
        $this->app->instance(EssPullRunner::class, new class($test) extends EssPullRunner
        {
            public function __construct(private EssPullButtonTest $t)
            {
            }

            public function run(int $limit = 200, int $wait = 0): ?array
            {
                if (! Cache::store('file')->lock(self::LOCK, 5)->get()) {
                    return null;
                }
                Cache::store('file')->lock(self::LOCK)->forceRelease();
                $this->t->ran($limit);

                return ['leave' => ['taken' => 2, 'reversed' => 1, 'errors' => 0], 'permits' => ['taken' => 0, 'reversed' => 0, 'errors' => 0],
                    'attendance' => ['taken' => 0, 'reversed' => 0, 'errors' => 0],
                    'medical' => ['taken' => 0, 'reversed' => 0, 'errors' => 1, 'failed' => 'RuntimeException 0', 'message' => 'ESS answered 500']];
            }
        });
    }

    protected function tearDown(): void
    {
        Cache::store('file')->lock(EssPullRunner::LOCK)->forceRelease();
        parent::tearDown();
    }

    public function ran(int $limit): void
    {
        $this->calls[] = $limit;
    }

    public function test_add_on_leave_or_post_on_medical_claims_runs_the_pull_and_writes_the_audit(): void
    {
        $this->account('lv', $this->group('LV', 'Ordinary', ['/leave_schedule' => ['Add']]));
        $this->signIn('lv')->assertOk();
        $this->api('POST', 'ess-pull', ['menu' => '/leave_schedule'])->assertOk()
            ->assertJsonPath('data.leave.taken', 2)->assertJsonPath('data.leave.reversed', 1)
            ->assertJsonPath('data.medical.failed', 'RuntimeException 0')->assertJsonPath('data.medical.message', 'ESS answered 500');
        $this->assertSame([200], $this->calls);
        $this->assertTrue(DB::connection('hris')->table('audit_logs')->where('action', 'Take from ESS')->where('route', '/leave_schedule')->exists());

        $this->account('md', $this->group('MD', 'Ordinary', ['/ess_medical_claims' => ['Post']]));
        $this->signIn('md')->assertOk();
        $this->api('POST', 'ess-pull', ['menu' => '/ess_medical_claims'])->assertOk();
        $this->assertCount(2, $this->calls);
    }

    public function test_view_only_is_refused_and_nothing_is_taken(): void
    {
        $this->account('vw', $this->group('VW', 'Ordinary', ['/leave_schedule' => ['Edit'], '/ess_medical_claims' => ['Unpost']]));
        $this->signIn('vw')->assertOk();
        $this->api('POST', 'ess-pull', ['menu' => '/leave_schedule'])->assertStatus(403);
        $this->api('POST', 'ess-pull', ['menu' => '/ess_medical_claims'])->assertStatus(403);
        $this->api('POST', 'ess-pull', ['menu' => '/payroll'])->assertStatus(422);
        $this->assertSame([], $this->calls);
    }

    public function test_settings_that_are_missing_are_named_and_a_running_job_is_not_run_twice(): void
    {
        $this->account('lv', $this->group('LV', 'Ordinary', ['/leave_schedule' => ['Add']]));
        $this->signIn('lv')->assertOk();

        config(['hris_ess.enabled' => false]);
        $this->api('POST', 'ess-pull', ['menu' => '/leave_schedule'])->assertStatus(409)->assertJsonPath('code', 'ESS_OFF');
        config(['hris_ess.enabled' => true, 'hris_ess.user' => '']);
        $this->api('POST', 'ess-pull', ['menu' => '/leave_schedule'])->assertStatus(409)->assertJsonPath('code', 'ESS_USER_NOT_SET');
        config(['hris_ess.user' => 'ess', 'hris_bridge.ess_api_url' => '']);
        $this->api('POST', 'ess-pull', ['menu' => '/leave_schedule'])->assertStatus(409)->assertJsonPath('code', 'ESS_NOT_SET');
        config(['hris_bridge.ess_api_url' => 'http://ess.test/api']);

        // the job holds the lock
        $lock = Cache::store('file')->lock(EssPullRunner::LOCK, 60);
        $this->assertTrue($lock->get());
        $this->api('POST', 'ess-pull', ['menu' => '/leave_schedule'])->assertStatus(409)->assertJsonPath('code', 'ESS_PULL_BUSY');
        $this->assertSame([], $this->calls);
        $lock->release();
    }

    public function test_the_job_does_nothing_while_the_button_runs(): void
    {
        $this->app->forgetInstance(EssPullRunner::class);
        $lock = Cache::store('file')->lock(EssPullRunner::LOCK, 60);
        $this->assertTrue($lock->get());
        $this->assertNull(app(EssPullRunner::class)->run());
        $this->artisan('hris:ess-pull')->expectsOutput('ESS is being taken right now (the Take from ESS button). Nothing was done.')->assertSuccessful();
        $lock->release();
    }
}
