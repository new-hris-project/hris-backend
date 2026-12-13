<?php

namespace App\Services\Hris;

/**
 * full-api (Evan team, 13-12-2026): the business trips of employees, asked from api-employee-self-service (POST hris/trip_rows,
 * X-Service-Key, as EssTimeData) instead of reading the ESS databases (one owner per database). Used by the Termination check
 * "a record after the effective date blocks the termination".
 */
class EssTrips
{
    public function __construct(private EssOnBehalf $ess)
    {
    }

    /** ESS is set up on this server (without it the trips are not checked) */
    public function ready(): bool
    {
        return $this->ess->ready();
    }

    /**
     * The trips (not canceled, not rejected) on which one of the employees travels and whose last day (actual return, else end,
     * else start date) is after $date, earliest first: [{id, nik, start_date, end_date, last_day, status}].
     * ESS refusing or unreachable: null.
     */
    public function after(array $niks, string $date): ?array
    {
        if (! $niks) {
            return [];
        }
        try {
            [$status, $json] = $this->ess->call('POST', 'trip_rows', '', [], ['nik' => array_values(array_map('strval', $niks)), 'after' => $date]);
        } catch (\Throwable) {
            return null;
        }

        return $status < 400 && ($json['success'] ?? false) ? array_values((array) ($json['data'] ?? [])) : null;
    }
}
