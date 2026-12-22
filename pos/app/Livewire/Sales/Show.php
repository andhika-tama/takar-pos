<?php

namespace App\Livewire\Sales;

use App\Actions\CorrectSale;
use App\Models\Sale;
use App\Models\ShopSetting;
use Illuminate\Support\Collection;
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

    public bool $confirmingReturn = false;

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
        $this->confirmingVoid = $this->confirmingReturn = false;
    }

    public function void(): void
    {
        $this->confirmingVoid = false;
        app(CorrectSale::class)->void($this->sale, $this->reason, auth()->user());
        $this->resetForm();
    }

    /** Checks the typed quantities and the reason, then asks to confirm. Nothing is written until performReturn(). */
    public function returnItems(): void
    {
        $this->resetErrorBag();
        $items = [];
        foreach ($this->quantities as $lineId => $quantity) {
            $quantity = trim($quantity);
            if ($quantity !== '' && ! ctype_digit($quantity)) {
                throw ValidationException::withMessages(['items' => __('Return quantities must be whole numbers.')]);
            }
            if ((int) $quantity > 0) {
                $items[$lineId] = (int) $quantity;
            }
        }
        if (trim($this->reason) === '') {
            throw ValidationException::withMessages(['reason' => __('Write why the sale is corrected.')]);
        }
        if ($this->sale->corrections()->where('type', 'void')->exists()) {
            throw ValidationException::withMessages(['sale' => __('This sale is already voided.')]);
        }
        if ($items === []) {
            throw ValidationException::withMessages(['items' => __('Choose at least one item to return.')]);
        }
        $returned = $this->returned();
        foreach ($this->sale->items()->whereIn('id', array_keys($items))->get() as $line) {
            if ($items[$line->id] > $line->quantity - (int) ($returned[$line->id]->quantity ?? 0)) {
                throw ValidationException::withMessages(['items' => __('Return quantity is more than what is left of the sale.')]);
            }
        }
        $this->confirmingReturn = true;
    }

    public function performReturn(): void
    {
        // Only the confirm sheet (returnItems) may apply a return.
        if (! $this->confirmingReturn) {
            return;
        }
        $this->confirmingReturn = false;
        $items = [];
        foreach ($this->quantities as $lineId => $quantity) {
            if (is_scalar($quantity) && ctype_digit((string) $quantity) && (int) $quantity > 0) {
                $items[] = ['sale_item_id' => (int) $lineId, 'quantity' => (int) $quantity];
            }
        }

        app(CorrectSale::class)->return($this->sale, $items, $this->reason, auth()->user());
        $this->resetForm();
    }

    /** @return Collection<int, object{quantity: int|string, net: int|string, tax: int|string}> per sale line, what earlier corrections took back */
    private function returned(): Collection
    {
        return DB::table('sale_correction_items')->whereIn('sale_item_id', $this->sale->items()->pluck('id'))
            ->selectRaw('sale_item_id, SUM(quantity) AS quantity, SUM(net_amount) AS net, SUM(tax_amount) AS tax')
            ->groupBy('sale_item_id')->get()->keyBy('sale_item_id');
    }

    /** The refund the confirm sheet shows: the same cumulative half-up maths CorrectSale applies. */
    private function preview(Collection $items, Collection $returned): array
    {
        $lines = [];
        $total = 0;
        foreach ($items as $item) {
            $quantity = (int) ($this->quantities[$item->id] ?? 0);
            if ($quantity < 1) {
                continue;
            }
            $before = $returned[$item->id] ?? null;
            [$net, $tax] = CorrectSale::refundShare($item, $quantity, (int) ($before->quantity ?? 0), (int) ($before->net ?? 0), (int) ($before->tax ?? 0));
            $lines[] = ['item' => $item, 'quantity' => $quantity, 'refund' => $net + $tax];
            $total += $net + $tax;
        }

        return ['lines' => $lines, 'total' => $total];
    }

    private function resetForm(): void
    {
        $this->reason = '';
        $this->quantities = $this->sale->items()->pluck('id')->mapWithKeys(fn ($id) => [$id => ''])->all();
    }

    public function render(): View
    {
        $items = $this->sale->items()->get();
        $returnedRows = $this->returned();
        $corrections = $this->sale->corrections()->with(['owner:id,name', 'items.saleItem'])->oldest('id')->get();

        return view('livewire.sales.show', [
            'items' => $items,
            'returned' => $returnedRows->pluck('quantity', 'sale_item_id'),
            'preview' => $this->confirmingReturn ? $this->preview($items, $returnedRows) : null,
            'corrections' => $corrections,
            'payment' => $this->sale->payment,
            'cashier' => $this->sale->cashier,
            'voided' => $corrections->contains('type', 'void'),
            'refunded' => (int) $corrections->sum('refund_total'),
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title($this->sale->number);
    }
}
