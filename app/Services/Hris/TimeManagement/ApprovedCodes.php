<?php

namespace App\Services\Hris\TimeManagement;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The attendance codes of the requests of ESS (leave trn_cuti and permit trn_izin, per day with its code) and the date the LAST
 * approver approved them (findings A2-25, 16-12-2026): Daily Wages Calculation counts such a day by that date, not by the date of
 * the day. Final: a permit when it is approved; a leave when approved_final_at is filled, or when it has no unpaid day (then the
 * superior is the last approver). A rejected, canceled or cancel-approved request does not count. Read only (the tables of ESS).
 */
class ApprovedCodes
{
    /** the reason ESS could not be read */
    public ?string $error = null;

    private function trn()
    {
        return DB::connection('ess_transaction');
    }

    /**
     * The days of requests whose last approval falls from $from to $to (dates).
     *
     * @param  string[]  $niks
     * @return array<string, array<int, array{date:string, code:string, approved:string}>> nik => days
     */
    public function approvedIn(array $niks, string $from, string $to): array
    {
        $out = [];
        foreach ($this->rows($niks, fn ($q, string $col) => $q->whereRaw("DATE($col) BETWEEN ? AND ?", [$from, $to])) as $r) {
            $out[(string) $r->nik][] = ['date' => substr((string) $r->date, 0, 10), 'code' => (string) $r->kode_activity, 'approved' => substr((string) $r->approved, 0, 10)];
        }

        return $out;
    }

    /**
     * The days from $from to $to that belong to a finally approved request (whatever the approval date): they are counted by
     * their approval date, so not again by the date of the day.
     *
     * @return array<string, array<string, true>> nik => date => true
     */
    public function requestDays(array $niks, string $from, string $to): array
    {
        $out = [];
        foreach ($this->rows($niks, fn ($q) => $q->whereBetween('d.date', [$from, $to])) as $r) {
            $out[(string) $r->nik][substr((string) $r->date, 0, 10)] = true;
        }

        return $out;
    }

    /** @return array<int, object> nik, date, kode_activity, approved of the final requests */
    private function rows(array $niks, callable $where): array
    {
        $niks = array_values(array_unique(array_map('strval', $niks)));
        if (! $niks) {
            return [];
        }
        $out = [];
        try {
            foreach (array_chunk($niks, 500) as $part) {
                $izin = $this->trn()->table('trn_izin as h')->join('trn_izin_detail as d', 'd.id_header', '=', 'h.id')->whereIn('h.nik', $part)
                    ->whereNotNull('h.approved_at')->whereNull('h.rejected_at')->whereNull('h.canceled_at')->whereNull('h.cancel_approved_at');
                $where($izin, 'h.approved_at');
                foreach ($izin->get(['h.nik', 'd.date', 'd.kode_activity', 'h.approved_at as approved']) as $r) {
                    $out[] = $r;
                }
                $last = 'COALESCE(h.approved_final_at, h.approved_at)';
                $cuti = $this->trn()->table('trn_cuti as h')->join('trn_cuti_detail as d', 'd.id_header', '=', 'h.id')->whereIn('h.nik', $part)
                    ->whereNotNull('h.approved_at')->whereNull('h.rejected_at')->whereNull('h.canceled_at')->whereNull('h.cancel_approved_at')
                    ->where(fn ($q) => $q->whereNotNull('h.approved_final_at')
                        ->orWhereNotExists(fn ($x) => $x->from('trn_cuti_detail as u')->whereColumn('u.id_header', 'h.id')->where('u.tipe', 'potong_gaji')));
                $where($cuti, $last);
                foreach ($cuti->selectRaw("h.nik, d.date, d.kode_activity, $last as approved")->get() as $r) {
                    $out[] = $r;
                }
            }
        } catch (Throwable) {
            $this->error = 'The approved requests of ESS could not be read.';

            return [];
        }

        return $out;
    }
}
