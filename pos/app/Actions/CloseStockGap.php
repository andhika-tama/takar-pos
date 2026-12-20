<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\StockGap;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** REV-2: the Owner closes one stock gap by entering the counted stock, written as an adjustment with a reason and audited. */
final class CloseStockGap
{
    /** @throws AuthorizationException|ValidationException Not an Owner, gap not open, bad count or no reason; nothing changed. */
    public function handle(StockGap $gap, int $counted, string $reason, User $owner): StockGap
    {
        if (! Gate::forUser($owner)->allows('owner')) {
            throw new AuthorizationException(__('Only the Owner can close a stock gap.'));
        }
        $reason = trim($reason);
        if ($counted < 0) {
            throw ValidationException::withMessages(['counted' => __('Enter the counted stock, zero or more.')]);
        }
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Write why the stock changes.')]);
        }

        return DB::transaction(function () use ($gap, $counted, $reason, $owner) {
            // Lock the gap first: a second close of the same gap waits, then finds it closed.
            $fresh = StockGap::whereKey($gap->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== 'open') {
                throw ValidationException::withMessages(['counted' => __('This stock gap is already closed.')]);
            }
            $product = Product::whereKey($fresh->product_id)->lock('for no key update')->firstOrFail();
            $delta = $counted - $product->stock_on_hand;
            if ($delta !== 0) {
                app(AdjustStock::class)->handle($product, $delta, $reason, $owner);
            }

            $fresh->forceFill(['status' => 'closed', 'counted_stock' => $counted, 'closed_by' => $owner->id, 'closed_at' => now()])->save();
            AuditLog::record('stock_gap.closed', $fresh, ['status' => 'open'], [
                'status' => 'closed', 'counted_stock' => $counted, 'reason' => $reason, 'delta' => $delta,
            ]);

            return $fresh;
        });
    }
}
