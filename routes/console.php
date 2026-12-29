<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// A work day is final 16 hours after it ends (the longest shift), so yesterday is final by
// 16:00 in the stores' clock. Each pass rebuilds the last seven final days, catching segments
// a browser sent late.
Schedule::command('usage:aggregate-daily')
    ->dailyAt('17:00')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer();

// Timed station visits (drive-thru permission): cut off the ones whose time is up. The browser
// leaves on its own at the deadline; this holds it for one that doesn't. It sweeps every 15 s
// itself (--minute), in the background: nothing here may be scheduled more often than once a
// minute, since a sub-minute task keeps schedule:run busy for its whole minute, and the workers'
// "schedule:run; sleep 60" loop then checks only every other minute (the daily aggregate above
// was never started from Dec 9 to Dec 18, 2026 that way).
Schedule::command('screens:end-visits --minute')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping()
    ->onOneServer();

// Media sent to many stores is copied after the upload's response; this finishes any copy run a
// deploy or crash stopped half-way.
Schedule::command('screens:media-broadcasts:resume')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Suspected-playback audio clips are kept 14 days (ScreenPlaybackFlag::CLIP_DAYS); the flags stay.
Schedule::command('usage:prune-playback-clips')
    ->dailyAt('04:30')
    ->timezone('America/New_York')
    ->withoutOverlapping()
    ->onOneServer();
