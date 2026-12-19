<?php

namespace Tests\Concerns;

use App\Actions\Checkout;
use App\Actions\CheckoutRequest;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\User;
use App\Support\Pricing;
use App\Support\PromoResolver;
use Illuminate\Support\Str;

/** Makes sales the way the till does: through Checkout, with the total the till would show. */
trait SellsProducts
{
    /**
     * A cash sale, paid exactly, at the prices of the given unit objects (a stale object sends a stale total)
     * and with the promos in force now.
     *
     * @param  list<array{0: ProductUnit, 1: int, 2?: array{type: string, value: int}}>  $lines  unit, quantity, manual discount
     * @param  array<string, mixed>  $request  overrides for the CheckoutRequest array
     */
    protected function sell(User $cashier, array $lines, array $request = []): Sale
    {
        $settings = ShopSetting::current();
        // An unsaved unit (an unknown id) has no product, so no promo.
        $promos = array_map(fn (array $line) => $line[0]->product ? PromoResolver::forProduct($line[0]->product, now()) : null, $lines);
        $total = Pricing::price(array_map(fn (array $line, $promo) => [
            'unit_price' => $line[0]->sell_price,
            'tiers' => $line[0]->tiers,
            'quantity' => $line[1],
            'base_quantity' => $line[1] * $line[0]->factor,
            'manual_discount' => $line[2] ?? null,
            'promo' => $promo ? ['type' => $promo->discount_type, 'value' => $promo->discount_value] : null,
        ], $lines, $promos), $request['transaction_discount'] ?? null, $settings->tax_enabled ? $settings->tax_rate_bp : 0)->grandTotal;

        return app(Checkout::class)->handle(CheckoutRequest::fromArray($request + [
            'checkout_key' => (string) Str::uuid(),
            'lines' => array_map(fn (array $line, $promo) => [
                'product_unit_id' => $line[0]->id,
                'quantity' => $line[1],
                'manual_discount' => $line[2] ?? null,
                'promo_id' => $promo?->id,
            ], $lines, $promos),
            'transaction_discount' => null,
            'payment' => ['method' => 'tunai', 'paid' => $total],
            'client_total' => $total,
        ]), $cashier);
    }
}
