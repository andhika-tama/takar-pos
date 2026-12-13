<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\User;
use App\Support\AuditLog;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** PROMO-1..PROMO-3: creates or changes a promo, refusing overlaps and nominal discounts above a unit's price. */
final class SavePromo
{
    // Promos are saved rarely and only by the Owner, so one lock for all saves keeps the overlap check race-free.
    private const LOCK = 1901;

    /**
     * @param  array{name: string, discount_type: string, discount_value: int, starts_at: CarbonInterface, ends_at: CarbonInterface, product_ids: list<int>, category_ids: list<int>}  $data
     * @return list<string> Names of covered products the promo prices below cost (a warning, not a refusal).
     *
     * @throws ValidationException Nothing was saved.
     */
    public function handle(User $owner, array $data, ?Promo $promo = null): array
    {
        return DB::transaction(function () use ($owner, $data, $promo) {
            DB::select('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);

            $promo?->refresh()->load('products:id', 'categories:id');
            $productIds = $this->sorted($data['product_ids']);
            $categoryIds = $this->sorted($data['category_ids']);

            if ($promo?->hasStarted()) {
                $this->assertOnlyTheEndChanged($promo, $data, $productIds, $categoryIds);
            }

            $covered = Product::whereIn('id', $productIds)->orWhereIn('category_id', $categoryIds)->get(['id', 'name', 'category_id', 'cost_price', 'deactivated_at']);
            if ($covered->isEmpty()) {
                $this->refuse('coverage', __('Choose at least one product, or a category that has products.'));
            }

            $this->assertNoOverlap($covered, $data, $promo);

            $units = ProductUnit::with('product:id,name,cost_price')->whereIn('product_id', $covered->whereNull('deactivated_at')->modelKeys())
                ->whereNull('deactivated_at')->orderBy('product_id')->orderBy('factor')->get();
            if ($data['discount_type'] === 'nominal' && ! $promo?->hasStarted()) {
                $this->assertWithinUnitPrices($units, $data['discount_value']);
            }

            $before = $promo ? ['product_ids' => $this->sorted($promo->products->modelKeys()), 'category_ids' => $this->sorted($promo->categories->modelKeys())] : null;
            $promo ??= new Promo(['created_by' => $owner->id]);
            $promo->fill(collect($data)->only('name', 'discount_type', 'discount_value', 'starts_at', 'ends_at')->all())->save();

            $after = ['product_ids' => $productIds, 'category_ids' => $categoryIds];
            if ($before !== $after) {
                $promo->products()->sync($productIds);
                $promo->categories()->sync($categoryIds);
                // ACC-6: the observer sees the promo row only.
                AuditLog::record('promo.coverage_updated', $promo, $before ?? [], $after);
            }

            return $this->belowCost($units, $data);
        });
    }

    /** PROMO-2: after the start only the end may change, and only to a time still ahead (to stop now, end it early). */
    private function assertOnlyTheEndChanged(Promo $promo, array $data, array $productIds, array $categoryIds): void
    {
        if ($promo->hasEnded()) {
            $this->refuse('promo', __('An ended promo cannot be changed.'));
        }

        $unchanged = $data['name'] === $promo->name
            && $data['discount_type'] === $promo->discount_type
            && $data['discount_value'] === $promo->discount_value
            // The form works to the minute.
            && $data['starts_at']->copy()->startOfMinute()->eq($promo->starts_at->startOfMinute())
            && $productIds === $this->sorted($promo->products->modelKeys())
            && $categoryIds === $this->sorted($promo->categories->modelKeys());

        if (! $unchanged) {
            $this->refuse('promo', __('This promo has started, so only its end time can change.'));
        }

        if ($data['ends_at']->lte(now())) {
            $this->refuse('ends_at', __('Choose an end time that is still ahead. To stop the promo now, end it early.'));
        }
    }

    /** PROMO-3: no product may be in two promos at one moment, whether it is covered directly or through its category. */
    private function assertNoOverlap(Collection $covered, array $data, ?Promo $promo): void
    {
        $others = Promo::overlapping($data['starts_at'], $data['ends_at'])
            ->when($promo, fn ($q) => $q->whereKeyNot($promo->id))
            ->with('products:id', 'categories:id')->orderBy('starts_at')->get();

        foreach ($others as $other) {
            $clash = $covered->first(fn (Product $p) => $other->products->contains($p->id) || $other->categories->contains($p->category_id));
            if ($clash) {
                $this->refuse('coverage', __(':product is already in the promo :promo at that time.', ['product' => $clash->name, 'promo' => $other->name]));
            }
        }
    }

    /** PROMO-3: a nominal discount (per base unit) may not exceed any covered unit's price per base unit. */
    private function assertWithinUnitPrices(Collection $units, int $value): void
    {
        $cheapest = $units->sortBy(fn (ProductUnit $u) => intdiv($u->sell_price, $u->factor))->first();
        if ($cheapest && $value > intdiv($cheapest->sell_price, $cheapest->factor)) {
            $this->refuse('discount_value', __('The discount is above :price, the price per :base of :product (:unit).', [
                'price' => rupiah(intdiv($cheapest->sell_price, $cheapest->factor)),
                'base' => $units->first(fn (ProductUnit $u) => $u->product_id === $cheapest->product_id && $u->factor === 1)->name,
                'product' => $cheapest->product->name,
                'unit' => $cheapest->name,
            ]));
        }
    }

    /** @return list<string> */
    private function belowCost(Collection $units, array $data): array
    {
        return $units->filter(function (ProductUnit $u) use ($data) {
            $discount = $data['discount_type'] === 'percent'
                ? Money::percentOf($u->sell_price, $data['discount_value'])
                : min($data['discount_value'] * $u->factor, $u->sell_price);

            return $u->sell_price - $discount < $u->product->cost_price * $u->factor;
        })->map(fn (ProductUnit $u) => $u->product->name)->unique()->values()->all();
    }

    /** @return list<int> */
    private function sorted(array $ids): array
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
