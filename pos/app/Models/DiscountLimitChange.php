<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** PROMO-7: one change of the maximum manual discount (basis points), in force from effective_at. Rows are only added. */
#[Fillable(['limit_bp', 'effective_at', 'created_by'])]
class DiscountLimitChange extends Model
{
    // Keep the offset and microseconds, as Promo does (and compare with them: a bound Carbon loses the microseconds).
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected function casts(): array
    {
        return ['effective_at' => 'immutable_datetime'];
    }

    /** The change in force at $t, or null when none had started. */
    public static function at(CarbonInterface $t): ?self
    {
        return static::where('effective_at', '<=', $t->format('Y-m-d H:i:s.uP'))->orderByDesc('effective_at')->orderByDesc('id')->first();
    }
}
