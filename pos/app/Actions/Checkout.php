<?php

namespace App\Actions;

use App\Enums\Role;
use App\Exceptions\CheckoutRejected;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\DiscountLimit;
use App\Support\PricedSale;
use App\Support\Pricing;
use App\Support\PromoResolver;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** SELL-3..SELL-7, SELL-9, plan D4: records a sale all-or-nothing, once per checkout_key. */
final class Checkout
{
    /**
     * Returns the sale; wasRecentlyCreated is false when the key was already recorded (a retry replays it,
     * whatever its cart says now).
     *
     * @throws CheckoutRejected Nothing was recorded.
     */
    public function handle(CheckoutRequest $r, User $cashier): Sale
    {
        if ($sale = Sale::firstWhere('checkout_key', $r->checkoutKey)) {
            return $sale;
        }

        $units = ProductUnit::with('product')->findMany(array_column($r->lines, 'product_unit_id'))->keyBy('id');
        foreach ($r->lines as $line) {
            $unit = $units->get($line['product_unit_id']);
            if (! $unit || $unit->deactivated_at || $unit->product->deactivated_at) {
                throw new CheckoutRejected(CheckoutRejected::INACTIVE, __('A product in the cart is no longer for sale.'));
            }
        }

        $settings = ShopSetting::current();
        $taxBp = $settings->tax_enabled ? $settings->tax_rate_bp : 0;
        // PROMO-4: the server decides each line's promo; the till only says which one it saw.
        $now = now();
        $promos = array_map(fn (array $line) => PromoResolver::forProduct($units[$line['product_unit_id']]->product, $now), $r->lines);
        // Current sell prices: price history at sold_at comes with a later task.
        $priceLines = fn (bool $discounts) => Pricing::price(array_map(fn (array $line, $promo) => [
            'unit_price' => $units[$line['product_unit_id']]->sell_price,
            'quantity' => $line['quantity'],
            'base_quantity' => $line['quantity'] * $units[$line['product_unit_id']]->factor,
            'manual_discount' => $discounts ? ($line['manual_discount'] ?? null) : null,
            'promo' => $promo ? ['type' => $promo->discount_type, 'value' => $promo->discount_value] : null,
        ], $r->lines, $promos), $discounts ? $r->transactionDiscount : null, $taxBp);
        try {
            $cart = $priceLines(true);
        } catch (InvalidArgumentException) {
            // A promo that started or ended since the till built the cart is the real cause: tell it so, with the server's cart.
            if (! $this->promoChanged($r, $promos)) {
                throw new CheckoutRejected(CheckoutRejected::INVALID_DISCOUNT, __('A discount is not valid. Check the cart and try again.'));
            }
            $cart = $priceLines(false);
        }

        // What the server priced each line with, sent back with a refusal so the till can re-sync.
        $reject = fn (string $reason, string $message) => new CheckoutRejected($reason, $message, $cart, array_map(fn (array $line, $promo) => [
            'product_unit_id' => $line['product_unit_id'],
            'unit_price' => $units[$line['product_unit_id']]->sell_price,
            'promo_id' => $promo?->id,
        ], $r->lines, $promos));

        if ($this->promoChanged($r, $promos)) {
            throw $reject(CheckoutRejected::PROMO_CHANGED, __('A promo has started or ended. Check the cart and try again.'));
        }
        foreach ($r->lines as $i => $line) {
            // PROMO-5: a promo line takes no manual discount, so the limit below never meets one (PROMO-7).
            if ($promos[$i] && isset($line['manual_discount'])) {
                throw $reject(CheckoutRejected::INVALID_DISCOUNT, __('A promo item cannot get another discount.'));
            }
        }

        // PROMO-7: the Owner is exempt from the manual discount limit.
        if ($cashier->role !== Role::Owner && $this->overLimit($r, $units, $cart, DiscountLimit::at($now))) {
            throw $reject(CheckoutRejected::DISCOUNT_LIMIT, __('A manual discount is above the limit the Owner set.'));
        }

        if ($r->clientTotal !== $cart->grandTotal) {
            throw $reject(CheckoutRejected::PRICE_MISMATCH, __('Prices have changed. Check the cart and try again.'));
        }

        // PAY-2, PAY-3: the till checks this too; the server is the authority.
        $payment = $r->payment;
        if ($payment['method'] === 'qris' && ! ($payment['confirmed'] ?? false)) {
            throw $reject(CheckoutRejected::PAYMENT, __('The QRIS payment is not confirmed yet.'));
        }
        if ($payment['method'] === 'tunai' && $payment['paid'] < $cart->grandTotal) {
            throw $reject(CheckoutRejected::PAYMENT, __('The payment does not cover the total.'));
        }

        try {
            return DB::transaction(fn () => $this->record($r, $cashier, $units, $promos, $cart, $taxBp, $now, $reject));
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'sales_checkout_key_unique')) {
                throw $e;
            }

