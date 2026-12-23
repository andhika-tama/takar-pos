<?php

namespace App\Livewire;

use App\Livewire\Concerns\PicksProducts;
use App\Models\Category;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseReceipt;
use App\Models\ShopSetting;
use App\Models\Supplier;
use App\Support\MarginGuard;
use App\Support\RecentSales;
use App\Support\StockFilter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * CAT-1, CAT-2, CAT-4, UNIT-1, UNIT-3, UNIT-4: products with their units. Row 0 of $units is always the
 * base unit (factor 1). Stock has no input here: it moves only through the ledger. CAT-6: the list is searched and
 * paged on the server; a scan finds its product.
 */
class Products extends Component
{
    use PicksProducts, WithPagination;

    private const MAX_PRICE = 1_000_000_000;

    public const MAX_TIERS = 5;

    /** D8: one of StockFilter::FILTERS; anything else shows every active product. Untyped: it comes from the address. */
    #[Url]
    public $filter = '';

    /** An address may open one product's form (?edit=5, from Barang masuk's margin warning). Leaving the form clears it. */
    #[Url(as: 'edit', except: '')]
    public $open = '';

    public string $name = '';

    public $category_id = '';

    public $supplier_id = '';

    public $cost_price = '';

    public $low_stock_threshold = 0;

    /** The purchase unit, picked by its factor (unique per product). */
    public $purchase_factor = 1;

    /** @var list<array{id: ?int, name: string, factor: int|string, sell_price: int|string, tiers: list<array{min_qty: int|string, unit_price: int|string}>, barcode: ?string}> */
    public array $units = [];

