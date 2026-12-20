<?php

use App\Jobs\RefreshForecasts;
use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// RST-6: nightly at 02:00 shop time. The zone is an Owner setting, so it is read when the scheduler ticks, not at boot.
Schedule::job(new RefreshForecasts)->hourly()
    ->when(fn () => CarbonImmutable::now(ShopSetting::current()->time_zone)->hour === 2);

// OPS-3, D17: nightly backup at 01:00 shop time, before the forecast refresh; takar:backup keeps the newest 14.
Schedule::command('takar:backup')->hourly()
    ->when(fn () => CarbonImmutable::now(ShopSetting::current()->time_zone)->hour === 1);
