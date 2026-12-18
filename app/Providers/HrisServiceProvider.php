<?php

namespace App\Providers;

use App\Http\Middleware\Hris\HrisAccess;
use App\Http\Middleware\Hris\HrisRequest;
use App\Http\Middleware\Hris\HrisSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class HrisServiceProvider extends ServiceProvider
{
    private const LOCAL_HOSTS = ['127.0.0.1', '::1', 'localhost'];

    public function register(): void
    {
        if (config('hris.local_only') || in_array(config('app.env'), ['hrislocal', 'hrisfull', 'hristest', 'hrisapi'], true)) {
            self::assertLocal(config('database.connections', []));
        }
    }

    public function boot(): void
    {
        // full-api: no connection to the old databases (NoLegacyDatabases)
        if (\App\Services\Hris\NoLegacyDatabases::on()) {
            \App\Services\Hris\NoLegacyDatabases::lockConnections();
            \App\Services\Hris\NoLegacyDatabases::refuseOldQueries();
        }
        Route::aliasMiddleware('hris.session', HrisSession::class);
        Route::aliasMiddleware('hris.access', HrisAccess::class);
        Route::aliasMiddleware('hris.uat', \App\Http\Middleware\Hris\HrisUatMode::class);
        // API v1 for the other applications, with their own key (full-api, docs/KONTRAK-API-FULL-API.md); registered first
        Route::prefix('hris-api/v1')->group(base_path('routes/hris-api-v1.php'));
        Route::prefix('hris-api')->middleware(HrisRequest::class)->group(base_path('routes/hris.php'));
        // the apps of the other team (recruitment portal, ESS), off unless HRIS_BRIDGE=on (the user, 04-12-2026)
        Route::prefix('hris-bridge')->middleware(\App\Http\Middleware\Hris\BridgeToken::class)->group(base_path('routes/bridge.php'));
        // ESS asks who holds a role (the readers of an OM email), server to server with a shared secret (the user, 10-12-2026)
        Route::prefix('hris-ess')->middleware(\App\Http\Middleware\Hris\ServiceKey::class)
            ->get('role-holders', [\App\Http\Controllers\Hris\Bridge\EssRoleHoldersController::class, 'show']);
        // profile changes from ESS as Personal Data Change requests, approved and posted by HR (the user, 11-12-2026, option A)
        Route::prefix('hris-ess')->middleware(\App\Http\Middleware\Hris\ServiceKey::class)->group(function () {
            Route::get('personal-data-changes', [\App\Http\Controllers\Hris\Bridge\EssPersonalDataChangeController::class, 'index']);
            Route::post('personal-data-changes', [\App\Http\Controllers\Hris\Bridge\EssPersonalDataChangeController::class, 'store']);
        });
        Route::prefix('hris-ess')->middleware(\App\Http\Middleware\Hris\BridgeToken::class.':ess')->group(base_path('routes/ess.php'));
        // the leave approved in ESS: hris:ess-pull --auto runs at the interval set in Schedule Leave & Absence (U-20); the HRIS server of
        // full-api starts it every minute itself (serve-hris.mjs), a server with the scheduler cron line runs it from here
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function ($schedule) {
            // the reminders that came due go to their reviewers by email (Reminder Setup › Reviewed by, the user, 05-12-2026)
            $schedule->command('hris:reminders-send')->dailyAt('07:00')->timezone('Asia/Jakarta')->withoutOverlapping();
            // API v1 webhooks (full-api): find the events and send the due ones, when HRIS_WEBHOOKS=on
            if (config('hris_api.webhooks')) {
                $schedule->command('hris:webhooks')->everyMinute()->withoutOverlapping();
            }
            if (config('hris_ess.enabled')) {
                $schedule->command('hris:ess-pull --auto')->everyMinute()->withoutOverlapping();
            }
            if (config('hris_legacy.enabled')) {
                $schedule->command('hris:legacy-sync')->everyFiveMinutes()->withoutOverlapping();
                $schedule->command('hris:legacy-details')->everyFiveMinutes()->withoutOverlapping();
                $schedule->command('hris:legacy-payslip')->everyFiveMinutes()->withoutOverlapping();
            }
        });
    }

    /** Stops the application when a connection could reach another computer. */
    public static function assertLocal(array $connections): void
    {
        foreach ($connections as $name => $c) {
            if (($c['driver'] ?? '') === 'sqlite') {
                continue;
            }
            $hosts = array_merge((array) ($c['host'] ?? []), (array) ($c['read']['host'] ?? []), (array) ($c['write']['host'] ?? []));
            if (! empty($c['url']) || ! $hosts || array_diff($hosts, self::LOCAL_HOSTS)) {
                throw new RuntimeException("HRIS local mode: database connection [$name] is not on this computer. Nothing was started.");
            }
        }
    }
}
