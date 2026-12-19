<?php

namespace App\Actions;

use App\Exceptions\CheckoutRejected;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Support\DiscountLimit;
use App\Support\PricedSale;
use App\Support\Pricing;
use App\Support\PromoResolver;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The sale rules online checkout and offline sync share (SELL-3..SELL-7, PAY-2, PAY-3, PROMO-4..PROMO-7): a request
 * priced at one instant with given unit prices, every rule checked, ready to record.
 */
final class CheckedSale
{
    /**
     * @param  Collection<int, ProductUnit>  $units  by id, with product
     * @param  list<Promo|null>  $promos  per line: the promo in force, whether or not it won the line
     * @param  PricedSale  $cart  each line says the unit price it was charged at and its price_source
     */
    private function __construct(
        private readonly CheckoutRequest $request,
        private readonly Collection $units,
        private readonly array $promos,
        public readonly PricedSale $cart,
        private readonly int $taxBp,
    ) {}

    /**
     * Prices the lines with $prices and the promos and discount limit in force at $t, then applies the rules.
     *
     * @param  Collection<int, ProductUnit>  $units  every requested unit by id, with its product, known sellable at $t
     * @param  array<int, array{sell_price: int, tiers: list<array{min_qty: int, unit_price: int}>}>  $prices  unit id => price list at $t
     * @param  bool  $ownerExempt  PROMO-7: the Owner made the sale and is the one sending it
     *
     * @throws CheckoutRejected Checkout's reasons (not stock); nothing was recorded.
     */
    public static function check(CheckoutRequest $r, Collection $units, array $prices, CarbonInterface $t, bool $ownerExempt): self
    {
        $settings = ShopSetting::current();
        $taxBp = $settings->tax_enabled ? $settings->tax_rate_bp : 0;
        // PROMO-4: the server decides each line's promo; the till only says which one it saw.
        $promos = array_map(fn (array $line) => PromoResolver::forProduct($units[$line['product_unit_id']]->product, $t), $r->lines);
        $promoChanged = false;
        foreach ($r->lines as $i => $line) {
            $promoChanged = $promoChanged || $promos[$i]?->id !== ($line['promo_id'] ?? null);
        }

        $priceLines = fn (bool $discounts) => Pricing::price(array_map(fn (array $line, $promo) => [
            'unit_price' => $prices[$line['product_unit_id']]['sell_price'],
            'tiers' => $prices[$line['product_unit_id']]['tiers'],
            'quantity' => $line['quantity'],
            'base_quantity' => $line['quantity'] * $units[$line['product_unit_id']]->factor,
            'manual_discount' => $discounts ? ($line['manual_discount'] ?? null) : null,
            'promo' => $promo ? ['type' => $promo->discount_type, 'value' => $promo->discount_value] : null,
        ], $r->lines, $promos), $discounts ? $r->transactionDiscount : null, $taxBp);
        try {
            $cart = $priceLines(true);
        } catch (InvalidArgumentException) {
            // A promo that started or ended since the till built the cart is the real cause: tell it so, with the server's cart.
            if (! $promoChanged) {
                throw new CheckoutRejected(CheckoutRejected::INVALID_DISCOUNT, __('A discount is not valid. Check the cart and try again.'));
            }
            $cart = $priceLines(false);
        }

        $sale = new self($r, $units, $promos, $cart, $taxBp);

        if ($promoChanged) {
            throw $sale->reject(CheckoutRejected::PROMO_CHANGED, __('A promo has started or ended. Check the cart and try again.'));
        }
        foreach ($r->lines as $i => $line) {
            // PROMO-5: a promo line takes no manual discount, so the limit below never meets one (PROMO-7). A line
            // whose grosir tier beat the promo is not a promo line (TIER-4).
            if ($cart->lines[$i]['price_source'] === 'promo' && isset($line['manual_discount'])) {
                throw $sale->reject(CheckoutRejected::INVALID_DISCOUNT, __('A promo item cannot get another discount.'));
            }
        }

        // PROMO-7: the Owner is exempt from the manual discount limit.
        if (! $ownerExempt && $sale->overLimit(DiscountLimit::at($t))) {
            throw $sale->reject(CheckoutRejected::DISCOUNT_LIMIT, __('A manual discount is above the limit the Owner set.'));
        }

        if ($r->clientTotal !== $cart->grandTotal) {
            throw $sale->reject(CheckoutRejected::PRICE_MISMATCH, __('Prices have changed. Check the cart and try again.'));
        }

        // PAY-2, PAY-3: the till checks this too; the server is the authority.
        $payment = $r->payment;
        if ($payment['method'] === 'qris' && ! ($payment['confirmed'] ?? false)) {
            throw $sale->reject(CheckoutRejected::PAYMENT, __('The QRIS payment is not confirmed yet.'));
        }
        if ($payment['method'] === 'tunai' && $payment['paid'] < $cart->grandTotal) {
            throw $sale->reject(CheckoutRejected::PAYMENT, __('The payment does not cover the total.'));
        }

        return $sale;
    }

