<?php

namespace App\Livewire\Stock;

use App\Livewire\Concerns\PicksProducts;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\SaleCorrection;
use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** STK-4, STK-5: one product's stock history, newest first, with the on-hand after each movement. CAT-6: search and scans. */
class Movements extends Component
{
    use PicksProducts, WithPagination;

    #[Url(as: 'product')]
    public $product_id = '';

    /** D12: one movement type, or all of them. */
    #[Url]
    public $type = '';

    public const TYPES = ['sale', 'purchase', 'adjustment', 'return', 'sync_gap'];

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function updatedProductId(): void
    {
        $this->resetPage();
    }

    public function updatedType(): void
    {
        $this->resetPage();
    }

    /** History covers inactive products and units too. */
    public function scanned(string $code): void
    {
        if ($unit = $this->scannedUnit($code)) {
            $this->product_id = $unit->product_id;
            $this->resetPage();
        }
    }

    public function render(): View
    {
        $product = Product::with(['units' => fn ($query) => $query->orderBy('factor')])->find((int) $this->product_id);
        $zone = ShopSetting::current()->time_zone;
        $movements = $in = $out = null;

        if ($product) {
            $movements = $product->stockMovements()->with(['user:id,name', 'source' => fn (MorphTo $source) => $source->morphWith([
                SaleCorrection::class => ['sale:id'],
                PurchaseReceipt::class => ['supplier:id,name'],
            ])])
                ->when(in_array($this->type, self::TYPES, true), fn ($query) => $query->where('type', $this->type))
                ->latest('id')->paginate(20);

            // On-hand after a row = on-hand now minus every newer movement, of any type, so a filter cannot change it.
            // Only for the rows shown: in the query above, Postgres would work it out for every row it skips too.
            $after = $product->stockMovements()->whereKey($movements->pluck('id'))
                ->select('id')
                ->selectRaw('? - coalesce((select sum(newer.quantity) from stock_movements newer where newer.product_id = stock_movements.product_id and newer.id > stock_movements.id), 0) as stock_after', [$product->stock_on_hand])
                ->pluck('stock_after', 'id');
            $movements->each(fn ($movement) => $movement->stock_after = $after[$movement->id]);

            // D12: the last 30 shop days, today included.
            $month = $product->stockMovements()->where('created_at', '>=', CarbonImmutable::now($zone)->startOfDay()->subDays(29)->utc())
                ->selectRaw('coalesce(sum(quantity) filter (where quantity > 0), 0) as came, coalesce(-sum(quantity) filter (where quantity < 0), 0) as went')
                ->toBase()->first();
            [$in, $out] = [(int) $month->came, (int) $month->went];
        }

        return view('livewire.stock.movements', [
            'products' => $products = $this->productOptions(Product::query(), [$this->product_id])->get(['id', 'name']),
            'capped' => $products->count() >= self::PRODUCT_OPTIONS,
            'product' => $product,
            'movements' => $movements,
            'in' => $in,
            'out' => $out,
            'timeZone' => $zone,
        ])->title(__('Stock history'));
    }
}
