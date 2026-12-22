<?php

namespace App\Livewire;

use App\Actions\CreateSupplierOrders;
use App\Jobs\RefreshForecasts;
use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\SupplierOrderItem;
use App\Support\RestockReason;
use App\Support\ReviewNotices;
use App\Support\SlowMovers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * RST-2..RST-7: restock advice from the latest succeeded forecast run. The page never calls the forecast service:
 * "Perbarui" only queues RefreshForecasts (plan D14).
 */
class Restock extends Component
{
    /** When the Owner queued a refresh in this page view; cleared once a run started after it has finished. */
    public ?string $queuedAt = null;

    /** ORD-1, D15: purchase units per product where the Owner moved the stepper; the others keep the suggestion. */
    #[Locked]
    public array $packs = [];

    /** '' is the advice, 'jarang-laku' the slow movers. */
    #[Url(except: '')]
    public $tab = '';

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function refreshForecasts(): void
    {
        RefreshForecasts::dispatch();
        $this->queuedAt = now()->toIso8601String();
    }

    /** The stepper jumps from the supplier's minimum straight to 0, which means not ordered. */
    public function step(int $productId, int $direction): void
    {
        $row = $this->rows()->first(fn (array $row) => $row['productId'] === $productId && $row['orderable']);
        if (! $row) {
            return;
        }

        $this->packs[$productId] = $direction > 0
            ? min(max($row['packs'] + 1, $row['moq']), 100000)
            : ($row['packs'] > $row['moq'] ? $row['packs'] - 1 : 0);
    }

    /** One supplier's draft, or every supplier's. */
    public function createOrders(CreateSupplierOrders $createSupplierOrders, ?int $supplierId = null): void
    {
        $rows = $this->rows()->filter(fn (array $row) => $row['orderable'] && ($supplierId === null || $row['supplierId'] === $supplierId));
        // Every row's quantity as shown, not only the moved ones: the action would fill the others with the suggestion.
        $packs = $rows->pluck('packs', 'productId')->all();

        if ($createSupplierOrders->handle(array_keys($packs), Auth::user(), $packs)->isEmpty()) {
            $this->addError('packs', __('Nothing to order. Set a quantity above 0 first.'));

            return;
        }

        $this->redirectRoute('restock.orders', $supplierId ? ['supplier' => $supplierId] : [], navigate: true);
    }

