<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Plan D14: one RefreshForecasts run, running -> succeeded or failed. */
#[Fillable(['status', 'started_at', 'finished_at', 'error'])]
class ForecastRun extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function results(): HasMany
    {
        return $this->hasMany(ForecastResult::class);
    }

    /** RST-6: what the restock page shows, even after later runs failed. */
    public static function latestSucceeded(): ?self
    {
        return static::where('status', 'succeeded')->latest('finished_at')->latest('id')->first();
    }
}
