<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled tasks (Decision 8 retention; brief §19 ops)
*/

// Purge expired media-tmp files (Decision 12; spec: media-handling retention).
Schedule::command('media:cleanup')->hourly();

// Keep failed-job retention bounded (Decision 8 failed-job retention).
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('queue:prune-batches --hours=48')->daily();

// Nightly reminder for inactive users (spec: nightly-reminder).
Schedule::command('reminder:nightly')->dailyAt('22:00')->timezone('Asia/Tehran');
