<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ShopSetting;
use App\Models\User;

/**
 * Everything the till needs to sell, as one array: GET /pos embeds it, and /api/till/snapshot (Task 24) serves the same
 * shape. No cost prices. Promos cover now to 7 days ahead; the till decides which one is in force at the moment of sale.
 */
final class TillCatalog
{
    /** @return array<string, mixed> */
    public static function for(User $user): array
    {
        $now = now();
        $promoMap = PromoResolver::activeMap($now, $now->copy()->addDays(7));

        $promos = [];
        foreach ($promoMap as $productId => $list) {
            foreach ($list as $promo) {
                $promos[$promo['id']] ??= [
                    'id' => $promo['id'],
                    'name' => $promo['name'],
                    'type' => $promo['discount_type'],
                    'value' => $promo['discount_value'],
                    'starts_at' => $promo['starts_at']->toIso8601String(),
                    'ends_at' => $promo['ends_at']->toIso8601String(),
                    'product_ids' => [],
                ];
                $promos[$promo['id']]['product_ids'][] = $productId;
            }
        }

        $products = Product::whereNull('deactivated_at')
            ->with(['units' => fn ($q) => $q->whereNull('deactivated_at')->orderBy('factor')->orderBy('id')])
            ->orderBy('name')->orderBy('id')
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'category_id' => $p->category_id,
                'stock_on_hand' => $p->stock_on_hand,
                'low_stock_threshold' => $p->low_stock_threshold,
                'promo_ids' => array_column($promoMap[$p->id] ?? [], 'id'), // resolution order: the first in force applies
                'units' => $p->units->map->only(['id', 'name', 'factor', 'sell_price', 'tiers', 'barcode'])->all(),
            ]);

        // Barcodes of units that cannot be sold any more, so a scan can say "not for sale" instead of "unknown".
        $inactiveBarcodes = ProductUnit::whereNotNull('barcode')
            ->where(fn ($q) => $q->whereNotNull('deactivated_at')->orWhereHas('product', fn ($p) => $p->whereNotNull('deactivated_at')))
            ->pluck('barcode')->values()->all();

        $shop = ShopSetting::current();

        return [
            'categories' => Category::orderBy('name')->get(['id', 'name'])->toArray(),
            'products' => $products->all(),
            'inactive_barcodes' => $inactiveBarcodes,
            'promos' => array_values($promos),
            'tax' => ['enabled' => $shop->tax_enabled, 'rate_bp' => $shop->tax_rate_bp],
            'discount_limit_bp' => DiscountLimit::at($now),
            'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role->value],
            'shop' => Receipt::shopArray($shop),
            'generated_at' => $now->toIso8601String(),
        ];
    }
}
