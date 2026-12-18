<?php

namespace App\Services\Hris\TimeManagement;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\EssOnBehalf;

/**
 * full-api (Evan team, 12-12-2026): the ESS shifts and daily activities of Time Management, asked from api-employee-self-service
 * (hris/time_masters, hris/time_rows, hris/shift_change; X-Service-Key, as Request Leave) instead of reading the ESS databases (one
 * owner per database). The answers keep the column names of the ESS tables. A failure stops with HrisStop; the callers decide how.
 */
class EssTimeData
{
    private ?array $masters = null;

    public function __construct(private EssOnBehalf $ess)
    {
    }

    /** @return array{activities: array, shifts: array, shift_assignments: array} */
    public function masters(): array
    {
        return $this->masters ??= $this->data('GET', 'time_masters');
    }

    /** @return array{shifts: array<int, array>, activities: array<int, array>, mass_leave?: array<int, array>} */
    public function rows(array $niks, string $from, string $to, bool $history = false): array
    {
        if (! $niks) {
            return ['shifts' => [], 'activities' => []];
        }

        return $this->data('POST', 'time_rows', ['nik' => array_values(array_map('strval', $niks)), 'from' => $from, 'to' => $to, 'history' => $history]);
    }

    /** a new trn_shift row; an unknown shift: HrisStop 422 SHIFT_NOT_FOUND */
    public function changeShift(string $nik, string $shift, string $from, ?string $to, string $by): int
    {
        return (int) ($this->data('POST', 'shift_change', ['nik' => $nik, 'kode_shift' => $shift, 'from' => $from, 'to' => $to, 'by' => $by])['id'] ?? 0);
    }

    private function data(string $method, string $path, ?array $body = null): array
    {
        if (! $this->ess->ready()) {
            throw new HrisStop(503, 'ESS_UNAVAILABLE', 'ESS is not set up on this server.');
        }
        [$status, $json] = $this->ess->call($method, $path, '', [], $body);
        if ($status >= 400 || ! ($json['success'] ?? false)) {
            throw new HrisStop($status >= 500 ? 502 : 422, (string) ($json['code'] ?? 'ESS_REFUSED'), (string) ($json['message'] ?? 'ESS refused the request.'));
        }

        return (array) ($json['data'] ?? []);
    }
}
