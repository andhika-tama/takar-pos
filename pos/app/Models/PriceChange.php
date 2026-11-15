<?php

namespace App\Models;

use Database\Factories\PriceChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** D21: a unit's whole price list at effective_at. The price at time t is the latest row with effective_at <= t. */
#[Fillable(['product_unit_id', 'sell_price', 'tiers', 'effective_at'])]
class PriceChange extends Model
{
    /** @use HasFactory<PriceChangeFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP'; // keep microseconds: two changes in one second must still order

    protected function casts(): array
    {
        return ['tiers' => 'array', 'effective_at' => 'datetime'];
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }
}
