<?php

namespace App\Actions;

use App\Enums\Role;
use App\Models\Sale;
use App\Models\SaleCorrection;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\AuditLog;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** COR-1..COR-3, ACC-6: an Owner voids a whole sale or returns items. The sale is never changed; a correction sits beside it. */
final class CorrectSale
{
    /** @throws AuthorizationException|ValidationException */
    public function void(Sale $sale, string $reason, User $owner): SaleCorrection
    {
        return $this->apply($sale, 'void', null, $reason, $owner);
    }

    /**
     * @param  list<array{sale_item_id: int, quantity: int}>  $items  quantity in the sale line's unit
     *
     * @throws AuthorizationException|ValidationException
     */
    public function return(Sale $sale, array $items, string $reason, User $owner): SaleCorrection
    {
        return $this->apply($sale, 'return', $items, $reason, $owner);
    }

    /**
     * Cumulative half-up: what returning $quantity more units refunds, given what was returned and refunded before.
     * Never overshoots, and the return that completes the line lands exactly on its total.
     *
     * @return array{int, int} net and tax
     */
    public static function refundShare(SaleItem $line, int $quantity, int $beforeQuantity, int $beforeNet, int $beforeTax): array
    {
        return [
            Money::divide($line->net_total * ($beforeQuantity + $quantity), $line->quantity) - $beforeNet,
            Money::divide($line->tax_share * ($beforeQuantity + $quantity), $line->quantity) - $beforeTax,
        ];
    }

    private function apply(Sale $sale, string $type, ?array $requested, string $reason, User $owner): SaleCorrection
    {
        if ($owner->role !== Role::Owner) {
            throw new AuthorizationException(__('Only the Owner can void or return a sale.'));
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Write why the sale is corrected.')]);
        }

        return DB::transaction(function () use ($sale, $type, $requested, $reason, $owner) {
            // Serialises corrections of one sale, so two cannot both pass the remaining-quantity check.
            DB::selectOne('SELECT id FROM sales WHERE id = ? FOR UPDATE', [$sale->id]);

            $lines = $sale->items()->get()->keyBy('id');
            $returned = DB::table('sale_correction_items')->whereIn('sale_item_id', $lines->keys())
                ->selectRaw('sale_item_id, SUM(quantity) AS quantity, SUM(net_amount) AS net, SUM(tax_amount) AS tax')
                ->groupBy('sale_item_id')->get()->keyBy('sale_item_id');

            if ($type === 'void') {
                if ($sale->corrections()->exists()) {
                    throw ValidationException::withMessages(['sale' => __('This sale already has a void or a return.')]);
                }
                $requested = $lines->map(fn (SaleItem $l) => ['sale_item_id' => $l->id, 'quantity' => $l->quantity])->values()->all();
            } elseif ($sale->corrections()->where('type', 'void')->exists()) {
                throw ValidationException::withMessages(['sale' => __('This sale is already voided.')]);
            }

            $rows = [];
            foreach ($requested as $request) {
                $line = $lines->get($request['sale_item_id']);
                $quantity = $request['quantity'];
                $before = (int) ($returned[$line?->id]->quantity ?? 0);
                if (! $line || $quantity < 1 || $quantity > $line->quantity - $before) {
                    throw ValidationException::withMessages(['items' => __('Return quantity is more than what is left of the sale.')]);
                }
                $rows[$line->id] ??= ['line' => $line, 'quantity' => 0];
                $rows[$line->id]['quantity'] += $quantity;
                if ($rows[$line->id]['quantity'] > $line->quantity - $before) {
                    throw ValidationException::withMessages(['items' => __('Return quantity is more than what is left of the sale.')]);
                }
            }
            if ($rows === []) {
                throw ValidationException::withMessages(['items' => __('Choose at least one item to return.')]);
            }

            $refund = 0;
            $amounts = [];
            // Stock is written in ascending product order like checkout (plan D4), so parallel runs cannot deadlock.
            $rows = collect($rows)->sortBy(fn ($row) => $row['line']->product_id)->all();
            foreach ($rows as $row) {
                /** @var SaleItem $line */
                $line = $row['line'];
                $quantity = $row['quantity'];
                $before = (int) ($returned[$line->id]->quantity ?? 0);
                [$net, $tax] = self::refundShare($line, $quantity, $before, (int) ($returned[$line->id]->net ?? 0), (int) ($returned[$line->id]->tax ?? 0));
                $amounts[] = [$line, $quantity, $net, $tax];
                $refund += $net + $tax;
            }

            $correction = SaleCorrection::create(['sale_id' => $sale->id, 'type' => $type, 'reason' => $reason, 'owner_id' => $owner->id, 'refund_total' => $refund]);
            $audit = [];
            foreach ($amounts as [$line, $quantity, $net, $tax]) {
                $correction->items()->create([
                    'sale_item_id' => $line->id, 'quantity' => $quantity, 'base_quantity' => $quantity * $line->unit_factor,
                    'net_amount' => $net, 'tax_amount' => $tax,
                ]);
                StockMovement::record($line->product, $quantity * $line->unit_factor, 'return', $owner, $reason, $correction);
                $audit[] = ['sale_item_id' => $line->id, 'quantity' => $quantity, 'refund' => $net + $tax];
            }

            AuditLog::record($type === 'void' ? 'sale.voided' : 'sale.returned', $correction, [], [
                'sale_id' => $sale->id, 'reason' => $reason, 'items' => $audit, 'refund_total' => $refund,
            ]);

            return $correction;
        });
    }
}
