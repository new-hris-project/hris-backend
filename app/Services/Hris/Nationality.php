<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * Foreign worker (TKA) follows the nationality (the user, 10-12-2026): Indonesia = No, another country = Yes. A change of nationality
 * (India -> Indonesia) changes the flag too, so JP, THR and the other TKA rules follow it. Only an employee without a nationality keeps
 * the flag that was entered.
 */
class Nationality
{
    /** the codes of Indonesia besides the record of the country master named Indonesia */
    private const HOME = ['ID', 'IDN', 'WNI', 'INA'];

    public static function home(): string
    {
        return once(fn () => strtoupper((string) (DB::connection('hris')->table('master_records')->where('collection', '/negara')
            ->whereRaw('LOWER(name) = ?', ['indonesia'])->value('record_key') ?? 'INA')));
    }

    public static function isForeign(?string $nationality, bool $flag = false): bool
    {
        $code = strtoupper(trim((string) $nationality));
        if ($code === '') {
            return $flag;
        }

        return $code !== self::home() && ! in_array($code, self::HOME, true);
    }
}
