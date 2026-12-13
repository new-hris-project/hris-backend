<?php

namespace App\Http\Middleware\Hris;

use App\Services\Hris\Api\ApiClients;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * API v1 (docs/KONTRAK-API-FULL-API.md): X-Service-Key of one application, its rights (the scope named on the route),
 * its limit per minute, and one log row per call (application, route, status, time; no data).
 */
class ApiClientKey
{
    public function handle(Request $request, Closure $next, string $scope)
    {
        $start = microtime(true);
        // wrong keys from one computer: at most 30 a minute (pen test 13-12-2026)
        $fails = 'hris-api-v1-fail|'.$request->ip();
        if (RateLimiter::tooManyAttempts($fails, 30)) {
            return ApiClients::error(429, 'rate_limited', 'Too many requests');
        }
        $client = ApiClients::find((string) $request->header('X-Service-Key'));
        if ($client === null) {
            RateLimiter::hit($fails, 60);

            return ApiClients::error(401, 'service_key_invalid', 'Service key invalid');
        }
        $key = 'hris-api-v1|'.$client['name'];
        if (RateLimiter::tooManyAttempts($key, $client['rate_per_minute'])) {
            $res = ApiClients::error(429, 'rate_limited', 'Too many requests');
            $res->headers->set('Retry-After', (string) max(1, RateLimiter::availableIn($key)));
        } elseif (! ApiClients::allows($client, $scope, $request)) {
            RateLimiter::hit($key, 60);
            $res = ApiClients::error(403, 'forbidden', 'This key may not use this endpoint');
        } else {
            RateLimiter::hit($key, 60);
            $request->attributes->set('api_client', $client);
            try {
                $res = $next($request);
            } catch (Throwable $e) {
                Log::error('HRIS API v1: '.$e::class.' at '.$request->route()?->uri());
                $res = ApiClients::error(500, 'server_error', 'Server error');
            }
        }
        $res->headers->set('X-Content-Type-Options', 'nosniff');
        if (! $res->headers->has('Cache-Control') || $res->getStatusCode() >= 400) {
            $res->headers->set('Cache-Control', 'no-store, private');
        }
        try {
            DB::connection('hris')->table('api_call_logs')->insert(['client_name' => $client['name'], 'method' => $request->method(),
                'route' => substr((string) $request->route()?->uri(), 0, 150), 'status' => $res->getStatusCode(),
                'duration_ms' => (int) round((microtime(true) - $start) * 1000), 'created_at' => now()->format('Y-m-d H:i:s.v')]);
        } catch (Throwable $e) {
            Log::warning('HRIS API v1: the call could not be logged: '.$e::class);
        }

        return $res;
    }
}
