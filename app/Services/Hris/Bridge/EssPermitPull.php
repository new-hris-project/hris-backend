<?php

namespace App\Services\Hris\Bridge;

use Illuminate\Support\Facades\DB;

/**
 * Permits approved in ESS (Sakit, Izin, Mangkir, Terlambat, Tugas Luar Kantor, ...) become Schedule Leave & Absence in HRIS,
 * all of them (the user, 05-12-2026). The kind comes from the Activity master of ESS, not from a fixed list:
 * - unpaid (is_cuti_tidak_dibayar), or an activity named Mangkir => "Absence (unpaid)";
 * - late (is_late) => "Late Present";
 * - a permit with hours (start and end time) => "Paid Permit" for the 1st or 2nd half of the day, or the full day when it spans both;
 * - anything else => "Paid Permit".
 * Days of the same kind and part of the day that follow each other become one transaction. A permit canceled or rejected in ESS
 * after it was taken is reversed, as for leave. Nothing is written to ESS; ESS is read through its API (full-api, 12-12-2026).
 */
class EssPermitPull extends EssLeavePull
{
    public const SOURCE = 'trn_izin';

    protected const KIND = 'permit';

    protected const LABEL = 'ESS permit #';

    private const LATE = 'Late Present';

    /** the Activity master of ESS of the permits of the last finalNotTaken() */
    private array $activities = [];

    protected function finalNotTaken(int $limit): array
    {
        $done = DB::connection('hris')->table('ess_links')->where('source', static::SOURCE)->where('state', '!=', 'error')->distinct()->pluck('source_id')->all();
        $answer = $this->source->final(static::KIND, (string) config('hris_ess.from'), $done, $limit);
        $this->activities = $answer['activities'] ?? [];

        return array_map(fn (array $r) => (object) $r, $answer['rows'] ?? []);
    }

    protected function runs(object $head): array
    {
        $runs = [];
        foreach ($head->days as $d) {
            $d = (object) $d;
            $date = substr((string) $d->date, 0, 10);
            $a = isset($this->activities[$d->kode_activity]) ? (object) $this->activities[$d->kode_activity] : null;
            $kind = match (true) {
                $a !== null && ((int) ($a->is_cuti_tidak_dibayar ?? 0) === 1 || stripos((string) $a->nama, 'mangkir') !== false) => self::UNPAID,
                $a !== null && (int) ($a->is_late ?? 0) === 1 => self::LATE,
                default => self::PAID,
            };
            $part = $kind === self::LATE ? 'Full Day' : $this->part((string) $d->start_time, (string) $d->end_time);
            $i = count($runs) - 1;
            // a late arrival is one day each: HRIS keeps it on its own date
            if ($part === 'Full Day' && $kind !== self::LATE && $i >= 0 && $runs[$i]['jenis'] === $kind && $runs[$i]['hari'] === 'Full Day'
                && $this->leave->workDays($runs[$i]['mulai'], $date) === $runs[$i]['n'] + 1) {
                $runs[$i]['akhir'] = $date;
                $runs[$i]['n']++;
            } else {
                $runs[] = ['jenis' => $kind, 'hari' => $part, 'mulai' => $date, 'akhir' => $date, 'n' => 1];
            }
        }

        return $runs;
    }

    /** hours that end by 13:00 are the 1st half, hours that start from 12:00 the 2nd half; no hours or both halves = the full day */
    private function part(string $start, string $end): string
    {
        $start = substr($start, 0, 5);
        $end = substr($end, 0, 5);
        if ($start === '' || $end === '') {
            return 'Full Day';
        }

        return match (true) {
            $end <= '13:00' => '1st Half',
            $start >= '12:00' => '2nd Half',
            default => 'Full Day',
        };
    }
}
