<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One sale line as sold (SELL-6, UNIT-6): quantity in the sold unit, base_quantity and unit_cost in base units. */
#[Fillable([
    'product_id', 'product_unit_id', 'product_name', 'unit_name', 'unit_factor', 'quantity', 'base_quantity',
    'unit_price', 'price_source', 'unit_cost', 'manual_discount_type', 'manual_discount_value', 'item_discount',
    'promo_id', 'promo_name', 'transaction_discount_share', 'net_total', 'tax_share',
])]
class SaleItem extends Model
{
    public $timestamps = false;

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(SaleCorrectionItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