    #[Locked]
    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $confirmingId = null;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function mount(): void
    {
        $id = filter_var($this->open, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || ! Product::whereKey($id)->exists()) {
            $this->open = '';

            return;
        }

        $this->edit($id);
        $this->open = (string) $id;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilter(): void
    {
        $this->resetPage();
    }

    public function scanned(string $code): void
    {
        // On the form, a scan only fills the barcode field that has focus (productPicker.js).
        if ($this->showForm) {
            return;
        }

        // A filter must not hide the product just scanned.
        $this->filter = '';
        $this->resetPage();
        $this->scannedUnit($code);
    }

    public function create(): void
    {
        $this->close();
        $this->units = [$this->newUnit('pcs', 1)];
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $product = Product::findOrFail($id);

        $this->close();
        $this->fill($product->only('name', 'category_id', 'cost_price', 'low_stock_threshold'));
        $this->supplier_id = $product->supplier_id ?? '';
        $this->units = $product->units()->whereNull('deactivated_at')->orderBy('factor')->get()
            ->map(fn (ProductUnit $unit) => $unit->only('id', 'name', 'factor', 'sell_price', 'tiers', 'barcode'))->all();
        $this->purchase_factor = $product->purchaseUnit()->factor;
        $this->editingId = $product->id;
        $this->showForm = true;
    }

    public function addUnit(): void
    {
        $this->units[] = $this->newUnit('', '');
    }

    /** TIER-1: a grosir price row on unit $index. */
    public function addTier(int $index): void
    {
        if (isset($this->units[$index])) {
            $this->units[$index]['tiers'][] = ['min_qty' => '', 'unit_price' => ''];
        }
    }

    public function removeTier(int $index, int $tier): void
    {
        if (isset($this->units[$index]['tiers'][$tier])) {
            array_splice($this->units[$index]['tiers'], $tier, 1);
        }
    }

    /** The base unit (row 0) stays. A saved unit is deactivated on save, never deleted (it may be in sales). */
    public function removeUnit(int $index): void
    {
        if ($index < 1 || ! isset($this->units[$index])) {
            return;
        }

        if ((string) $this->units[$index]['factor'] === (string) $this->purchase_factor) {
            $this->purchase_factor = 1;
        }
        array_splice($this->units, $index, 1);
    }

    /** Rows come from the client, and the form renders them on every update, so check their shape as they arrive. */
    public function updatedUnits(): void
    {
        $this->normaliseUnits();
    }

    private function normaliseUnits(): void
    {
        $this->units = array_map(
            // Arrays in the text fields would throw while rendering; barcode stays as sent so its 'string' rule names it.
            // A row keeps its key order: the browser takes a reordered row as new and drops what is being typed in it.
            fn (array $row) => array_replace(
                $row + ['id' => null, 'name' => '', 'factor' => '', 'sell_price' => '', 'tiers' => [], 'barcode' => ''],
                array_map(fn ($v) => is_scalar($v) || $v === null ? $v : '', array_intersect_key($row, array_flip(['name', 'factor', 'sell_price']))),
            ),
            array_values(array_filter($this->units, 'is_array')),
        );
    }

    public function save(): void
    {
        // $units comes from the client: re-key it so row 0, the base unit, always gets the factor-1 rule, and each
        // unit's tiers so each tier is checked against the one before it.
        $this->normaliseUnits();
        foreach ($this->units as $i => $row) {
            $tiers = $row['tiers'] ?? [];
            $this->units[$i]['tiers'] = is_array($tiers) ? array_values($tiers) : $tiers; // not an array: the rules refuse it
        }
        $product = $this->editingId ? Product::findOrFail($this->editingId) : new Product;
        $this->matchUnits($product);
        $data = $this->validate($this->rules($product), [
            'units.*.tiers.max' => __('A unit has at most :max grosir prices.'),
            'units.*.tiers.*.min_qty.gt' => __('Each grosir minimum quantity must be more than the one before.'),
            'units.*.tiers.*.unit_price.lt' => __('A grosir price must be lower than the sell price and than the grosir price before.'),
        ]);

        DB::transaction(function () use ($product, $data) {
            if ($product->exists) {
                // Product row before its units, like checkout and receiving (lock rule on StockMovement).
                Product::whereKey($product->id)->lock('for no key update')->first();
            }
            $product->fill([
                ...Arr::only($data, ['name', 'category_id', 'cost_price', 'low_stock_threshold']),
                'supplier_id' => $data['supplier_id'] ?: null,
            ])->save();

            $kept = [];
            foreach ($this->units as $row) {
                $unit = $row['id'] ? $product->units()->findOrFail($row['id']) : new ProductUnit(['product_id' => $product->id]);
                $unit->fill([
                    'name' => $row['name'],
                    'factor' => (int) $row['factor'],
                    'sell_price' => (int) $row['sell_price'],
                    'tiers' => array_map(fn ($tier) => ['min_qty' => (int) $tier['min_qty'], 'unit_price' => (int) $tier['unit_price']], $row['tiers']),
                    'barcode' => $row['barcode'],
                ])->forceFill(['deactivated_at' => null])->save();
                $kept[$unit->factor] = $unit->id;
            }

            // One by one, so each deactivation reaches the audit log. The base unit is never deactivated.
            $product->units()->whereNotIn('id', $kept)->where('factor', '<>', 1)->whereNull('deactivated_at')->get()
                ->each(fn (ProductUnit $unit) => $unit->forceFill(['deactivated_at' => now()])->save());
            $purchase = (int) $data['purchase_factor'];
            $product->update(['purchase_unit_id' => $purchase === 1 ? null : $kept[$purchase]]);
        });

        $this->close();
        session()->flash('notice', __(':name saved.', ['name' => $data['name']]));
    }

    /** Back out of the confirmation when one is open, so the form keeps its edits; otherwise out of the form. */
    public function cancel(): void
    {
        if ($this->confirmingId) {
            $this->confirmingId = null;

            return;
        }

        $this->close();
    }

    /** Closes the form; the list keeps its search, filter and page. */
    private function close(): void
    {
        if ($this->showForm) {
            // The view puts focus back on the product's row.
            $this->dispatch('product-form-closed', id: $this->editingId);
        }
        $this->resetExcept('search', 'filter', 'paginators');
        $this->resetValidation();
    }

    public function confirmRemove(int $id): void
    {
        $this->confirmingId = Product::findOrFail($id)->id;
    }

    /** CAT-4: deactivate a product with history, delete one without. The button says which. */
    public function remove(int $id): void
    {
        $product = Product::findOrFail($id);
        $this->close();

        if ($product->hasHistory()) {
            $product->forceFill(['deactivated_at' => now()])->save();

            return;
        }

        DB::transaction(function () use ($product) {
            $product->update(['purchase_unit_id' => null]);
            PriceChange::whereIn('product_unit_id', $product->units()->select('id'))->delete();
            $product->units()->delete();
            $product->delete();
        });
    }

    public function activate(int $id): void
    {
        Product::findOrFail($id)->forceFill(['deactivated_at' => null])->save();
    }

    public function render(): View
    {
        $minimum = ShopSetting::current()->min_margin_bp;

        return view('livewire.products', [
            // The list's figures are not worked out behind the form.
            ...($this->showForm ? [] : $this->listData($minimum)),
            'categories' => $this->showForm ? Category::orderBy('name')->get() : [],
            'suppliers' => $this->showForm ? Supplier::orderBy('name')->get() : [],
            'editing' => $editing = $this->editingId ? Product::findOrFail($this->editingId) : null,
            'used' => $editing?->hasHistory() ?? false,
            'summary' => $editing ? $this->summary($editing) : null,
            'preview' => $this->showForm ? $this->preview($minimum) : null,
            'minimum' => $minimum,
            'confirming' => $this->confirmingId ? Product::findOrFail($this->confirmingId) : null,
        ])->title(__('Products'));
    }

    /**
     * D11: what the form says about a saved product. Prices are the base unit's last five price rows, each with the
     * price before it (null for the first ever).
     *
     * @return array{stock: int, weekly: int, value: int, receivedAt: ?string, prices: list<array{price: int, previous: ?int, date: string}>}
     */
    private function summary(Product $product): array
    {
        $zone = ShopSetting::current()->time_zone;
        $changes = $product->baseUnit()->priceChanges()->latest('effective_at')->latest('id')->limit(6)->get();
        $received = PurchaseReceipt::whereHas('items', fn (Builder $q) => $q->whereIn('product_unit_id', $product->units()->select('id')))
            ->latest()->latest('id')->first();

        return [
            'stock' => $product->stock_on_hand,
            'weekly' => RecentSales::perWeek([$product->id])[$product->id] ?? 0,
            'value' => $product->stock_on_hand * $product->cost_price,
            'receivedAt' => $received?->created_at->setTimezone($zone)->translatedFormat('j M'),
            'prices' => $changes->take(5)->map(fn (PriceChange $change, int $i) => [
                'price' => $change->sell_price,
                'previous' => $changes->get($i + 1)?->sell_price,
                'date' => $change->effective_at->setTimezone($zone)->translatedFormat('j M Y'),
            ])->values()->all(),
        ];
    }

    /**
     * MRG-1 on the form as typed: each unit's cost and margin, each grosir price's margin, and MarginGuard's warnings.
     * The values come from the client, so anything that is not a whole number in range counts as not filled in yet.
     *
     * @return array{units: array<int, array{cost: ?int, margin: ?int, tiers: array<array{margin: ?int, low: bool}>}>, warnings: list<array{unit: string, margin_bp: int, suggested_price: int}>}
     */
    private function preview(int $minimum): array
    {
        $number = fn ($value, int $max): ?int => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]) === false ? null : (int) $value;
        $cost = $number($this->cost_price, self::MAX_PRICE);
        $rows = [];
        $units = [];

