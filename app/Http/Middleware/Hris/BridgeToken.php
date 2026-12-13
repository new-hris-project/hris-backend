<?php

namespace App\Http\Middleware\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\SessionService;
use Closure;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The login of the apps of the other team (the recruitment portal): the bearer token of api-users-new, "id|encrypted token".
 * The token must be the HR web login (hris_web) and not expired; its NIK must be an active HRIS user, whose own HRIS rights
 * then apply. Answers in the old api-hris shape ({success, message}). (the user, 04-12-2026)
 */
class BridgeToken
{
    public function __construct(private SessionService $sessions)
    {
    }

    public function handle(Request $request, Closure $next, ?string $mode = null)
    {
        if (! config('hris_bridge.enabled')) {
            return $this->refuse(404, 'Not found');
        }
        // wrong keys or tokens from one computer: at most 30 a minute (pen test 13-12-2026)
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts(self::FAILS.$request->ip(), 30)) {
            return $this->refuse(429, 'Too many requests');
        }
        // The recruitment portal when HRIS itself called it for a signed-in user (HRIS sends the portal its internal key and the NIK):
        // the portal answers back with the same key and NIK, and that HRIS user's own rights apply (the user, 09-12-2026)
        if ($mode !== 'ess' && $request->hasHeader('X-Internal-Key') && $request->bearerToken() === null) {
            $key = (string) config('hris_portal.key');
            $nik = trim((string) $request->header('X-Nik'));
            if ($key === '' || ! hash_equals($key, (string) $request->header('X-Internal-Key')) || $nik === '' || strlen($nik) > 30) {
                return $this->refuse(401, 'Token Invalid');
            }

            return $this->asUser($request, $next, $nik);
        }
        $parts = explode('|', (string) $request->bearerToken(), 2);
        if (count($parts) !== 2 || ! ctype_digit($parts[0])) {
            return $this->refuse(401, "Request token can't be empty", true);
        }
        try {
            $key = (string) config('hris_bridge.users_key');
            $key = Str::startsWith($key, 'base64:') ? base64_decode(substr($key, 7)) : $key;
            $plain = (new Encrypter($key, config('app.cipher', 'AES-256-CBC')))->decryptString($parts[1]);
            $pat = DB::connection(config('hris_bridge.users_connection'))->table(config('hris_bridge.users_table'))->where('id', (int) $parts[0])->first(['token', 'name', 'nik', 'expires_at']);
        } catch (\Throwable $e) {
            Log::warning('HRIS bridge token refused: '.$e::class);

            return $this->refuse(401, 'Token Invalid');
        }
        if (! $pat || ! hash_equals((string) $pat->token, $plain) || $pat->name !== config($mode === 'ess' ? 'hris_bridge.ess_app' : 'hris_bridge.hr_app') || ($pat->expires_at !== null && strtotime($pat->expires_at) < time())) {
            return $this->refuse(401, 'Token Invalid');
        }
        if ($mode === 'ess') {
            // ESS: the employee of the NIK (the tasks of the exit clearance and interview, the user 05-12-2026)
            $e = DB::connection('hris')->table('employees')->where('employee_no', (string) $pat->nik)->first();
            if (! $e) {
                return $this->refuse(403, 'This NIK is not an employee of HRIS.');
            }
            if (\App\Services\Hris\EmployeeAccess::employeeEnded($e)) {
                return $this->refuse(403, 'This employee has left the company.');
            }
            $request->attributes->add(['hris_employee' => $e, 'hris_bridge' => true]);

            return $next($request);
        }

        return $this->asUser($request, $next, (string) $pat->nik);
    }

    /** the HRIS user of the NIK, with its own rights */
    private function asUser(Request $request, Closure $next, string $nik)
    {
        $user = $this->sessions->userQuery()->where('u.employee_no', $nik)->first();
        if (! $user || $user->status !== 'Active' || $user->group_status !== 'Active' || ($user->locked_until ?? null) > HrisTime::now() || SessionService::left($user)) {
            return $this->refuse(403, 'This NIK has no active HRIS user.');
        }
        $request->attributes->add(['hris_user' => $user, 'hris_bridge' => true]);

        return $next($request);
    }

    private const FAILS = 'hris-bridge-fail|';

    private function refuse(int $status, string $message, bool $expired = false)
    {
        if ($status === 401) {
            \Illuminate\Support\Facades\RateLimiter::hit(self::FAILS.request()->ip(), 60);
        }

        return response()->json(['success' => false, 'expired_token' => $expired, 'data' => [], 'message' => $message], $status);
    }
}
