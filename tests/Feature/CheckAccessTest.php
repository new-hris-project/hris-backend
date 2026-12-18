<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckAccess;
use App\Http\Middleware\ValidateBearerToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * CheckAccess against a faked api-users-new, plus the route map in config/access_routes.php. No database: the
 * test routes put the NIK on the request themselves instead of running ValidateBearerToken.
 */
class CheckAccessTest extends TestCase
{
    const ME = 'http://users.test/api/access/me';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'access.mode' => 'enforce',
            'services.users_api.url' => 'http://users.test',
            'access_routes' => [
                'GET sim_view' => 'hris_web.sim.feature.view',
                'POST sim_any' => ['hris_web.sim.feature.approve', 'hris_web.sim.other.approve'],
                'GET sim_open' => null,
                'GET sim_closed' => false,
            ],
        ]);

        Route::middleware([TestNik::class, CheckAccess::class])->group(function () {
            foreach (['get' => ['sim_view', 'sim_open', 'sim_closed', 'sim_unmapped'], 'post' => ['sim_any']] as $method => $uris) {
                foreach ($uris as $uri) Route::$method("/api/$uri", fn () => response()->json(['success' => true]));
            }
        });
    }

    private function fakeKeys(array $keys, int $status = 200): void
    {
        Http::fake([self::ME => Http::response(['success' => true, 'data' => ['keys' => $keys, 'tree' => []]], $status)]);
    }

    private function hit(string $method, string $uri)
    {
        return $this->json($method, "/api/$uri", [], ['Authorization' => 'Bearer 1|token']);
    }

    public function test_allows_a_user_with_the_key(): void
    {
        $this->fakeKeys(['hris_web.sim.feature.view']);

        $this->hit('GET', 'sim_view')->assertOk();
        Http::assertSent(fn ($r) => $r->url() === self::ME && $r->hasHeader('Authorization', 'Bearer 1|token'));
    }

    public function test_refuses_a_user_without_the_key(): void
    {
        $this->fakeKeys(['hris_web.sim.feature.approve']);

        $this->hit('GET', 'sim_view')->assertStatus(403)
            ->assertExactJson(['success' => false, 'data' => [], 'message' => 'Ops.. Access Denied']);
    }

    public function test_any_of_the_listed_keys_is_enough(): void
    {
        $this->fakeKeys(['hris_web.sim.other.approve']);

        $this->hit('POST', 'sim_any')->assertOk();
    }

    public function test_null_allows_any_user_without_asking_the_users_api(): void
    {
        Http::fake();

        $this->hit('GET', 'sim_open')->assertOk();
        Http::assertNothingSent();
    }

    public function test_false_and_unmapped_routes_are_refused(): void
    {
        $this->fakeKeys(['hris_web.sim.feature.view']);

        $this->hit('GET', 'sim_closed')->assertStatus(403);
        $this->hit('GET', 'sim_unmapped')->assertStatus(403);
    }

    public function test_users_api_failure_is_503(): void
    {
        $this->fakeKeys([], 500);

        $this->hit('GET', 'sim_view')->assertStatus(503);
    }

    public function test_keys_are_cached_per_nik(): void
    {
        $this->fakeKeys(['hris_web.sim.feature.view']);

        $this->hit('GET', 'sim_view')->assertOk();
        $this->hit('GET', 'sim_view')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_log_mode_lets_everything_through_and_logs(): void
    {
        config(['access.mode' => 'log']);
        Log::spy();
        $this->fakeKeys([], 500);

        $this->hit('GET', 'sim_view')->assertOk();
        $this->hit('GET', 'sim_unmapped')->assertOk();
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_starts_with($m, 'access would deny: 9900000001 GET sim_view'))->once();
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'GET sim_unmapped is not in config/access_routes.php'))->once();
    }

    public function test_off_mode_skips_the_check(): void
    {
        config(['access.mode' => 'off']);
        Http::fake();

        $this->hit('GET', 'sim_unmapped')->assertOk();
        Http::assertNothingSent();
    }

    public function test_every_token_route_is_in_the_map_with_well_formed_keys(): void
    {
        $map = require base_path('config/access_routes.php');
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            if (!in_array(ValidateBearerToken::class, $route->gatherMiddleware(), true)) continue;
            $uri = preg_replace('#^api/#', '', $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                if (!array_key_exists("$method $uri", $map)) $missing[] = "$method $uri";
            }
        }
        $this->assertSame([], $missing, 'routes missing from config/access_routes.php');

        foreach ($map as $route => $value) {
            if ($value === null || $value === false) continue;
            foreach ((array) $value as $key) {
                $this->assertMatchesRegularExpression('/^hris_web\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $key, $route);
            }
        }
    }

    public function test_revise_medical_accepts_the_revise_approve_or_request_edit_key(): void
    {
        $map = require base_path('config/access_routes.php');

        $this->assertEqualsCanonicalizing(
            ['hris_web.ess.ess_medical_claim.revise', 'hris_web.ess.ess_medical_claim.approve', 'hris_web.ess.ess_medical_request.edit'],
            (array) $map['PUT revise_medical']
        );
    }
}

/** Stands in for ValidateBearerToken: puts a fixed NIK on the request. */
class TestNik
{
    public function handle(Request $request, Closure $next)
    {
        $request->attributes->set('nik', '9900000001');

        return $next($request);
    }
}
