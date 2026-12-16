<?php

namespace Tests\Feature;

use App\Models\ScreenUsageSegment;
use App\Models\Station;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The report reuses a work day's numbers (livekit.report_cache_seconds) instead of reading every
 * row again on each load, and the station rows of a range come from whole cached days.
 */
class ReportCacheTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAuthServer();
        User::factory()->create(['id' => 42, 'name' => 'Maria Manager']);
        Store::create(['id' => 7, 'store_number' => '1001']);
        $this->station = Station::create(['store_id' => 7, 'name' => 'Make line', 'room_name' => 'make-line-1001', 'type' => Station::TYPE_STANDARD]);
        config(['livekit.facts_from' => '2026-12-01 00:00:00', 'livekit.verify_from' => '2026-11-01 00:00:00', 'livekit.strict_from' => null]);
        Carbon::setTestNow(Carbon::parse('2026-12-16 20:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(string $kind, ?string $state, string $from, string $to, string $surface = 'page'): void
    {
        ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 42,
            'user_name' => 'Maria Manager', 'kind' => $kind, 'state' => $state, 'surface' => $surface, 'talking_seconds' => 0,
            'started_at' => Carbon::parse($from, 'UTC'), 'ended_at' => Carbon::parse($to, 'UTC'),
        ]);
    }

    private function report(): array
    {
        $q = http_build_query(['stores' => ['1001'], 'from' => '2026-12-16T00:00:00Z', 'to' => '2026-12-17T00:00:00Z', 'tz' => 'UTC']);

        return $this->getJson('/api/usage/report?'.$q, $this->headers())->assertOk()->json();
    }

    public function test_a_day_is_read_once_and_reused_while_the_cache_lasts(): void
    {
        config(['livekit.report_cache_seconds' => 60]);
        $this->row('session', null, '2026-12-16 15:00:00', '2026-12-16 16:00:00');
        $this->row('st_online', null, '2026-12-16 15:00:00', '2026-12-16 16:00:00', 'station');
        $first = $this->report();
        $this->assertSame(3600, $first['users'][0]['on_screen']);

        // A later row is not seen until the cache runs out: the same answer, without reading again.
        $this->row('session', null, '2026-12-16 17:00:00', '2026-12-16 18:00:00');
        $this->assertSame(3600, $this->report()['users'][0]['on_screen']);

        Carbon::setTestNow(Carbon::parse('2026-12-16 20:02:00', 'UTC'));
        $this->assertSame(7200, $this->report()['users'][0]['on_screen']);
    }

    public function test_station_rows_from_cached_days_are_the_same_as_read_whole(): void
    {
        $this->row('session', null, '2026-12-16 15:00:00', '2026-12-16 16:00:00');
        $this->row('st_online', null, '2026-12-16 15:00:00', '2026-12-16 16:00:00', 'station');
        $this->row('st_display', 'shown', '2026-12-16 15:00:00', '2026-12-16 15:30:00', 'station');
        $uncached = $this->report()['screens'];

        config(['livekit.report_cache_seconds' => 60]);
        $this->assertSame($uncached, $this->report()['screens']);
        $this->assertSame($uncached, $this->report()['screens']);
    }
}
