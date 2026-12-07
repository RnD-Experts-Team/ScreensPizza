<?php

namespace Tests\Feature;

use App\Models\ScreenControlEvent;
use App\Models\ScreenUsageSegment;
use App\Models\Station;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

class StationLinkTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Station $station;
    private string $device;
    private string $phone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        config(['livekit.host' => 'wss://livekit.test', 'livekit.api_key' => 'key', 'livekit.api_secret' => str_repeat('s', 40)]);

        User::factory()->create(['id' => 42, 'name' => 'Maria Manager']);
        Store::create(['id' => 7, 'store_number' => '1001']);
        $this->station = Station::create(['store_id' => 7, 'name' => 'Make line', 'room_name' => 'make-line-1001', 'type' => Station::TYPE_STANDARD]);
        $this->device = str_repeat('a', 64);
        $this->phone = str_repeat('b', 64);
    }

    private function makeLink(): string
    {
        return $this->postJson("/api/station-links/{$this->station->id}", [], $this->headers())->assertOk()->json('key');
    }

    private function join(string $key, string $device, array $info = [])
    {
        return $this->postJson('/api/station-link/join', ['key' => $key, 'device' => $device, 'info' => $info]);
    }

    public function test_the_first_device_binds_the_link_and_gets_a_session(): void
    {
        $key = $this->makeLink();

        $this->join($key, $this->device, ['ua' => 'Edge', 'screen_w' => 1920])
            ->assertOk()
            ->assertJsonPath('room', 'make-line-1001')
            ->assertJsonPath('station.id', $this->station->id)
            ->assertJsonStructure(['token', 'server_url', 'media']);

        $station = $this->station->fresh();
        $this->assertNotNull($station->device_bound_at);
        $this->assertSame('Edge', $station->device_info['ua']);
        // Only hashes are stored.
        $this->assertNotSame($key, $station->link_hash);
        $this->assertSame(hash('sha256', $key), $station->link_hash);

        // The same device keeps working.
        $this->join($key, $this->device)->assertOk();
    }

    public function test_another_device_is_refused_and_counted(): void
    {
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();

        $this->join($key, $this->phone, ['ua' => 'Android', 'mobile' => true])
            ->assertStatus(423)->assertJsonPath('error', 'device_mismatch');

        $station = $this->station->fresh();
        $this->assertSame(1, $station->rejected_joins);
        $this->assertTrue($station->last_rejected_info['mobile']);
        $this->assertNotNull($station->last_rejected_at);
    }

    public function test_an_unknown_link_is_not_found(): void
    {
        $this->join(str_repeat('f', 48), $this->device)->assertNotFound()->assertJsonPath('error', 'unknown_link');
    }

    public function test_replacing_the_link_kills_the_old_one_and_frees_the_device(): void
    {
        $old = $this->makeLink();
        $this->join($old, $this->device)->assertOk();

        $new = $this->makeLink();
        $this->join($old, $this->device)->assertNotFound();
        $this->join($new, $this->phone)->assertOk();
    }

    public function test_reset_device_lets_a_new_device_take_the_same_link(): void
    {
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();

        $this->postJson("/api/station-links/{$this->station->id}/reset-device", [], $this->headers())->assertNoContent();

        $this->join($key, $this->phone)->assertOk();
        $this->join($key, $this->device)->assertStatus(423);
    }

    public function test_link_management_needs_a_token_the_auth_server_accepts(): void
    {
        $this->postJson("/api/station-links/{$this->station->id}")->assertUnauthorized();

        $this->tokenAuthorized = false;
        $this->postJson("/api/station-links/{$this->station->id}", [], $this->headers())->assertForbidden();
        $this->getJson('/api/station-links?store=1001', $this->headers())->assertForbidden();
    }

    public function test_the_link_status_lists_the_store_and_never_the_secrets(): void
    {
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();

        $response = $this->getJson('/api/station-links?store=1001', $this->headers())->assertOk();
        $row = collect($response->json('stations'))->firstWhere('id', $this->station->id);
        $this->assertTrue($row['has_link']);
        $this->assertNotNull($row['device_bound_at']);
        $this->assertStringNotContainsString(hash('sha256', $key), $response->getContent());

        // The public station list does not leak them either.
        $public = $this->getJson('/api/1001/stations')->assertOk()->getContent();
        $this->assertStringNotContainsString('link_hash', $public);
        $this->assertStringNotContainsString('device_hash', $public);
    }

    public function test_password_sign_in_can_be_turned_off(): void
    {
        Store::whereKey(7)->first()->update(['station_password' => 'secret']);

        $this->postJson("/api/1001/tokens/stations/{$this->station->id}", ['password' => 'secret'])->assertOk();

        config(['livekit.station_password_login' => false]);
        $this->postJson("/api/1001/tokens/stations/{$this->station->id}", ['password' => 'secret'])->assertForbidden();
    }

    private function witness(string $key, string $device, array $segments)
    {
        return $this->postJson('/api/station-link/witness', [
            'key' => $key, 'device' => $device, 'sent_at' => now()->toIso8601String(), 'segments' => $segments,
        ]);
    }

    private function seg(string $kind, ?string $state, Carbon $from, Carbon $to, ?string $id = null): array
    {
        return ['id' => $id ?? (string) Str::ulid(), 'kind' => $kind, 'state' => $state,
            'started_at' => $from->toIso8601String(), 'ended_at' => $to->toIso8601String()];
    }

    public function test_station_rows_go_into_the_usage_table_under_the_connected_manager(): void
    {
        User::factory()->create(['id' => 43, 'name' => 'Omar Manager']);
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();
        $t = now()->subHour()->startOfMinute();
        $shown = (string) Str::ulid();

        // Page shown for 30 min. Maria (42) is connected for minutes 0-10, Omar (43) for 20-30,
        // nobody for 10-20, and user 999 is not a user here.
        $this->witness($key, $this->device, [
            $this->seg('display', 'shown', $t, $t->copy()->addMinutes(30), $shown),
            $this->seg('manager', '42', $t, $t->copy()->addMinutes(10)),
            $this->seg('manager', '43', $t->copy()->addMinutes(20), $t->copy()->addMinutes(30)),
            $this->seg('manager', '999', $t, $t->copy()->addMinutes(30)),
            $this->seg('display', 'sideways', $t, $t->copy()->addMinutes(5)),                  // not a state
            $this->seg('audio', 'heard', now()->subDays(30), now()->subDays(30)->addMinute()), // too old
        ])->assertNoContent();

        $rows = ScreenUsageSegment::orderBy('user_id')->orderBy('kind')->get();
        $this->assertSame(['st_display', 'st_online', 'st_display', 'st_online'], $rows->pluck('kind')->all());
        $this->assertSame([42, 42, 43, 43], $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $this->assertTrue($rows->every(fn ($r) => $r->surface === 'station' && (int) $r->station_id === $this->station->id));
        $this->assertSame('Maria Manager', $rows[0]->user_name);
        // Each manager's row is cut to the time they were connected.
        $this->assertSame(600, (int) $rows[0]->started_at->diffInSeconds($rows[0]->ended_at));
        $this->assertTrue($rows[2]->started_at->eq($t->copy()->addMinutes(20)));

        // The still-open segments are re-sent later: the same rows grow, none is added. Maria's
        // segment was delivered and is gone from the batch, yet her row stays as it was.
        $this->witness($key, $this->device, [
            $this->seg('display', 'shown', $t, $t->copy()->addMinutes(40), $shown),
            $this->seg('manager', '43', $t->copy()->addMinutes(20), $t->copy()->addMinutes(40), $rows[3]->id),
        ])->assertNoContent();

        $this->assertSame(4, ScreenUsageSegment::count());
        $omar = ScreenUsageSegment::where('user_id', 43)->where('kind', 'st_display')->sole();
        $this->assertSame(1200, (int) $omar->started_at->diffInSeconds($omar->ended_at));
        $maria = ScreenUsageSegment::where('user_id', 42)->where('kind', 'st_display')->sole();
        $this->assertSame(600, (int) $maria->started_at->diffInSeconds($maria->ended_at));
    }

    public function test_witness_from_another_device_is_refused(): void
    {
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();

        $this->witness($key, $this->phone, [$this->seg('manager', '42', now()->subMinutes(10), now()->subMinutes(5))])->assertForbidden();
        $this->assertSame(0, ScreenUsageSegment::count());
        $this->assertSame(1, $this->station->fresh()->rejected_joins);
    }

    public function test_a_manager_cannot_write_station_rows_or_see_them_as_their_own(): void
    {
        $segment = fn (array $o) => array_merge([
            'id' => (string) Str::ulid(), 'room' => 'make-line-1001', 'kind' => 'camera', 'state' => 'visible', 'surface' => 'page',
            'started_at' => now()->subMinutes(10)->toIso8601String(), 'ended_at' => now()->subMinutes(5)->toIso8601String(),
        ], $o);

        $this->postJson('/api/1001/usage/segments', ['segments' => [$segment(['kind' => 'st_display', 'state' => 'shown'])]], $this->headers())
            ->assertUnprocessable();
        $this->postJson('/api/1001/usage/segments', ['segments' => [$segment(['surface' => 'station'])]], $this->headers())
            ->assertUnprocessable();
        $this->assertSame(0, ScreenUsageSegment::count());

        // A station row cannot be overwritten through the manager's endpoint either.
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();
        $id = (string) Str::ulid();
        $this->witness($key, $this->device, [$this->seg('manager', '42', now()->subMinutes(10), now()->subMinutes(5), $id)])->assertNoContent();
        $this->postJson('/api/1001/usage/segments', ['segments' => [$segment(['id' => $id, 'kind' => 'session', 'state' => null, 'ended_at' => now()->toIso8601String()])]], $this->headers())
            ->assertNoContent();
        $kept = ScreenUsageSegment::sole();
        $this->assertSame('st_online', $kept->kind);
        $this->assertSame(300, (int) $kept->started_at->diffInSeconds($kept->ended_at));

        // Their live view gets what the station reported about them, read-only and marked as the station's.
        $mine = $this->getJson('/api/usage/mine?'.http_build_query(['from' => now()->subDay()->toIso8601String(), 'to' => now()->toIso8601String()]), $this->headers())
            ->assertOk()->json('segments');
        $this->assertCount(1, $mine);
        $this->assertSame('station', $mine[0]['surface']);
        $this->assertSame('st_online', $mine[0]['kind']);
        $this->assertSame($this->station->id, $mine[0]['station_id']);
    }

    public function test_from_verify_from_on_only_time_a_station_confirmed_counts(): void
    {
        config(['livekit.verify_from' => '2026-11-30 15:30:00']);
        // The manager: on screen with a face and talking for the whole hour (1200 s said).
        $t0 = Carbon::parse('2026-11-30 15:00:00', 'UTC');
        $row = fn (string $kind, ?string $state, int $fromMin, int $toMin, int $talking = 0, string $surface = 'page') => ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 42, 'user_name' => 'Maria Manager',
            'kind' => $kind, 'state' => $state, 'surface' => $surface, 'talking_seconds' => $talking,
            'started_at' => $t0->copy()->addMinutes($fromMin), 'ended_at' => $t0->copy()->addMinutes($toMin),
        ]);
        $row('session', null, 0, 60);
        $row('main', null, 0, 60);
        $row('camera', 'visible', 0, 60);
        $row('mic', 'open', 0, 60, 1200);
        // The station saw her only from minute 40 to 50, page on screen, speaker not proven either way.
        $row('st_online', null, 40, 50, 0, 'station');
        $row('st_display', 'shown', 40, 50, 0, 'station');

        $query = http_build_query(['stores' => ['1001'], 'from' => '2026-11-30T00:00:00Z', 'to' => '2026-12-01T12:00:00Z', 'tz' => 'UTC']);
        $user = $this->getJson('/api/usage/report?'.$query, $this->headers())->assertOk()->json('users.0');

        // Before 15:30 the old rule: 30 min present without a station. After it only 40-50 counts.
        $this->assertSame(40 * 60, $user['present']);
        $this->assertSame(20 * 60, $user['present_unconfirmed']);
        $this->assertSame(0, $user['present_blocked']);
        // Talking: 1200 s over 60 min, 20 s a minute; minutes 30-40 and 50-60 are unconfirmed.
        $this->assertSame(800, $user['talking']);
        $this->assertSame(400, $user['talking_unconfirmed']);

        // The stored daily aggregate and Boots on the Ground count it the same way.
        $this->artisan('usage:aggregate-daily', ['--start' => '2026-11-30', '--end' => '2026-11-30'])->assertSuccessful();
        $daily = \Illuminate\Support\Facades\DB::table('screen_usage_daily')->where('user_id', 42)->get();
        $this->assertSame(40 * 60, (int) $daily->sum('present'));
        $this->assertSame(20 * 60, (int) $daily->sum('present_unconfirmed'));
        $this->assertSame(800, (int) $daily->sum('talking'));
        $this->assertSame(400, (int) $daily->sum('talking_unconfirmed'));
        $boots = $this->getJson('/api/usage/boots-on-the-ground?'.$query, $this->headers())->assertOk()->json();
        $this->assertSame(40 * 60, (int) round($boots['totals']['present']));
        $this->assertSame(800, (int) round($boots['totals']['talking']));
    }

    public function test_without_verify_from_nothing_is_taken_off_for_a_missing_station(): void
    {
        config(['livekit.verify_from' => null]);
        $t0 = Carbon::parse('2026-11-30 15:00:00', 'UTC');
        foreach ([['session', null, 0], ['main', null, 0], ['camera', 'visible', 0], ['mic', 'open', 600]] as [$kind, $state, $talking]) {
            ScreenUsageSegment::create([
                'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 42, 'user_name' => 'Maria Manager',
                'kind' => $kind, 'state' => $state, 'surface' => 'page', 'talking_seconds' => $talking,
                'started_at' => $t0, 'ended_at' => $t0->copy()->addHour(),
            ]);
        }
        $query = http_build_query(['stores' => ['1001'], 'from' => '2026-11-30T00:00:00Z', 'to' => '2026-12-01T12:00:00Z', 'tz' => 'UTC']);
        $user = $this->getJson('/api/usage/report?'.$query, $this->headers())->assertOk()->json('users.0');
        $this->assertSame(3600, $user['present']);
        $this->assertSame(0, $user['present_unconfirmed']);
        $this->assertSame(600, $user['talking']);
    }

    public function test_the_report_checks_a_manager_against_the_station(): void
    {
        // The manager: on screen and a face for 40 of 60 min, talking 20 of them, tab hidden for 20.
        $t0 = Carbon::parse('2026-11-30 15:00:00', 'UTC');
        $row = fn (string $kind, ?string $state, int $fromMin, int $toMin, int $talking = 0, string $surface = 'page') => ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 42, 'user_name' => 'Maria Manager',
            'kind' => $kind, 'state' => $state, 'surface' => $surface, 'talking_seconds' => $talking,
            'started_at' => $t0->copy()->addMinutes($fromMin), 'ended_at' => $t0->copy()->addMinutes($toMin),
        ]);
        $row('session', null, 0, 60);
        $row('main', null, 0, 60);
        $row('camera', 'visible', 0, 40);
        $row('camera', 'unverified', 40, 60);
        $row('mic', 'open', 0, 60, 1200);
        $row('tab', 'hidden', 30, 50);
        $row('device', 'virtual', 0, 5);
        $row('liveness', 'static', 15, 30);

        // The station, while she was connected: page shown for the first 30 min, then covered;
        // speaker heard for 15 min, then silent.
        $saw = fn (string $kind, ?string $state, int $fromMin, int $toMin) => $row($kind, $state, $fromMin, $toMin, 0, 'station');
        $saw('st_online', null, 0, 60);
        $saw('st_display', 'shown', 0, 30);
        $saw('st_display', 'hidden', 30, 60);
        $saw('st_audio', 'heard', 0, 15);
        $saw('st_audio', 'silent', 15, 60);

        $query = http_build_query(['stores' => ['1001'], 'from' => '2026-11-30T00:00:00Z', 'to' => '2026-12-01T12:00:00Z', 'tz' => 'UTC']);
        $report = $this->getJson('/api/usage/report?'.$query, $this->headers())->assertOk()->json();

        // Present is a face on camera that the station did not report as blocked.
        $user = $report['users'][0];
        $this->assertSame(30 * 60, $user['present']);
        $this->assertSame(30 * 60, $user['present_delivered']);
        $this->assertSame(10 * 60, $user['present_blocked']);
        $this->assertSame(30 * 60, $user['away']);
        $this->assertSame(20 * 60, $user['unverified']);
        $this->assertSame(0, $user['present_tab_hidden']);       // hidden 30-50, present only until 30
        $this->assertSame(5 * 60, $user['virtual_cam']);
        $this->assertSame(15 * 60, $user['static_face']);
        // Talking is what the station's speaker let through: a quarter of the hour.
        $this->assertSame(300, $user['talking']);
        $this->assertSame(300, $user['talking_heard']);
        $this->assertSame(900, $user['talking_unheard']);
        $this->assertSame(20 * 60, $report['camera']['unverified']);
        $this->assertSame(10 * 60, $report['camera']['blocked']);
        $this->assertSame(30 * 60, $report['totals']['present']);
        $this->assertSame(30 * 60, $report['stores'][0]['present']);
        $this->assertSame(300, $report['stores'][0]['talking']);

        $screen = collect($report['screens'])->firstWhere('station_id', $this->station->id);
        $this->assertSame(3600, $screen['online']);
        $this->assertSame(1800, $screen['shown']);
        $this->assertSame(1800, $screen['hidden']);
        $this->assertSame(900, $screen['heard']);
        $this->assertSame(2700, $screen['silent']);
        // The screen's own present / talking (the manager's time while it was in the main tile).
        $this->assertSame(30 * 60, $screen['present']);
        $this->assertSame(300, $screen['talking']);

        // Boots on the Ground reads the same net numbers.
        $boots = $this->getJson('/api/usage/boots-on-the-ground?'.$query, $this->headers())->assertOk()->json();
        $this->assertSame(30 * 60, (int) round($boots['totals']['present']));
        $this->assertSame(300, (int) round($boots['totals']['talking']));
    }

    public function test_the_daily_aggregate_and_the_csv_carry_blocked_and_unheard(): void
    {
        $t0 = Carbon::parse('2026-11-20 15:00:00', 'UTC');
        $row = fn (string $kind, ?string $state, int $fromMin, int $toMin, int $talking = 0, string $surface = 'page') => ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 42, 'user_name' => 'Maria Manager',
            'kind' => $kind, 'state' => $state, 'surface' => $surface, 'talking_seconds' => $talking,
            'started_at' => $t0->copy()->addMinutes($fromMin), 'ended_at' => $t0->copy()->addMinutes($toMin),
        ]);
        $row('session', null, 0, 60);
        $row('main', null, 0, 60);
        $row('camera', 'visible', 0, 60);
        $row('mic', 'open', 0, 60, 1200);
        $row('st_display', 'hidden', 45, 60, 0, 'station');
        $row('st_audio', 'silent', 30, 60, 0, 'station');

        $this->artisan('usage:aggregate-daily', ['--start' => '2026-11-20', '--end' => '2026-11-20'])->assertSuccessful();

        $daily = \Illuminate\Support\Facades\DB::table('screen_usage_daily')->where('work_date', '2026-11-20')->sole();
        $this->assertSame(45 * 60, (int) $daily->present);
        $this->assertSame(15 * 60, (int) $daily->present_blocked);
        $this->assertSame(600, (int) $daily->talking);
        $this->assertSame(600, (int) $daily->talking_unheard);

    }

    public function test_usage_segments_from_long_ago_are_not_accepted(): void
    {
        $this->postJson('/api/1001/usage/segments', ['segments' => [[
            'id' => (string) Str::ulid(), 'room' => 'make-line-1001', 'kind' => 'camera', 'state' => 'visible', 'surface' => 'page',
            'started_at' => now()->subDays(20)->toIso8601String(), 'ended_at' => now()->subDays(20)->addHour()->toIso8601String(),
        ], [
            'id' => (string) Str::ulid(), 'room' => 'make-line-1001', 'kind' => 'tab', 'state' => 'hidden', 'surface' => 'page',
            'started_at' => now()->subMinutes(10)->toIso8601String(), 'ended_at' => now()->subMinutes(5)->toIso8601String(),
        ]]], $this->headers())->assertNoContent();

        $this->assertSame('tab', ScreenUsageSegment::sole()->kind);
    }

    public function test_station_controls_and_shares_are_logged_and_counted(): void
    {
        $t = now()->subHour()->startOfMinute();
        $control = fn (string $id, string $action, ?string $value) => [
            'id' => $id, 'room' => 'make-line-1001', 'kind' => 'control', 'state' => null, 'surface' => 'page',
            'action' => $action, 'value' => $value,
            'started_at' => $t->copy()->addMinutes(5)->toIso8601String(), 'ended_at' => $t->copy()->addMinutes(5)->toIso8601String(),
        ];
        $micOff = (string) Str::ulid();
        $share = [
            'id' => (string) Str::ulid(), 'room' => 'make-line-1001', 'kind' => 'share', 'state' => 'link', 'surface' => 'page',
            'started_at' => $t->copy()->addMinutes(10)->toIso8601String(), 'ended_at' => $t->copy()->addMinutes(20)->toIso8601String(),
        ];
        // Shares count inside the manager's connected time (her shift), like everything else.
        $session = array_merge($share, ['id' => (string) Str::ulid(), 'kind' => 'session', 'state' => null,
            'started_at' => $t->toIso8601String(), 'ended_at' => $t->copy()->addMinutes(30)->toIso8601String()]);
        $this->postJson('/api/1001/usage/segments', ['segments' => [$control($micOff, 'station_mic', 'off'), $share, $session]], $this->headers())
            ->assertNoContent();
        // A re-send changes nothing; an unknown action is refused.
        $this->postJson('/api/1001/usage/segments', ['segments' => [$control($micOff, 'station_mic', 'on')]], $this->headers())
            ->assertNoContent();
        $this->postJson('/api/1001/usage/segments', ['segments' => [$control((string) Str::ulid(), 'reboot', null)]], $this->headers())
            ->assertUnprocessable();

        $event = ScreenControlEvent::sole();
        $this->assertSame('station_mic', $event->action);
        $this->assertSame('off', $event->value);
        $this->assertSame($this->station->id, $event->station_id);
        // Control rows are a log, never usage segments.
        $this->assertEqualsCanonicalizing(['share', 'session'], ScreenUsageSegment::pluck('kind')->all());

        $range = ['stores' => ['1001'], 'from' => $t->copy()->subHour()->toIso8601String(), 'to' => now()->toIso8601String()];
        $timeline = $this->getJson('/api/usage/timeline?'.http_build_query($range + ['user_id' => $event->user_id]), $this->headers())
            ->assertOk()->json();
        $this->assertSame('station_mic', $timeline['controls'][0]['action']);
        $this->assertSame('Make line', $timeline['controls'][0]['station']);

        $user = $this->getJson('/api/usage/report?'.http_build_query($range + ['tz' => 'UTC']), $this->headers())->assertOk()->json('users.0');
        $this->assertSame(600, $user['sharing']);

        // The station reports its camera switched off by a manager, filed under the connected manager.
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();
        $this->witness($key, $this->device, [
            $this->seg('manager', '42', $t, $t->copy()->addMinutes(30)),
            $this->seg('camera', 'off', $t->copy()->addMinutes(5), $t->copy()->addMinutes(15)),
        ])->assertNoContent();
        $this->assertSame(1, ScreenUsageSegment::where('kind', 'st_camera')->where('state', 'off')->count());
    }

    public function test_present_while_the_watched_station_had_its_camera_or_mic_switched_off_does_not_count(): void
    {
        config(['livekit.verify_from' => null]);
        $t0 = Carbon::parse('2026-11-30 15:00:00', 'UTC');
        $row = fn (string $kind, ?string $state, int $fromMin, int $toMin, string $surface = 'page') => ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 42, 'user_name' => 'Maria Manager',
            'kind' => $kind, 'state' => $state, 'surface' => $surface, 'talking_seconds' => 0,
            'started_at' => $t0->copy()->addMinutes($fromMin), 'ended_at' => $t0->copy()->addMinutes($toMin),
        ]);
        $row('session', null, 0, 60);
        $row('main', null, 0, 60);
        $row('camera', 'visible', 0, 60);
        $row('st_online', null, 0, 60, 'station');
        $row('st_display', 'shown', 0, 60, 'station');
        // Its camera switched off for minutes 20-30 and its mic for 25-40: 20 minutes off in all.
        $row('st_camera', 'off', 20, 30, 'station');
        $row('st_mic', 'off', 25, 40, 'station');

        $query = http_build_query(['stores' => ['1001'], 'from' => '2026-11-30T00:00:00Z', 'to' => '2026-12-01T12:00:00Z', 'tz' => 'UTC']);
        $report = $this->getJson('/api/usage/report?'.$query, $this->headers())->assertOk()->json();
        $this->assertSame(40 * 60, $report['users'][0]['present']);
        $this->assertSame(20 * 60, $report['users'][0]['present_controls_off']);
        $this->assertSame(20 * 60, $report['totals']['present_controls_off']);
        $screen = collect($report['screens'])->firstWhere('station_id', $this->station->id);
        $this->assertSame(10 * 60, $screen['camera_switched_off']);
        $this->assertSame(15 * 60, $screen['mic_switched_off']);
        // A mic switched off is not "missing".
        $this->assertSame(0, $screen['mic_missing']);

        $this->artisan('usage:aggregate-daily', ['--start' => '2026-11-30', '--end' => '2026-11-30'])->assertSuccessful();
        $daily = \Illuminate\Support\Facades\DB::table('screen_usage_daily')->where('user_id', 42)->get();
        $this->assertSame(40 * 60, (int) $daily->sum('present'));
        $this->assertSame(20 * 60, (int) $daily->sum('present_controls_off'));
        // Boots on the Ground (DSPR v1, the business reports, lc-portal) reads the same numbers.
        $boots = $this->getJson('/api/usage/boots-on-the-ground?'.$query, $this->headers())->assertOk()->json();
        $this->assertSame(40 * 60, (int) round($boots['totals']['present']));
        $this->assertSame(20 * 60, $boots['totals']['controls_off']);
        $this->assertSame(20 * 60, $boots['managers'][0]['controls_off']);
        $this->assertSame(0, $boots['totals']['sharing']);

        // The scheduled exports carry it in hours.
        config(['services.x_secret_key' => 'excel-secret']);
        $export = $this->withHeader('X-Secret-Key', 'excel-secret')
            ->getJson('/api/usage/export/boots-on-the-ground?date=2026-11-30&stores=1001')->assertOk()->json('by_store.1001');
        $this->assertEquals(0.33, $export['week']['current']['controls_off_hours']);
        $this->assertEquals(0.33, $export['week_detail']['overall']['controls_off_hours']);
        $this->assertEquals(0.67, $export['week']['current']['video_hours']);
        $daily = $this->withHeader('X-Secret-Key', 'excel-secret')->getJson('/api/usage/export/daily?date=2026-11-30&stores=1001')->assertOk()->json('managers.0');
        $this->assertEquals(0.33, $daily['controls_off_hours']);
        $this->assertEquals(0, $daily['sharing_hours']);
    }
}
