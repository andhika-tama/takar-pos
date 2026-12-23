<?php

namespace App\Support;

use App\Models\ForecastResult;
use App\Models\ForecastRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * D4: the advice in the latest successful forecast run and what of it Belanja still asks the Owner about. The restock
 * page draws its rows from rows(); the menu count and the home page count asked().
 */
final class RestockSummary
{
    /** ORD-3: ordered or received since the run was made, so the suggestion is met. */
    private const MET = "CASE WHEN p.on_order > forecast_results.on_order_snapshot THEN 'ordered' WHEN received.product_id IS NOT NULL THEN 'arrived' END";

    private const FACTOR = 'COALESCE(u.factor, 1)';

    /** The suggestion in whole purchase units, at least the supplier's minimum: what an untouched row orders. */
    private const PACKS = 'GREATEST((COALESCE(forecast_results.suggested_quantity, 0)::bigint + '.self::FACTOR.' - 1) / '.self::FACTOR.', COALESCE(s.min_order_qty, 1))';

    public static function count(): int
    {
        return self::asked()->count();
    }

    /** cost is what Belanja estimates for the same rows untouched. @return array{count: int, cost: int} */
    public static function summary(): array
    {
        $row = self::asked()
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(('.self::PACKS.')::bigint * '.self::FACTOR.' * p.cost_price), 0) AS cost')
            ->toBase()->first();

        return ['count' => (int) $row->count, 'cost' => (int) $row->cost];
    }

    /** A run's results, each with draft_supplier_id, met ('ordered', 'arrived' or null) and default_packs. */
    public static function rows(int $runId): Builder
    {
        return self::query($runId)->select('forecast_results.*', 'drafted.supplier_id as draft_supplier_id')
            ->selectRaw(self::MET.' AS met, '.self::PACKS.' AS default_packs');
    }

    /**
     * Something to order that is not on a draft, ordered, received or deactivated. A product without a supplier counts:
     * the Owner is still asked to choose one.
     */
    private static function asked(): Builder
    {
        return self::query(ForecastRun::succeeded()->select('id')->limit(1))
            ->where('forecast_results.suggested_quantity', '>', 0)
            ->where('forecast_results.status', '<>', 'missing_lead_time')
            ->whereNull('p.deactivated_at')
            ->whereNull('drafted.product_id')
            ->whereRaw('('.self::MET.') IS NULL');
    }

    /** $run is a run id, or a query selecting one. */
    private static function query(mixed $run): Builder
    {
        $drafted = DB::table('supplier_order_items as i')
            ->join('supplier_orders as o', 'o.id', '=', 'i.supplier_order_id')
            ->join('product_units as du', 'du.id', '=', 'i.product_unit_id')
            ->where('o.status', 'draft')
            ->groupBy('du.product_id')
            ->selectRaw('du.product_id, MAX(o.supplier_id) AS supplier_id');

        // Goods received since the run's snapshots: they are taken as the run starts, not as it ends.
        $received = DB::table('purchase_receipts as r')
            ->join('purchase_receipt_items as i', 'i.purchase_receipt_id', '=', 'r.id')
            ->join('product_units as ru', 'ru.id', '=', 'i.product_unit_id')
            ->where('r.created_at', '>=', ForecastRun::query()->select('started_at')->where('id', $run))
            ->distinct()->select('ru.product_id');

        return ForecastResult::query()
            ->where('forecast_results.forecast_run_id', $run)
            ->join('products as p', 'p.id', '=', 'forecast_results.product_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'p.supplier_id')
            // The unit CreateSupplierOrders orders in: the purchase unit, or the base unit when none is named.
            ->leftJoin('product_units as u', fn ($join) => $join->on('u.product_id', '=', 'p.id')
                ->whereRaw('CASE WHEN p.purchase_unit_id IS NULL THEN u.factor = 1 ELSE u.id = p.purchase_unit_id END'))
            ->leftJoinSub($drafted, 'drafted', 'drafted.product_id', '=', 'p.id')
            ->leftJoinSub($received, 'received', 'received.product_id', '=', 'p.id');
    }
}
