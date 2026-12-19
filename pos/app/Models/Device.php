<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A till (browser) that registered itself. The id is a uuid made on the device. */
#[Fillable(['id', 'user_id', 'label', 'last_seen_at'])]
class Device extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }
}
