<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Polling fallback for webhooks that never arrive and submit jobs that were lost.
Schedule::command('pixelforge:reconcile')->everyMinute()->withoutOverlapping();
