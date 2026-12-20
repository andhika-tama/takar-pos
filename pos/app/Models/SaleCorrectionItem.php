<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One corrected sale line: quantity in the sold unit, base_quantity put back in stock, the refund as net + tax. */
#[Fillable(['sale_correction_id', 'sale_item_id', 'quantity', 'base_quantity', 'net_amount', 'tax_amount'])]
class SaleCorrectionItem extends Model
{
    public $timestamps = false;

    public function correction(): BelongsTo
    {
        return $this->belongsTo(SaleCorrection::class, 'sale_correction_id');
    }

    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }
}
