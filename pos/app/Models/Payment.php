<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** How a sale was paid: tunai (change = tendered - total) or a confirmed qris. */
#[Fillable(['method', 'amount_tendered', 'change_amount', 'qris_confirmed', 'qris_reference'])]
class Payment extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['qris_confirmed' => 'boolean'];
    }
}
