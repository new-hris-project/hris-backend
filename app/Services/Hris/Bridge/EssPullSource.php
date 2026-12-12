<?php

namespace App\Services\Hris\Bridge;

use App\Services\Hris\EssOnBehalf;
use RuntimeException;

/**
 * full-api (12-12-2026): where the ESS pulls (hris:ess-pull) read ESS. HRIS no longer reads the ESS databases (one owner per database,
 * no connection to another database): it asks api-employee-self-service, server to server (X-Service-Key, routes hris/pull_final and
 * hris/pull_gone). The rules of "final" and "canceled" are those of ESS, the same as the pulls used before.
 */
class EssPullSource
{
    public function __construct(private EssOnBehalf $ess)
    {
    }

    /**
     * The final requests of a kind (leave, permit, attendance, medical) from a date, not in $done, oldest first.
     * permit also answers activities {kode: {nama, is_cuti_tidak_dibayar, is_late}}.
     *
     * @return array{rows: array, activities?: array}
     */
    public function final(string $kind, string $from, array $done, int $limit): array
    {
        return $this->post('pull_final', ['kind' => $kind, 'from' => $from, 'done' => array_values(array_map('strval', $done)), 'limit' => $limit]);
    }

    /** @return array[] [{id, nik, date}] the ones of $ids canceled or rejected in ESS (date only for attendance) */
    public function gone(string $kind, array $ids, int $limit): array
    {
        if (! $ids) {
            return [];
        }

        return $this->post('pull_gone', ['kind' => $kind, 'ids' => array_values(array_map('strval', $ids)), 'limit' => $limit])['rows'] ?? [];
    }

    private function post(string $path, array $body): array
    {
        if (! $this->ess->ready()) {
            throw new RuntimeException('ESS is not set up: HRIS_ESS_API_URL and HRIS_ESS_SERVICE_KEY must be filled in.');
        }
        [$status, $json] = $this->ess->call('POST', $path, '', [], $body);
        if ($status !== 200 || ! is_array($json['data'] ?? null)) {
            throw new RuntimeException('ESS answered '.$path.' with '.$status.': '.mb_substr((string) ($json['message'] ?? ''), 0, 300));
        }

        return $json['data'];
    }
}
