<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Promo;
use App\Models\ShopSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** D3, D8, D9: the product list's filters and the stock value. Stock, cost and threshold are in base units. */
final class StockFilter
{
    /** The list's filter values. '' is every active product; `perlu` is menipis and habis together (the phone's chip and Beranda's row). */
    public const FILTERS = ['', 'perlu', 'menipis', 'habis', 'margin', 'promo', 'nonaktif'];

    public static function for(string $filter): Builder
    {
        return match ($filter) {
            'perlu' => self::lowOrOut(),
            'menipis' => self::low(),
            'habis' => self::out(),
            'margin' => self::lowMargin(),
            'promo' => self::promoted(),
            'nonaktif' => Product::query()->whereNotNull('deactivated_at'),
            default => self::active(),
        };
    }

    /** Above zero, at or below the product's threshold. */
    public static function low(): Builder
    {
        return self::active()->where('stock_on_hand', '>', 0)->whereColumn('stock_on_hand', '<=', 'low_stock_threshold');
    }

    public static function out(): Builder
    {
        return self::active()->where('stock_on_hand', '<=', 0);
    }

    public static function lowOrOut(): Builder
    {
        return self::active()->where(fn (Builder $q) => $q->where('stock_on_hand', '<=', 0)->orWhereColumn('stock_on_hand', '<=', 'low_stock_threshold'));
    }

    /** D9: the active stock at cost. */
    public static function value(): int
    {
        return (int) self::active()->sum(DB::raw('stock_on_hand::bigint * cost_price'));
    }

    /** MRG-1: MarginGuard::check() in SQL, so the list can filter and page. Keep the two the same. */
    private static function lowMargin(): Builder
    {
        $minimum = ShopSetting::current()->min_margin_bp;

        return self::active()->whereExists(fn ($q) => $q->from('product_units as u')
            ->whereColumn('u.product_id', 'products.id')
            ->whereNull('u.deactivated_at')
            ->where('u.sell_price', '>', 0)
            ->whereRaw('(u.sell_price::bigint - products.cost_price::bigint * u.factor) * 10000 < ?::bigint * u.sell_price', [$minimum]));
    }

    /** Covered by a promo in force now, directly or through the category. */
    private static function promoted(): Builder
    {
        $inForce = Promo::inForce(now())->select('id');

        return self::active()->where(fn (Builder $q) => $q
            ->whereIn('id', DB::table('promo_products')->whereIn('promo_id', $inForce)->select('product_id'))
            ->orWhereIn('category_id', DB::table('promo_categories')->whereIn('promo_id', $inForce)->select('category_id')));
    }

    private static function active(): Builder
    {
        return Product::query()->whereNull('deactivated_at');
    }
}
