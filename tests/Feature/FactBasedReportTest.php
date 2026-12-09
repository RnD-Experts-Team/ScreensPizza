<?php

namespace Tests\Feature;

use App\Models\ScreenUsageSegment;
use App\Models\Station;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The fact-based rules (livekit.facts_from): only a fault a station proved takes time away, and
 * talking is the manager's voice the stations heard arriving. Earlier time keeps the old rules.
 */
class FactBasedReportTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Station $station;
    private Station $other;
    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        User::factory()->create(['id' => 42, 'name' => 'Maria Manager']);
        Store::create(['id' => 7, 'store_number' => '1001']);
        $this->station = Station::create(['store_id' => 7, 'name' => 'Make line', 'room_name' => 'make-line-1001', 'type' => Station::TYPE_STANDARD]);
        $this->other = Station::create(['store_id' => 7, 'name' => 'BOH', 'room_name' => 'boh-1001', 'type' => Station::TYPE_STANDARD]);

        // The day under test is wholly on the fact side, unless a test moves the cut-over, and
        // the two-way verification is on: its "unconfirmed" must not take anything from it.
        $this->t0 = Carbon::parse('2026-12-02 15:00:00', 'UTC');
        config(['livekit.facts_from' => '2026-12-01 00:00:00', 'livekit.verify_from' => '2026-11-01 00:00:00']);
    }

    private function row(string $kind, ?string $state, int $fromMin, int $toMin, int $talking = 0, string $surface = 'page', ?Station $station = null): void
    {
        ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => ($station ?? $this->station)->id, 'user_id' => 42,
            'user_name' => 'Maria Manager', 'kind' => $kind, 'state' => $state, 'surface' => $surface, 'talking_seconds' => $talking,
            'started_at' => $this->t0->copy()->addMinutes($fromMin), 'ended_at' => $this->t0->copy()->addMinutes($toMin),
        ]);
    }

    private function saw(string $kind, ?string $state, int $fromMin, int $toMin, ?Station $station = null): void
    {
        $this->row($kind, $state, $fromMin, $toMin, 0, 'station', $station);
    }

    /** The manager: connected with the station in the main tile, a face and an open mic for the hour. */
    private function manager(int $talking = 1200): void
    {
        $this->row('session', null, 0, 60);
        $this->row('main', null, 0, 60);
        $this->row('camera', 'visible', 0, 60);
        $this->row('mic', 'open', 0, 60, $talking);
    }

    private function query(): string
    {
        return http_build_query(['stores' => ['1001'], 'from' => '2026-12-02T00:00:00Z', 'to' => '2026-12-03T12:00:00Z', 'tz' => 'UTC']);
    }

    private function report(): array
    {
        return $this->getJson('/api/usage/report?'.$this->query(), $this->headers())->assertOk()->json();
    }

    public function test_talking_is_the_voice_the_station_heard_minus_its_silent_speaker(): void
    {
        $this->manager();
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 0, 60);
        // Voice arriving for minutes 0-10 and 20-30; the speaker proven silent for 25-30.
        $this->saw('st_talk', 'speaking', 0, 10);
        $this->saw('st_talk', 'speaking', 20, 30);
        $this->saw('st_audio', 'silent', 25, 30);

        $user = $this->report()['users'][0];
        // The manager's own 1200 s do not count where the station reported: 15 minutes did.
        $this->assertSame(15 * 60, $user['talking']);
        $this->assertSame(5 * 60, $user['talking_unheard']);
        $this->assertSame(0, $user['talking_unconfirmed']);
        $this->assertSame(3600, $user['present']);
        $this->assertSame(0, $user['present_blocked']);
        $this->assertSame(0, $user['present_unconfirmed']);
    }

    public function test_where_the_station_sent_nothing_the_managers_own_talking_counts_and_nothing_is_taken(): void
    {
        $this->manager(1200);

        $user = $this->report()['users'][0];
        $this->assertSame(1200, $user['talking']);
        $this->assertSame(3600, $user['present']);
        $this->assertSame(0, $user['present_unconfirmed']);
        $this->assertSame(0, $user['present_blocked']);
        $this->assertSame(0, $user['talking_unconfirmed']);
        $this->assertSame(0, $user['talking_unheard']);
    }

    public function test_the_managers_talking_fills_in_only_the_time_the_station_did_not_report(): void
    {
        // 1200 s said over the hour, 20 s a minute. The station reported 0-30 and heard 5 minutes.
        $this->manager(1200);
        $this->saw('st_online', null, 0, 30);
        $this->saw('st_video', 'receiving', 0, 30);
        $this->saw('st_talk', 'speaking', 0, 5);

        $this->assertSame(300 + 600, $this->report()['users'][0]['talking']);
    }

    public function test_talk_to_all_heard_at_two_stations_counts_once(): void
    {
        $this->row('session', null, 0, 60);
        $this->row('session', null, 0, 60, 0, 'page', $this->other);
        $this->row('main', null, 0, 60);
        $this->row('camera', 'visible', 0, 60);
        $this->row('talk_all', null, 0, 10);
        $this->row('mic', 'open', 0, 60, 600);
        $this->row('mic', 'open', 0, 60, 600, 'page', $this->other);
        foreach ([$this->station, $this->other] as $station) {
            $this->saw('st_online', null, 0, 60, $station);
            $this->saw('st_video', 'receiving', 0, 60, $station);
            $this->saw('st_talk', 'speaking', 0, 10, $station);
        }

        $report = $this->report();
        $this->assertSame(600, $report['users'][0]['talking']);
        $this->assertSame(600, $report['stores'][0]['talking']);
        $this->assertSame(600, $report['totals']['talking']);
        $screen = collect($report['screens'])->firstWhere('station_id', $this->other->id);
        $this->assertSame(600, $screen['talk']);
    }

    public function test_present_loses_only_what_the_main_tile_station_proved(): void
    {
        $this->manager(0);
        $this->saw('st_online', null, 0, 60);
        // Page hidden for 10-20; the manager's video arrives only until minute 40.
        $this->saw('st_display', 'hidden', 10, 20);
        $this->saw('st_video', 'receiving', 0, 40);
        // Another station, not in the main tile, proves nothing about this time.
        $this->saw('st_online', null, 0, 60, $this->other);

        $report = $this->report();
        $user = $report['users'][0];
        $this->assertSame(30 * 60, $user['present']);
        $this->assertSame(30 * 60, $user['present_blocked']);
        $this->assertSame(0, $user['present_unconfirmed']);
        $this->assertSame(30 * 60, $user['away']);
        $this->assertSame(30 * 60, $report['camera']['blocked']);
        $screen = collect($report['screens'])->firstWhere('station_id', $this->station->id);
        $this->assertSame(40 * 60, $screen['video']);
        $this->assertSame(30 * 60, $screen['present']);
    }

    public function test_a_station_still_on_the_old_page_takes_nothing_away(): void
    {
        // Online all hour, but no st_video or st_talk from this station all day: the old page.
        $this->manager(1200);
        $this->saw('st_online', null, 0, 60);

        $user = $this->report()['users'][0];
        $this->assertSame(3600, $user['present']);
        $this->assertSame(0, $user['present_blocked']);
        $this->assertSame(1200, $user['talking']);

        $boots = $this->getJson('/api/usage/boots-on-the-ground?'.$this->query(), $this->headers())->assertOk()->json();
        $this->assertSame(3600, $boots['totals']['present']);
        $this->assertSame(1200, $boots['totals']['talking']);
    }

    public function test_a_station_that_reported_facts_that_day_proves_missing_video(): void
    {
        User::factory()->create(['id' => 43, 'name' => 'Omar Manager']);
        $other = fn (Carbon $at) => ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 43, 'user_name' => 'Omar Manager',
            'kind' => 'st_video', 'state' => 'receiving', 'surface' => 'station', 'talking_seconds' => 0,
            'started_at' => $at, 'ended_at' => $at->copy()->addMinutes(5),
        ]);
        $this->manager(1200);
        $this->saw('st_online', null, 0, 60);

        // Another manager's video arrived there the day before: not this day, still the old way.
        $other(Carbon::parse('2026-12-01 18:00:00', 'UTC'));
        $this->assertSame(3600, $this->report()['users'][0]['present']);

        // Earlier the same day (in the stores' clock): the station runs the new page, so no
        // video for this manager is a proven fault, and no voice arrived.
        $other(Carbon::parse('2026-12-02 13:00:00', 'UTC'));
        $user = $this->report()['users'][0];
        $this->assertSame(0, $user['present']);
        $this->assertSame(3600, $user['present_blocked']);
        $this->assertSame(0, $user['talking']);
    }

    public function test_every_consumer_counts_the_same(): void
    {
        $this->manager(1200);
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 0, 40);
        $this->saw('st_talk', 'speaking', 0, 10);
        $this->saw('st_talk', 'speaking', 45, 50);
        $this->saw('st_audio', 'silent', 45, 50);
        // Present 40 min (no video 40-60), talking 10 min, 5 min unheard.

        $report = $this->report();
        $this->assertSame(40 * 60, $report['users'][0]['present']);
        $this->assertSame(600, $report['users'][0]['talking']);
        $this->assertSame(600, $report['days'][0]['talking']);

        // Boots on the Ground, the daily aggregate, and the exports read through the same rules.
        $boots = $this->getJson('/api/usage/boots-on-the-ground?'.$this->query(), $this->headers())->assertOk()->json();
        $this->assertSame(40 * 60, $boots['totals']['present']);
        $this->assertSame(600, $boots['totals']['talking']);
        $this->assertSame(600, $boots['managers'][0]['stations'][0]['talking']);

        config(['services.x_secret_key' => 'excel-secret']);
        $daily = $this->withHeader('X-Secret-Key', 'excel-secret')->getJson('/api/usage/export/daily?date=2026-12-02&stores=1001')->assertOk()->json('managers.0');
        $this->assertEquals(0.67, $daily['present_hours']);
        $this->assertEquals(0.17, $daily['talking_hours']);

        $this->artisan('usage:aggregate-daily', ['--start' => '2026-12-02', '--end' => '2026-12-02'])->assertSuccessful();
        $stored = DB::table('screen_usage_daily')->where('user_id', 42)->get();
        $this->assertSame(40 * 60, (int) $stored->sum('present'));
        $this->assertSame(20 * 60, (int) $stored->sum('present_blocked'));
        $this->assertSame(600, (int) $stored->sum('talking'));
        $this->assertSame(300, (int) $stored->sum('talking_unheard'));
        $this->assertSame(0, (int) $stored->sum('present_unconfirmed'));

        // The stored day reads back the same.
        $again = $this->report();
        $this->assertSame(40 * 60, $again['users'][0]['present']);
        $this->assertSame(600, $again['users'][0]['talking']);
    }

    public function test_time_before_facts_from_keeps_the_old_rules_exactly(): void
    {
        // A rich hour, counted with the cut-over after it and with no cut-over at all: identical.
        $this->manager(1200);
        $this->row('tab', 'hidden', 30, 50);
        $this->row('share', 'link', 5, 15);
        $this->saw('st_online', null, 10, 50);
        $this->saw('st_display', 'shown', 10, 30);
        $this->saw('st_display', 'hidden', 30, 50);
        $this->saw('st_audio', 'heard', 10, 20);
        $this->saw('st_audio', 'silent', 20, 50);
        $this->saw('st_video', 'receiving', 10, 20);
        $this->saw('st_talk', 'speaking', 10, 40);
        $this->saw('st_mic', 'off', 12, 18);

        config(['livekit.facts_from' => '2026-12-05 00:00:00']);
        $later = $this->report();
        config(['services.x_secret_key' => 'excel-secret']);
        $csvLater = $this->withHeader('X-Secret-Key', 'excel-secret')->get('/api/usage/export/stations?start_date=2026-12-02&end_date=2026-12-02&stores=1001')->streamedContent();

        config(['livekit.facts_from' => null]);
        $never = $this->report();
        $csvNever = $this->withHeader('X-Secret-Key', 'excel-secret')->get('/api/usage/export/stations?start_date=2026-12-02&end_date=2026-12-02&stores=1001')->streamedContent();

        $this->assertSame($never, $later);
        $this->assertSame($csvNever, $csvLater);
        // And those are the old numbers: unconfirmed and unheard still taken away.
        $this->assertSame(20 * 60, $never['users'][0]['present_unconfirmed']);
        $this->assertGreaterThan(0, $never['users'][0]['talking_unheard']);
    }

    public function test_a_day_across_the_cut_over_is_split_there(): void
    {
        config(['livekit.verify_from' => null, 'livekit.facts_from' => '2026-12-02 15:30:00']);
        // 1200 s said over the hour; the speaker heard all along; voice arriving 40-45 only.
        $this->manager(1200);
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 0, 45);
        $this->saw('st_audio', 'heard', 0, 60);
        $this->saw('st_talk', 'speaking', 40, 45);

        $user = $this->report()['users'][0];
        // Old rules for 0-30 (half the 1200 s, heard), the voice that arrived after it.
        $this->assertSame(600 + 300, $user['talking']);
        // No video 45-60 only counts on the fact side; before it nothing was missing.
        $this->assertSame(45 * 60, $user['present']);
        $this->assertSame(15 * 60, $user['present_blocked']);
    }

    public function test_the_station_reports_each_managers_voice_and_video(): void
    {
        $key = str_repeat('k', 48);
        $device = str_repeat('a', 64);
        Station::whereKey($this->station->id)->update(['link_hash' => hash('sha256', $key), 'device_hash' => hash('sha256', $device), 'device_bound_at' => now()]);
        $t = now()->subHour()->startOfMinute();
        $seg = fn (string $kind, ?string $state, int $from, int $to, ?string $id = null) => [
            'id' => $id ?? (string) Str::ulid(), 'kind' => $kind, 'state' => $state,
            'started_at' => $t->copy()->addMinutes($from)->toIso8601String(), 'ended_at' => $t->copy()->addMinutes($to)->toIso8601String(),
        ];
        $talk = (string) Str::ulid();
        $send = fn (array $segments) => $this->postJson('/api/station-link/witness', [
            'key' => $key, 'device' => $device, 'sent_at' => now()->toIso8601String(), 'segments' => $segments,
        ]);

        $send([
            $seg('manager', '42', 0, 30),
            $seg('talk', '42', 5, 10, $talk),
            $seg('video', '42', 0, 30),
            $seg('talk', '999', 5, 10),     // not a user here
            $seg('video', 'abc', 0, 30),    // not a user id
        ])->assertNoContent();
        $send([$seg('screen', '42', 0, 5)])->assertUnprocessable();

        $rows = ScreenUsageSegment::orderBy('kind')->get();
        $this->assertSame(['st_online', 'st_talk', 'st_video'], $rows->pluck('kind')->all());
        $this->assertSame([null, 'speaking', 'receiving'], $rows->pluck('state')->all());
        $this->assertTrue($rows->every(fn ($r) => (int) $r->user_id === 42 && $r->surface === 'station' && (int) $r->station_id === $this->station->id));

        // A still-open burst re-sent later grows the same row.
        $send([$seg('talk', '42', 5, 12, $talk)])->assertNoContent();
        $row = ScreenUsageSegment::where('kind', 'st_talk')->sole();
        $this->assertSame(420, (int) $row->started_at->diffInSeconds($row->ended_at));
    }

    public function test_the_live_view_gets_the_cut_over(): void
    {
        $mine = $this->getJson('/api/usage/mine?'.http_build_query(['from' => now()->subDay()->toIso8601String(), 'to' => now()->toIso8601String()]), $this->headers())
            ->assertOk()->json();
        $this->assertSame(Carbon::parse('2026-12-01 00:00:00', 'UTC')->getTimestampMs(), $mine['facts_from']);
    }

    public function test_the_live_view_gets_the_days_each_station_reported_facts(): void
    {
        // The station in the main tile ran the new page that day (another manager's video
        // arrived there); BOH is online for her too but never reported a fact.
        User::factory()->create(['id' => 43, 'name' => 'Omar Manager']);
        ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 43, 'user_name' => 'Omar Manager',
            'kind' => 'st_video', 'state' => 'receiving', 'surface' => 'station', 'talking_seconds' => 0,
            'started_at' => Carbon::parse('2026-12-02 13:00:00', 'UTC'), 'ended_at' => Carbon::parse('2026-12-02 13:05:00', 'UTC'),
        ]);
        $this->manager(0);
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_online', null, 0, 60, $this->other);

        $days = $this->getJson('/api/usage/mine?'.http_build_query(['from' => '2026-12-02T00:00:00Z', 'to' => '2026-12-03T00:00:00Z']), $this->headers())
            ->assertOk()->json('reporting_days');

        // The whole day in the stores' clock (New York, UTC-5 in December), in ms.
        $this->assertSame([(string) $this->station->id => [[
            Carbon::parse('2026-12-02 05:00:00', 'UTC')->getTimestampMs(),
            Carbon::parse('2026-12-03 05:00:00', 'UTC')->getTimestampMs(),
        ]]], $days);

        // With nothing in the answer it is an empty object, not a list.
        $this->assertStringContainsString('"reporting_days":{}', $this->getJson('/api/usage/mine?'.http_build_query(['from' => '2026-11-01T00:00:00Z', 'to' => '2026-11-02T00:00:00Z']), $this->headers())->getContent());
    }
}
