<?php

namespace App\Livewire\Stock;

use App\Actions\AdjustStock;
use App\Livewire\Concerns\PicksProducts;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** STK-3: the Owner adds or removes stock with a reason, in base units, and sees the latest adjustments. CAT-6: search and scans. */
class Adjustments extends Component
{
    use PicksProducts;

    public $product_id = '';

    /** add or remove, because a phone number keyboard often has no minus sign. */
    public $direction = 'add';

    public $quantity = '';

    public $reason = '';

    #[Locked]
    public bool $showForm = false;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function create(): void
    {
        $this->cancel();
        $this->showForm = true;
    }

    /** Adjustments are in base units, so any unit's barcode chooses its product. */
    public function scanned(string $code): void
    {
        if ($unit = $this->scannedUnit($code)) {
            $this->product_id = $unit->product_id;
        }
    }

    public function save(AdjustStock $adjustStock): void
    {
        $data = $this->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'direction' => ['required', 'in:add,remove'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $delta = $data['direction'] === 'remove' ? -(int) $data['quantity'] : (int) $data['quantity'];
        $adjustStock->handle(Product::findOrFail($data['product_id']), $delta, $data['reason'], Auth::user());

        $this->cancel();
    }

    public function cancel(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    public function render(): View
    {
        $baseUnit = fn ($query) => $query->where('factor', 1);

        return view('livewire.stock.adjustments', [
            'adjustments' => StockMovement::where('type', 'adjustment')->latest('id')->limit(20)
                ->with(['product:id,name', 'product.units' => $baseUnit, 'user:id,name'])->get(),
            'products' => $products = $this->showForm
                ? $this->productOptions(Product::query(), [$this->product_id])->with(['units' => $baseUnit])->get()
                : collect(),
            'capped' => $products->count() >= self::PRODUCT_OPTIONS,
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Adjustments'));
    }
}
