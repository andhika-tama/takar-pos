<?php

namespace App\Livewire\Sales;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ShopSetting;
use App\Models\User;
use App\Support\ClosingDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** SELL-7, REV-1: the Owner's sales, newest first, filtered by day range (shop time zone) and cashier. Starts on today. */
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public $cashier = '';

    /** '', 'tunai' or 'qris'; anything else filters nothing. */
    #[Url]
    public $method = '';

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function mount(): void
    {
        $today = now(ShopSetting::current()->time_zone)->toDateString();
        $this->from = $this->from ?: $today;
        $this->to = $this->to ?: $today;
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $timeZone = ShopSetting::current()->time_zone;
        // An empty or unreadable date leaves that end open; PostgreSQL has no year 0. Day edges are built in the shop zone.
        $day = fn (string $date) => $date >= '0001-01-01' && CarbonImmutable::canBeCreatedFromFormat($date, 'Y-m-d')
            ? CarbonImmutable::createFromFormat('!Y-m-d', $date, $timeZone) : null;
        $start = $day($this->from)?->toIso8601String(); // with the offset, so the DB session zone cannot shift it
        $end = $day($this->to)?->addDay()->toIso8601String();
        $byMethod = in_array($this->method, ['tunai', 'qris'], true);

        $filtered = Sale::query()
            ->when($start, fn ($query) => $query->where('sold_at', '>=', $start))
            ->when($end, fn ($query) => $query->where('sold_at', '<', $end))
            ->when($this->cashier !== '', fn ($query) => $query->where('cashier_id', (int) $this->cashier))
            ->when($byMethod, fn ($query) => $query->whereHas('payment', fn ($query) => $query->where('method', $this->method)));

        $sales = (clone $filtered)->with(['cashier:id,name', 'payment:id,sale_id,method', 'device:id,label'])
            ->withExists([
                'corrections as is_voided' => fn ($query) => $query->where('type', 'void'),
                'corrections as has_returns' => fn ($query) => $query->where('type', 'return'),
            ])
            ->withSum('items as item_count', 'quantity')
            ->withSum('corrections as refunded', 'refund_total')
            ->latest('sold_at')->latest('id')
            ->paginate(20);

        return view('livewire.sales.index', [
            'sales' => $sales,
            'summary' => $this->summary($filtered, ! $byMethod || ! ClosingDays::anyUncounted($day($this->from), $day($this->to))),
            'range' => $this->rangeLabel($day($this->from), $day($this->to), now($timeZone)->toDateString()),
            'singleDay' => $start && $end && $this->from === $this->to,
            'cashiers' => User::orderBy('name')->get(['id', 'name']),
            'timeZone' => $timeZone,
        ])->title(__('Sales'));
    }

    /**
     * D7: sales not voided and their omzet, net of returns and without tax (as SalesReport). The omzet of one payment
     * method gives the expected cash away, so it stays null while a day in the range waits for its count (CLOSE-2).
     *
     * @return array{count: int, omzet: ?int}
     */
    private function summary(Builder $filtered, bool $withOmzet): array
    {
        $kept = $filtered->whereDoesntHave('corrections', fn ($query) => $query->where('type', 'void'));
        if (! $withOmzet) {
            return ['count' => $kept->count(), 'omzet' => null];
        }
        $ids = (clone $kept)->select('id');
        $returned = DB::table('sale_correction_items as c')->join('sale_items as i', 'i.id', '=', 'c.sale_item_id')
            ->whereIn('i.sale_id', $ids)->sum('c.net_amount');

        return ['count' => $kept->count(), 'omzet' => (int) SaleItem::whereIn('sale_id', $ids)->sum('net_total') - (int) $returned];
    }

    private function rangeLabel(?CarbonImmutable $from, ?CarbonImmutable $to, string $today): string
    {
        $date = fn (CarbonImmutable $day) => $day->translatedFormat('j M Y');

        return match (true) {
            $from && $to => $from->equalTo($to)
                ? ($from->toDateString() === $today ? __('Today') : $date($from))
                : $date($from).' – '.$date($to),
            (bool) $from => __('From').' '.$date($from),
            (bool) $to => __('Until').' '.$date($to),
            default => __('All dates'),
        };
    }
}
