<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\StockCount;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** OPN-2, D24: one adjustment per counted line of (counted − stock when counted), never taking stock below zero. */
final class FinishCount
{
    /**
     * @return array{adjusted: int, clamped: list<array{product_id: int, name: string, wanted: int, applied: int}>}
     *
     * @throws ValidationException The count is not open; nothing changed.
     */
    public function handle(StockCount $count, User $owner): array
    {
        return DB::transaction(function () use ($count, $owner) {
            if (! StockCount::whereKey($count->id)->where('status', 'open')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['count' => __('This count is closed.')]);
            }

            $adjusted = 0;
            $clamped = [];
            foreach ($count->lines()->orderBy('product_id')->get() as $line) {
                $wanted = $line->difference();
                if ($wanted === 0) {
                    continue;
                }

                $product = Product::lock('for no key update')->findOrFail($line->product_id);
                $applied = max($wanted, -$product->stock_on_hand);
                if ($applied !== $wanted) {
                    $clamped[] = ['product_id' => $product->id, 'name' => $product->name, 'wanted' => $wanted, 'applied' => $applied];
                }
                if ($applied !== 0) {
                    app(AdjustStock::class)->handle($product, $applied, __('Stock count #:id', ['id' => $count->id]), $owner);
                    $adjusted++;
                }
            }

            $count->forceFill(['status' => 'finished', 'finished_at' => now()])->save();
            AuditLog::record('stock_count.finished', $count, ['status' => 'open'], ['status' => 'finished', 'adjusted' => $adjusted, 'clamped' => $clamped]);

            return ['adjusted' => $adjusted, 'clamped' => $clamped];
        });
    }
}
