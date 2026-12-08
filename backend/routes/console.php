<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$refreshMinutes = max(1, min(59, (int) config('ai.recommendation_refresh_minutes', 3)));

Schedule::command('ai:refresh-recommendations')
    ->cron("*/{$refreshMinutes} * * * *")
    ->when(fn () => (bool) config('ai.enabled'))
    ->withoutOverlapping(10)
    ->runInBackground();
