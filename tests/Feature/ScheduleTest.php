<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The workers run the scheduler as "schedule:run; sleep 60". A task scheduled more often than
 * once a minute keeps schedule:run busy for its whole minute, and that loop then checks only
 * every other minute: usage:aggregate-daily (due at one minute a day) was never started from
 * Dec 9 to Dec 18, 2026.
 */
class ScheduleTest extends TestCase
{
    /** @return list<Event> */
    private function events(): array
    {
        $this->artisan('schedule:list')->assertSuccessful();

        return app(Schedule::class)->events();
    }

    public function test_nothing_is_scheduled_more_often_than_once_a_minute(): void
    {
        foreach ($this->events() as $event) {
            $this->assertFalse($event->isRepeatable(), "{$event->command} repeats within the minute");
        }
    }

    public function test_the_visit_sweep_runs_every_minute_in_the_background(): void
    {
        $sweep = collect($this->events())->first(fn (Event $e) => str_contains($e->command, 'screens:end-visits --minute'));

        $this->assertNotNull($sweep);
        $this->assertSame('* * * * *', $sweep->expression);
        $this->assertTrue($sweep->runInBackground);
    }

    public function test_the_daily_aggregate_is_due_at_17_00_new_york_only(): void
    {
        $aggregate = collect($this->events())->first(fn (Event $e) => str_contains($e->command, 'usage:aggregate-daily'));

        Carbon::setTestNow(Carbon::parse('2026-12-18 17:00:00', 'America/New_York'));
        $this->assertTrue($aggregate->isDue($this->app));
        Carbon::setTestNow(Carbon::parse('2026-12-18 17:01:00', 'America/New_York'));
        $this->assertFalse($aggregate->isDue($this->app));
    }
}