    /** A refusal with the server's cart and, per line, what the server priced it with, so the till can re-sync. */
    public function reject(string $reason, string $message): CheckoutRejected
    {
        return new CheckoutRejected($reason, $message, $this->cart, array_map(fn (array $line, $promo, array $priced) => [
            'product_unit_id' => $line['product_unit_id'],
            'unit_price' => $priced['unit_price'],
            'promo_id' => $promo?->id,
        ], $this->request->lines, $this->promos, $this->cart->lines));
    }

    /**
     * Writes the sale, its items and its payment; stock is the caller's. Call inside a transaction.
     *
     * @param  array<string, mixed>  $attributes  cashier_id, sold_at, received_at and the offline fields
     */
    public function record(array $attributes): Sale
    {
        $r = $this->request;
        $cart = $this->cart;
        $sale = Sale::create($attributes + [
            'checkout_key' => $r->checkoutKey,
            'gross_total' => $cart->grossTotal,
            'item_discount_total' => $cart->itemDiscountTotal,
            'transaction_discount_type' => $r->transactionDiscount['type'] ?? null,
            'transaction_discount_value' => $r->transactionDiscount['value'] ?? null,
            'transaction_discount_amount' => $cart->transactionDiscountAmount,
            'net_total' => $cart->netTotal,
            'tax_rate_bp' => $this->taxBp,
            'tax_amount' => $cart->taxAmount,
            'grand_total' => $cart->grandTotal,
        ]);

        foreach ($r->lines as $i => $line) {
            $unit = $this->units[$line['product_unit_id']];
            $sale->items()->create([
                'product_id' => $unit->product_id,
                'product_unit_id' => $unit->id,
                'product_name' => $unit->product->name,
                'unit_name' => $unit->name,
                'unit_factor' => $unit->factor,
                'quantity' => $line['quantity'],
                'base_quantity' => $line['quantity'] * $unit->factor,
                'unit_cost' => $unit->product->cost_price,
                'manual_discount_type' => $line['manual_discount']['type'] ?? null,
                'manual_discount_value' => $line['manual_discount']['value'] ?? null,
                // TIER-2: a line whose grosir tier beat the promo did not get the promo.
                'promo_id' => $cart->lines[$i]['price_source'] === 'promo' ? $this->promos[$i]->id : null,
                'promo_name' => $cart->lines[$i]['price_source'] === 'promo' ? $this->promos[$i]->name : null,
                ...$cart->lines[$i], // unit_price, item_discount, price_source, transaction_discount_share, net_total, tax_share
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

        return $sale;
    }

    /**
     * Base units sold per product, in ascending product id, so parallel sales never lock products in opposite orders (plan D4).
     *
     * @return list<array{Product, int}>
     */
    public function baseQuantities(): array
    {
        $taken = [];
        foreach ($this->request->lines as $line) {
            $unit = $this->units[$line['product_unit_id']];
            $taken[$unit->product_id] = ($taken[$unit->product_id] ?? 0) + $line['quantity'] * $unit->factor;
        }
        ksort($taken);

        return array_map(fn (int $productId, int $quantity) => [$this->units->firstWhere('product_id', $productId)->product, $quantity],
            array_keys($taken), $taken);
    }

    /** A nominal discount counts as basis points of the amount it applies to; integer maths, so the limit itself passes. */
    private function overLimit(int $limitBp): bool
    {
        $over = fn (?array $discount, int $base) => match ($discount['type'] ?? null) {
            'percent' => $discount['value'] > $limitBp,
            'nominal' => $limitBp * $base < $discount['value'] * 10000,
            default => false,
        };

        foreach ($this->request->lines as $i => $line) {
            // TIER-4: measured on the line at the price it is charged, the grosir tier when that applies.
            if ($over($line['manual_discount'] ?? null, $this->cart->lines[$i]['unit_price'] * $line['quantity'])) {
                return true;
            }
        }

        return $over($this->request->transactionDiscount, $this->cart->grossTotal - $this->cart->itemDiscountTotal);
    }
}
