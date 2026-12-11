<?php

namespace App\Services\Hris\Payroll;

use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/** Exact numbers for payroll (fractions, never floats). Rounding is half up, also for negative numbers: -2.5 becomes -2. */
final class Q
{
    /** Empty or not a number = 0. */
    public static function n(mixed $v): BigRational
    {
        if ($v instanceof BigNumber) {
            return $v->toBigRational();
        }
        if (is_float($v)) {
            $v = json_encode($v, JSON_THROW_ON_ERROR);
        }
        $v = trim((string) $v);

        return BigRational::of(preg_match('/^-?\d+(\.\d+)?([eE][+-]?\d+)?$/', $v) ? $v : 0);
    }

    public static function add(mixed ...$v): BigRational
    {
        return array_reduce($v, fn (BigRational $a, $b) => $a->plus(self::n($b)), BigRational::zero())->simplified();
    }

    public static function sub(mixed $a, mixed ...$b): BigRational
    {
        return self::n($a)->minus(self::add(...$b))->simplified();
    }

    public static function mul(mixed ...$v): BigRational
    {
        return array_reduce($v, fn (BigRational $a, $b) => $a->multipliedBy(self::n($b)), BigRational::one())->simplified();
    }

    public static function div(mixed $a, mixed $b): BigRational
    {
        return self::n($a)->dividedBy(self::n($b))->simplified();
    }

    /** $v × $percent ÷ 100 */
    public static function pct(mixed $v, mixed $percent): BigRational
    {
        return self::div(self::mul($v, $percent), 100);
    }

    public static function round(mixed $v, int $scale = 0): BigRational
    {
        return self::n($v)->toScale($scale, RoundingMode::HALF_CEILING)->toBigRational();
    }

    public static function floor(mixed $v): BigRational
    {
        return self::n($v)->toScale(0, RoundingMode::FLOOR)->toBigRational();
    }

    public static function ceil(mixed $v): BigRational
    {
        return self::n($v)->toScale(0, RoundingMode::CEILING)->toBigRational();
    }

    public static function cmp(mixed $a, mixed $b): int
    {
        return self::n($a)->compareTo(self::n($b));
    }

    public static function min(mixed ...$v): BigRational
    {
        return array_reduce($v, fn (?BigRational $a, $b) => $a !== null && self::cmp($a, $b) <= 0 ? $a : self::n($b));
    }

    public static function max(mixed ...$v): BigRational
    {
        return array_reduce($v, fn (?BigRational $a, $b) => $a !== null && self::cmp($a, $b) >= 0 ? $a : self::n($b));
    }

    /** > 0 */
    public static function pos(mixed $v): bool
    {
        return self::n($v)->getSign() > 0;
    }

    public static function zero(mixed $v): bool
    {
        return self::n($v)->isZero();
    }

    /** As text, with at most 10 decimals. */
    public static function text(mixed $v): string
    {
        // strippedOfTrailingZeros: stripTrailingZeros raised a deprecation on every call, which made a month of slips slow (12-12-2026)
        $n = self::n($v)->toScale(10, RoundingMode::HALF_CEILING)->strippedOfTrailingZeros();

        return (string) $n->toScale(max(0, $n->getScale()));
    }

    /** Every number of a result as text. */
    public static function plain(mixed $v): mixed
    {
        return is_array($v) ? array_map(self::plain(...), $v) : ($v instanceof BigNumber ? self::text($v) : $v);
    }
}