            // A parallel request with this key committed first; this one rolled back. Replay that sale.
            return Sale::where('checkout_key', $r->checkoutKey)->sole();
        }
    }

    /** @param  list<Promo|null>  $promos  per line */
    private function promoChanged(CheckoutRequest $r, array $promos): bool
    {
        foreach ($r->lines as $i => $line) {
            if ($promos[$i]?->id !== ($line['promo_id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** A nominal discount counts as basis points of the amount it applies to; integer maths, so the limit itself passes. */
    private function overLimit(CheckoutRequest $r, Collection $units, PricedSale $cart, int $limitBp): bool
    {
        $over = fn (?array $discount, int $base) => match ($discount['type'] ?? null) {
            'percent' => $discount['value'] > $limitBp,
            'nominal' => $limitBp * $base < $discount['value'] * 10000,
            default => false,
        };

        foreach ($r->lines as $line) {
            if ($over($line['manual_discount'] ?? null, $units[$line['product_unit_id']]->sell_price * $line['quantity'])) {
                return true;
            }
        }

        return $over($r->transactionDiscount, $cart->grossTotal - $cart->itemDiscountTotal);
    }

    /**
     * @param  list<Promo|null>  $promos  per line
     * @param  \Closure(string, string): CheckoutRejected  $reject
     */
    private function record(CheckoutRequest $r, User $cashier, Collection $units, array $promos, PricedSale $cart, int $taxBp, CarbonInterface $now, \Closure $reject): Sale
    {
        $sale = Sale::create([
            'checkout_key' => $r->checkoutKey,
            'cashier_id' => $cashier->id,
            'sold_at' => $now,
            'received_at' => $now,
            'gross_total' => $cart->grossTotal,
            'item_discount_total' => $cart->itemDiscountTotal,
            'transaction_discount_type' => $r->transactionDiscount['type'] ?? null,
            'transaction_discount_value' => $r->transactionDiscount['value'] ?? null,
            'transaction_discount_amount' => $cart->transactionDiscountAmount,
            'net_total' => $cart->netTotal,
            'tax_rate_bp' => $taxBp,
            'tax_amount' => $cart->taxAmount,
            'grand_total' => $cart->grandTotal,
        ]);

        $taken = [];
        foreach ($r->lines as $i => $line) {
            $unit = $units[$line['product_unit_id']];
            $base = $line['quantity'] * $unit->factor;
            $taken[$unit->product_id] = ($taken[$unit->product_id] ?? 0) + $base;

            $sale->items()->create([
                'product_id' => $unit->product_id,
                'product_unit_id' => $unit->id,
                'product_name' => $unit->product->name,
                'unit_name' => $unit->name,
                'unit_factor' => $unit->factor,
                'quantity' => $line['quantity'],
                'base_quantity' => $base,
                'unit_price' => $unit->sell_price,
                'unit_cost' => $unit->product->cost_price,
                'manual_discount_type' => $line['manual_discount']['type'] ?? null,
                'manual_discount_value' => $line['manual_discount']['value'] ?? null,
                'promo_id' => $promos[$i]?->id,
                'promo_name' => $promos[$i]?->name,
                ...$cart->lines[$i], // item_discount, price_source, transaction_discount_share, net_total, tax_share
            ]);
        }

        $isQris = $r->payment['method'] === 'qris';
        $tendered = $isQris ? $cart->grandTotal : $r->payment['paid'];
        $sale->payment()->create([
            'method' => $r->payment['method'],
            'amount_tendered' => $tendered,
            'change_amount' => $tendered - $cart->grandTotal,
            'qris_confirmed' => $isQris && ($r->payment['confirmed'] ?? false),
            'qris_reference' => $isQris ? ($r->payment['reference'] ?? null) : null,
        ]);

        // Ascending product id, so parallel checkouts never lock products in opposite orders (plan D4).
        ksort($taken);
        foreach ($taken as $productId => $quantity) {
            $product = $units->firstWhere('product_id', $productId)->product;
            if (! StockMovement::take($product, $quantity, 'sale', $cashier, $sale)) {
                throw $reject(CheckoutRejected::STOCK, __('Not enough stock for :name.', ['name' => $product->name]));
            }
        }

        return $sale;
    }
}
