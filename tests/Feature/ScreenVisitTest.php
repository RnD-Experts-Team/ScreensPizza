<?php

namespace Tests\Feature;

use App\Models\ScreenVisit;
use App\Models\Station;
use App\Models\Store;
use App\Services\Livekit\LivekitRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

class ScreenVisitTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Station $makeLine;
    private Station $front;
    private Station $driveThru;

    /** @var array<int, array{0: string, 1: string}> */
    private array $removed = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        config([
            'livekit.host' => 'wss://livekit.test',
            'livekit.api_key' => 'key',
            'livekit.api_secret' => str_repeat('s', 40),
            'livekit.visit_minutes' => 10,
            'livekit.visit_extend_minutes' => 5,
            'livekit.visit_extend_window_seconds' => 60,
        ]);

        Store::create(['id' => 7, 'store_number' => '1001']);
        // Creating a store adds its Drive Thru station (Store::booted).
        $this->driveThru = Station::where('store_id', 7)->where('type', Station::TYPE_DRIVE_THROUGH)->firstOrFail();
        $this->makeLine = Station::create(['store_id' => 7, 'name' => 'Make line', 'room_name' => 'make-line-1001', 'type' => Station::TYPE_STANDARD]);
        $this->front = Station::create(['store_id' => 7, 'name' => 'Front', 'room_name' => 'front-1001', 'type' => Station::TYPE_STANDARD]);

        $test = $this;
        $this->app->instance(LivekitRooms::class, new class($test) extends LivekitRooms {
            public function __construct(private ScreenVisitTest $test) {}

            public function removeParticipant(string $room, string $identity): void
            {
                $this->test->recordRemoval($room, $identity);
            }
        });
    }

    public function recordRemoval(string $room, string $identity): void
    {
        $this->removed[] = [$room, $identity];
    }

    /** The permission through a role held at the store, as it is given. */
    private function asDriveThruHolder(): void
    {
        $this->tokenStorePermissions = [3 => ['screens user', 'drive thru']];
    }

    private function startVisit(array $stations = [])
    {
        $query = $stations ? '?' . http_build_query(['stations' => $stations]) : '';

        return $this->postJson("/api/1001/tokens/visit{$query}", [], $this->headers());
    }

    public function test_a_visit_gets_its_own_identity_and_a_ten_minute_deadline(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();

        $res = $this->startVisit()->assertOk();

        $visit = ScreenVisit::sole();
        $this->assertSame(42, $visit->user_id);
        $this->assertSame('2026-12-08 15:10:00', $visit->expires_at->toDateTimeString());
        $res->assertJsonPath('identity', 'supervisor:7:visit:' . $visit->id)
            ->assertJsonPath('visit.id', $visit->id)
            ->assertJsonPath('visit.expires_in', 600)
            ->assertJsonPath('visit.extend_minutes', 5)
            ->assertJsonPath('visit.extend_window', 60);

        // Never the Drive Thru, and not the managers' shared identity.
        $rooms = collect($res->json('tokens'))->pluck('room')->sort()->values()->all();
        $this->assertSame(['front-1001', 'make-line-1001'], $rooms);
        $this->assertNotSame('supervisor:7', $res->json('identity'));
    }

    public function test_two_visitors_never_share_an_identity(): void
    {
        $this->asDriveThruHolder();
        $first = $this->startVisit()->assertOk()->json('identity');

        // Another user (the fake auth server always answers user 42, so make the first visit theirs).
        ScreenVisit::query()->update(['user_id' => 99]);
        $second = $this->startVisit()->assertOk()->json('identity');

        $this->assertNotSame($first, $second);
        $this->assertSame(2, ScreenVisit::count());
    }

    public function test_asking_again_keeps_the_running_visit_and_its_deadline(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();
        $this->startVisit([$this->makeLine->id])->assertOk();

        Carbon::setTestNow('2026-12-08 15:04:00');
        $this->startVisit([$this->front->id])->assertOk()->assertJsonPath('visit.expires_in', 360);

        $visit = ScreenVisit::sole();
        $this->assertSame('2026-12-08 15:10:00', $visit->expires_at->toDateTimeString());
        $this->assertEqualsCanonicalizing(['make-line-1001', 'front-1001'], $visit->rooms);
    }

    public function test_after_the_deadline_joining_starts_a_new_visit(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();
        $this->startVisit()->assertOk();

        Carbon::setTestNow('2026-12-08 15:10:01');
        $this->startVisit()->assertOk()->assertJsonPath('visit.expires_in', 600);

        $this->assertSame(2, ScreenVisit::count());
    }

    public function test_extending_only_in_the_last_minute_and_once_per_period(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();
        $id = $this->startVisit()->assertOk()->json('visit.id');
        $extend = fn () => $this->postJson("/api/1001/tokens/visit/{$id}/extend", [], $this->headers());

        // Too early: 9 minutes left.
        Carbon::setTestNow('2026-12-08 15:01:00');
        $extend()->assertStatus(409)->assertJsonPath('error', 'too_early')->assertJsonPath('opens_in', 480);

        // In the last minute: +5 minutes.
        Carbon::setTestNow('2026-12-08 15:09:10');
        $extend()->assertOk()->assertJsonPath('visit.extensions', 1)->assertJsonPath('visit.expires_in', 350);
        $this->assertSame('2026-12-08 15:15:00', ScreenVisit::sole()->expires_at->toDateTimeString());

        // Pressing again right away is refused: no stacking.
        $extend()->assertStatus(409)->assertJsonPath('error', 'too_early');

        // The next period's last minute: again.
        Carbon::setTestNow('2026-12-08 15:14:30');
        $extend()->assertOk()->assertJsonPath('visit.extensions', 2);
        $this->assertSame('2026-12-08 15:20:00', ScreenVisit::sole()->expires_at->toDateTimeString());

        // Once over, it can't be brought back.
        Carbon::setTestNow('2026-12-08 15:20:00');
        $extend()->assertStatus(410)->assertJsonPath('error', 'ended');
    }

    public function test_only_the_visitor_can_extend_their_visit(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();
        $id = $this->startVisit()->assertOk()->json('visit.id');
        ScreenVisit::query()->update(['user_id' => 99]);

        Carbon::setTestNow('2026-12-08 15:09:30');
        $this->postJson("/api/1001/tokens/visit/{$id}/extend", [], $this->headers())->assertNotFound();
    }

    public function test_the_extension_length_and_window_come_from_the_config(): void
    {
        config(['livekit.visit_extend_minutes' => 3, 'livekit.visit_extend_window_seconds' => 120]);
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();
        $id = $this->startVisit()->assertOk()->json('visit.id');

        Carbon::setTestNow('2026-12-08 15:08:00');
        $this->postJson("/api/1001/tokens/visit/{$id}/extend", [], $this->headers())->assertOk();
        $this->assertSame('2026-12-08 15:13:00', ScreenVisit::sole()->expires_at->toDateTimeString());
    }

    public function test_the_sweep_removes_visits_whose_time_is_up_from_every_room(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();
        $this->startVisit()->assertOk();
        $visit = ScreenVisit::sole();

        // Still running: nothing happens.
        Carbon::setTestNow('2026-12-08 15:09:59');
        $this->artisan('screens:end-visits')->assertSuccessful();
        $this->assertSame([], $this->removed);
        $this->assertNull($visit->fresh()->ended_at);

        Carbon::setTestNow('2026-12-08 15:10:00');
        $this->artisan('screens:end-visits')->assertSuccessful();
        $this->assertEqualsCanonicalizing([
            ['make-line-1001', $visit->identity()],
            ['front-1001', $visit->identity()],
        ], $this->removed);
        $this->assertNotNull($visit->fresh()->ended_at);

        // Done once.
        $this->removed = [];
        $this->artisan('screens:end-visits')->assertSuccessful();
        $this->assertSame([], $this->removed);
    }

    public function test_the_scheduled_run_sweeps_every_15_seconds_for_its_minute(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();
        $this->startVisit()->assertOk();
        $visit = ScreenVisit::sole();

        // Sweeps at :40, :55, 10:10 and 10:25; the visit is due at 15:10:00.
        Sleep::fake(syncWithCarbon: true);
        Carbon::setTestNow('2026-12-08 15:09:40');
        $this->artisan('screens:end-visits --minute')->assertSuccessful();

        $this->assertCount(2, $this->removed);
        $this->assertSame('2026-12-08 15:10:10', $visit->fresh()->ended_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 15:10:25', now()->format('Y-m-d H:i:s'));
        Sleep::assertSleptTimes(3);
    }

    public function test_the_sweep_ends_the_visit_even_when_livekit_refuses(): void
    {
        $this->app->instance(LivekitRooms::class, new class extends LivekitRooms {
            public function removeParticipant(string $room, string $identity): void
            {
                throw new \RuntimeException('participant not found');
            }
        });
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->asDriveThruHolder();
        $this->startVisit()->assertOk();

        Carbon::setTestNow('2026-12-08 15:11:00');
        $this->artisan('screens:end-visits')->assertSuccessful();
        $this->assertNotNull(ScreenVisit::sole()->ended_at);
    }

    public function test_the_drive_thru_works_as_before_for_holders(): void
    {
        $this->asDriveThruHolder();

        $this->postJson('/api/1001/tokens/drive-thru', [], $this->headers())
            ->assertOk()
            ->assertJsonPath('identity', 'supervisor:7')
            ->assertJsonPath('station.id', $this->driveThru->id)
            ->assertJsonPath('tokens.0.room', $this->driveThru->room_name)
            ->assertJsonPath('tokens.0.can_publish_camera', false);

        // No timer on the Drive Thru.
        $this->assertSame(0, ScreenVisit::count());
    }

    public function test_a_store_without_a_drive_thru_says_so(): void
    {
        $this->asDriveThruHolder();
        $this->driveThru->delete();

        $this->postJson('/api/1001/tokens/drive-thru', [], $this->headers())
            ->assertNotFound()->assertJsonPath('error', 'no_drive_thru');
    }

    public function test_supervisor_tokens_never_include_the_drive_thru(): void
    {
        $res = $this->postJson('/api/1001/tokens/supervisor?' . http_build_query(['stations' => [$this->driveThru->id, $this->front->id]]), [], $this->headers())
            ->assertOk()
            ->assertJsonPath('identity', 'supervisor:7');

        $this->assertSame(['front-1001'], collect($res->json('tokens'))->pluck('room')->all());
    }

    public function test_observer_tokens_never_include_the_drive_thru(): void
    {
        $res = $this->postJson('/api/1001/tokens/observer', [], $this->headers())->assertOk();

        $this->assertNotContains($this->driveThru->room_name, collect($res->json('tokens'))->pluck('room')->all());
    }

    public function test_holders_are_sent_to_visits_instead_of_supervisor_tokens(): void
    {
        $this->asDriveThruHolder();

        $this->postJson('/api/1001/tokens/supervisor', [], $this->headers())
            ->assertForbidden()
            ->assertJsonPath('error', 'visit_required');
    }

    public function test_a_global_grant_also_sends_holders_to_visits(): void
    {
        $this->tokenPermissions = ['drive thru'];

        $this->postJson('/api/1001/tokens/supervisor', [], $this->headers())
            ->assertForbidden()
            ->assertJsonPath('error', 'visit_required');
    }

    public function test_store_managers_without_the_permission_keep_supervisor_tokens(): void
    {
        $this->tokenStorePermissions = [3 => ['screens user', 'reports view']];

        $this->postJson('/api/1001/tokens/supervisor', [], $this->headers())->assertOk();
    }

    public function test_super_admins_keep_untimed_supervisor_tokens(): void
    {
        $this->tokenPermissions = ['drive thru', 'screens user'];
        $this->tokenRoles = ['super-admin'];

        $this->postJson('/api/1001/tokens/supervisor', [], $this->headers())
            ->assertOk()
            ->assertJsonPath('identity', 'supervisor:7');
    }

    public function test_the_routes_follow_the_auth_server_decision(): void
    {
        $this->asDriveThruHolder();
        $this->tokenAuthorized = false;

        $this->postJson('/api/1001/tokens/visit', [], $this->headers())->assertForbidden();
        $this->postJson('/api/1001/tokens/drive-thru', [], $this->headers())->assertForbidden();
        $this->assertSame(0, ScreenVisit::count());
    }

    public function test_the_livekit_api_url_is_https_for_a_wss_host(): void
    {
        $this->assertSame('https://lk.example.com', LivekitRooms::apiUrl('wss://lk.example.com'));
        $this->assertSame('http://localhost:7880', LivekitRooms::apiUrl('ws://localhost:7880'));
        $this->assertSame('https://lk.example.com', LivekitRooms::apiUrl('https://lk.example.com'));
    }
}
