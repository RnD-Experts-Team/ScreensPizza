<?php

namespace Tests\Feature;

use App\Http\Controllers\ScreenUsageController;
use App\Http\Controllers\StationLinkController;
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
 * The live counter's exact part (GET /usage/mine `settled`): the current shift counted by the
 * report's own code up to the moment everything has arrived, and the rounding of pushed times.
 */
class LiveSettledTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Station $station;
    private Station $other;
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        config(['livekit.facts_from' => '2026-12-01 00:00:00', 'livekit.verify_from' => '2026-11-01 00:00:00',
            'livekit.host' => 'wss://livekit.test', 'livekit.api_key' => 'key', 'livekit.api_secret' => str_repeat('s', 40)]);
        User::factory()->create(['id' => 42, 'name' => 'Maria Manager']);
        Store::create(['id' => 7, 'store_number' => '1001']);
        $this->station = Station::create(['store_id' => 7, 'name' => 'Make line', 'room_name' => 'make-line-1001', 'type' => Station::TYPE_STANDARD]);
        $this->other = Station::create(['store_id' => 7, 'name' => 'BOH', 'room_name' => 'boh-1001', 'type' => Station::TYPE_STANDARD]);

        // 10:00 in the stores' clock.
        $this->now = Carbon::parse('2026-12-10 15:00:00', 'UTC');
        Carbon::setTestNow($this->now);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A row from $fromMin to $toMin minutes around now. */
    private function row(string $kind, ?string $state, float $fromMin, float $toMin, string $surface = 'page', ?Station $station = null, int $talking = 0): void
    {
        ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => ($station ?? $this->station)->id, 'user_id' => 42,
            'user_name' => 'Maria Manager', 'kind' => $kind, 'state' => $state, 'surface' => $surface, 'talking_seconds' => $talking,
            'started_at' => $this->at($fromMin), 'ended_at' => $this->at($toMin),
        ]);
    }

    private function saw(string $kind, ?string $state, float $fromMin, float $toMin, ?Station $station = null): void
    {
        $this->row($kind, $state, $fromMin, $toMin, 'station', $station);
    }

    private function at(float $min): Carbon
    {
        return $this->now->copy()->addSeconds((int) round($min * 60));
    }

    private function witnessedAt(Station $station, ?float $min): void
    {
        Station::whereKey($station->id)->update(['last_witness_at' => $min === null ? null : $this->at($min)]);
    }

    /** The manager's latest push to store 7, as store() records it. */
    private function pushedAt(?float $min): void
    {
        DB::table('screen_usage_pushes')->where('user_id', 42)->delete();
        if ($min !== null) {
            DB::table('screen_usage_pushes')->insert(['user_id' => 42, 'store_id' => 7, 'pushed_at' => $this->at($min)]);
        }
    }

    /** `until` for push times at $min minutes: held back by the margin. */
    private function held(float $min): int
    {
        return $this->at($min)->subSeconds(ScreenUsageController::SETTLED_MARGIN_SECONDS)->getTimestampMs();
    }

    private function settled(): ?array
    {
        return $this->getJson('/api/usage/mine?'.http_build_query([
            'from' => $this->now->copy()->subDay()->toIso8601String(), 'to' => $this->now->copy()->addMinute()->toIso8601String(),
        ]), $this->headers())->assertOk()->json('settled');
    }

    /** ISO 8601 with milliseconds, as the browsers send it. */
    private function iso(Carbon $at): string
    {
        return $at->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public function test_station_and_manager_times_are_rounded_to_the_nearest_second(): void
    {
        $key = $this->postJson("/api/station-links/{$this->station->id}", [], $this->headers())->assertOk()->json('key');
        $device = str_repeat('a', 64);
        $this->postJson('/api/station-link/join', ['key' => $key, 'device' => $device])->assertOk();
        $t = $this->now->copy()->subMinutes(10);
        $seg = fn (string $kind, string $state, float $from, float $to) => ['id' => (string) Str::ulid(), 'kind' => $kind, 'state' => $state,
            'started_at' => $this->iso($t->copy()->addMilliseconds((int) ($from * 1000))), 'ended_at' => $this->iso($t->copy()->addMilliseconds((int) ($to * 1000)))];

        $this->postJson('/api/station-link/witness', ['key' => $key, 'device' => $device, 'sent_at' => $this->iso($this->now), 'segments' => [
            $seg('manager', '42', 0, 60),
            // 0.7 s of voice: flooring both ends made it 0 s; to the nearest second it is 1 s.
            $seg('talk', '42', 0.2, 0.9),
            // 1.2 s: flooring gave 1 s, rounding gives 2 s (5 to 7).
            $seg('talk', '42', 5.4, 6.6),
        ]])->assertNoContent();

        $talk = ScreenUsageSegment::where('kind', 'st_talk')->orderBy('started_at')->get();
        $this->assertSame([0, 5], $talk->map(fn ($r) => (int) $t->diffInSeconds($r->started_at))->all());
        $this->assertSame([1, 7], $talk->map(fn ($r) => (int) $t->diffInSeconds($r->ended_at))->all());

        // The manager's own segments the same way: 0.6 s to 10.4 s is 1 s to 10 s.
        $this->postJson('/api/1001/usage/segments', ['sent_at' => $this->iso($this->now), 'segments' => [[
            'id' => (string) Str::ulid(), 'room' => 'make-line-1001', 'kind' => 'camera', 'state' => 'visible', 'surface' => 'page',
            'started_at' => $this->iso($t->copy()->addMilliseconds(600)), 'ended_at' => $this->iso($t->copy()->addMilliseconds(10400)),
        ]]], $this->headers())->assertNoContent();

        $camera = ScreenUsageSegment::where('kind', 'camera')->sole();
        $this->assertSame(1, (int) $t->diffInSeconds($camera->started_at));
        $this->assertSame(10, (int) $t->diffInSeconds($camera->ended_at));
    }

    public function test_settled_is_null_without_a_shift(): void
    {
        $this->assertNull($this->settled());

        // The last connection ended 4 hours ago (SHIFT_GAP): that shift is over.
        $this->row('session', null, -300, -240);
        $this->pushedAt(-240);
        $this->assertNull($this->settled());

        // Back within the gap: on a shift again, the same one.
        $this->row('session', null, -60, 0);
        $this->pushedAt(0);
        $this->witnessedAt($this->station, 0);
        $this->assertSame($this->at(-300)->getTimestampMs(), $this->settled()['since']);
    }

    public function test_until_is_held_back_by_a_connected_station_that_has_not_pushed(): void
    {
        $this->row('session', null, -60, 0);
        $this->row('main', null, -60, 0);
        $this->row('camera', 'visible', -60, 0);
        $this->saw('st_online', null, -60, 0);
        $this->saw('st_video', 'receiving', -60, 0);

        // The station last pushed 3 minutes ago: nothing after that is final.
        $this->pushedAt(0);
        $this->witnessedAt($this->station, -3);
        $settled = $this->settled();
        $this->assertSame($this->at(-60)->getTimestampMs(), $settled['since']);
        $this->assertSame($this->held(-3), $settled['until']);
        $this->assertSame(57 * 60 - 5, $settled['totals']['present']);
        $this->assertSame(57 * 60 - 5, $settled['totals']['connected']);

        // A second station joined 4 minutes ago and has not pushed during it: held at its start,
        // not at its push from long before (its rows for this manager exist only while connected).
        $this->row('session', null, -4, 0, station: $this->other);
        $this->witnessedAt($this->other, -500);
        $this->assertSame($this->held(-4), $this->settled()['until']);
        // Never pushed at all: the same.
        $this->witnessedAt($this->other, null);
        $this->assertSame($this->held(-4), $this->settled()['until']);

        // That connection ended more than 2 minutes ago: it holds nothing back any more.
        ScreenUsageSegment::where('station_id', $this->other->id)->update(['ended_at' => $this->at(-2.5)]);
        $this->assertSame($this->held(-3), $this->settled()['until']);
    }

    public function test_a_station_that_is_down_does_not_freeze_the_counter(): void
    {
        $this->row('session', null, -60, 0);
        $this->row('main', null, -60, 0);
        $this->row('camera', 'visible', -60, 0);
        $this->saw('st_online', null, -60, 0);
        $this->saw('st_video', 'receiving', -60, 0);
        $this->pushedAt(0);
        $this->witnessedAt($this->station, 0);

        // Another station's tile has been open for the whole hour, and that station never pushed
        // (its PC is off): after SETTLE_SILENT_SECONDS it is not waited for.
        $this->row('session', null, -60, 0, station: $this->other);
        $this->witnessedAt($this->other, null);
        $settled = $this->settled();
        $this->assertSame($this->held(0), $settled['until']);
        $this->assertSame(60 * 60 - 5, $settled['totals']['present']);

        // It pushed long before this connection: the same.
        $this->witnessedAt($this->other, -500);
        $this->assertSame($this->held(0), $this->settled()['until']);

        // It pushed 4 minutes ago and went quiet: still waited for, until the limit.
        $this->witnessedAt($this->other, -4);
        $this->assertSame($this->held(-4), $this->settled()['until']);
        $this->witnessedAt($this->other, -ScreenUsageController::SETTLE_SILENT_SECONDS / 60);
        $this->assertSame($this->held(0), $this->settled()['until']);
    }

    public function test_until_is_held_back_by_the_users_own_last_push(): void
    {
        $this->row('session', null, -60, -1.5);
        $this->row('camera', 'visible', -60, -1.5);
        $this->pushedAt(-1.5);
        $this->witnessedAt($this->station, 0);

        $this->assertSame($this->held(-1.5), $this->settled()['until']);

        // Connected at a store this person has not pushed to: nothing after the shift's start is final.
        $this->pushedAt(null);
        $this->assertSame($this->at(-60)->getTimestampMs(), $this->settled()['until']);

        // Never later than the shift's latest connected moment (here 1.5 min ago), whatever a push says.
        $this->pushedAt(5);
        $this->witnessedAt($this->station, 5);
        $this->assertSame($this->at(-1.5)->getTimestampMs(), $this->settled()['until']);
        $this->assertSame(5, ScreenUsageController::SETTLED_MARGIN_SECONDS);
    }

    public function test_the_totals_are_the_reports_numbers_for_the_same_range(): void
    {
        // A shift from 08:00 to 09:30 in the stores' clock, with every kind of proven fault.
        $this->row('session', null, -120, -30);
        $this->row('main', null, -120, -30);
        $this->row('camera', 'visible', -120, -30);
        $this->row('mic', 'open', -120, -30, talking: 600);
        $this->saw('st_online', null, -120, -30);
        $this->saw('st_video', 'receiving', -120, -60);        // no video for the last 30 minutes
        $this->saw('st_talk', 'speaking', -110, -100);
        $this->saw('st_audio', 'silent', -105, -100);          // half of that voice unheard
        $this->saw('st_display', 'shown', -120, -50);
        $this->saw('st_display', 'hidden', -50, -40);
        $this->saw('st_display', 'shown', -40, -30);
        $this->saw('st_camera', 'off', -90, -85);              // camera switched off from the dashboard
        $this->pushedAt(0);
        $this->witnessedAt($this->station, 0);

        // Held at the shift's latest connected moment (30 min ago): nothing after it is final.
        $settled = $this->settled();
        $this->assertSame($this->at(-30)->getTimestampMs(), $settled['until']);

        $report = $this->getJson('/api/usage/report?'.http_build_query([
            'stores' => ['1001'], 'from' => '2026-12-10T05:00:00Z', 'to' => '2026-12-11T05:00:00Z', 'tz' => 'America/New_York',
        ]), $this->headers())->assertOk()->json('users.0');

        $this->assertSame([
            'connected' => $report['on_screen'],
            'present' => $report['present'],
            'talking' => $report['talking'],
            'present_blocked' => $report['present_blocked'],
            'talking_unheard' => $report['talking_unheard'],
            'present_controls_off' => $report['present_controls_off'],
        ], $settled['totals']);
        // Not a trivial match: every figure is there.
        $this->assertSame(90 * 60, $settled['totals']['connected']);
        $this->assertSame(300, $settled['totals']['talking']);
        $this->assertSame(300, $settled['totals']['talking_unheard']);
        $this->assertSame(30 * 60, $settled['totals']['present_blocked']);
        $this->assertSame(300, $settled['totals']['present_controls_off']);
        $this->assertSame(55 * 60, $settled['totals']['present']);

        // Cut at an earlier moment (here the manager's own last push, less the margin): only what came before it counts.
        $this->pushedAt(-75 + ScreenUsageController::SETTLED_MARGIN_SECONDS / 60);
        $settled = $this->settled();
        $this->assertSame($this->at(-75)->getTimestampMs(), $settled['until']);
        $this->assertSame(['connected' => 45 * 60, 'present' => 40 * 60, 'talking' => 300, 'present_blocked' => 0,
            'talking_unheard' => 300, 'present_controls_off' => 300], $settled['totals']);
    }

    /**
     * Why a station row older than `until` cannot arrive later: the page pushes its whole journal,
     * open segments ending at the push moment, and the mark is that moment on the clock its rows
     * are stored in, even from a PC whose clock is a little off (not corrected under 60 s) or far
     * off (corrected). Anything sent later was opened after it. A late, older push never moves it back.
     */
    public function test_a_station_push_marks_the_moment_on_the_clock_its_rows_are_stored_in(): void
    {
        $key = $this->postJson("/api/station-links/{$this->station->id}", [], $this->headers())->assertOk()->json('key');
        $device = str_repeat('a', 64);
        $this->postJson('/api/station-link/join', ['key' => $key, 'device' => $device])->assertOk();
        $push = function (Carbon $clock, ?string $id = null) use ($key, $device) {
            $id ??= (string) Str::ulid();
            $this->postJson('/api/station-link/witness', ['key' => $key, 'device' => $device, 'sent_at' => $this->iso($clock), 'segments' => [
                ['id' => $id, 'kind' => 'manager', 'state' => '42', 'started_at' => $this->iso($clock->copy()->subMinutes(5)), 'ended_at' => $this->iso($clock)],
            ]])->assertNoContent();

            return $id;
        };

        // The station's clock is 30.4 s slow: its open row and the mark end at the same moment.
        $id = $push($this->now->copy()->subMilliseconds(30400));
        $row = ScreenUsageSegment::findOrFail(strtolower($id));
        $this->assertTrue($row->ended_at->eq($this->station->fresh()->last_witness_at));
        $this->assertTrue($row->ended_at->eq($this->at(-0.5)));

        // An earlier push arriving late (under a minute: not taken for a wrong clock) does not move it back.
        $push($this->now->copy()->subSeconds(45));
        $this->assertTrue($this->station->fresh()->last_witness_at->eq($this->at(-0.5)));

        // A clock 2 hours fast is moved onto server time, rows and mark alike.
        $id = $push($this->now->copy()->addHours(2));
        $this->assertTrue(ScreenUsageSegment::findOrFail(strtolower($id))->ended_at->eq($this->now));
        $this->assertTrue($this->station->fresh()->last_witness_at->eq($this->now));
    }

    /**
     * The manager's side, the same way: the push time is `sent_at` on the clock the rows are
     * stored in (a PC 1-60 s slow is not corrected, and its rows and its push time are slow
     * alike), never moved back by a push that arrives late. `until` follows it, not updated_at.
     */
    public function test_a_manager_push_marks_the_moment_on_the_clock_its_rows_are_stored_in(): void
    {
        $id = (string) Str::ulid();
        $push = function (Carbon $clock, ?string $id = null) {
            $id ??= (string) Str::ulid();
            $this->postJson('/api/1001/usage/segments', ['sent_at' => $this->iso($clock), 'segments' => [[
                'id' => $id, 'room' => 'make-line-1001', 'kind' => 'session', 'state' => null, 'surface' => 'page',
                'started_at' => $this->iso($clock->copy()->subMinutes(30)), 'ended_at' => $this->iso($clock),
            ]]], $this->headers())->assertNoContent();

            return $id;
        };
        $mark = fn () => Carbon::parse(DB::table('screen_usage_pushes')->where(['user_id' => 42, 'store_id' => 7])->value('pushed_at'), 'UTC');

        // The PC's clock is 30.4 s slow: its open session and the push time end at the same moment.
        $id = $push($this->now->copy()->subMilliseconds(30400), $id);
        $row = ScreenUsageSegment::findOrFail(strtolower($id));
        $this->assertTrue($row->ended_at->eq($mark()));
        $this->assertTrue($row->ended_at->eq($this->at(-0.5)));
        // updated_at is the arrival (now); `until` is the push time, less the margin.
        $this->assertTrue($row->updated_at->eq($this->now));
        $this->witnessedAt($this->station, 0);
        $this->assertSame($this->held(-0.5), $this->settled()['until']);

        // An earlier push arriving late does not move it back.
        $push($this->now->copy()->subSeconds(45));
        $this->assertTrue($mark()->eq($this->at(-0.5)));

        // A clock 2 hours fast is moved onto server time, rows and push time alike.
        $id = $push($this->now->copy()->addHours(2));
        $this->assertTrue(ScreenUsageSegment::findOrFail(strtolower($id))->ended_at->eq($this->now));
        $this->assertTrue($mark()->eq($this->now));
    }

    /** A batch cut at the page's cap (120 in a keepalive, 500) may have left rows behind: the push time stays. */
    public function test_a_batch_cut_at_the_pages_cap_does_not_move_the_push_time(): void
    {
        $key = $this->postJson("/api/station-links/{$this->station->id}", [], $this->headers())->assertOk()->json('key');
        $device = str_repeat('a', 64);
        $this->postJson('/api/station-link/join', ['key' => $key, 'device' => $device])->assertOk();
        $rows = fn (int $n, Carbon $clock) => array_map(fn () => ['id' => (string) Str::ulid(), 'kind' => 'manager', 'state' => '42',
            'started_at' => $this->iso($clock->copy()->subMinute()), 'ended_at' => $this->iso($clock)], range(1, $n));
        $witness = fn (int $n, Carbon $clock) => $this->postJson('/api/station-link/witness', [
            'key' => $key, 'device' => $device, 'sent_at' => $this->iso($clock), 'segments' => $rows($n, $clock),
        ])->assertNoContent();
        $usage = fn (int $n, Carbon $clock) => $this->postJson('/api/1001/usage/segments', ['sent_at' => $this->iso($clock),
            'segments' => array_map(fn () => ['id' => (string) Str::ulid(), 'room' => 'make-line-1001', 'kind' => 'camera', 'state' => 'visible',
                'surface' => 'page', 'started_at' => $this->iso($clock->copy()->subMinute()), 'ended_at' => $this->iso($clock)], range(1, $n)),
        ], $this->headers())->assertNoContent();
        $mark = fn () => DB::table('screen_usage_pushes')->where(['user_id' => 42, 'store_id' => 7])->value('pushed_at');

        $witness(3, $this->at(-0.5));
        $usage(3, $this->at(-0.5));
        $this->assertTrue($this->station->fresh()->last_witness_at->eq($this->at(-0.5)));
        $this->assertTrue(Carbon::parse($mark(), 'UTC')->eq($this->at(-0.5)));

        foreach (StationLinkController::CAPPED_BATCH_SIZES as $cap) {
            $witness($cap, $this->at(-0.25));
            $usage($cap, $this->at(-0.25));
            $this->assertTrue($this->station->fresh()->last_witness_at->eq($this->at(-0.5)));
            $this->assertTrue(Carbon::parse($mark(), 'UTC')->eq($this->at(-0.5)));
        }

        // Any other size, even a big one, moves it on.
        $witness(121, $this->at(-0.25));
        $usage(121, $this->at(-0.25));
        $this->assertTrue($this->station->fresh()->last_witness_at->eq($this->at(-0.25)));
        $this->assertTrue(Carbon::parse($mark(), 'UTC')->eq($this->at(-0.25)));
    }

    public function test_a_push_held_up_in_a_busy_server_is_not_taken_for_a_wrong_clock(): void
    {
        // The page built its batch 67 s ago and the server only now handles it; the page's own
        // round-trip measure says its clock is right (offset 0), so nothing is shifted.
        $sent = $this->now->copy()->subSeconds(67);
        $row = fn (string $id) => [
            'id' => $id, 'room' => 'make-line-1001', 'kind' => 'camera', 'state' => 'visible', 'surface' => 'page',
            'started_at' => $this->iso($sent->copy()->subSeconds(30)), 'ended_at' => $this->iso($sent),
        ];
        $id = (string) Str::ulid();
        $this->postJson('/api/1001/usage/segments', ['sent_at' => $this->iso($sent), 'clock_offset_ms' => 0, 'segments' => [$row($id)]],
            $this->headers())->assertNoContent();
        $camera = ScreenUsageSegment::find(strtolower($id));
        $this->assertSame($sent->getTimestamp(), $camera->ended_at->getTimestamp());

        // Without the measure the arrival time is all there is: 67 s late reads as a clock 67 s behind.
        $other = (string) Str::ulid();
        $this->postJson('/api/1001/usage/segments', ['sent_at' => $this->iso($sent), 'segments' => [$row($other)]],
            $this->headers())->assertNoContent();
        $this->assertSame($sent->getTimestamp() + 67, ScreenUsageSegment::find(strtolower($other))->ended_at->getTimestamp());
    }

    public function test_a_measured_clock_offset_under_a_minute_is_corrected(): void
    {
        // Store 17, 2026-12-31: station PCs whose Windows time service was stopped ran 48 s behind.
        // The station page measures that itself, so its rows are moved onto the server's clock
        // (before, only an offset above 60 s was, and "video received" sat 48 s away from the face).
        $key = $this->postJson("/api/station-links/{$this->station->id}", [], $this->headers())->assertOk()->json('key');
        $device = str_repeat('a', 64);
        $this->postJson('/api/station-link/join', ['key' => $key, 'device' => $device])->assertOk();
        $true = $this->now->copy()->subMinutes(10);
        $stationClock = $true->copy()->subSeconds(48);
        $seg = fn (string $kind, string $state, int $from, int $to) => ['id' => (string) Str::ulid(), 'kind' => $kind, 'state' => $state,
            'started_at' => $this->iso($stationClock->copy()->addSeconds($from)), 'ended_at' => $this->iso($stationClock->copy()->addSeconds($to))];
        $this->postJson('/api/station-link/witness', ['key' => $key, 'device' => $device, 'sent_at' => $this->iso($this->now->copy()->subSeconds(48)),
            'clock_offset_ms' => 48_200, 'segments' => [$seg('manager', '42', 0, 120), $seg('video', '42', 10, 100)]])->assertNoContent();
        $video = ScreenUsageSegment::where('kind', 'st_video')->sole();
        $this->assertSame(10, (int) $true->diffInSeconds($video->started_at));
        $this->assertSame(100, (int) $true->diffInSeconds($video->ended_at));

        // The manager's page the same way, and a clock that is only a few seconds off is left alone.
        $row = fn (string $id, Carbon $end) => [
            'id' => $id, 'room' => 'make-line-1001', 'kind' => 'camera', 'state' => 'visible', 'surface' => 'page',
            'started_at' => $this->iso($end->copy()->subSeconds(30)), 'ended_at' => $this->iso($end),
        ];
        $end = $this->now->copy()->subMinutes(5);
        [$fast, $near] = [(string) Str::ulid(), (string) Str::ulid()];
        $this->postJson('/api/1001/usage/segments', ['sent_at' => $this->iso($this->now), 'clock_offset_ms' => -31_000, 'segments' => [$row($fast, $end)]],
            $this->headers())->assertNoContent();
        $this->assertSame($end->getTimestamp() - 31, ScreenUsageSegment::find(strtolower($fast))->ended_at->getTimestamp());
        $this->postJson('/api/1001/usage/segments', ['sent_at' => $this->iso($this->now), 'clock_offset_ms' => 3_400, 'segments' => [$row($near, $end)]],
            $this->headers())->assertNoContent();
        $this->assertSame($end->getTimestamp(), ScreenUsageSegment::find(strtolower($near))->ended_at->getTimestamp());
    }
}
