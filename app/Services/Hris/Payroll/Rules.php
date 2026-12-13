<?php

namespace App\Services\Hris\Payroll;

use Brick\Math\BigRational;
use DateTimeImmutable;

/**
 * Dates and the settings of the Payroll Policy: proration, the cut-off day and the performance allowance (TP / IK) of a
 * year. Months are written as YYYY-MM and dates as YYYY-MM-DD, so they can be compared as text.
 */
final class Rules
{
    public readonly int $cutoff;

    public readonly bool $full;

    public readonly string $tp;

    public readonly string $ik;

    public readonly string $bpc;

    /** @var array<string, true> */
    private array $holidays;

    /** @param array<string, mixed> $policy the Payroll Policy with its defaults @param string[] $holidays */
    public function __construct(public readonly array $policy, array $holidays)
    {
        // 32 = nobody joins on or after it: everyone who joins this month is paid this month (a month's own cut-off date, 12-12-2026)
        $this->cutoff = min(32, max(1, (int) $policy['cutoff'] ?: 16));
        $this->full = str_starts_with((string) $policy['prorate'], 'None');
        $this->tp = (string) ($policy['tp_code'] ?: 'I31');
        $this->ik = (string) ($policy['ik_code'] ?: 'I30');
        $this->bpc = (string) ($policy['bpc_code'] ?: 'I15');
        $this->holidays = array_fill_keys($holidays, true);
    }

    public static function first(string $p): string
    {
        return $p.'-01';
    }

    public static function last(string $p): string
    {
        return (new DateTimeImmutable($p.'-01'))->format('Y-m-t');
    }

    public static function month(string $p, int $add): string
    {
        return (new DateTimeImmutable($p.'-01'))->modify(($add < 0 ? '' : '+').$add.' months')->format('Y-m');
    }

    /** Months between two dates or months; the day does not count. */
    public static function months(string $from, string $to): int
    {
        return ((int) substr($to, 0, 4) - (int) substr($from, 0, 4)) * 12 + (int) substr($to, 5, 2) - (int) substr($from, 5, 2);
    }

    public static function days(string $from, string $to): int
    {
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
    }

    public function workDays(string $from, string $to): int
    {
        $n = 0;
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $n += (int) $d->format('N') < 6 && ! isset($this->holidays[$d->format('Y-m-d')]) ? 1 : 0;
        }

