<?php

namespace App\Livewire;

use App\Actions\FinishCount;
use App\Actions\RecordCount;
use App\Livewire\Concerns\PicksProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockCount as StockCountModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * OPN-1 to OPN-3: the Owner's stok opname. Only one count is open at a time (a unique index), so the page always shows
 * it and a count left half-done is simply continued. Scans add the scanned unit's factor; typing sets the number.
 */
class StockCount extends Component
{
    use PicksProducts;

    /** The category to start a count for; empty is the whole shop. */
    public $categoryId = '';

    /** The product whose line shows the stepper; none chosen means the one counted last. Only compared, never trusted. */
    public $current = null;

    /** 'finish' or 'discard' while a confirm sheet is open. */
    #[Locked]
    public ?string $confirming = null;

    /** What the last finished count did, shown once on the start screen. */
    #[Locked]
    public ?array $result = null;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function start(): void
    {
        $this->validate(['categoryId' => ['nullable', 'integer', 'exists:categories,id']]);
        $this->result = null;

        if (! $this->openCount()) {
            StockCountModel::create(['category_id' => $this->categoryId ?: null, 'status' => 'open', 'started_by' => Auth::id()]);
        }
    }

    /** A scan of any unit adds that unit's factor to the product's count. */
    public function scanned(string $code, RecordCount $recordCount): void
    {
        $count = $this->openCount();
        $unit = $count ? $this->scannedUnit($code) : null;
        if (! $unit) {
            return;
        }

        $current = $count->lines()->where('product_id', $unit->product_id)->value('counted') ?? 0;
        $recordCount->handle($count, $unit->product, $current + $unit->factor);
        $this->current = $unit->product_id;
        $this->search = '';
    }

    public function setCount(int $productId, mixed $quantity, RecordCount $recordCount): void
    {
        $count = $this->openCount();
        abort_unless($count, 404);
        $product = Product::findOrFail($productId);

        Validator::make(['quantity' => $quantity], ['quantity' => ['required', 'integer', 'min:0', 'max:1000000']], [], ['quantity' => __('Quantity')])->validate();
        $recordCount->handle($count, $product, (int) $quantity);
        $this->current = $product->id;
    }

    /** The stepper: one more or one less than the stored count, so quick taps all count. */
    public function step(int $productId, int $delta, RecordCount $recordCount): void
    {
        $count = $this->openCount();
        abort_unless($count, 404);
        $product = Product::findOrFail($productId);

        $counted = (int) $count->lines()->where('product_id', $product->id)->value('counted');
        $recordCount->handle($count, $product, max(0, $counted + ($delta <=> 0)));
        $this->current = $product->id;
    }

    public function confirmFinish(): void
    {
        $this->confirming = $this->openCount() ? 'finish' : null;
    }

    public function confirmDiscard(): void
    {
        $this->confirming = $this->openCount() ? 'discard' : null;
    }

    public function finish(FinishCount $finishCount): void
    {
        $count = $this->openCount();
        abort_unless($count, 404);

        $this->result = $finishCount->handle($count, Auth::user());
        $this->cancel();
    }

    /** Cancelling a count writes no stock movement. */
    public function discard(): void
    {
        $count = $this->openCount();
        abort_unless($count, 404);

        $this->cancel();
        // Only while still open: another tab may have finished it since it was read.
        if (! StockCountModel::whereKey($count->id)->where('status', 'open')->update(['status' => 'cancelled'])) {
            throw ValidationException::withMessages(['count' => __('This count is closed.')]);
        }
    }

    /** Closes the confirm sheet. */
    public function cancel(): void
    {
        $this->confirming = null;
    }

    private function openCount(): ?StockCountModel
    {
        return StockCountModel::where('status', 'open')->first();
    }

    public function render(): View
    {
        $count = $this->openCount()?->load('category:id,name');
        $lines = $count
            ? $count->lines()->with(['product:id,name,stock_on_hand', 'product.units' => fn ($q) => $q->where('factor', 1)])->orderByDesc('counted_at')->orderByDesc('id')->get()
            : collect();

        // Below the counted lines: the products still to count, or those the search finds among them.
        // shortcut: only the first matches by name are listed, and the hint says so; page them if the Owner asks.
        $uncounted = $count ? Product::query()->whereNull('deactivated_at')->whereNotIn('id', $lines->pluck('product_id'))
            ->when($count->category_id, fn ($q) => $q->where('category_id', $count->category_id)) : null;
        $limit = trim((string) $this->search) === '' ? 30 : 8;
        $found = $count
            ? (clone $uncounted)->search((string) $this->search)->orderBy('name')->orderBy('id')->limit($limit + 1)
                ->with(['units' => fn ($q) => $q->where('factor', 1)])->get()
            : collect();

        return view('livewire.stock-count', [
            'count' => $count,
            'lines' => $lines,
            'found' => $found->take($limit),
            'capped' => $found->count() > $limit,
            // Counted lines stay in the total, also for a product deactivated since.
            'total' => $count ? $uncounted->count() + $lines->count() : 0,
            'differences' => $lines->filter(fn ($line) => $line->difference() !== 0)->count(),
            'categories' => $count ? collect() : Category::orderBy('name')->get(['id', 'name']),
            // What finishing would do now, shown in the summary sheet; FinishCount decides again under lock.
            'summary' => $this->confirming === 'finish' ? $lines->map(function ($line) {
                $wanted = $line->difference();

                return ['name' => $line->product->name, 'wanted' => $wanted, 'applied' => max($wanted, -$line->product->stock_on_hand)];
            })->filter(fn ($row) => $row['wanted'] !== 0)->values() : collect(),
        ])->title(__('Stock count'));
    }
}
