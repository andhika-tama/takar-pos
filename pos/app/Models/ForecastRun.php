<?php

namespace App\Models;

use App\Jobs\RefreshForecasts;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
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

    /** Runs left `running` longer than the job may live: killed before they could record a failure. */
    public static function stale(): Builder
    {
        return static::where('status', 'running')->where('started_at', '<', now()->subSeconds(RefreshForecasts::TIMEOUT));
    }

    public function isStale(): bool
    {
        return $this->status === 'running' && $this->started_at->lt(now()->subSeconds(RefreshForecasts::TIMEOUT));
    }

    /** RST-6: what the restock page shows, even after later runs failed. */
    public static function latestSucceeded(): ?self
    {
        return static::succeeded()->first();
    }

    /** Succeeded runs, newest first. */
    public static function succeeded(): Builder
    {
        return static::where('status', 'succeeded')->latest('finished_at')->latest('id');
    }
}