        return $n;
    }

    /** The share of a month that was worked, from the join date to the resign date. */
    public function share(?string $join, ?string $resign, string $p, ?string $basis = null): BigRational
    {
        $s = self::first($p);
        $l = self::last($p);
        if (! $join || $join > $l || ($resign && $resign < $s)) {
            return Q::n(0);
        }
        $a = max($join, $s);
        $b = $resign && $resign < $l ? $resign : $l;
        if ($b < $a) {
            return Q::n(0);
        }

        return ($basis ?? $this->policy['prorate']) === 'Working days' ? Q::div($this->workDays($a, $b), max(1, $this->workDays($s, $l)))
            : Q::div(self::days($a, $b) + 1, self::days($s, $l) + 1);
    }

    /**
     * The same rules with the cut-off of one month. The cut-off date of a Salary run (given at Generate, 12-12-2026): normally the
     * 15th, other dates in some months; who joins after that date is paid next month.
     */
    public function withCutoffDate(string $date): self
    {
        $day = (int) substr($date, 8, 2) + 1;

        // a month without a run of its own keeps the cut-off of the policy (base_cutoff), not the one of this run
        return new self(['cutoff' => $day, 'base_cutoff' => $this->policy['base_cutoff'] ?? $this->cutoff, 'month_cutoffs' => [substr($date, 0, 7) => $day] + ($this->policy['month_cutoffs'] ?? [])] + $this->policy, array_keys($this->holidays));
    }

    /**
     * The cut-off day of each month from the cut-off date of its own salary run (period => day). A month is judged by its own
     * cut-off: December 2026 (cut-off 13-12) paid again the November days of employees who joined on 15-11, which November
     * (cut-off 15-11) had already paid. @param array<string, int> $days
     */
    public function withMonthCutoffs(array $days): self
    {
        return new self(['month_cutoffs' => $days + ($this->policy['month_cutoffs'] ?? [])] + $this->policy, array_keys($this->holidays));
    }

    /** Joined on or after the cut-off day: paid next month. */
    public function deferred(?string $join, ?string $resign, string $p): bool
    {
        return $join && substr($join, 0, 7) === $p && (int) substr($join, 8, 2) >= ($this->policy['month_cutoffs'][$p] ?? $this->policy['base_cutoff'] ?? $this->cutoff)
            && ($this->policy['defer_leave'] !== 'Paid in that month' || ! ($resign && substr($resign, 0, 7) === $p));
    }

    /** @return array{now:BigRational, carry:BigRational, deferred:bool} the share of this month, and of last month when it was not paid then */
    public function plan(?string $join, ?string $resign, string $p): array
    {
        if ($this->full) {
            return ['now' => Q::n(Q::pos($this->share($join, $resign, $p, 'Calendar days')) ? 1 : 0), 'carry' => Q::n(0), 'deferred' => false];
        }
        $deferred = $this->deferred($join, $resign, $p);
        $before = self::month($p, -1);

        return ['now' => $deferred ? Q::n(0) : $this->share($join, $resign, $p),
            'carry' => $this->deferred($join, $resign, $before) ? $this->share($join, $resign, $before) : Q::n(0), 'deferred' => $deferred];
    }

    public function eligible(array $e, string $p): bool
    {
        // joined on or after the cut-off day: not in this month at all, paid with the next month (decision of the user, 03-12-2026)
        if ($this->deferred($e['join'], $e['resign'], $p)) {
            return false;
        }
        if ($e['join'] <= self::last($p) && ($e['active'] || ($e['resign'] && $e['resign'] >= self::first($p)))) {
            return true;
        }

        return $e['resign'] && $e['resign'] < self::first($p) && $e['join'] && Q::pos($this->plan($e['join'], $e['resign'], $p)['carry']);
    }

    /** The first month of the deduction of a warning letter. */
    public function warningMonth(string $issued): string
    {
        $m = substr($issued, 0, 7);

        return $this->policy['sp_start'] !== 'Month of the issue date' && (int) substr($issued, 8, 2) >= $this->cutoff ? self::month($m, 1) : $m;
    }

    /**
     * The highest deduction (%) of the posted warning letters in a month.
     *
     * @param  array<int, array{from:string, to:?string, pct:mixed, months:int}>  $letters
     */
    public function warning(array $letters, string $p): BigRational
    {
        $pct = Q::n(0);
        foreach ($letters as $v) {
            $a = preg_match('/^\d{4}-\d\d$/', (string) ($v['start'] ?? '')) ? $v['start'] : $this->warningMonth($v['from']);
            $z = max($a, substr($v['to'] ?: $v['from'], 0, 7));
            $hit = match (true) {
                $v['months'] > 0 => $p >= $a && $p <= self::month($a, $v['months'] - 1),
                $this->policy['sp_scope'] === 'Whole warning period' => $p >= $a && $p <= $z,
                default => $p === $a,
            };
            $pct = $hit ? Q::max($pct, $v['pct']) : $pct;
        }

        return $pct;
    }

    /**
     * The performance allowance of every month of a year.
     *
     * Normal = amount × share worked × (1 − warning %). Year-balanced: month = normal × (1 + rate); a rate that turns back an
 * earlier rate of the other sign (+5 % after −5 %) gives back the rupiah of that earlier rate, also when the TP changed in
 * between (File TP Sugarcane, the user, 04-12-2026); the join month is
     * lowered by the rates of the other months, so the year adds up to the normal amount. Otherwise: (normal + last
     * month) × (1 + rate), with a true-up in December. The last month of an employee = all normal − all paid.
     *
     * @param  callable(string): mixed  $base  amount of a month
     * @param  callable(string): mixed  $rate  percentage of a month
     * @param  callable(string): mixed  $warning  deduction percentage of a month
     * @return array<string, array{normal:BigRational, paid:BigRational}>
     */
    public function allowance(int $year, ?string $join, ?string $resign, callable $base, callable $rate, callable $warning): array
    {
        $basis = $this->full ? 'Calendar days' : $this->policy['prorate'];
        $balanced = $this->policy['tp_method'] !== 'Monthly rate with December true-up';
        $late = fn (string $p) => $this->deferred($join, $resign, $p);
        $resignMonth = $resign ? substr($resign, 0, 7) : '';
        $end = $resignMonth !== '' && $late($resignMonth) ? self::month($resignMonth, 1) : $resignMonth;
        $joinMonth = $balanced && $join && (int) substr($join, 0, 4) === $year ? substr($join, 0, 7) : '';
        $sumNormal = $sumPaid = $carry = $sumRight = $open = $openPct = Q::n(0);
        $december = ($year - 1).'-12';
        if ($late($december)) {
            $carry = Q::mul($base($december), $this->share($join, $resign, $december, $basis), Q::sub(1, Q::div($warning($december), 100)));
            // what is paid this year for last December belongs to last year: it is part of the right of this year's payments
            $sumRight = $carry;
        }
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $p = sprintf('%04d-%02d', $year, $m);
            if ($end !== '' && $p > $end) {
                break;
            }
            $share = $this->share($join, $resign, $p, $basis);
            if (Q::zero($share) && Q::zero($carry)) {
                $out[$p] = ['normal' => Q::n(0), 'paid' => Q::n(0)];

                continue;
            }
            $amount = $base($p);
            if (Q::zero($amount) && ! Q::zero($carry) && $p === $end) {
                $amount = $base($resignMonth);
            }
            $cut = Q::div(Q::max(0, Q::min(100, $warning($p))), 100);
            $normal = Q::mul($amount, $share, Q::sub(1, $cut));
            // the rupiah of the rate of the month, before the warning cut
            $extra = Q::pct(Q::mul($amount, $share), $rate($p));
            if ($balanced && ! $late($p) && $p !== $joinMonth && $p !== $end && ! ($m === 12 && $this->policy['tp_settle'] !== 'Termination month only')) {
                [$extra, $open, $openPct] = self::turnBack(Q::mul($amount, $share), Q::n($rate($p)), $open, $openPct);
            }
            // the right of the month (the user, 03-12-2026): the TP of the month for the days of the right, less what a warning
            // letter cuts from what is paid that month (SP1 50 % of 900.000 = 450.000; the cut is not given back)
            $before = Q::add($sumRight, Q::mul($amount, $share));
            $sumRight = Q::sub($before, Q::mul($cut, Q::add(Q::mul($amount, $share), $extra)));
            $adjust = Q::n(0);
            if ($p === $joinMonth) {
                for ($k = $m + 1; $k <= 12; $k++) {
                    $q = sprintf('%04d-%02d', $year, $k);
                    $adjust = Q::sub($adjust, Q::pct($base($q), $rate($q)));
                }
            }
            $sumNormal = Q::add($sumNormal, $normal);
            if ($late($p)) {
                $carry = Q::add($normal, $adjust);
                $out[$p] = ['normal' => $normal, 'paid' => Q::n(0)];

                continue;
            }
            $final = $p === $end || ($m === 12 && $this->policy['tp_settle'] !== 'Termination month only');
            $paid = match (true) {
                // year-balanced: in December and in the termination month the year is settled, so that all payments of the
                // year are the right of the year (TP of each month x the share of the month, less the warning-letter cuts)
                // the warning letter cuts all that is paid in that month, the settlement too (SP3 = nothing, as Blue; the user, 03-12-2026)
                $balanced && $final => Q::mul(Q::sub($before, $sumPaid), Q::sub(1, $cut)),
                $p === $end, ! $balanced && $m === 12 && $this->policy['tp_settle'] !== 'Termination month only' => Q::sub($sumNormal, $sumPaid),
                $p === $joinMonth => Q::add($normal, $adjust, $carry),
                $balanced => Q::add(Q::mul(Q::add(Q::mul($amount, $share), $extra), Q::sub(1, $cut)), $carry),
                $this->policy['tp_rate_base'] === 'Full monthly amount' => Q::add($normal, $carry, Q::pct($amount, $rate($p))),
                default => Q::mul(Q::add($normal, $carry), Q::add(1, Q::div($rate($p), 100))),
            };
            $carry = Q::n(0);
            $sumPaid = Q::add($sumPaid, $paid);
            $out[$p] = ['normal' => $normal, 'paid' => $paid];
        }

        return $out;
    }

    /**
     * The rupiah of a monthly rate. A rate of the other sign than the rates still open first turns them back at their own
     * rupiah (−5 % of 5.468.000 in September, +5 % in November gives back 273.400 even if the TP is 7.250.000 by then);
     * what is left of the rate counts on the amount of this month.
     *
     * @return array{0:BigRational, 1:BigRational, 2:BigRational} the rupiah of the month, what is still open (rupiah, %)
     */
    public static function turnBack(mixed $amount, BigRational $rate, BigRational $open, BigRational $openPct): array
    {
        if ($rate->isZero()) {
            return [Q::n(0), $open, $openPct];
        }
        $back = Q::n(0);
        if (! $openPct->isZero() && $rate->isPositive() !== $openPct->isPositive()) {
            $k = Q::min($rate->abs(), $openPct->abs());
            $back = Q::mul($open, Q::div($k, $openPct->abs()))->negated();
            $open = Q::add($open, $back);
            $openPct = $rate->isPositive() ? Q::add($openPct, $k) : Q::sub($openPct, $k);
            $rate = $rate->isPositive() ? Q::sub($rate, $k) : Q::add($rate, $k);
        }
        $rest = Q::pct($amount, $rate);

        return [Q::add($back, $rest), Q::add($open, $rest), Q::add($openPct, $rate)];
    }
}
