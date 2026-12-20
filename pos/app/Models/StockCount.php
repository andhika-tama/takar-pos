<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** OPN-1, OPN-3: a stok opname for one category or the whole shop (category_id null). One is open at a time. */
#[Fillable(['category_id', 'status', 'started_by'])]
class StockCount extends Model
{
    protected function casts(): array
    {
        return ['finished_at' => 'datetime'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class);
    }
}
