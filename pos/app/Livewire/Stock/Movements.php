<?php

namespace App\Livewire\Stock;

use App\Models\Product;
use App\Models\ShopSetting;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** STK-4, STK-5: one product's stock history, newest first, with the on-hand after each movement. */
class Movements extends Component
{
    use WithPagination;

    #[Url(as: 'product')]
    public $product_id = '';

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function updatedProductId(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $product = Product::with(['units' => fn ($query) => $query->where('factor', 1)])->find((int) $this->product_id);
        $movements = $product?->stockMovements()->with('user:id,name')->latest('id')->paginate(20);

        if ($movements?->isNotEmpty()) {
            // On-hand after the newest row on this page = on-hand now minus every newer movement.
            $after = $product->stock_on_hand - (int) $product->stockMovements()->where('id', '>', $movements->first()->id)->sum('quantity');
            foreach ($movements as $movement) {
                $movement->stock_after = $after;
                $after -= $movement->quantity;
            }
        }

        return view('livewire.stock.movements', [
            'products' => Product::orderBy('name')->get(['id', 'name']),
            'product' => $product,
            'movements' => $movements,
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Stock history'));
    }
}
