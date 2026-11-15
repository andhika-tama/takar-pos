<?php

namespace App\Livewire\Stock;

use App\Actions\ReceiveStock;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\ShopSetting;
use App\Models\Supplier;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** STK-2, UNIT-5: the Owner records goods received, in any unit, and sees the latest receipts. */
class Receipts extends Component
{
    public $supplier_id = '';

    /** @var list<array{product_unit_id: int|string, quantity: int|string, unit_cost: int|string}> */
    public array $lines = [];

    #[Locked]
    public bool $showForm = false;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function create(): void
    {
        $this->cancel();
        $this->lines = [$this->newLine()];
        $this->showForm = true;
    }

    public function addLine(): void
    {
        $this->lines[] = $this->newLine();
    }

    public function removeLine(int $index): void
    {
        if (count($this->lines) > 1 && isset($this->lines[$index])) {
            array_splice($this->lines, $index, 1);
        }
    }

    public function save(ReceiveStock $receiveStock): void
    {
        $this->lines = array_values($this->lines);
        $data = $this->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'lines.*.unit_cost' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ]);

        $receiveStock->handle(Supplier::findOrFail($data['supplier_id']), array_map(fn (array $line) => [
            'product_unit_id' => (int) $line['product_unit_id'],
            'quantity' => (int) $line['quantity'],
            'unit_cost' => (int) $line['unit_cost'],
        ], $data['lines']), Auth::user());

        $this->cancel();
    }

    public function cancel(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    public function render(): View
    {
        return view('livewire.stock.receipts', [
            'receipts' => PurchaseReceipt::with('supplier:id,name', 'items')->latest('id')->limit(20)->get(),
            'suppliers' => Supplier::orderBy('name')->get(),
            'products' => $this->showForm
                ? Product::whereNull('deactivated_at')->orderBy('name')
                    ->with(['units' => fn ($query) => $query->whereNull('deactivated_at')->orderBy('factor')])->get()
                : collect(),
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Goods received'));
    }

    private function newLine(): array
    {
        return ['product_unit_id' => '', 'quantity' => 1, 'unit_cost' => ''];
    }
}
