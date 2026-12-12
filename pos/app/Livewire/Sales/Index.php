<?php

namespace App\Livewire\Sales;

use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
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
        // An unreadable date leaves that end of the range open.
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $this->from, $timeZone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $this->to, $timeZone);

        $sales = Sale::with(['cashier:id,name', 'payment:id,sale_id,method'])
            ->withExists([
                'corrections as is_voided' => fn ($query) => $query->where('type', 'void'),
                'corrections as has_returns' => fn ($query) => $query->where('type', 'return'),
            ])
            ->when($start, fn ($query) => $query->where('sold_at', '>=', $start))
            ->when($end, fn ($query) => $query->where('sold_at', '<', $end->addDay()))
            ->when($this->cashier !== '', fn ($query) => $query->where('cashier_id', (int) $this->cashier))
            ->latest('sold_at')->latest('id')
            ->paginate(20);

        return view('livewire.sales.index', [
            'sales' => $sales,
            'cashiers' => User::orderBy('name')->get(['id', 'name']),
            'timeZone' => $timeZone,
        ])->title(__('Sales'));
    }
}
