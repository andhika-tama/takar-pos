<?php

namespace App\Support;

use App\Models\DiscountLimitChange;
use Carbon\CarbonInterface;

/** PROMO-7, plan D9: the maximum manual discount (basis points) a Kasir may give, as in force at a moment. */
final class DiscountLimit
{
    public static function at(CarbonInterface $t): int
    {
        return DiscountLimitChange::at($t)?->limit_bp ?? 10000;
    }
}
