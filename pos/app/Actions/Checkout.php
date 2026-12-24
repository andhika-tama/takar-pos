<?php

namespace App\Actions;

use App\Enums\Role;
use App\Exceptions\CheckoutRejected;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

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

        if ($r->cashierId !== null && $r->cashierId !== $cashier->id) {
            throw new CheckoutRejected(CheckoutRejected::CASHIER, __('This device is now signed in as :name. Nothing was recorded: check the cart, then finish again.', ['name' => $cashier->name]));
        }

        $units = ProductUnit::with('product')->findMany(array_column($r->lines, 'product_unit_id'))->keyBy('id');
        foreach ($r->lines as $line) {
            $unit = $units->get($line['product_unit_id']);
            if (! $unit || $unit->deactivated_at || $unit->product->deactivated_at) {
                throw new CheckoutRejected(CheckoutRejected::INACTIVE, __('A product in the cart is no longer for sale.'));
            }
        }

        // Online sells at the current price list; an offline sale is checked against price history (SyncOfflineSale).
        $now = now();
        $checked = CheckedSale::check($r, $units, $units->map->only(['sell_price', 'tiers'])->all(), $now, $cashier->role === Role::Owner);

        try {
            return DB::transaction(function () use ($checked, $cashier, $now) {
                $sale = $checked->record(['cashier_id' => $cashier->id, 'sold_at' => $now, 'received_at' => $now]);
                foreach ($checked->baseQuantities() as [$product, $quantity]) {
                    if (! StockMovement::take($product, $quantity, 'sale', $cashier, $sale)) {
                        throw $checked->reject(CheckoutRejected::STOCK, __('Not enough stock for :name.', ['name' => $product->name]));
                    }
                }

                return $sale;
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'sales_checkout_key_unique')) {
                throw $e;
            }

            // A parallel request with this key committed first; this one rolled back. Replay that sale.
            return Sale::where('checkout_key', $r->checkoutKey)->sole();
        }
    }
}
