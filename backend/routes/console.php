<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('publishers:prepare-payouts')->dailyAt('00:10')->timezone('UTC')->withoutOverlapping();

Schedule::command('publishers:maintain-allowances')->everyMinute()->withoutOverlapping();
Schedule::command('publishers:promote')->hourly()->withoutOverlapping();
