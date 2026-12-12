<?php

namespace App\Support;

class Money
{
    /** Basis points (10000 = 100%) of a rupiah amount, half-up, integer math only. */
    public static function percentOf(int $amount, int $bp): int
    {
        // Money is non-negative here (the DB enforces CHECK >= 0); a negative would round the wrong way.
        if ($amount < 0 || $bp < 0 || $bp > 10000) {
            throw new \InvalidArgumentException('percentOf needs amount >= 0 and basis points within 0..10000.');
        }

        // shortcut: amount * bp must fit in int (amount <= PHP_INT_MAX / 10000), true for all callers.
        $product = $amount * $bp;

        // Split quotient/remainder so adding the half never overflows.
        return intdiv($product, 10000) + ($product % 10000 >= 5000 ? 1 : 0);
    }

    /** A rupiah amount split over a whole count, half-up (UNIT-5: Rp100.000 per dus of 24 is Rp4.167 per pcs). */
    public static function divide(int $amount, int $count): int
    {
        if ($amount < 0 || $count < 1) {
            throw new \InvalidArgumentException('divide needs amount >= 0 and count >= 1.');
        }

        // Remainder compared to the half without overflow: r >= count - r.
        $remainder = $amount % $count;

        return intdiv($amount, $count) + ($remainder >= $count - $remainder ? 1 : 0);
    }

    /** Signed whole-percent change from previous to current, half-up on its size; null when there is nothing to compare with. */
    public static function changePercent(int $current, int $previous): ?int
    {
        if ($previous <= 0) {
            return null;
        }

        $size = self::divide(abs($current - $previous) * 100, $previous);

        return $current < $previous ? -$size : $size;
    }
}
