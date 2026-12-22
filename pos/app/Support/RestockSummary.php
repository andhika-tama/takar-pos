<?php

namespace App\Support;

use App\Models\ForecastResult;
use App\Models\ForecastRun;
use Illuminate\Database\Eloquent\Builder;

/** D4: the advice waiting in the latest successful forecast run, for the menu count and the home page. */
final class RestockSummary
{
    public static function count(): int
    {
        return self::query()->count();
    }

    /** cost is the suggested base units at each product's current base cost. @return array{count: int, cost: int} */
    public static function summary(): array
    {
        $row = self::query()->join('products as p', 'p.id', '=', 'forecast_results.product_id')
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(forecast_results.suggested_quantity * p.cost_price), 0) AS cost')
            ->toBase()->first();

        return ['count' => (int) $row->count, 'cost' => (int) $row->cost];
    }

    private static function query(): Builder
    {
        return ForecastResult::where('forecast_run_id', ForecastRun::succeeded()->select('id')->limit(1))
            ->where('suggested_quantity', '>', 0);
    }
}
