<?php

namespace App\Actions;

use App\Enums\Role;
use App\Exceptions\CheckoutRejected;
use App\Models\Device;
use App\Models\ProductUnit;
use App\Models\RejectedSync;
use App\Models\Sale;
use App\Models\StockGap;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\PriceHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * OFF-4, OFF-8..OFF-10, OFF-12, plan D7..D10: records an offline sale once per checkout_key, checked against the
 * prices, promos and discount limit in force at its sale time, even when stock cannot cover it.
 */
final class SyncOfflineSale
{
    /** Online refusal reasons as sync reason codes (Ruling M4-5). */
    private const REASONS = [
        CheckoutRejected::PROMO_CHANGED => RejectedSync::PROMO_MISMATCH,
        CheckoutRejected::INVALID_DISCOUNT => RejectedSync::INVALID_PAYLOAD,
        CheckoutRejected::DISCOUNT_LIMIT => RejectedSync::DISCOUNT_LIMIT,
        CheckoutRejected::PRICE_MISMATCH => RejectedSync::PRICE_MISMATCH,
        CheckoutRejected::PAYMENT => RejectedSync::INVALID_PAYLOAD,
    ];

    /** D10: a device clock ahead of the server by more than this is wrong, not skew. */
    private const FUTURE_GRACE_SECONDS = 60;

    /**
     * $payload is the till's body, structurally valid (Task 27 validates it): the online checkout body plus device_id,
     * sold_at, cashier_id and each line's unit_price. $u is the session user: it authorises the sync and, when it is the
     * cashier, the Owner's discount limit exemption (SC-8); the sale is recorded under the payload's cashier (OFF-13).
     * Business refusals come back as status rejected, never thrown.
     */
    public function handle(array $payload, Device $d, User $u): SyncResult
    {
        $key = $payload['checkout_key'];
        if ($sale = Sale::firstWhere('checkout_key', $key)) {
            return $this->duplicate($sale);
        }
        if ($rejected = RejectedSync::firstWhere('checkout_key', $key)) {
            return new SyncResult(SyncResult::REJECTED, reason_code: $rejected->reason_code);
        }

        $receivedAt = now()->toImmutable();
        $reject = fn (string $reason) => $this->reject($payload, $d, $receivedAt, $reason);

        // OFF-12: a Kasir deactivated while offline still has the sale recorded, flagged.
        $cashier = User::find($payload['cashier_id']);
        if (! $cashier) {
            return $reject(RejectedSync::INVALID_PAYLOAD);
        }

        // D10, Ruling M4-7. In the app zone, because Eloquent stores the wall-clock time without its offset.
        $soldAt = CarbonImmutable::parse($payload['sold_at'])->setTimezone(config('app.timezone'));
        $clockFlagged = $soldAt->lt($receivedAt->subDay()) || $soldAt->gt($receivedAt->addSeconds(self::FUTURE_GRACE_SECONDS));
        $t = $clockFlagged ? $receivedAt : $soldAt; // the stored sold_at; every rule is checked at it

        $r = CheckoutRequest::fromArray($payload);
        $units = ProductUnit::with('product')->findMany(array_column($r->lines, 'product_unit_id'))->keyBy('id');
        $prices = [];
        foreach ($r->lines as $line) {
            $id = $line['product_unit_id'];
            $price = $units->has($id) ? PriceHistory::at($id, $t) : null;
            // Ruling M4-3: the unit and its product were on sale at t (a later deactivation does not matter).
            if (! $price || ! PriceHistory::unitWasActiveAt($id, $t) || ! PriceHistory::wasActiveAt($units[$id]->product_id, $t)) {
                return $reject(RejectedSync::UNKNOWN_PRODUCT);
            }
            $prices[$id] = $price->only('sell_price', 'tiers'); // TIER-3: the grosir tiers in force at t too
        }

        try {
            // SC-8: the exemption needs the Owner signed in, so a Kasir cannot claim it by naming the Owner as cashier.
            $checked = CheckedSale::check($r, $units, $prices, $t, $cashier->role === Role::Owner && $cashier->is($u));
        } catch (CheckoutRejected $e) {
            return $reject(self::REASONS[$e->reason]);
        }

        // OFF-2, D9: the till says what it charged; the server compares it with its own price at t (the sell price or
        // the grosir tier that won the line), never trusts it.
        foreach ($r->lines as $i => $line) {
            if ($line['unit_price'] !== $checked->cart->lines[$i]['unit_price']) {
                return $reject(RejectedSync::PRICE_MISMATCH);
            }
        }

        try {
            return DB::transaction(function () use ($checked, $cashier, $d, $t, $soldAt, $receivedAt, $clockFlagged) {
                $sale = $checked->record([
                    'cashier_id' => $cashier->id,
                    'cashier_flagged' => ! $cashier->active,
                    'device_id' => $d->id,
                    'sold_at' => $t,
                    'device_sold_at' => $soldAt, // REV-1: what the device said, kept even when sold_at is replaced
                    'received_at' => $receivedAt,
                    'clock_flagged' => $clockFlagged,
                ]);

                // Plan "stock gap rule" (D8): money changed hands, so stock that cannot cover the sale is first
                // lifted by a sync_gap movement, then taken to zero; never below, and the ledger still sums to on-hand.
                $gaps = [];
                foreach ($checked->baseQuantities() as [$product, $quantity]) {
                    // NO KEY UPDATE: FOR UPDATE would deadlock with the KEY SHARE locks this sale's items already hold via their FK.
                    $available = DB::selectOne('SELECT stock_on_hand FROM products WHERE id = ? FOR NO KEY UPDATE', [$product->id])->stock_on_hand;
                    if ($quantity > $available) {
                        StockMovement::record($product, $quantity - $available, 'sync_gap', $cashier, null, $sale);
                        $gaps[] = StockGap::create([
                            'product_id' => $product->id,
                            'sale_id' => $sale->id,
                            'device_id' => $d->id,
                            'quantity_short' => $quantity - $available,
                            'status' => 'open',
                        ]);
                    }
                    StockMovement::record($product, -$quantity, 'sale', $cashier, null, $sale);
                }

                return new SyncResult(SyncResult::CREATED, $sale, $gaps);
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'sales_checkout_key_unique')) {
                throw $e;
            }

            // A parallel request with this key committed first; this one rolled back.
            return $this->duplicate(Sale::where('checkout_key', $key)->sole());
        }
    }

