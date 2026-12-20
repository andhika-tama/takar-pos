<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** quantity is in the received unit (not base units); unit_cost is per that unit. */
#[Fillable(['product_unit_id', 'quantity', 'unit_factor', 'unit_cost'])]
class PurchaseReceiptItem extends Model
{
    public $timestamps = false;
}
