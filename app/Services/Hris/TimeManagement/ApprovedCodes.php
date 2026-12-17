<?php

namespace App\Services\Hris\TimeManagement;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The attendance codes of the requests of ESS, per day with its code, and the date the LAST approver approved them (findings
 * A2-25 and O-26, 17-12-2026): Daily Wages Calculation counts such a day by that date, not by the date of the day. E.g. daily
 * cut-off 16: WFH of 13-12-2026 approved on 17-12-2026 is paid in January. Every request type of ESS that gives a day its code:
 * - permit (trn_izin: WFH, Izin, Tugas Luar Kantor ...): final when approved;
 * - leave (trn_cuti): final when approved_final_at is filled, or when it has no unpaid day (then the superior is the last approver);
 * - business trip (trn_dinas_new, the employee travels: final approval, its days up to the actual return; the old trn_dinas:
 *   approved by the superior). A day of a trip that holds a leave keeps the leave (as ESS writes the attendance).
 * A rejected, canceled or cancel-approved request does not count. Days without a request (Hadir, taps and attendance
 * corrections, Mangkir, Schedule Leave & Absence of HRIS, system) count by their own date (DailyWages). Read only.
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
        foreach ($this->rows($niks, $from, $to, true) as $r) {
            $out[$r['nik']][] = ['date' => $r['date'], 'code' => $r['code'], 'approved' => $r['approved']];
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
        foreach ($this->rows($niks, $from, $to, false) as $r) {
            if ($r['date'] >= $from && $r['date'] <= $to) {
                $out[$r['nik']][$r['date']] = true;
            }
        }

        return $out;
    }

    /**
     * @param  bool  $byApproval  true: requests approved from $from to $to; false: requests with a day from $from to $to
     * @return array<int, array{nik:string, date:string, code:string, approved:string}> one per employee and date
     */
    private function rows(array $niks, string $from, string $to, bool $byApproval): array
    {
        $niks = array_values(array_unique(array_map('strval', $niks)));
        if (! $niks) {
            return [];
        }
        $out = [];
        $add = function (string $nik, string $date, string $code, string $approved) use (&$out) {
            $out[$nik.'|'.$date] ??= ['nik' => $nik, 'date' => $date, 'code' => $code, 'approved' => substr($approved, 0, 10)];
        };
        $when = fn ($q, string $col, string $day) => $byApproval ? $q->whereRaw("DATE($col) BETWEEN ? AND ?", [$from, $to]) : $q->whereBetween($day, [$from, $to]);
        try {
            foreach (array_chunk($niks, 500) as $part) {
                // leave first: a day of a trip that holds a leave keeps the leave
                $last = 'COALESCE(h.approved_final_at, h.approved_at)';
                $cuti = $this->trn()->table('trn_cuti as h')->join('trn_cuti_detail as d', 'd.id_header', '=', 'h.id')->whereIn('h.nik', $part)
                    ->whereNotNull('h.approved_at')->whereNull('h.rejected_at')->whereNull('h.canceled_at')->whereNull('h.cancel_approved_at')
                    ->where(fn ($q) => $q->whereNotNull('h.approved_final_at')
                        ->orWhereNotExists(fn ($x) => $x->from('trn_cuti_detail as u')->whereColumn('u.id_header', 'h.id')->where('u.tipe', 'potong_gaji')));
                foreach ($when($cuti, $last, 'd.date')->selectRaw("h.nik, d.date, d.kode_activity, $last as approved")->get() as $r) {
                    $add((string) $r->nik, substr((string) $r->date, 0, 10), (string) $r->kode_activity, (string) $r->approved);
                }
                $izin = $this->trn()->table('trn_izin as h')->join('trn_izin_detail as d', 'd.id_header', '=', 'h.id')->whereIn('h.nik', $part)
                    ->whereNotNull('h.approved_at')->whereNull('h.rejected_at')->whereNull('h.canceled_at')->whereNull('h.cancel_approved_at');
                foreach ($when($izin, 'h.approved_at', 'd.date')->get(['h.nik', 'd.date', 'd.kode_activity', 'h.approved_at as approved']) as $r) {
                    $add((string) $r->nik, substr((string) $r->date, 0, 10), (string) $r->kode_activity, (string) $r->approved);
                }
                $trips = [];
                $new = $this->trn()->table('trn_dinas_new')->whereIn('nik', $part)->where('employee_travels', 1)->whereNotNull('approved_final_at')
                    ->whereNull('rejected_at')->whereNull('canceled_at')->whereNotNull('kode_activity');
                $new = $byApproval ? $new->whereRaw('DATE(approved_final_at) BETWEEN ? AND ?', [$from, $to])
                    : $new->where('start_date', '<=', $to)->where(fn ($q) => $q->where('end_date', '>=', $from)->orWhere('actual_return_date', '>=', $from));
                foreach ($new->get(['nik', 'kode_activity', 'start_date', 'end_date', 'actual_return_date', 'approved_final_at as approved']) as $t) {
                    $end = substr((string) $t->end_date, 0, 10);
                    $trips[] = [$t, $t->actual_return_date ? min($end, substr((string) $t->actual_return_date, 0, 10)) : $end];
                }
                $old = $this->trn()->table('trn_dinas')->whereIn('nik', $part)->whereNotNull('approved_at')->whereNull('rejected_at')->whereNull('canceled_at')->whereNotNull('kode_activity');
                $old = $byApproval ? $old->whereRaw('DATE(approved_at) BETWEEN ? AND ?', [$from, $to]) : $old->where('start_date', '<=', $to)->where('end_date', '>=', $from);
                foreach ($old->get(['nik', 'kode_activity', 'start_date', 'end_date', 'approved_at as approved']) as $t) {
                    $trips[] = [$t, substr((string) $t->end_date, 0, 10)];
                }
                if ($trips) {
                    $leave = $this->leaveDays($part, min(array_map(fn ($x) => substr((string) $x[0]->start_date, 0, 10), $trips)), max(array_column($trips, 1)));
                    foreach ($trips as [$t, $end]) {
                        for ($d = substr((string) $t->start_date, 0, 10); $d !== '' && $d <= $end; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
                            if (! isset($leave[(string) $t->nik.'|'.$d])) {
                                $add((string) $t->nik, $d, (string) $t->kode_activity, (string) $t->approved);
                            }
                        }
                    }
                }
            }
        } catch (Throwable) {
            $this->error = 'The approved requests of ESS could not be read.';

            return [];
        }

        return array_values($out);
    }

    /** @return array<string, true> "nik|date" of the days of a finally approved leave (any approval date) */
    private function leaveDays(array $niks, string $from, string $to): array
    {
        $out = [];
        foreach ($this->trn()->table('trn_cuti as h')->join('trn_cuti_detail as d', 'd.id_header', '=', 'h.id')->whereIn('h.nik', $niks)->whereBetween('d.date', [$from, $to])
            ->whereNotNull('h.approved_at')->whereNull('h.rejected_at')->whereNull('h.canceled_at')->whereNull('h.cancel_approved_at')->get(['h.nik', 'd.date']) as $r) {
            $out[(string) $r->nik.'|'.substr((string) $r->date, 0, 10)] = true;
        }

        return $out;
    }
}
