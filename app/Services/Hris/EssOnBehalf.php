<?php

namespace App\Services\Hris;

use App\Http\Controllers\Hris\HrisStop;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HRIS asks ESS (api-employee-self-service) on behalf of an employee: Leave Administration > Request Leave (the user, 10-12-2026).
 * HR picks the employee in HRIS and ESS runs its own code for that employee, so the checks, the balance and the approval by the
 * leader are those of the mobile app. Server to server: X-Service-Key = HRIS_ESS_SERVICE_KEY (hris_bridge.service_key, the same
 * secret ESS sends for role-holders) and X-Nik = the employee; ESS answers its routes hris/* (HrisOnBehalf) in plain JSON.
 * HRIS checks first that its user may do this for that employee.
 */
class EssOnBehalf
{
    /** the base of the ESS API, e.g. http://127.0.0.1:8201/api; empty = not set up */
    public function url(): string
    {
        return rtrim((string) config('hris_bridge.ess_api_url'), '/');
    }

    public function ready(): bool
    {
        return $this->url() !== '' && (string) config('hris_bridge.service_key') !== '';
    }

    private function headers(string $nik): array
    {
        // HRIS is in English, so the messages of ESS are too
        // no NIK: a route of the HRIS server itself (hris/leave_list), not on behalf of one employee
        return array_filter(['X-Service-Key' => (string) config('hris_bridge.service_key'), 'X-Nik' => $nik, 'Accept-Language' => 'en', 'Accept' => 'application/json'], fn ($v) => $v !== '');
    }

    /**
     * One call: [status, json]. ESS answers a refusal (jsonFalse) with 400 and {success:false, message, code?}.
     * A server that cannot be reached, or an answer that is not JSON, stops with 502.
     */
    public function call(string $method, string $path, string $nik, array $query = [], ?array $body = null): array
    {
        $this->needReady();
        try {
            $http = Http::timeout(60)->withHeaders($this->headers($nik));
            $res = match ($method) {
                'GET' => $http->get($this->url().'/hris/'.$path, $query),
                'POST' => $http->asJson()->post($this->url().'/hris/'.$path, $body ?? []),
                'PATCH' => $http->asJson()->patch($this->url().'/hris/'.$path, $body ?? []),
            };
        } catch (ConnectionException $e) {
            Log::warning('ESS on behalf: '.$method.' '.$path.' '.$e->getMessage());
            throw new HrisStop(502, 'ESS_DOWN', 'ESS cannot be reached. Try again later.');
        }

        return $this->answer($res, $method.' '.$path);
    }

    /**
     * Several GETs at once (the Request Leave page of one employee): name => path. Each part is [status, json]; a part that
     * failed is [502, {success:false, message}] so the others still show.
     */
    public function many(array $paths, string $nik): array
    {
        $this->needReady();
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn ($name) => $pool->as($name)->timeout(60)->withHeaders($this->headers($nik))->get($this->url().'/hris/'.$paths[$name]),
            array_keys($paths)));
        $out = [];
        foreach ($paths as $name => $path) {
            $res = $responses[$name] ?? null;
            if (! $res instanceof \Illuminate\Http\Client\Response) {
                Log::warning('ESS on behalf: GET '.$path.' '.($res instanceof \Throwable ? $res->getMessage() : 'no answer'));
                $out[$name] = [502, ['success' => false, 'message' => 'ESS cannot be reached. Try again later.']];

                continue;
            }
            try {
                $out[$name] = $this->answer($res, 'GET '.$path);
            } catch (HrisStop $e) {
                $out[$name] = [$e->status, ['success' => false, 'message' => $e->getMessage(), 'code' => $e->errorCode]];
            }
        }

        return $out;
    }

    private function answer(\Illuminate\Http\Client\Response $res, string $what): array
    {
        $json = $res->json();
        if (! is_array($json)) {
            Log::warning('ESS on behalf: '.$what.' answered '.$res->status().' without JSON');
            throw new HrisStop(502, 'ESS_ANSWER', $res->status() === 404 ? 'ESS does not offer this yet. Update api-employee-self-service.' : 'ESS could not answer. Try again later.');
        }
        if ($res->status() === 404 && ! array_key_exists('data', $json)) {
            // HrisOnBehalf answers an unknown employee with data []; without it the key or the route was refused
            Log::warning('ESS on behalf: '.$what.' answered 404 (service key or route)');
            throw new HrisStop(502, 'ESS_KEY', 'ESS refused HRIS. HRIS_ESS_SERVICE_KEY must be the same in HRIS and in api-employee-self-service, and ESS must be up to date.');
        }
        if ($res->status() >= 500) {
            Log::warning('ESS on behalf: '.$what.' answered '.$res->status().': '.mb_substr((string) ($json['message'] ?? ''), 0, 300));

            return [502, ['success' => false, 'message' => 'ESS could not process this. Try again later.']];
        }

        return [$res->status(), $json];
    }

    private function needReady(): void
    {
        if (! $this->ready()) {
            throw new HrisStop(503, 'ESS_NOT_SET', 'Request Leave is not set up: HRIS_ESS_API_URL and HRIS_ESS_SERVICE_KEY must be filled in.');
        }
    }
}
