<?php

namespace App\Models;

use App\Observers\AuditObserver;
use Database\Factories\ShopSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** The single settings row (id 1). Rates are basis points; owner_whatsapp is 62… digits. */
#[Fillable([
    'business_name', 'address', 'time_zone', 'tax_enabled', 'tax_rate_bp', 'service_level', 'review_period_days',
    'min_margin_bp', 'default_opening_float', 'owner_whatsapp',
])]
#[ObservedBy(AuditObserver::class)]
class ShopSetting extends Model
{
    /** @use HasFactory<ShopSettingFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['tax_enabled' => 'boolean'];
    }

    public static function current(): self
    {
        if ($settings = static::find(1)) {
            return $settings;
        }

        $settings = (new static)->forceFill(['id' => 1, 'business_name' => config('app.name')]);
        $settings->save();

        return $settings->refresh(); // load the column defaults
    }
}