        foreach ($this->units as $i => $unit) {
            $factor = $number($unit['factor'] ?? null, 100_000) ?: null;
            $unitCost = $cost === null || $factor === null ? null : $cost * $factor;
            $price = $number($unit['sell_price'] ?? null, self::MAX_PRICE) ?: null;
            $margin = fn (?int $price) => $price && $unitCost !== null ? MarginGuard::marginBp($price, $unitCost) : null;

            $rows[$i] = [
                'cost' => $unitCost,
                'margin' => $margin($price),
                'tiers' => array_map(function ($tier) use ($number, $margin, $unitCost, $minimum) {
                    $price = is_array($tier) ? ($number($tier['unit_price'] ?? null, self::MAX_PRICE) ?: null) : null;

                    return ['margin' => $margin($price), 'low' => $price && $unitCost !== null && ($price - $unitCost) * 10000 < $minimum * $price];
                }, is_array($unit['tiers'] ?? null) ? $unit['tiers'] : []),
            ];
            if ($price && $factor) {
                $units[] = (new ProductUnit)->forceFill(['name' => (string) ($unit['name'] ?? ''), 'factor' => $factor, 'sell_price' => $price]);
            }
        }

        $product = (new Product)->forceFill(['cost_price' => $cost ?? 0])->setRelation('units', collect($units));

