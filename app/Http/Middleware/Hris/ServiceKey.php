<?php

namespace App\Http\Middleware\Hris;

use Closure;
use Illuminate\Http\Request;

/**
 * Server to server calls of api-employee-self-service: X-Service-Key must equal hris_bridge.service_key (HRIS_ESS_SERVICE_KEY).
 * Off (404) unless HRIS_BRIDGE=on; refused when the secret is not set. No user: only data that names no one's own record
 * (who holds a role) is answered this way. (the user, 10-12-2026)
 */
class ServiceKey
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('hris_bridge.enabled')) {
            return response()->json(['success' => false, 'message' => 'Not found', 'data' => []], 404);
        }
        $key = (string) config('hris_bridge.service_key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Service-Key'))) {
            return response()->json(['success' => false, 'message' => 'Service key invalid', 'data' => []], 401);
        }

        return $next($request);
    }
}
