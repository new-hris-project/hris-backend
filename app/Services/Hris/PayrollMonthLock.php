<?php

namespace App\Services\Hris;

use App\Http\Controllers\Hris\HrisStop;
use Illuminate\Support\Facades\DB;

/**
 * Data that a processed or posted payroll used cannot change (findings 11-12-2026, the user: "Seluruh transaksi yg akan berimpact
 * pada proses payroll berjalan hrs dilock. Kecuali dia mau input changes yg berlaku dibulan berikutnya").
 *  - data with an effective date: refused when a month from that date on is processed or posted (unpost and ungenerate first);
 *    a change that starts in a later month is allowed;
 *  - data without a date (a PDC field, a master without a start date): refused while a month is processed and not posted yet
 *    (the user, 11-12-2026); after posting it counts from the next month, the posted results keep what they recorded.
 * Months from before HRIS (historical runs) lock too (the user, 11-12-2026: no change with an effective date in September or
 * October); they cannot be unposted, so such a change must start after the last processed month.
 */
class PayrollMonthLock
{
    /** The masters the salary payroll reads. */
    public const MASTERS = ['/komponen_gaji', '/bpjs_tk', '/bpjs_kesehatan', '/pph_ter', '/pph_pajak', '/ptkp', '/biaya_jabatan', '/pph_pesangon', '/pph_template',
        '/kriteria_gaji', '/lokasi', '/umr', '/perusahaan', '/group_bisnis', '/tingkat_peringatan', '/trn_hari_libur', '/template_gaji', '/bpc_rate', '/__terminasi',
        '/kota', '/provinsi', '/pinjaman_komponen_gaji', '/tipe_pinjaman', '/jp_wage_cap'];

    /** Masters whose records the payroll picks by date: collection => [start field, end field or null]. */
    private const DATED = ['/umr' => ['start_date', null], '/kriteria_gaji' => ['start_date', 'end_date'], '/jp_wage_cap' => ['start_date', 'end_date'],
        '/bpc_rate' => ['tanggal_efektif', null], '/trn_hari_libur' => ['tanggal', null], '/bpjs_tk' => ['start_date', 'end_date']];

    /** PDC fields the payroll uses (age of the JP, religion of the THR, foreign worker). */
    public const EMPLOYEE_FIELDS = ['birth_date', 'religion_code', 'nationality_code', 'is_foreign_worker'];

    private function db()
    {
        return DB::connection('hris');
    }

    /** @return array<string, string> month => Processed / Posted of the employee from $from (YYYY-MM) to $to, months before HRIS too */
    public function employee(int $employee, string $from, ?string $to = null): array
    {
        $out = [];
        foreach ($this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employee)
            ->where('p.type', 'Salary')->whereIn('r.status', ['Processed', 'Posted'])->where('p.period', '>=', substr($from, 0, 7))
            ->when($to !== null, fn ($q) => $q->where('p.period', '<=', substr($to, 0, 7)))->orderBy('p.period')->sharedLock()->get(['p.period', 'r.status']) as $r) {
            $out[$r->period] = ($out[$r->period] ?? 'Posted') === 'Posted' && $r->status === 'Posted' ? 'Posted' : 'Processed';
        }

