<?php

namespace App\Http\Middleware\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\SecuritySettings;
use App\Services\Hris\SessionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Only a valid session gets through, and a change also needs the token of that session. */
class HrisSession
{
    /** what a user can do while the password must be changed */
    private const WHILE_CHANGING = ['hris-api/auth/me', 'hris-api/auth/password', 'hris-api/auth/logout'];

    public function __construct(private SessionService $sessions, private AuditService $audit, private SecuritySettings $settings)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        try {
            $token = $request->cookies->get(SessionService::name());
            [$user, $session, $reason] = $this->sessions->find($token);
            if ($reason !== null) {
                if ($session) {
                    $this->close($session->id, $user, $reason);
                }

                return $this->refuse(401, $reason === 'time' ? 'SESSION_EXPIRED' : 'SIGN_IN',
                    $reason === 'time' ? 'Your session ended. Sign in again.' : 'Sign in first.')->withCookie($this->sessions->forget());
            }
            if (! $request->isMethodSafe() && ! hash_equals($session->csrf_hash, hash('sha256', (string) $request->header('X-CSRF-Token')))) {
                return $this->refuse(403, 'CSRF', 'This page is out of date. Reload it and try again.');
            }
            $user->password_due = (bool) $user->must_change_password || $this->expired($user);
            if ($user->password_due && ! in_array($request->path(), self::WHILE_CHANGING, true)) {
                return $this->refuse(403, 'PASSWORD_CHANGE', 'Change your password first.');
            }
            $this->sessions->touch($session);
            app(\App\Services\Hris\EmployeeStatus::class)->daily();
            app(\App\Services\Hris\Transactions\PcnDue::class)->daily();
        } catch (\Throwable $e) {
            // the message of a database error can contain data, so it is not logged or shown
            Log::error('HRIS session check failed: '.$e::class.' '.$e->getCode());

            return $this->refuse(503, 'UNAVAILABLE', 'HRIS is not available. Try again later.');
        }
        $request->attributes->add(['hris_user' => $user, 'hris_session' => $session, 'hris_token' => $token]);

        return $next($request);
    }

    private function expired(object $user): bool
    {
        $days = (int) $this->settings->get()['exp'];

        return $days > 0 && $user->password_changed_at !== null && strtotime($user->password_changed_at.' UTC') + $days * 86400 < time();
    }

    private function close(string $id, ?object $user, string $reason): void
    {
        DB::connection('hris')->transaction(function () use ($id, $user, $reason) {
            if ($this->sessions->end($id)) {
                $this->audit->add(['action' => 'Logout', 'detail' => $reason === 'time' ? 'The session ended: time limit' : 'The session ended: the account or group is not active'], $user);
            }
        }, 3);
    }

    private function refuse(int $status, string $code, string $message)
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], $status);
    }
}
