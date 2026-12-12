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
