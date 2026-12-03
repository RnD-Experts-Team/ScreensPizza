<?php

namespace Tests\Feature;

use App\Models\ScreenUsageSegment;
use App\Models\Station;
use App\Models\StationWitnessSegment;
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

    public function test_the_bound_device_reports_what_it_witnessed(): void
    {
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();
        $id = (string) Str::ulid();

        $this->witness($key, $this->device, [
            $this->seg('display', 'shown', now()->subMinutes(10), now()->subMinutes(5), $id),
            $this->seg('display', 'sideways', now()->subMinutes(10), now()->subMinutes(5)), // not a state
            $this->seg('audio', 'heard', now()->subDays(30), now()->subDays(30)->addMinute()), // too old
        ])->assertNoContent();

        $row = StationWitnessSegment::sole();
        $this->assertSame($this->station->id, (int) $row->station_id);

        // Re-sending the open segment extends it.
        $this->witness($key, $this->device, [$this->seg('display', 'shown', now()->subMinutes(10), now()->subMinute(), $id)])->assertNoContent();
        $this->assertSame(1, StationWitnessSegment::count());
        $this->assertTrue(StationWitnessSegment::sole()->ended_at->gt($row->ended_at));
    }

    public function test_witness_from_another_device_is_refused(): void
    {
        $key = $this->makeLink();
        $this->join($key, $this->device)->assertOk();

        $this->witness($key, $this->phone, [$this->seg('display', 'shown', now()->subMinutes(10), now()->subMinutes(5))])->assertForbidden();
        $this->assertSame(0, StationWitnessSegment::count());
        $this->assertSame(1, $this->station->fresh()->rejected_joins);
    }

    public function test_the_report_checks_a_manager_against_the_station(): void
    {
        // The manager: on screen and a face for 60 min, talking 20 of them, tab hidden for 10.
        $t0 = Carbon::parse('2026-11-30 15:00:00', 'UTC');
        $usage = fn (string $kind, ?string $state, int $fromMin, int $toMin, int $talking = 0) => ScreenUsageSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'user_id' => 42, 'user_name' => 'Maria Manager',
            'kind' => $kind, 'state' => $state, 'surface' => 'page', 'talking_seconds' => $talking,
            'started_at' => $t0->copy()->addMinutes($fromMin), 'ended_at' => $t0->copy()->addMinutes($toMin),
        ]);
        $usage('session', null, 0, 60);
        $usage('camera', 'visible', 0, 40);
        $usage('camera', 'unverified', 40, 60);
        $usage('mic', 'open', 0, 60, 1200);
        $usage('tab', 'hidden', 30, 50);
        $usage('device', 'virtual', 0, 5);
        $usage('liveness', 'static', 35, 60);

        // The station: page shown for the first 30 min, then covered; speaker silent for the last 45.
        $saw = fn (string $kind, ?string $state, int $fromMin, int $toMin) => StationWitnessSegment::create([
            'id' => (string) Str::ulid(), 'store_id' => 7, 'station_id' => $this->station->id, 'kind' => $kind, 'state' => $state,
            'started_at' => $t0->copy()->addMinutes($fromMin), 'ended_at' => $t0->copy()->addMinutes($toMin),
        ]);
        $saw('online', null, 0, 60);
        $saw('display', 'shown', 0, 30);
        $saw('display', 'hidden', 30, 60);
        $saw('audio', 'heard', 0, 15);
        $saw('audio', 'silent', 15, 60);

        $report = $this->getJson('/api/usage/report?'.http_build_query([
            'stores' => ['1001'], 'from' => '2026-11-30T00:00:00Z', 'to' => '2026-12-01T12:00:00Z', 'tz' => 'UTC',
        ]), $this->headers())->assertOk()->json();

        $user = $report['users'][0];
        $this->assertSame(40 * 60, $user['present']);
        $this->assertSame(30 * 60, $user['present_delivered']);
        $this->assertSame(10 * 60, $user['present_blocked']);
        $this->assertSame(20 * 60, $user['unverified']);
        $this->assertSame(10 * 60, $user['present_tab_hidden']); // minutes 30-40: present and hidden
        $this->assertSame(5 * 60, $user['virtual_cam']);
        $this->assertSame(5 * 60, $user['static_face']);         // minutes 35-40
        $this->assertSame(1200, $user['talking']);
        $this->assertSame(300, $user['talking_heard']);          // a quarter of the mic time was heard
        $this->assertSame(900, $user['talking_unheard']);
        $this->assertSame(20 * 60, $report['camera']['unverified']);
        $this->assertSame(30 * 60, $report['totals']['present_delivered']);

        $screen = collect($report['screens'])->firstWhere('station_id', $this->station->id);
        $this->assertSame(3600, $screen['online']);
        $this->assertSame(1800, $screen['shown']);
        $this->assertSame(1800, $screen['hidden']);
        $this->assertSame(900, $screen['heard']);
        $this->assertSame(2700, $screen['silent']);
        $this->assertSame(0, $screen['rejected_joins']);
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
}
