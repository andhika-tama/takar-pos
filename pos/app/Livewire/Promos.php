<?php

namespace App\Livewire;

use App\Actions\SavePromo;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\ShopSetting;
use App\Support\MarginGuard;
use App\Support\Pricing;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** PROMO-1..PROMO-3: scheduled promos. Times are typed in the shop's time zone; a percent is typed as "12,5". */
class Promos extends Component
{
    private const LOCAL_TIME = 'Y-m-d\TH:i';

    private const PREVIEW_ROWS = 10;

    /** The list's status filter; any other value shows everything. */
    public $status = '';

    public string $name = '';

    public string $discount_type = 'percent';

    public $discount_value = '';

    public string $starts_at = '';

    public string $ends_at = '';

    public array $product_ids = [];

    public array $category_ids = [];

    #[Locked]
    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $confirmingId = null;

    #[Locked]
    public ?int $endingId = null;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    /** "Buat promo" on the slow movers list names a product: the form opens with it, if it is one that can be chosen. */
    public function mount(): void
    {
        $id = filter_var(request()->query('product'), FILTER_VALIDATE_INT);
        if ($id && Product::whereNull('deactivated_at')->whereKey($id)->exists()) {
            $this->create();
            $this->product_ids = [$id];
        }
    }

    public function create(): void
    {
        $this->cancel();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $promo = Promo::with('products:id', 'categories:id')->findOrFail($id);
        $zone = ShopSetting::current()->time_zone;

        $this->cancel();
        $this->fill([
            'name' => $promo->name,
            'discount_type' => $promo->discount_type,
            'discount_value' => $promo->discount_type === 'percent' ? Settings::percent($promo->discount_value) : (string) $promo->discount_value,
            'starts_at' => $promo->starts_at->setTimezone($zone)->format(self::LOCAL_TIME),
            'ends_at' => $promo->ends_at->setTimezone($zone)->format(self::LOCAL_TIME),
            'product_ids' => $promo->products->modelKeys(),
            'category_ids' => $promo->categories->modelKeys(),
        ]);
        $this->editingId = $promo->id;
        $this->showForm = true;
    }

