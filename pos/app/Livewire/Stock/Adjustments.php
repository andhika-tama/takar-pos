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

    /** The reason chips and their note; they only write `reason`. */
    public $chip = '';

    public $note = '';

    public const REASONS = ['damaged' => 'Damaged', 'expired' => 'Expired', 'lost' => 'Lost', 'own_use' => 'Own use', 'other' => 'Other'];

    #[Locked]
    public bool $showForm = false;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    /** Shows the form on a phone. It keeps what is in it: a narrowed window may already hold typed values. */
    public function create(): void
    {
        $this->showForm = true;
    }

    /** "Rusak" or "Rusak · catatan". "Lainnya" alone leaves the reason empty, which save() refuses. */
    public function updated(string $name): void
    {
        if ($name !== 'chip' && $name !== 'note') {
            return;
        }

        $chip = is_string($this->chip) ? $this->chip : '';
        $note = is_string($this->note) ? trim($this->note) : '';
        $label = isset(self::REASONS[$chip]) ? __(self::REASONS[$chip]) : '';
        $this->reason = $label === '' || ($chip === 'other' && $note === '') ? '' : implode(' · ', array_filter([$label, $note], 'strlen'));
    }

    /** Adjustments are in base units, so any unit's barcode chooses its product. */
    public function scanned(string $code): void
    {
        $this->showForm = true; // on a phone the scan opens the form it fills
        if ($unit = $this->scannedUnit($code)) {
            $this->product_id = $unit->product_id;
        }
    }

    public function save(AdjustStock $adjustStock): void
    {
        // "Lainnya" alone left the reason empty; say at the note what is missing.
        $needsNote = $this->chip === 'other' && $this->reason === '';

        $data = $this->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'direction' => ['required', 'in:add,remove'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'max:255'],
            'note' => $needsNote ? ['required'] : ['nullable'],
        ], ['note.required' => __('Write a note for "Lainnya".')]);

        $delta = $data['direction'] === 'remove' ? -(int) $data['quantity'] : (int) $data['quantity'];
        $adjustStock->handle(Product::findOrFail($data['product_id']), $delta, $data['reason'], Auth::user());

        $this->cancel();
        session()->flash('notice', __('Stock adjustment saved.'));
    }

    public function cancel(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    public function render(): View
    {
        $baseUnit = fn ($query) => $query->where('factor', 1);
        $products = $this->productOptions(Product::query(), [$this->product_id])->with(['units' => fn ($query) => $query->whereNull('deactivated_at')->orderBy('factor')])->get();
        $selected = $products->firstWhere('id', (int) (is_scalar($this->product_id) ? $this->product_id : 0));
        $quantity = filter_var($this->quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);

        return view('livewire.stock.adjustments', [
            'adjustments' => StockMovement::where('type', 'adjustment')->latest('id')->limit(20)
                ->with(['product:id,name', 'product.units' => $baseUnit, 'user:id,name'])->get(),
            'products' => $products,
            'selected' => $selected,
            'after' => $selected && $quantity !== false ? $selected->stock_on_hand + ($this->direction === 'remove' ? -$quantity : $quantity) : null,
            'capped' => $products->count() >= self::PRODUCT_OPTIONS,
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Adjustments'));
    }
}