    private function duplicate(Sale $sale): SyncResult
    {
        return new SyncResult(SyncResult::DUPLICATE, $sale, StockGap::where('sale_id', $sale->id)->orderBy('id')->get()->all());
    }

    /** OFF-9: the refusal is kept, so the Owner sees it and a resend of the key gets the same answer. */
    private function reject(array $payload, Device $d, CarbonImmutable $receivedAt, string $reason): SyncResult
    {
        // An online sale of this key may have committed since handle() looked: then there is nothing to refuse.
        if ($sale = Sale::firstWhere('checkout_key', $payload['checkout_key'])) {
            return $this->duplicate($sale);
        }

        try {
            // Its own (save)point, so losing the race below leaves any outer transaction usable.
            DB::transaction(fn () => RejectedSync::create([
                'checkout_key' => $payload['checkout_key'],
                'device_id' => $d->id,
                'payload' => $payload,
                'reason_code' => $reason,
                'received_at' => $receivedAt,
            ]));
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'rejected_syncs_checkout_key_unique')) {
                throw $e;
            }

            // A parallel request with this key was refused first: answer as it did.
            $reason = RejectedSync::where('checkout_key', $payload['checkout_key'])->value('reason_code');
        }

        // Or it may commit while the row is written. rejected_syncs is insert-only, so the row stays; the sale wins.
        if ($sale = Sale::firstWhere('checkout_key', $payload['checkout_key'])) {
            return $this->duplicate($sale);
        }

        return new SyncResult(SyncResult::REJECTED, reason_code: $reason);
    }
}