    public function save(SavePromo $savePromo): void
    {
        $percent = function (string $attribute, mixed $value, Closure $fail) {
            if (! is_scalar($value) || ! Settings::basisPoints((string) $value)) {
                $fail(__('Enter a percentage above 0 and up to 100, such as 10 or 12,5.'));
            }
        };

        $data = $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'discount_type' => ['required', 'in:percent,nominal'],
            'discount_value' => $this->discount_type === 'percent' ? ['required', $percent] : ['required', 'integer', 'min:1', 'max:1000000000'],
            'starts_at' => ['required', 'date_format:'.self::LOCAL_TIME],
            'ends_at' => ['required', 'date_format:'.self::LOCAL_TIME, 'after:starts_at'],
            'product_ids' => ['array'],
            'product_ids.*' => ['integer', 'exists:products,id'],
            'category_ids' => ['array'],
            'category_ids.*' => ['integer', 'exists:categories,id'],
        ]);

        $creating = $this->editingId === null;
        $zone = ShopSetting::current()->time_zone;
        $belowCost = $savePromo->handle(Auth::user(), [
            ...$data,
            'discount_value' => $data['discount_type'] === 'percent' ? Settings::basisPoints($data['discount_value']) : (int) $data['discount_value'],
            'starts_at' => CarbonImmutable::createFromFormat(self::LOCAL_TIME, $data['starts_at'], $zone)->startOfMinute(),
            'ends_at' => CarbonImmutable::createFromFormat(self::LOCAL_TIME, $data['ends_at'], $zone)->startOfMinute(),
        ], $this->editingId ? Promo::findOrFail($this->editingId) : null);

        $this->cancel();
        if ($creating) {
            $this->status = ''; // a filter could hide the new promo
        }
        if ($belowCost !== []) {
            session()->flash('belowCost', __('Promo saved. The promo price is below cost for: :products.', ['products' => implode(', ', $belowCost)]));
        } else {
            session()->flash('notice', __(':name saved.', ['name' => $data['name']]));
        }
    }

    public function cancel(): void
    {
        if ($this->showForm) {
            // The view puts focus back on the promo's row.
            $this->dispatch('promo-form-closed', id: $this->editingId);
        }
        $this->resetExcept('status');
        $this->resetValidation();
    }

    public function confirmEnd(int $id): void
    {
        $this->endingId = Promo::findOrFail($id)->id;
    }

    /** PROMO-2: ending early sets the end to now. */
    public function end(int $id): void
    {
        $promo = Promo::findOrFail($id);
        $this->cancel();

        if (! $promo->hasStarted() || $promo->hasEnded()) {
            $this->addError('promo', __('Only a running promo can be ended early.'));

            return;
        }

        $promo->update(['ends_at' => now()]);
    }

    public function confirmDelete(int $id): void
    {
        $this->confirmingId = Promo::findOrFail($id)->id;
    }

    /** PROMO-2: once started it is only ended: a till that is still offline may hold sales at its price. */
    public function delete(int $id): void
    {
        $promo = Promo::findOrFail($id);
        $this->cancel();

        $refused = __(':name has started, so it cannot be deleted, only ended.', ['name' => $promo->name]);
        if ($promo->hasStarted()) {
            $this->addError('promo', $refused);

            return;
        }

        try {
            DB::transaction(fn () => $promo->delete());
        } catch (QueryException $e) {
            // It started and sold since the check: the foreign key refuses (23001 from PostgreSQL 18, 23503 before).
            if (! in_array($e->getCode(), ['23001', '23503'], true)) {
                throw $e;
            }
            $this->addError('promo', $refused);
        }
    }

    public function render(): View
    {
        $editing = $this->editingId ? Promo::findOrFail($this->editingId) : null;
        $settings = ShopSetting::current();
        $promos = $this->showForm ? collect() : Promo::with('products:id,name', 'categories:id,name')->withExists('saleItems')->orderByDesc('starts_at')->get();
        $byState = $promos->groupBy(fn (Promo $p) => $p->hasEnded() ? 'ended' : ($p->hasStarted() ? 'running' : 'scheduled'));

        return view('livewire.promos', [
            'promos' => $byState->get($this->status) ?? (in_array($this->status, ['running', 'scheduled', 'ended'], true) ? collect() : $promos),
            'counts' => ['' => $promos->count()] + array_map(fn (string $state) => $byState->get($state)?->count() ?? 0,
                ['running' => 'running', 'scheduled' => 'scheduled', 'ended' => 'ended']),
            'products' => $this->showForm ? Product::whereNull('deactivated_at')->orderBy('name')->get(['id', 'name']) : collect(),
            'categories' => $this->showForm ? Category::orderBy('name')->get(['id', 'name']) : collect(),
            'preview' => $this->showForm ? $this->preview($settings->min_margin_bp) : null,
            'minimum' => $settings->min_margin_bp,
            'locked' => $editing?->hasStarted() ?? false,
            'confirming' => $this->confirmingId ? Promo::findOrFail($this->confirmingId) : null,
            'ending' => $this->endingId ? Promo::findOrFail($this->endingId) : null,
            'timeZone' => $settings->time_zone,
        ])->title(__('Promos'));
    }

    /**
     * D18: what the typed discount does to the covered products, priced by Pricing as a sale would be. Rows show the
     * base unit, at most PREVIEW_ROWS, the worst first; the warnings look at every unit of every covered product.
     *
     * @return array{rows: list<array>, total: int, belowCost: list<string>, belowMargin: list<string>}|null
     */
    private function preview(int $minimum): ?array
    {
        $value = $this->discount_type === 'percent'
            ? (is_scalar($this->discount_value) ? Settings::basisPoints((string) $this->discount_value) : null)
            : filter_var($this->discount_value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000000]]);
        $productIds = array_map('intval', array_filter($this->product_ids, 'is_numeric'));
        $categoryIds = array_map('intval', array_filter($this->category_ids, 'is_numeric'));
        if (! $value || ($productIds === [] && $categoryIds === [])) {
            return null;
        }
        $promo = ['type' => $this->discount_type === 'percent' ? 'percent' : 'nominal', 'value' => $value];

        $rows = Product::whereNull('deactivated_at')
            ->where(fn ($q) => $q->whereIn('id', $productIds)->orWhereIn('category_id', $categoryIds))
            ->with(['units' => fn ($q) => $q->whereNull('deactivated_at')->orderBy('factor')])
            ->orderBy('name')->orderBy('id')->get()
            ->map(function (Product $product) use ($promo, $minimum) {
                $priced = Pricing::price($product->units->map(fn (ProductUnit $u) => [
                    'unit_price' => $u->sell_price, 'quantity' => 1, 'base_quantity' => $u->factor, 'promo' => $promo,
                ])->all(), null, 0)->lines;
                $loss = null;
                $thin = null;
                foreach ($product->units as $i => $unit) {
                    $after = $unit->sell_price - $priced[$i]['item_discount'];
                    $cost = $product->cost_price * $unit->factor;
                    $loss ??= $after < $cost ? $unit : null;
                    $thin ??= $after > 0 && ($after - $cost) * 10000 < $minimum * $after ? $unit : null;
                }
                $base = $product->units->first();
                $after = $base->sell_price - $priced[0]['item_discount'];
                $margin = fn (int $price) => $price > 0 ? MarginGuard::marginBp($price, $product->cost_price * $base->factor) : null;

                return [
                    'name' => $product->name, 'base' => $base->name, 'before' => $base->sell_price, 'after' => $after,
                    'marginBefore' => $margin($base->sell_price), 'marginAfter' => $margin($after),
                    'rank' => $loss ? 0 : ($thin ? 1 : 2),
                    // Trouble only in a larger unit names that unit, since the row shows the base price.
                    'flag' => ($worst = $loss ?? $thin) && $worst->factor > $base->factor ? $product->name.' ('.$worst->name.')' : $product->name,
                ];
            })->sortBy('rank')->values();

        return [
            'rows' => $rows->take(self::PREVIEW_ROWS)->map(fn (array $row) => Arr::except($row, ['rank', 'flag']))->all(),
            'total' => $rows->count(),
            'belowCost' => $rows->where('rank', 0)->pluck('flag')->all(),
            'belowMargin' => $rows->where('rank', 1)->pluck('flag')->all(),
        ];
    }
}