        return ['units' => $rows, 'warnings' => $cost === null ? [] : MarginGuard::check($product, $minimum)];
    }

    /** @return array<string, mixed> */
    private function listData(int $minimum): array
    {
        $products = $this->page();

        return [
            'products' => $products,
            'activeFilter' => $this->activeFilter(),
            'counts' => collect(StockFilter::FILTERS)->mapWithKeys(fn (string $filter) => [$filter => StockFilter::for($filter)->count()])->all(),
            'stockValue' => StockFilter::value(),
            'weekly' => RecentSales::perWeek($products->modelKeys()),
            'flagged' => $products->getCollection()->mapWithKeys(fn (Product $product) => [$product->id => MarginGuard::check($product, $minimum)])->all(),
        ];
    }

    /** The list's page. Rows can leave it (deactivated, deleted, saved out of the filter): then the new last page shows. */
    private function page(): LengthAwarePaginator
    {
        $page = fn () => $this->listQuery()->with('category:id,name')
            ->with(['units' => fn ($query) => $query->whereNull('deactivated_at')->orderBy('factor')])
            ->paginate(25);

        $products = $page();
        if ($products->currentPage() <= $products->lastPage()) {
            return $products;
        }
        $this->setPage($products->lastPage());

        return $page();
    }

    private function activeFilter(): string
    {
        return in_array($this->filter, StockFilter::FILTERS, true) ? $this->filter : '';
    }

    /** The list's products, by name. CAT-6: without a filter, a search or scan also finds an inactive product. */
    private function listQuery(): Builder
    {
        $filter = $this->activeFilter();
        $query = $filter === '' && trim((string) $this->search) !== '' ? Product::query() : StockFilter::for($filter);

        return $query->search((string) $this->search)->orderBy('name')->orderBy('id');
    }

    /**
     * Ties each form row to a unit of this product, by trusted ids only: row 0 to the base unit, other rows
     * to their own unit, and a new row to a removed unit with the same factor (adding dus back revives it).
     * Also trims barcodes (empty becomes null).
     */
    private function matchUnits(Product $product): void
    {
        $units = $product->exists ? $product->units()->get() : collect();
        $claimed = [];

        foreach ($this->units as $i => $row) {
            $id = $i === 0
                ? $units->firstWhere('factor', 1)?->id
                : $units->first(fn (ProductUnit $unit) => $unit->id === (int) ($row['id'] ?? 0) && $unit->factor !== 1)?->id;
            $this->units[$i]['id'] = in_array($id, $claimed, true) ? null : $id;
            $claimed[] = $this->units[$i]['id'];
        }

        foreach ($this->units as $i => $row) {
            if ($row['id'] === null && $i > 0) {
                $match = $units->first(fn (ProductUnit $unit) => $unit->factor === (int) $row['factor'] && ! in_array($unit->id, $claimed, true));
                $this->units[$i]['id'] = $match?->id;
                $claimed[] = $match?->id;
            }
            // Not a string: left as sent, so the rules refuse it.
            $this->units[$i]['barcode'] = is_string($row['barcode']) ? (trim($row['barcode']) ?: null) : $row['barcode'];
        }
    }

    private function rules(Product $product): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'cost_price' => ['required', 'integer', 'min:0', 'max:'.self::MAX_PRICE],
            'low_stock_threshold' => ['required', 'integer', 'min:0', 'max:1000000'],
            'purchase_factor' => ['required', Rule::in(array_column($this->units, 'factor'))],
            'units' => ['required', 'array', 'min:1'],
        ];

        foreach ($this->units as $i => $row) {
            $rules["units.$i.name"] = ['required', 'string', 'max:20'];
            $rules["units.$i.factor"] = $i === 0
                ? ['required', 'in:1']
                : ['required', 'integer', 'min:2', 'max:100000',
                    Rule::unique('product_units', 'factor')->where('product_id', $product->id)->ignore($row['id'])];
            $rules["units.$i.sell_price"] = ['required', 'integer', 'min:0', 'max:'.self::MAX_PRICE];
            $rules["units.$i.barcode"] = ['nullable', 'string', 'max:32', Rule::unique('product_units', 'barcode')->ignore($row['id'])];

            // TIER-1: at most 5, min_qty strictly rising from 2, unit_price strictly falling and below the sell price.
            $rules["units.$i.tiers"] = ['array', 'max:'.self::MAX_TIERS];
            foreach (is_array($row['tiers']) ? array_keys($row['tiers']) : [] as $j) {
                $rules["units.$i.tiers.$j"] = ['array:min_qty,unit_price'];
                $rules["units.$i.tiers.$j.min_qty"] = ['required', 'integer', 'min:2', 'max:100000', ...($j > 0 ? ['gt:units.'.$i.'.tiers.'.($j - 1).'.min_qty'] : [])];
                $rules["units.$i.tiers.$j.unit_price"] = ['required', 'integer', 'min:1', "lt:units.$i.sell_price", ...($j > 0 ? ['lt:units.'.$i.'.tiers.'.($j - 1).'.unit_price'] : [])];
            }
        }

        // After the per-row rules: an explicit key listed later would replace these merged wildcard rules.
        return [...$rules, 'units.*.factor' => ['distinct'], 'units.*.barcode' => ['nullable', 'distinct']];
    }

    private function newUnit(string $name, int|string $factor): array
    {
        return ['id' => null, 'name' => $name, 'factor' => $factor, 'sell_price' => '', 'tiers' => [], 'barcode' => ''];
    }
}
