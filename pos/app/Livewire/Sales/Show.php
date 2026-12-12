<?php

namespace App\Livewire\Sales;

use App\Actions\CorrectSale;
use App\Models\Sale;
use App\Models\ShopSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;

/** SELL-7, COR-1..COR-3: one sale with its corrections, and the Owner's void and return forms. */
class Show extends Component
{
    public Sale $sale;

    public string $reason = '';

    /** @var array<int, string> typed return quantity per sale line id */
    public array $quantities = [];

    public bool $confirmingVoid = false;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function mount(Sale $sale): void
    {
        $this->sale = $sale;
        $this->resetForm();
    }

    public function confirmVoid(): void
    {
        $this->resetErrorBag();
        if (trim($this->reason) === '') {
            throw ValidationException::withMessages(['reason' => __('Write why the sale is corrected.')]);
        }
        $this->confirmingVoid = true;
    }

    public function cancel(): void
    {
        $this->confirmingVoid = false;
    }

    public function void(): void
    {
        $this->confirmingVoid = false;
        app(CorrectSale::class)->void($this->sale, $this->reason, auth()->user());
        $this->resetForm();
    }

    public function returnItems(): void
    {
        $items = [];
        foreach ($this->quantities as $lineId => $quantity) {
            $quantity = trim($quantity);
            if ($quantity !== '' && ! ctype_digit($quantity)) {
                throw ValidationException::withMessages(['items' => __('Return quantity is more than what is left of the sale.')]);
            }
            if ((int) $quantity > 0) {
                $items[] = ['sale_item_id' => (int) $lineId, 'quantity' => (int) $quantity];
            }
        }

        app(CorrectSale::class)->return($this->sale, $items, $this->reason, auth()->user());
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reason = '';
        $this->quantities = $this->sale->items()->pluck('id')->mapWithKeys(fn ($id) => [$id => ''])->all();
    }

    public function render(): View
    {
        $items = $this->sale->items()->get();
        $returned = DB::table('sale_correction_items')->whereIn('sale_item_id', $items->modelKeys())
            ->selectRaw('sale_item_id, SUM(quantity) AS quantity')->groupBy('sale_item_id')->pluck('quantity', 'sale_item_id');
        $corrections = $this->sale->corrections()->with(['owner:id,name', 'items.saleItem'])->oldest('id')->get();

        return view('livewire.sales.show', [
            'items' => $items,
            'returned' => $returned,
            'corrections' => $corrections,
            'payment' => $this->sale->payment,
            'cashier' => $this->sale->cashier,
            'voided' => $corrections->contains('type', 'void'),
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title($this->sale->number);
    }
}
