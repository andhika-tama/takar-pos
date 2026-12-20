<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** D24: `counted` and `recorded_on_hand` are in base units; recorded_on_hand is the stock when `counted` last changed. */
#[Fillable(['stock_count_id', 'product_id', 'counted', 'recorded_on_hand', 'counted_at'])]
class StockCountLine extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['counted_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function difference(): int
    {
        return $this->counted - $this->recorded_on_hand;
    }
}
