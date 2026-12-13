<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Promo;
use Carbon\CarbonInterface;

/** PROMO-4, plan "Promo resolution": which promo applies. Direct coverage beats category, then the earlier start, then the lower id. */
final class PromoResolver
{
    public static function forProduct(Product $p, CarbonInterface $at): ?Promo
    {
        return Promo::inForce($at)
            ->where(fn ($q) => $q->whereHas('products', fn ($q) => $q->whereKey($p->id))
                ->orWhereHas('categories', fn ($q) => $q->whereKey($p->category_id)))
            ->orderByRaw('EXISTS (SELECT 1 FROM promo_products WHERE promo_id = promos.id AND product_id = ?) DESC', [$p->id])
            ->orderBy('starts_at')->orderBy('id')
            ->first();
    }

    /**
     * Every promo in force at some moment in [from, to), per covered product (categories expanded), in resolution
     * order: the first one in force at a moment is the one forProduct() gives.
     *
     * @return array<int, list<array{id: int, name: string, discount_type: string, discount_value: int, starts_at: CarbonInterface, ends_at: CarbonInterface}>>
     */
    public static function activeMap(CarbonInterface $from, CarbonInterface $to): array
    {
        $promos = Promo::overlapping($from, $to)->with('products:id', 'categories.products:id,category_id')
            ->orderBy('starts_at')->orderBy('id')->get();

        $map = [];
        foreach ([true, false] as $direct) {
            foreach ($promos as $promo) {
                $productIds = $direct ? $promo->products->modelKeys() : $promo->categories->flatMap(fn ($c) => $c->products->modelKeys())->all();
                foreach ($productIds as $id) {
                    $map[$id][$promo->id] ??= $promo->only('id', 'name', 'discount_type', 'discount_value', 'starts_at', 'ends_at');
                }
            }
        }

        return array_map(array_values(...), $map);
    }
}
