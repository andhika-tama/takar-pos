<?php

namespace App\Livewire\Stock;

use App\Actions\ReceiveStock;
use App\Livewire\Concerns\PicksProducts;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseReceipt;
use App\Models\ShopSetting;
use App\Models\Supplier;
use App\Support\MarginGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** STK-2, UNIT-5: the Owner records goods received, in any unit, and sees the latest receipts. CAT-6: search and scans. */
class Receipts extends Component
{
    use PicksProducts;

    public $supplier_id = '';

    /** @var list<array{product_unit_id: int|string, quantity: int|string, unit_cost: int|string}> */
    public array $lines = [];

    /** MRG-1: units the last receipt pushed below the minimum margin. @var list<array{product: string, unit: string, margin: string, suggested: int}> */
    #[Locked]
    public array $warnings = [];

    #[Locked]
    public bool $showForm = false;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    /** A wide screen shows the form without create(), so it starts with its first line. */
    public function mount(): void
    {
        $this->lines = [$this->newLine()];
    }

    /** Shows the form on a phone. It keeps what is in it: a narrowed window may already hold typed lines. */
    public function create(): void
    {
        $this->warnings = [];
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

    /** A scanned unit fills the first empty line, or adds one to the line that already has it, or opens a new line. */
    public function scanned(string $code): void
    {
        $this->showForm = true; // on a phone the scan opens the form it fills
        $unit = $this->scannedUnit($code);
        if (! $unit) {
            return;
        }
        if ($unit->deactivated_at || $unit->product->deactivated_at) {
            $this->addError('search', __('Product is inactive'));

            return;
        }

        $units = array_map(fn ($id) => is_scalar($id) ? (string) $id : '', array_column($this->lines, 'product_unit_id'));
        $i = array_search((string) $unit->id, $units, true);
        if ($i !== false) {
            $this->lines[$i]['quantity'] = (int) $this->lines[$i]['quantity'] + 1;

            return;
        }

        $i = array_search('', $units, true);
        if ($i === false) {
            $this->lines[] = $this->newLine();
            $i = array_key_last($this->lines);
        }
        $this->lines[$i]['product_unit_id'] = $unit->id;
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

        $receipt = $receiveStock->handle(Supplier::findOrFail($data['supplier_id']), array_map(fn (array $line) => [
            'product_unit_id' => (int) $line['product_unit_id'],
            'quantity' => (int) $line['quantity'],
            'unit_cost' => (int) $line['unit_cost'],
        ], $data['lines']), Auth::user());

        $this->cancel();
        $this->warnings = $this->marginWarnings($receipt);
        session()->flash('notice', __('Goods received saved.'));
    }

    public function cancel(): void
    {
        $this->reset();
        $this->lines = [$this->newLine()];
        $this->resetValidation();
    }

    public function render(): View
    {
        // Shown while typing; a line that is not two whole numbers yet has no subtotal. save() validates for real.
        $subtotals = array_map(function ($line) {
            $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
            $cost = filter_var($line['unit_cost'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000000]]);

            return $quantity === false || $cost === false ? null : $quantity * $cost;
        }, $this->lines);

        return view('livewire.stock.receipts', [
            'subtotals' => $subtotals,
            'receipts' => PurchaseReceipt::with('supplier:id,name', 'user:id,name', 'items')->latest('id')->limit(20)->get(),
            'suppliers' => Supplier::orderBy('name')->get(),
            'products' => $products = $this->productOptions(Product::whereNull('deactivated_at'), $this->chosenProductIds())
                ->with(['units' => fn ($query) => $query->whereNull('deactivated_at')->orderBy('factor')])->get(),
            'capped' => $products->count() >= self::PRODUCT_OPTIONS,
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Goods received'));
    }

    /** @return list<array{id: int, product: string, unit: string, margin: string, suggested: int}> */
    private function marginWarnings(PurchaseReceipt $receipt): array
    {
        $products = Product::with('units')->findMany(ProductUnit::whereIn('id', $receipt->items()->pluck('product_unit_id'))->pluck('product_id')->unique());

        return $products->flatMap(fn (Product $product) => array_map(fn (array $flag) => [
            'id' => $product->id,
            'product' => $product->name,
            'unit' => $flag['unit'],
            'margin' => MarginGuard::percent($flag['margin_bp']),
            'suggested' => $flag['suggested_price'],
        ], MarginGuard::check($product)))->all();
    }

    /** @return list<int> the products of the units already chosen on the lines */
    private function chosenProductIds(): array
    {
        $ids = array_filter(array_column($this->lines, 'product_unit_id'), 'is_numeric');

        return ProductUnit::whereIn('id', array_map('intval', $ids))->pluck('product_id')->all();
    }

    private function newLine(): array
    {
        return ['product_unit_id' => '', 'quantity' => 1, 'unit_cost' => ''];
    }
}