        return $out;
    }

    /** @return array<string, string> month => Processed / Posted of every employee from $from (YYYY-MM), months before HRIS too */
    public function everyone(string $from): array
    {
        $out = [];
        foreach ($this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')
            ->whereIn('r.status', ['Processed', 'Posted'])->where('p.period', '>=', substr($from, 0, 7))->groupBy('p.period')->orderBy('p.period')
            ->selectRaw("p.period, SUM(r.status = 'Processed') open")->get() as $r) {
            $out[$r->period] = (int) $r->open > 0 ? 'Processed' : 'Posted';
        }

        return $out;
    }

    /** "The payroll of 2026-11 is already processed …", or null when $months is empty. */
    public function message(array $months, string $what, bool $everyone = false): ?string
    {
        if (! $months) {
            return null;
        }
        $keys = array_keys($months);
        $list = fn (array $m) => count($m) > 4 ? reset($m).' to '.end($m).' ('.count($m).' months)' : implode(', ', $m);
        $all = $list($keys);
        $posted = array_keys(array_filter($months, fn ($s) => $s === 'Posted'));
        $next = date('Y-m', strtotime(end($keys).'-01 +1 month'));
        // months from before HRIS cannot be unposted (the user, 11-12-2026: they lock too)
        $old = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('is_historical', true)->whereIn('period', $keys)->exists();
        $head = "The payroll of $all is already ".($posted ? 'processed ('.$list($posted).' posted)' : 'processed').($everyone ? '' : ' for this employee').' and uses this data.';
        if ($old) {
            return "$head Payroll before HRIS cannot be unposted, so the change must start in $next or later. Nothing was changed.";
        }

        return "$head ".($posted ? 'Unpost and ungenerate' : 'Ungenerate')." the payroll of $all in Payroll Process first, then $what."
            ." A change that starts in $next or later is allowed. Nothing was changed.";
    }

    private function stop(?string $why): void
    {
        if ($why !== null) {
            throw new HrisStop(409, 'PAYROLL_PROCESSED', $why);
        }
    }

    /** A record of the employee with a period (KPP, PTKP, PPh template, BPJS, bank account): $from = the first date the change touches. */
    public function refuseEmployee(int $employee, ?string $from, string $what): void
    {
        if ($from !== null && $from !== '') {
            $this->stop($this->message($this->employee($employee, $from), $what));
        }
    }

    /** A PDC field without a date: refused while a month of the employee is processed and not posted. */
    public function refuseEmployeeUndated(int $employee, string $what): void
    {
        $this->stop($this->message(array_filter($this->employee($employee, '0000-01'), fn ($s) => $s === 'Processed'), $what));
    }

    /**
     * A record of the employee with a period that is added ($old null), changed or removed: refused when the first date it
     * touches is in a processed or posted month. Only the end changed = from the day after the earlier end.
     */
    public function refuseRecord(int $employee, ?array $old, array $new, string $what, string $from = 'effective_from', string $to = 'effective_to'): void
    {
        $d = fn (?array $r, string $k) => $r === null ? '' : substr((string) ($r[$k] ?? ''), 0, 10);
        // a number is compared by its hash: its encryption differs every time it is saved
        $plain = fn (array $r) => array_filter($r, fn ($k) => ! str_ends_with((string) $k, '_encrypted'), ARRAY_FILTER_USE_KEY);
        $new = $plain($new);
        $old = $old === null ? null : $plain($old);
        $rest = fn (?array $r) => $r === null ? null : array_diff_key($r, array_flip([$to, 'version', 'updated_at', 'updated_by']));
        if ($old !== null && array_intersect_key($new, $old) == array_intersect_key($old, $new)) {
            return;
        }
        if ($old !== null && $rest(array_intersect_key($new, $old)) == $rest(array_intersect_key($old, $new))) {
            $ends = array_filter([$d($old, $to), $d($new, $to)]);
            $date = $ends ? date('Y-m-d', strtotime(min($ends).' +1 day')) : $d($new, $from);
        } else {
            $date = min(array_filter([$d($old, $from), $d($new, $from)]) ?: ['']);
        }
        // a record without a start counts from its start of employment: every month
        $this->refuseEmployee($employee, $date === '' ? '0000-01-01' : $date, $what);
    }

    /** Module records of an employee that the salary payroll reads: collection => [start field, end field]. */
    private const MODULES = ['/cnb_exception' => ['from', 'to'], '/tp_ik_rate' => ['period', '']];

    /** A module record (C&B Diary exception, TP/IK rate of an employee) that is added, changed, (in)activated or deleted. */
    public function refuseModule(string $collection, ?int $employee, ?array $old, array $new, string $what): void
    {
        if ($employee !== null && isset(self::MODULES[$collection])) {
            [$from, $to] = self::MODULES[$collection];
            $this->refuseRecord($employee, $old, $new, $what, $from, $to);
        }
    }

    /**
     * A master record that is added ($old null), changed, or deleted ($new null). Masters the payroll does not read are free.
     */
    public function refuseMaster(string $collection, ?array $old, ?array $new, string $what): void
    {
        if (! in_array($collection, self::MASTERS, true) || $old == $new) {
            return;
        }
        // the status of a BPJS TK Template follows its End Date (UAT 16-12-2026): only the End Date says from when it changes
        if ($collection === '/bpjs_tk') {
            unset($old['__status'], $new['__status']);
        }
        if ($old == $new) {
            return;
        }
        $from = $this->masterFrom($collection, $old, $new);
        $months = $from === null ? array_filter($this->everyone('0000-01'), fn ($s) => $s === 'Processed') : $this->everyone($from);
        if ($collection === '/tipe_pinjaman') {
            $months = $this->loanTypeMonths($months, $old, $new);
        }
        $this->stop($this->message($months, $what, true));
    }

    /**
     * Loan Type (UAT 14-12-2026, re-UAT of Loan Administration): the payroll reads of a loan type only its Subsidi Perusahaan and
     * Porsi Karyawan, and only for a posted loan saved before USER DECISION C (no employee_share: the payroll splits it). A loan
     * saved since keeps its own share and installments; the status does not count (a running loan keeps an Inactive type).
     * So a new loan type, or a change of its name, group, sparepart or allowed lists, is free in a processed month.
     */
    private function loanTypeMonths(array $months, ?array $old, ?array $new): array
    {
        $pick = fn (?array $r) => $r === null ? null : array_map(fn ($x) => is_numeric($x) ? (string) (0 + $x) : (string) ($x ?? ''),
            array_intersect_key(($r + ['subsidi_perusahaan' => '', 'porsi_karyawan' => '']), array_flip(['subsidi_perusahaan', 'porsi_karyawan'])));
        $code = (string) ($new['kode'] ?? $old['kode'] ?? '');
        if (($old !== null && $pick($old) == $pick($new)) || $code === '') {
            return [];
        }
        // only the months in which such a loan of this type runs (first month .. first month + tenor - 1, not eliminated before)
        return array_filter($months, fn ($s, $m) => $this->db()->table('employee_loans as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->where('l.loan_type_code', $code)->where('t.status', 'Posted')->whereRaw("JSON_EXTRACT(t.data, '$.employee_share') IS NULL")
            ->where('l.first_installment_period', '<=', $m)->whereRaw('PERIOD_DIFF(?, REPLACE(LEFT(l.first_installment_period, 7), \'-\', \'\')) < l.tenor', [str_replace('-', '', $m)])
            ->where(fn ($q) => $q->whereNull('l.eliminated_at')->orWhere('l.eliminated_at', '>=', $m.'-01'))->exists(), ARRAY_FILTER_USE_BOTH);
    }

    /** The first date a change of a dated master touches; null for a master without dates (or a record without one). */
    private function masterFrom(string $collection, ?array $old, ?array $new): ?string
    {
        [$start, $end] = self::DATED[$collection] ?? [null, null];
        if ($start === null) {
            return null;
        }
        $d = fn (?array $r, ?string $k) => $r === null || $k === null ? '' : substr((string) ($r[$k] ?? ''), 0, 10);
        $dates = [];
        // Salary by Criteria: each amount row has its own start (from); only the rows that change count
        // an empty field and a field that is not there are the same (a form sends every field)
        $plain = fn (?array $r) => $r === null ? null : array_filter(array_diff_key($r, array_flip(['amounts', 'hist', 'rate_hist', $end ?? ''])), fn ($x) => $x !== '' && $x !== null);
        if ($collection === '/kriteria_gaji' && $old !== null && $new !== null && $plain($old) == $plain($new) && $d($old, $end) === $d($new, $end)) {
            $rows = fn (array $r) => array_map(fn ($a) => json_encode($a), is_array($x = json_decode((string) ($r['amounts'] ?? ''), true)) ? $x : []);
            foreach ([array_diff($rows($old), $rows($new)), array_diff($rows($new), $rows($old))] as $changed) {
                foreach ($changed as $a) {
                    $dates[] = substr((string) (json_decode($a, true)['from'] ?? ''), 0, 10) ?: $d($new, $start);
                }
            }
        } elseif ($old !== null && $new !== null && $plain($old) == $plain($new) && ($old['amounts'] ?? null) == ($new['amounts'] ?? null)) {
            // only the end date changed: from the day after the earlier end
            $ends = array_filter([$d($old, $end), $d($new, $end)]);
            $dates[] = $ends ? date('Y-m-d', strtotime(min($ends).' +1 day')) : '';
        } else {
            $dates[] = $d($old, $start);
            $dates[] = $d($new, $start);
        }
        $dates = array_filter($dates, fn ($x) => preg_match('/^\d{4}-\d\d-\d\d$/', $x));

        return $dates ? min($dates) : null;
    }
}
