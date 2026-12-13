<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeAccess;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PasswordService;
use App\Services\Hris\SecuritySettings;
use App\Services\Hris\TwoFactor;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends HrisController
{
    private const WRONG = 'The user ID or password is wrong.';

    public function __construct(SessionService $sessions, AuditService $audit, private PasswordService $passwords, private SecuritySettings $settings, AccessService $access, private TwoFactor $twoFactor)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function login(Request $request)
    {
        // Wrong logins are counted per computer (address); a good login is not, so many employees behind one office address
        // can sign in at the same time. All logins of one address have a much higher limit (each login costs a password hash).
        $key = 'hris-login|'.$request->ip();
        $all = 'hris-login-all|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, config('hris.login_per_minute')) || RateLimiter::tooManyAttempts($all, config('hris.login_all_per_minute'))) {
            return $this->fail(429, 'TOO_MANY', 'Too many attempts. Wait a minute and try again.');
        }
        RateLimiter::hit($all, 60);
        $in = $request->validate(['user_id' => ['required', 'string', 'max:50'], 'password' => ['required', 'string', 'max:500'], 'code' => ['nullable', 'string', 'max:10']]);
        $code = trim($in['user_id']);

        [$status, $error, $message, $user, $token] = $this->atomic(function () use ($code, $in, $request) {
            $id = preg_match('/^[A-Za-z0-9._@-]+$/', $code) ? $this->db()->table('users')->where('user_id', $code)->lockForUpdate()->value('id') : null;
            $user = $id ? $this->sessions->userQuery()->where('u.id', $id)->lockForUpdate()->first() : null;
            if ($user && $user->locked_until !== null && $user->locked_until > HrisTime::now()) {
                $this->audit->add(['action' => 'Login', 'result' => 'Denied', 'detail' => 'The account is locked'], $user);

                return [423, 'LOCKED', 'This account is locked for a short time. Try again later.', null, null];
            }
            if (! $this->passwords->verify($in['password'], $user->password_hash ?? null)) {
                $locked = $user && $this->wrongPassword($user);
                $this->audit->add(['action' => 'Login', 'result' => 'Failed', 'user_code' => $code,
                    'detail' => ! $user ? 'Unknown user ID' : 'Wrong password'.($locked ? '; the account is locked' : '')], $user);

                return [401, 'WRONG', self::WRONG, null, null];
            }
            if ($user->status !== 'Active' || $user->group_status !== 'Active') {
                $this->audit->add(['action' => 'Login', 'result' => 'Denied', 'detail' => 'The account or group is not active'], $user);

                return [403, 'INACTIVE', 'This account is not active. Ask the HRIS administrator.', null, null];
            }
            if (($user->expires_on ?? null) !== null && $user->expires_on < HrisTime::today()) {
                $this->audit->add(['action' => 'Login', 'result' => 'Denied', 'detail' => 'The user ID expired'], $user);

                return [403, 'EXPIRED', 'This user ID has expired. Ask the HRIS administrator.', null, null];
            }
            if (SessionService::left($user)) {
                $this->audit->add(['action' => 'Login', 'result' => 'Denied', 'detail' => 'The employee of the user ID left; the last day was '.EmployeeAccess::until($user->employee_join_date ?? null, $user->employee_resign_date ?? null, $user->employee_last_working_date ?? null)], $user);

                return [403, 'LEFT', 'This employee has left the company, so this user ID cannot sign in anymore. Ask the HRIS administrator.', null, null];
            }
            // two-step sign-in: the password is right; without a code the screen asks for it, a wrong code counts as a wrong login
            if ($user->totp_enabled_at !== null) {
                $code = trim((string) ($in['code'] ?? ''));
                if ($code === '') {
                    return [401, 'CODE_NEEDED', 'Enter the 6-digit code of your authenticator app.', null, null];
                }
                if ($this->twoFactor->check($user, $code) === null) {
                    $locked = $this->wrongPassword($user);
                    $this->audit->add(['action' => 'Login', 'result' => 'Failed', 'detail' => 'Wrong 2FA code'.($locked ? '; the account is locked' : '')], $user);

                    return [401, 'WRONG_CODE', 'The code is wrong or was used already. Enter the new code of your authenticator app.', null, null];
                }
            }
            $this->db()->table('users')->where('id', $user->id)->update(['failed_attempts' => 0, 'locked_until' => null, 'last_login_at' => HrisTime::now()]);
            $token = $this->sessions->start($user->id, $request);
            $this->audit->add(['action' => 'Login', 'detail' => 'Signed in'], $user);

            return [200, null, null, $user, $token];
        });

        if (in_array($status, [401, 422, 423], true) && $error !== 'CODE_NEEDED') {
            RateLimiter::hit($key, 60);
        }

        return $status === 200 ? $this->ok($this->profile($user, $token))->withCookie($this->sessions->cookie($token)) : $this->fail($status, $error, $message);
    }

    public function me(Request $request)
    {
        return $this->ok($this->profile($this->user($request), $request->attributes->get('hris_token')));
    }

    public function changePassword(Request $request)
    {
        $in = $request->validate(['current_password' => ['required', 'string', 'max:500'], 'password' => ['required', 'string', 'max:500']]);
        $me = $this->user($request);

        [$status, $error, $message, $token] = $this->atomic(function () use ($me, $in, $request) {
            $this->db()->table('users')->where('id', $me->id)->lockForUpdate()->value('id');
            $user = $this->sessions->userQuery()->where('u.id', $me->id)->lockForUpdate()->first();
            if (! $this->passwords->verify($in['current_password'], $user->password_hash)) {
                $locked = $this->wrongPassword($user);
                if ($locked) {
                    $this->sessions->endAll($user->id);
                }
                $this->audit->add(['action' => 'Change Password', 'result' => 'Failed', 'detail' => 'Wrong current password'.($locked ? '; the account is locked' : '')], $user);

                return $locked ? [423, 'LOCKED', 'This account is locked for a short time. Try again later.', null] : [422, 'WRONG', 'The current password is wrong.', null];
            }
            $hist = (int) ($this->settings->get()['hist'] ?? 0);
            $problem = hash_equals($in['current_password'], $in['password']) ? 'Use a password that differs from the current one.'
                : ($this->passwords->problem($in['password'], $user->user_id, $user->name, $user->employee_no)
                    ?? ($this->passwords->usedBefore($user->id, $in['password'], $user->password_hash) ? "Use a password that differs from your last $hist passwords." : null));
            if ($problem) {
                return [422, 'PASSWORD_RULE', $problem, null];
            }
            if (! $user->must_change_password) {
                // a one-time password from the administrator is not one of the user's own
                $this->passwords->remember($user->id, $user->password_hash);
            }
            $this->db()->table('users')->where('id', $user->id)->update([
                'password_hash' => $this->passwords->hash($in['password']), 'must_change_password' => false,
                'password_changed_at' => HrisTime::now(), 'failed_attempts' => 0, 'locked_until' => null,
            ]);
            $this->sessions->endAll($user->id);
            $token = $this->sessions->start($user->id, $request);
            $this->audit->add(['action' => 'Change Password', 'detail' => 'All other sessions ended'], $user);

            return [200, null, null, $token];
        });
        if ($status !== 200) {
            return $this->fail($status, $error, $message);
        }
        $me->password_due = false;
        $me->must_change_password = 0;
        $me->password_changed_at = HrisTime::now();

        return $this->ok($this->profile($me, $token))->withCookie($this->sessions->cookie($token));
    }

    /**
     * The signed-in user types the password again before something private shows, e.g. the amounts of a salary slip (the user,
     * 05-12-2026). A wrong password counts toward the lock like a wrong sign-in.
     */
    public function confirmPassword(Request $request)
    {
        $in = $request->validate(['password' => ['required', 'string', 'max:500'], 'purpose' => ['nullable', 'string', 'max:100']]);
        $me = $this->user($request);
        $what = (string) ($in['purpose'] ?? 'Confirm');
        [$status, $error, $message] = $this->atomic(function () use ($me, $in, $what) {
            $user = $this->sessions->userQuery()->where('u.id', $me->id)->lockForUpdate()->first();
            if (! $this->passwords->verify($in['password'], $user->password_hash)) {
                $locked = $this->wrongPassword($user);
                if ($locked) {
                    $this->sessions->endAll($user->id);
                }
                $this->audit->add(['action' => 'Confirm Password', 'result' => 'Failed', 'detail' => $what.($locked ? '; the account is locked' : '')], $user);

                return $locked ? [423, 'LOCKED', 'This account is locked for a short time. Try again later.'] : [422, 'WRONG', 'The password is wrong.'];
            }
            $this->db()->table('users')->where('id', $user->id)->update(['failed_attempts' => 0]);
            $this->audit->add(['action' => 'Confirm Password', 'detail' => $what], $user);

            return [200, null, null];
        });

        return $status === 200 ? $this->ok(['confirmed' => true]) : $this->fail($status, $error, $message);
    }

    /** Starts two-step sign-in: a new secret for the authenticator app. It counts only after Enable with a good code. */
    public function twoFactorSetup(Request $request)
    {
        $me = $this->user($request);
        if ($me->totp_enabled_at !== null) {
            throw new HrisStop(409, 'ON', 'Two-step sign-in is already on. Turn it off first to use another app.');
        }
        $secret = $this->twoFactor->newSecret();
        $this->atomic(fn () => $this->db()->table('users')->where('id', $me->id)->update(['totp_secret_encrypted' => $this->twoFactor->seal($me->id, $secret), 'totp_last_step' => null]));

        return $this->ok(['secret' => $secret, 'uri' => $this->twoFactor->uri($me->user_id, $secret)]);
    }

    public function twoFactorEnable(Request $request)
    {
        // the password too, so a session left open cannot put its own authenticator on the account (pen test 13-12-2026)
        $in = $request->validate(['code' => ['required', 'string', 'max:10'], 'password' => ['required', 'string', 'max:500']]);
        $me = $this->user($request);

        [$status, $error, $message] = $this->atomic(function () use ($me, $in) {
            $user = $this->sessions->userQuery()->where('u.id', $me->id)->lockForUpdate()->first();
            if ($user->totp_enabled_at !== null || $this->passwords->verify($in['password'], $user->password_hash)) {
                return [200, null, null];
            }
            $locked = $this->wrongPassword($user);
            if ($locked) {
                $this->sessions->endAll($user->id);
            }
            $this->audit->add(['action' => 'Edit', 'result' => 'Failed', 'route' => '/two_factor', 'record' => $user->user_id, 'detail' => 'Turning on two-step sign-in: wrong password'.($locked ? '; the account is locked' : '')], $user);

            return $locked ? [423, 'LOCKED', 'This account is locked for a short time. Try again later.'] : [422, 'WRONG', 'The password is wrong.'];
        });
        if ($status !== 200) {
            return $this->fail($status, $error, $message);
        }

        return $this->ok($this->atomic(function () use ($me, $in) {
            $user = $this->sessions->userQuery()->where('u.id', $me->id)->lockForUpdate()->first();
            if ($user->totp_enabled_at !== null) {
                throw new HrisStop(409, 'ON', 'Two-step sign-in is already on.');
            }
            if ($user->totp_secret_encrypted === null || $this->twoFactor->check($user, trim($in['code'])) === null) {
                throw ValidationException::withMessages(['code' => ['The code is wrong. Check the time of your phone and enter the new code.']]);
            }
            $this->db()->table('users')->where('id', $user->id)->update(['totp_enabled_at' => HrisTime::now()]);
            $this->audit->add(['action' => 'Edit', 'route' => '/two_factor', 'record' => $user->user_id, 'detail' => 'Two-step sign-in turned on'], $user);

            return ['two_factor' => true];
        }));
    }

    /** Turning it off needs the password and a code, so a session left open cannot do it. */
    public function twoFactorDisable(Request $request)
    {
        $in = $request->validate(['password' => ['required', 'string', 'max:500'], 'code' => ['required', 'string', 'max:10']]);
        $me = $this->user($request);

        [$status, $error, $message] = $this->atomic(function () use ($me, $in) {
            $user = $this->sessions->userQuery()->where('u.id', $me->id)->lockForUpdate()->first();
            if ($user->totp_enabled_at === null) {
                return [409, 'OFF', 'Two-step sign-in is not on.'];
            }
            if (! $this->passwords->verify($in['password'], $user->password_hash) || $this->twoFactor->check($user, trim($in['code'])) === null) {
                $this->wrongPassword($user);
                $this->audit->add(['action' => 'Edit', 'result' => 'Failed', 'route' => '/two_factor', 'record' => $user->user_id, 'detail' => 'Turning off two-step sign-in: wrong password or code'], $user);

                return [422, 'WRONG', 'The password or the code is wrong.'];
            }
            $this->db()->table('users')->where('id', $user->id)->update(['totp_enabled_at' => null, 'totp_secret_encrypted' => null, 'totp_last_step' => null]);
            $this->audit->add(['action' => 'Edit', 'route' => '/two_factor', 'record' => $user->user_id, 'detail' => 'Two-step sign-in turned off'], $user);

            return [200, null, null];
        });

        return $status === 200 ? $this->ok(['two_factor' => false]) : $this->fail($status, $error, $message);
    }

    public function logout(Request $request)
    {
        $this->atomic(function () use ($request) {
            if ($this->sessions->end($request->attributes->get('hris_session')->id)) {
                $this->audit->add(['action' => 'Logout', 'detail' => 'Signed out'], $this->user($request));
            }
        });

        return $this->ok()->withCookie($this->sessions->forget());
    }

    /** @return bool the account is now locked */
    private function wrongPassword(object $user): bool
    {
        $n = $user->failed_attempts + 1;
        $lock = $n >= max(1, (int) $this->settings->get()['lock']);
        $this->db()->table('users')->where('id', $user->id)->update($lock
            ? ['failed_attempts' => 0, 'locked_until' => HrisTime::addMinutes((int) ($this->settings->get()['lockmin'] ?? config('hris.lock_minutes')))]
            : ['failed_attempts' => $n]);

        return $lock;
    }

    private function scopeLocations(object $u): ?array
    {
        $s = $this->access->dataScope($u);

        return ! empty($s['all']) || ! isset($s['loc']) || $s['loc'] === null ? null : array_values($s['loc']);
    }

    private function daysLeft(object $u, bool $due): ?int
    {
        $s = $this->settings->get();
        $exp = (int) $s['exp'];
        $warn = (int) ($s['warn'] ?? 0);
        if ($due || $exp < 1 || $warn < 1 || $u->password_changed_at === null) {
            return null;
        }
        $left = (int) ceil((strtotime($u->password_changed_at.' UTC') + $exp * 86400 - time()) / 86400);

        return $left <= $warn ? max(0, $left) : null;
    }

    private function profile(object $u, string $token): array
    {
        $exp = (int) $this->settings->get()['exp'];
        $due = $u->password_due ?? ($u->must_change_password
            || ($exp > 0 && $u->password_changed_at !== null && strtotime($u->password_changed_at.' UTC') + $exp * 86400 < time()));

        return [
            'user_id' => $u->user_id, 'name' => $u->name, 'employee_no' => $u->employee_no,
            'group' => ['code' => $u->group_code, 'name' => $u->group_name, 'type' => $u->group_type],
            'must_change_password' => (bool) $due,
            'two_factor' => ($u->totp_enabled_at ?? null) !== null,
            'csrf_token' => $this->sessions->csrf($token),
            'idle_minutes' => $this->sessions->idleMinutes(),
            // days until the password must change, when that is within the warning days of the Security Policy (Blue: Warn for ... days)
            'password_days_left' => $this->daysLeft($u, (bool) $due),
            // all = Administrator; groups = may manage the users of some groups (Administrator View); null = no User Manager
            'user_admin' => $this->access->isAdmin($u) ? 'all' : ($this->access->adminGroups($u) ? 'groups' : null),
            // the work locations of the data access (null = every location), for the choices of the screens
            'locations' => $this->scopeLocations($u),
            // null = all menus
            'menus' => $due ? [] : $this->access->menus($u),
            // the recruitment actions of the old app the user may do, from its menus and buttons (RecruitmentAccess)
            'rec_keys' => $due ? [] : app(\App\Services\Hris\RecruitmentAccess::class)->keys($u),
        ];
    }
}
