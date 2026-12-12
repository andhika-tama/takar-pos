<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product's restock advice from a run. Quantities are base units; the snapshots are what it was computed from. */
#[Fillable([
    'product_id', 'status', 'demand_class', 'method', 'forecast', 'baseline', 'weekly_rate', 'demand_deviation', 'safety_stock',
    'reorder_point', 'target_level', 'suggested_quantity', 'on_hand_snapshot', 'on_order_snapshot', 'lead_time_snapshot',
    'pack_size_snapshot', 'purchase_unit_name', 'base_unit_name',
])]
class ForecastResult extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'forecast' => 'array',
            'baseline' => 'array',
            'weekly_rate' => 'float',
            'demand_deviation' => 'float',
            'safety_stock' => 'float',
            'reorder_point' => 'float',
            'target_level' => 'float',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(ForecastRun::class, 'forecast_run_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