    public function render(): View
    {
        $zone = ShopSetting::current()->time_zone;
        // MRG-2: the slow movers do not depend on a forecast.
        if ($this->tab === 'jarang-laku') {
            return $this->slowMovers($zone);
        }

        $run = ForecastRun::latestSucceeded();
        $latest = ForecastRun::latest('started_at')->latest('id')->first();

        if ($this->queuedAt && $latest && $latest->finished_at && $latest->started_at->gte($this->queuedAt)) {
            $this->queuedAt = null;
        }

        $rows = $this->rows($run);
        $toOrder = $rows->where('group', 'order')->values();
        // D14: one card per supplier, products without one apart.
        $suppliers = $toOrder->where('hasSupplier', true)->groupBy('supplierId')->map(fn (Collection $group) => [
            'id' => $group->first()['supplierId'],
            'name' => $group->first()['supplier'],
            'whatsapp' => $group->first()['whatsapp'],
            'leadTime' => $group->first()['leadTime'],
            'rows' => $group->values(),
            'count' => $group->where('packs', '>', 0)->where('orderable', true)->count(),
            'cost' => $group->where('orderable', true)->sum('estimate'),
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return view('livewire.restock', [
            'notices' => $this->notices(),
            'updated' => $run ? waktu($run->finished_at, $zone) : null,
            // A stale run was killed before it could record its failure: it counts as failed, not busy.
            'failed' => $latest?->status === 'failed' || $latest?->isStale() ? waktu($latest->finished_at ?? $latest->started_at, $zone) : null,
            'busy' => $this->queuedAt !== null || ($latest?->status === 'running' && ! $latest->isStale()),
            'hasRun' => $run !== null,
            'toOrder' => $toOrder,
            'suppliers' => $suppliers,
            'orphans' => $toOrder->where('hasSupplier', false)->values(),
            'soon' => $toOrder->filter(fn (array $row) => $row['stock'] <= 0 || ($row['days'] !== null && $row['days'] <= 2))->count(),
            'out' => $toOrder->where('stock', '<=', 0)->pluck('name'),
            'notPossible' => $rows->where('group', 'impossible')->values(),
            'notNeeded' => $rows->where('group', 'none')->values(),
        ])->title(__('Restock advice'));
    }

    private function slowMovers(string $zone): View
    {
        $products = SlowMovers::list()->load('units');
        $history = SlowMovers::history($products->modelKeys());
        $today = now($zone)->startOfDay();
        $slow = $products->map(fn (Product $product) => [
            'id' => $product->id,
            'name' => $product->name,
            'stock' => angka($product->stock_on_hand).' '.$product->units->firstWhere('factor', 1)->name,
            'lastDays' => isset($history[$product->id]) ? (int) $history[$product->id]['last']->setTimezone($zone)->startOfDay()->diffInDays($today) : null,
            'sold' => $history[$product->id]['sold'] ?? 0,
            'capital' => $product->stock_on_hand * $product->cost_price,
        ]);

        return view('livewire.restock', [
            'notices' => $this->notices(),
            'slow' => $slow,
            // A product never sold has no day count, so it only stands here when no product has one.
            'longest' => $slow->whereNotNull('lastDays')->sortByDesc('lastDays')->first() ?? $slow->first(),
        ])->title(__('Slow movers'));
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

    /** The latest good run's rows, by product name. */
    private function rows(?ForecastRun $run = null): Collection
    {
        $run ??= ForecastRun::latestSucceeded();
        if (! $run) {
            return collect();
        }

        // Product id => the supplier of the draft it is on.
        $drafted = SupplierOrderItem::whereHas('order', fn ($q) => $q->where('status', 'draft'))
            ->with('productUnit:id,product_id', 'order:id,supplier_id')->get()
            ->mapWithKeys(fn (SupplierOrderItem $item) => [$item->productUnit->product_id => $item->order->supplier_id]);

        // Product ids with goods received since the run's snapshots: they are taken as the run starts, not as it ends.
        $received = DB::table('purchase_receipts as r')
            ->join('purchase_receipt_items as i', 'i.purchase_receipt_id', '=', 'r.id')
            ->join('product_units as u', 'u.id', '=', 'i.product_unit_id')
            ->where('r.created_at', '>=', $run->started_at->toIso8601String())
            ->distinct()->pluck('u.product_id')->flip();

        return $run->results()->with('product.supplier', 'product.units')->get()
            ->map(fn (ForecastResult $r) => $this->row($r, $drafted->get($r->product_id), $received->has($r->product_id)))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /** @return array<string, mixed> */
    private function row(ForecastResult $r, ?int $draftSupplierId, bool $received): array
    {
        $weeks = array_map(fn ($w) => RestockReason::perWeek((float) $w), $r->forecast);

        $product = $r->product;
        $supplier = $product->supplier;
        $stock = $product->stock_on_hand;
        // The unit CreateSupplierOrders will order in, and the same default quantity.
        $unit = $product->units->firstWhere(...($product->purchase_unit_id ? ['id', $product->purchase_unit_id] : ['factor', 1]));
        $orderable = $supplier && ! $product->deactivated_at && ! $draftSupplierId && $r->suggested_quantity > 0;
        $moq = $supplier?->min_order_qty ?? 1;
        // ORD-3: ordered or received since the run was made, so the suggestion is met: nothing more unless the Owner steps up.
        $met = match (true) {
            $product->on_order > $r->on_order_snapshot => __('Ordered'),
            $received => __('Arrived'),
            default => null,
        };
        $packs = $this->packs[$r->product_id] ?? ($met ? 0 : max(intdiv((int) $r->suggested_quantity + $unit->factor - 1, $unit->factor), $moq));
        // D14: days left only where the product's own sales support a rate (RST-5).
        $days = $r->status === 'ok' && $r->weekly_rate > 0 ? (int) floor(max($stock, 0) * 7 / $r->weekly_rate) : null;

        return [
            'id' => $r->id,
            'productId' => $r->product_id,
            'hasSupplier' => $supplier !== null,
            'supplierId' => $product->supplier_id,
            'whatsapp' => $supplier?->whatsapp,
            'leadTime' => $supplier?->lead_time_days,
            'name' => $product->name,
            'orderable' => $orderable,
            'draftSupplierId' => $draftSupplierId,
            'met' => $met,
            'inactive' => $product->deactivated_at !== null,
            'stock' => $stock,
            'low' => $stock <= $product->low_stock_threshold,
            // A category average is not this product's own sales.
            'perDay' => $r->weekly_rate === null || $r->method === 'CATEGORY' ? '—' : number_format($r->weekly_rate / 7, 1, ',', '.'),
            'days' => $days,
            'why' => match (true) {
                $r->status === 'insufficient_data' => __('Not enough data'),
                $stock <= 0 => __('Stock is empty'),
                $days === null => '—',
                $days === 0 => __('Runs out today'),
                default => __('Runs out in about :days days', ['days' => angka($days)]),
            },
            'moq' => $moq,
            'packs' => $packs,
            'order' => angka($packs).' '.$unit->name.($unit->factor > 1 && $packs ? ' ('.angka($packs * $unit->factor).')' : ''),
            'estimate' => $packs * $unit->factor * $product->cost_price,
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
                count(array_unique($weeks)) === 1 => __('Predicted :rate/week', ['rate' => $weeks[0]]),
                default => __('Predicted per week: :weeks', ['weeks' => implode(' · ', $weeks)]),
            },
            // RST-2: the 4-week moving average is always shown.
            'baseline' => $r->baseline === [] ? __('No 4-week average yet') : __('4-week average :rate/week', ['rate' => RestockReason::perWeek((float) $r->baseline[0])]),
            'method' => match ($r->method) {
                null => null,
                'AVG' => __('Method: average of the weeks so far'),
                'CATEGORY' => __('Method: category average'),
                default => __('Method :method', ['method' => $r->method]),
            },
            'supplier' => $supplier?->name,
        ];
    }
}
