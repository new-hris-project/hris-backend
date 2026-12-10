<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

// From api-hris 72a54e7a (keep in sync with api-employee-self-service/app/Services/AccessKeyService.php), plus the HRIS call below.

/**
 * Access keys from api-users-new. keys(): the caller's own keys (GET /api/access/me with the caller's token), cached per NIK
 * under the same cache key as the CheckAccess middleware. holders(): the NIKs holding a "send email" key (GET
 * /api/access/holders with the shared service token), which also works from cron jobs. See docs/access-check.md.
 */
class AccessKeyService
{
    /** After api-users-new fails, holds_any() and holders() answer "nothing" for this long without calling it again. */
    private const DOWN_SECONDS = 15;

    /** The user's key list, cached per NIK, or null when api-users-new did not give a usable answer. */
    public function keys(string $nik, string $token): ?array
    {
        $cacheKey = "access_keys:$nik";
        $keys = Cache::get($cacheKey);
        if (is_array($keys)) return $keys;
        if ($token === '') return null;

        try {
            // A User-Agent containing "postman" makes api-users-new answer in plain JSON instead of encrypted
            $response = Http::withToken($token)->acceptJson()->timeout(5)
                ->withUserAgent('PostmanRuntime/access-client')
                ->get(config('services.users_api.url') . '/api/access/me');
        } catch (Throwable $e) {
            Log::warning('access check: users API unreachable: ' . $e->getMessage());
            return null;
        }

        $keys = $response->json('data.keys');
        if (!$response->ok() || !is_array($keys)) {
            Log::warning('access check: users API answered HTTP ' . $response->status());
            return null;
        }

        Cache::put($cacheKey, $keys, config('access.cache_seconds', 60));

        return $keys;
    }

    /**
     * Does the user hold at least one of these keys? Reads the token of the current request; no answer from api-users-new
     * counts as no key.
     */
    public function holds_any(string $nik, array $keys): bool
    {
        if ($nik === '') return false;
        // a call of the HRIS Business Trip screens: the keys come from the user's User Group buttons (LegacyModuleController)
        $internal = request()?->attributes->get('hris_internal_keys');
        if (is_array($internal) && request()->attributes->get('hris_internal_nik') === $nik) {
            return (bool) array_intersect($keys, $internal);
        }
        // api-users-new just failed for this NIK: answer "no key" at once instead of waiting for the timeout again.
        $down = "access_keys_down:$nik";
        if (Cache::has($down)) return false;
        $held = $this->keys($nik, (string) request()?->bearerToken());
        if ($held === null) {
            Cache::put($down, true, self::DOWN_SECONDS);
            return false;
        }

        return (bool) array_intersect($keys, $held);
    }

    /**
     * NIKs holding $key (direct, by role, minus denies), cached for the access cache time. Only the keys api-users-new lists
     * in its holder_keys. Empty on any failure: an email that cannot find its readers is skipped, never an error.
     *
     * @return list<string>
     */
    public function holders(string $key): array
    {
        $cacheKey = 'access_holders:' . $key;
        $niks = Cache::get($cacheKey);
        if (is_array($niks)) return $niks;
        $down = 'access_holders_down:' . $key;
        if (Cache::has($down)) return [];

        $token = (string) config('services.users_api.service_token');
        if ($token === '') {
            Log::warning("access holders: ACCESS_SERVICE_TOKEN is not set, nobody gets $key");
            return [];
        }
        try {
            $response = Http::acceptJson()->timeout(5)->withHeaders(['X-Service-Token' => $token])
                ->get(config('services.users_api.url') . '/api/access/holders', ['key' => $key]);
        } catch (Throwable $e) {
            Log::warning("access holders: users API unreachable for $key: " . $e->getMessage());
            Cache::put($down, true, self::DOWN_SECONDS);
            return [];
        }
        $niks = $response->json('data.niks');
        if (!$response->ok() || !is_array($niks)) {
            Log::warning("access holders: users API answered HTTP {$response->status()} for $key");
            Cache::put($down, true, self::DOWN_SECONDS);
            return [];
        }
        $niks = array_values(array_map('strval', $niks));
        Cache::put($cacheKey, $niks, config('access.cache_seconds', 60));

        return $niks;
    }
}
