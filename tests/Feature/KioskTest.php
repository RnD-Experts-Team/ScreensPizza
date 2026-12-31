<?php

namespace Tests\Feature;

use App\Http\Controllers\KioskController;
use App\Models\Station;
use App\Models\StationKit;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The StationKiosk kit: its signed release, its heartbeat and HQ's list of every station's kit.
 */
class KioskTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Station $station;
    private string $key;
    private string $releases;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        Store::create(['id' => 7, 'store_number' => '1001']);
        $this->station = Station::create(['store_id' => 7, 'name' => 'Make line', 'room_name' => 'make-line-1001', 'type' => Station::TYPE_STANDARD]);
        $this->key = str_repeat('k', 48);
        $this->link($this->station, $this->key);

        // A release folder of its own, never the repo's kiosk/releases.
        $this->releases = storage_path('framework/testing/kiosk-'.uniqid());
        File::ensureDirectoryExists($this->releases);
        config(['kiosk.releases_path' => $this->releases]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->releases);
        parent::tearDown();
    }

    private function link(Station $station, string $key, bool $opened = true): void
    {
        Station::whereKey($station->id)->update([
            'link_hash' => hash('sha256', $key),
            'link_created_at' => now(),
            'device_hash' => $opened ? hash('sha256', 'device-'.$key) : null,
            'device_bound_at' => $opened ? now() : null,
        ]);
    }

    private function release(string $version): void
    {
        $installer = "# StationKiosk {$version}\r\nWrite-Host 'hi'\r\n";
        File::put($this->releases.'/Install-StationKiosk.ps1', $installer);
        // As PowerShell writes it: with a UTF-8 BOM.
        File::put($this->releases.'/current.json', "\xEF\xBB\xBF".json_encode([
            'version' => $version, 'sha256' => strtoupper(hash('sha256', $installer)), 'signature' => base64_encode('sig'),
        ]));
    }

    private function heartbeat(array $overrides = [])
    {
        return $this->postJson('/api/kiosk/heartbeat', array_merge([
            'key' => $this->key,
            'kit' => '2026.12.09.1',
            'facts' => ['v' => 1, 'display' => ['front' => true, 'fullscreen' => true, 'monitors' => 1, 'displayOn' => true],
                'speakers' => [['name' => 'Speakers (USB Audio)', 'default' => true, 'muted' => false, 'level' => 100, 'peak' => 0.2]],
                'mic' => ['name' => 'Microphone', 'present' => true, 'muted' => false, 'peak' => 0.03, 'zeroFor' => 0]],
            'updater' => ['state' => 'ok', 'note' => ''],
        ], $overrides));
    }

    public function test_the_release_is_served_with_its_installer(): void
    {
        $this->release('2026.12.09.2');

        $this->getJson('/api/kiosk/release')->assertOk()
            ->assertJsonPath('version', '2026.12.09.2')
            ->assertJsonPath('signature', base64_encode('sig'))
            ->assertJsonPath('url', url('/api/kiosk/release/installer'));

        $installer = $this->get('/api/kiosk/release/installer')->assertOk();
        $this->assertSame('text/plain; charset=utf-8', $installer->headers->get('Content-Type'));
        // The bytes are unchanged, so the sha256 the release names is theirs.
        $this->assertSame($this->getJson('/api/kiosk/release')->json('sha256'), hash('sha256', $installer->getContent()));
    }

    public function test_without_a_release_both_are_not_found(): void
    {
        $this->getJson('/api/kiosk/release')->assertNotFound();
        $this->get('/api/kiosk/release/installer')->assertNotFound();

        // An installer with no current.json is not a release either.
        File::put($this->releases.'/Install-StationKiosk.ps1', 'x');
        $this->get('/api/kiosk/release/installer')->assertNotFound();
    }

    public function test_the_heartbeat_keeps_one_row_per_station(): void
    {
        $this->heartbeat()->assertOk();
        $this->heartbeat(['kit' => '2026.12.10.1', 'updater' => ['state' => 'applying', 'note' => 'waiting for idle']])->assertOk();

        $kit = StationKit::sole();
        $this->assertSame($this->station->id, $kit->station_id);
        $this->assertSame('2026.12.10.1', $kit->kit_version);
        $this->assertSame('applying', $kit->updater_state);
        $this->assertSame('waiting for idle', $kit->updater_note);
        $this->assertSame('Speakers (USB Audio)', $kit->facts['speakers'][0]['name']);
        $this->assertNotNull($kit->last_heartbeat_at);
    }

    public function test_the_answer_asks_only_the_named_stores_to_harden_their_wifi(): void
    {
        $store = (string) \App\Models\Store::query()->value('store_number');

        config(['kiosk.wifi_harden_stores' => ['somewhere-else']]);
        $this->heartbeat()->assertOk()->assertExactJson(['wifi_harden' => false]);
        config(['kiosk.wifi_harden_stores' => [$store]]);
        $this->heartbeat()->assertOk()->assertExactJson(['wifi_harden' => true]);
        config(['kiosk.wifi_harden_stores' => ['*']]);
        $this->heartbeat()->assertOk()->assertExactJson(['wifi_harden' => true]);
        config(['kiosk.wifi_harden_stores' => []]);
        $this->heartbeat()->assertOk()->assertExactJson(['wifi_harden' => false]);
    }

    public function test_a_heartbeat_with_an_unknown_key_or_a_bad_shape_is_refused(): void
    {
        $this->heartbeat(['key' => str_repeat('z', 48)])->assertNotFound();
        $this->heartbeat(['kit' => 'latest'])->assertUnprocessable();
        $this->heartbeat(['updater' => ['state' => 'exploded']])->assertUnprocessable();
        $this->assertSame(0, StationKit::count());
    }

    public function test_the_heartbeat_has_its_own_limit_per_station(): void
    {
        config(['app.throttle_enforce' => true]);

        foreach (range(1, 6) as $_) {
            $this->heartbeat()->assertOk();
        }
        $this->heartbeat()->assertStatus(429);

        // Another station's kit is not held back by it.
        $other = Station::create(['store_id' => 7, 'name' => 'BOH', 'room_name' => 'boh-1001', 'type' => Station::TYPE_STANDARD]);
        $this->link($other, str_repeat('o', 48));
        $this->heartbeat(['key' => str_repeat('o', 48)])->assertOk();
    }

    public function test_the_station_list_shows_every_station_and_its_kit(): void
    {
        $this->release('2026.12.10.1');
        // Make line: linked, current kit, reporting. BOH: linked, old kit, silent for 10 minutes.
        // The store's Drive Through (made with the store): never linked, no kit.
        $this->heartbeat(['kit' => '2026.12.10.1'])->assertOk();
        $boh = Station::create(['store_id' => 7, 'name' => 'BOH', 'room_name' => 'boh-1001', 'type' => Station::TYPE_STANDARD]);
        $this->link($boh, str_repeat('o', 48));
        $this->heartbeat(['key' => str_repeat('o', 48), 'kit' => '2026.12.9.3', 'updater' => ['state' => 'verify_failed', 'note' => 'bad signature']])->assertOk();
        StationKit::whereKey($boh->id)->update(['last_heartbeat_at' => now()->subMinutes(10)]);
        $drive = Station::where('store_id', 7)->where('type', Station::TYPE_DRIVE_THROUGH)->sole();
        Store::create(['id' => 8, 'store_number' => '2002']);
        Station::create(['store_id' => 8, 'name' => 'Elsewhere', 'room_name' => 'x-2002', 'type' => Station::TYPE_STANDARD]);

        $response = $this->getJson('/api/kiosk/stations?'.http_build_query(['stores' => ['1001']]), $this->headers())->assertOk();
        $response->assertJsonPath('current_version', '2026.12.10.1');
        $rows = collect($response->json('stations'))->keyBy('name');
        $this->assertSame(['BOH', $drive->name, 'Make line'], $rows->keys()->all());

        $make = $rows['Make line'];
        $this->assertSame(['store', 'station_id', 'name', 'type', 'linked', 'kit', 'kit_current', 'last_seen', 'online', 'facts', 'updater'], array_keys($make));
        $this->assertSame('1001', $make['store']);
        $this->assertTrue($make['linked']);
        $this->assertTrue($make['kit_current']);
        $this->assertTrue($make['online']);
        $this->assertTrue($make['facts']['display']['fullscreen']);
        $this->assertSame(['state' => 'ok', 'note' => null], $make['updater']); // an empty note arrives as null

        // 2026.12.9.3 is older than 2026.12.10.1 as numbers, though not as text.
        $this->assertSame('2026.12.9.3', $rows['BOH']['kit']);
        $this->assertFalse($rows['BOH']['kit_current']);
        $this->assertFalse($rows['BOH']['online']);
        $this->assertSame('verify_failed', $rows['BOH']['updater']['state']);

        $this->assertSame($drive->id, $rows[$drive->name]['station_id']);
        $this->assertFalse($rows[$drive->name]['linked']);
        $this->assertNull($rows[$drive->name]['kit']);
        $this->assertFalse($rows[$drive->name]['kit_current']);
        $this->assertNull($rows[$drive->name]['last_seen']);
        $this->assertFalse($rows[$drive->name]['online']);
        $this->assertNull($rows[$drive->name]['updater']);

        // The secrets never leave.
        $this->assertStringNotContainsString(hash('sha256', $this->key), $response->getContent());
    }

    public function test_the_station_list_needs_a_token_the_auth_server_accepts(): void
    {
        $this->getJson('/api/kiosk/stations?stores[]=1001')->assertUnauthorized();
        $this->tokenAuthorized = false;
        $this->getJson('/api/kiosk/stations?stores[]=1001', $this->headers())->assertForbidden();
    }

    public function test_versions_compare_as_numbers(): void
    {
        $this->assertSame(-1, KioskController::compareVersions('2026.12.9.1', '2026.12.10.1'));
        $this->assertSame(0, KioskController::compareVersions('2026.12.09.1', '2026.12.9.1'));
        $this->assertSame(1, KioskController::compareVersions('2026.12.09.2', '2026.12.09'));
    }
}
