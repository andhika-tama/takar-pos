<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ORD-1, ORD-3: a draft is editable; `ordered` is final. Made by CreateSupplierOrders, finished by MarkOrderOrdered. */
#[Fillable(['supplier_id', 'status', 'created_by'])]
class SupplierOrder extends Model
{
    protected function casts(): array
    {
        return ['ordered_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierOrderItem::class);
    }
}
