<?php

namespace App\Livewire;

use App\Actions\CreateSupplierOrders;
use App\Jobs\RefreshForecasts;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\ShopSetting;
use App\Support\RestockReason;
use App\Support\ReviewNotices;
use App\Support\SlowMovers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;

/**
 * RST-2..RST-7: restock advice from the latest succeeded forecast run. The page never calls the forecast service:
 * "Perbarui" only queues RefreshForecasts (plan D14).
 */
class Restock extends Component
{
    /** When the Owner queued a refresh in this page view; cleared once a run started after it has finished. */
    public ?string $queuedAt = null;

    /** Product ids ticked for a supplier order (ORD-1). */
    public array $selected = [];

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function refreshForecasts(): void
    {
        RefreshForecasts::dispatch();
        $this->queuedAt = now()->toIso8601String();
    }

    public function createOrders(CreateSupplierOrders $createSupplierOrders): void
    {
        $this->validate(['selected' => ['array'], 'selected.*' => ['integer']]);

        if ($createSupplierOrders->handle(array_map('intval', $this->selected), Auth::user())->isEmpty()) {
            $this->addError('selected', __('Tick at least one product that has a supplier.'));

            return;
        }

        $this->redirectRoute('restock.orders', navigate: true);
    }

    public function render(): View
    {
        $zone = ShopSetting::current()->time_zone;
        $run = ForecastRun::latestSucceeded();
        $latest = ForecastRun::latest('started_at')->latest('id')->first();

        if ($this->queuedAt && $latest && $latest->finished_at && $latest->started_at->gte($this->queuedAt)) {
            $this->queuedAt = null;
        }

        $rows = $run ? $run->results()->with('product.supplier')->get()->map(fn (ForecastResult $r) => $this->row($r))->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE) : collect();

        return view('livewire.restock', [
            'notices' => $this->notices(),
            'updated' => $run ? waktu($run->finished_at, $zone) : null,
            // A stale run was killed before it could record its failure: it counts as failed, not busy.
            'failed' => $latest?->status === 'failed' || $latest?->isStale() ? waktu($latest->finished_at ?? $latest->started_at, $zone) : null,
            'busy' => $this->queuedAt !== null || ($latest?->status === 'running' && ! $latest->isStale()),
            'hasRun' => $run !== null,
            'slowMovers' => SlowMovers::list(),
            'toOrder' => $rows->where('group', 'order')->values(),
            'notPossible' => $rows->where('group', 'impossible')->values(),
            'notNeeded' => $rows->where('group', 'none')->values(),
        ])->title(__('Restock advice'));
    }

    /**
     * What needs the Owner's action, shown at the top (DESIGN.md notices slot). REV-3: open stock gaps and rejected sales.
     *
     * @return list<array{tone: 'warning'|'danger', text: string, href: string, action: string}>
     */
    private function notices(): array
    {
        return ReviewNotices::list();
    }

    /** @return array<string, mixed> */
    private function row(ForecastResult $r): array
    {
        $weeks = array_map(fn ($w) => RestockReason::perWeek((float) $w), $r->forecast);

        return [
            'id' => $r->id,
            'productId' => $r->product_id,
            'hasSupplier' => $r->product->supplier_id !== null,
            'name' => $r->product->name,
            'group' => match (true) {
                $r->suggested_quantity === null || $r->status === 'missing_lead_time' => 'impossible',
                $r->suggested_quantity > 0 => 'order',
                default => 'none',
            },
            'status' => $r->status,
            'quantity' => $r->suggested_quantity > 0 ? RestockReason::quantity($r) : null,
            'reason' => RestockReason::for($r),
            // RST-7: one weekly figure when all 4 weeks show the same, otherwise each week.
            'forecast' => match (true) {
                $weeks === [] => null,
                count(array_unique($weeks)) === 1 => __('Forecast :rate/week', ['rate' => $weeks[0]]),
                default => __('Forecast per week: :weeks', ['weeks' => implode(' · ', $weeks)]),
            },
            // RST-2: the 4-week moving average is always shown.
            'baseline' => $r->baseline === [] ? __('No baseline yet') : __('Baseline :rate/week', ['rate' => RestockReason::perWeek((float) $r->baseline[0])]),
            'method' => match ($r->method) {
                null => null,
                'AVG' => __('Method: average of the weeks so far'),
                'CATEGORY' => __('Method: category average'),
                default => __('Method :method', ['method' => $r->method]),
            },
            'supplier' => $r->product->supplier?->name,
        ];
    }
}
