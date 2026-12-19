<?php

namespace App\Support;

use App\Models\RejectedSync;
use App\Models\StockGap;

/** REV-3: the notice lines for open stock gaps and rejected offline sales, shown to the Owner and absent at zero. */
final class ReviewNotices
{
    /** @return list<array{tone: 'warning'|'danger', text: string, href: string, action: string}> */
    public static function list(): array
    {
        $gaps = StockGap::openCount();
        $rejected = RejectedSync::openCount();

        return array_values(array_filter([
            $gaps > 0 ? [
                'tone' => 'warning', 'text' => self::gapsText($gaps),
                'href' => route('stock.gaps'), 'action' => __('Review'),
            ] : null,
            $rejected > 0 ? [
                'tone' => 'danger', 'text' => self::rejectedText($rejected), // DESIGN.md Meaning: rejected is danger
                'href' => route('sales.rejected'), 'action' => __('Review'),
            ] : null,
        ]));
    }

    public static function gapsText(int $count): string
    {
        return $count === 1 ? __(':count open stock gap', ['count' => $count]) : __(':count open stock gaps', ['count' => angka($count)]);
    }

    public static function rejectedText(int $count): string
    {
        return $count === 1 ? __(':count rejected offline sale', ['count' => $count]) : __(':count rejected offline sales', ['count' => angka($count)]);
    }
}
