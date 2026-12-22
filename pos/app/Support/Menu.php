<?php

namespace App\Support;

use App\Models\ForecastResult;
use App\Models\ForecastRun;
use App\Models\RejectedSync;
use App\Models\StockGap;
use App\Models\SupplierOrder;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * REDESIGN.md section 6, in one place: the Owner's destinations, their tabs, routes and counts. The side menu, the bottom
 * menu, the Lainnya sheet and x-page-head read it. A count of zero is null, so nothing shows.
 */
final class Menu
{
    /**
     * Empty for anyone but the Owner. `routes` holds the route name patterns of every page under the destination.
     *
     * @return array<string, array{label: string, icon: string, route: string, routes: list<string>, count: ?int, tabs: list<array{label: string, route: string, query: array<string, string>, count: ?int}>}>
     */
    public static function for(?User $user): array
    {
        if (! $user || ! Gate::forUser($user)->allows('owner')) {
            return [];
        }

        // Once per request. Not once(): that memo outlives the request wherever one process serves several.
        if (! request()->attributes->has(self::class)) {
            request()->attributes->set(self::class, self::destinations());
        }

        return request()->attributes->get(self::class);
    }

    private static function destinations(): array
    {
        $rejected = RejectedSync::openCount() ?: null;
        $advice = ForecastResult::where('forecast_run_id', ForecastRun::succeeded()->select('id')->limit(1))
            ->where('suggested_quantity', '>', 0)->count() ?: null;
        $tab = fn (string $label, string $route, ?int $count = null, array $query = []) => compact('label', 'route', 'query', 'count');
        $destination = fn (string $label, string $icon, string $route, array $routes, array $tabs = [], ?int $count = null) => compact('label', 'icon', 'route', 'routes', 'count', 'tabs');

        return [
            'home' => $destination(__('Home'), 'house', 'home', ['home']),
            'sales' => $destination(__('Sales'), 'receipt', 'sales.index', ['sales.index', 'sales.rejected', 'sales.show', 'closing'], [
                $tab(__('History'), 'sales.index'),
                $tab(__('Rejected sales'), 'sales.rejected', $rejected),
                $tab(__('Day closing'), 'closing'),
            ], $rejected),
            'stock' => $destination(__('Stock'), 'package', 'products', ['products', 'categories', 'stock.*'], [
                $tab(__('Products'), 'products'),
                $tab(__('Goods received'), 'stock.receipts'),
                $tab(__('Adjustments'), 'stock.adjustments'),
                $tab(__('Stock count'), 'stock.counts'),
                $tab(__('Gaps'), 'stock.gaps', StockGap::openCount() ?: null),
                $tab(__('History'), 'stock.movements'),
                $tab(__('Categories'), 'categories'),
            ]),
            'restock' => $destination(__('Restock'), 'truck', 'restock', ['restock', 'restock.orders', 'suppliers'], [
                $tab(__('Restock advice'), 'restock', $advice),
                $tab(__('Orders'), 'restock.orders', SupplierOrder::where('status', 'draft')->count() ?: null),
                $tab(__('Suppliers'), 'suppliers'),
                $tab(__('Slow movers'), 'restock', SlowMovers::query()->count() ?: null, ['tab' => 'jarang-laku']),
            ]),
            'promos' => $destination(__('Promos'), 'tag', 'promos', ['promos']),
            'reports' => $destination(__('Reports'), 'chart-column', 'reports.omzet', ['reports.*'], [
                $tab(__('Omzet and profit'), 'reports.omzet'),
                $tab(__('Products'), 'reports.omzet', query: ['tab' => 'produk']),
                $tab(__('Busy hours'), 'reports.omzet', query: ['tab' => 'jam']),
            ]),
            'settings' => $destination(__('Settings'), 'settings-2', 'settings', ['settings', 'staff', 'data'], [
                $tab(__('Shop'), 'settings'),
                $tab(__('Staff'), 'staff'),
                $tab(__('Data & backups'), 'data'),
            ]),
        ];
    }
}
