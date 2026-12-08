<?php

namespace Tests\Feature;

use App\Models\MediaBroadcast;
use App\Models\Station;
use App\Models\StationMedia;
use App\Models\Store;
use App\Services\Livekit\LivekitRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The media library across stores: one upload, copied by the server once per chosen store and
 * shown on every station there; make primary / delete across stores.
 */
class MediaLibraryTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    /** @var array<int, array{room: string, data: array}> */
    public array $pushed = [];

    private Station $a1;
    private Station $a2;
    private Station $aDrive;
    private Station $b1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAuthServer();

        Storage::fake('local');
        Storage::fake('public');

        Store::create(['id' => 7, 'store_number' => '1001']);
        Store::create(['id' => 8, 'store_number' => '1002']);
        Store::create(['id' => 9, 'store_number' => '1003']);

        $this->a1 = Station::create(['store_id' => 7, 'name' => 'Make line', 'room_name' => 'make-1001', 'type' => Station::TYPE_STANDARD]);
        $this->a2 = Station::create(['store_id' => 7, 'name' => 'Front', 'room_name' => 'front-1001', 'type' => Station::TYPE_STANDARD]);
        $this->aDrive = Station::where('store_id', 7)->where('type', Station::TYPE_DRIVE_THROUGH)->sole();
        $this->b1 = Station::create(['store_id' => 8, 'name' => 'Make line', 'room_name' => 'make-1002', 'type' => Station::TYPE_STANDARD]);

        $test = $this;
        $this->app->instance(LivekitRooms::class, new class($test) extends LivekitRooms {
            public function __construct(private MediaLibraryTest $test)
            {
            }

            public function sendData(string $room, string $data, string $topic): void
            {
                $this->test->pushed[] = ['room' => $room, 'topic' => $topic, 'data' => json_decode($data, true)];
            }
        });
    }

    private function chunk(string $bytes): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'chunk');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'blob', 'application/octet-stream', null, true);
    }

    /** Uploads 'aaaabb' in two chunks to these stores and completes it. */
    private function broadcast(array $stores, array $extra = [])
    {
        $uploadId = $this->withHeaders($this->headers())
            ->postJson('/api/media-library/uploads', ['stores' => $stores, 'total_chunks' => 2])
            ->assertOk()
            ->json('upload_id');

        foreach (['aaaa', 'bb'] as $i => $bytes) {
            $this->withHeaders($this->headers())
                ->post("/api/media-library/uploads/{$uploadId}/chunks/{$i}?store={$stores[0]}", ['chunk' => $this->chunk($bytes)])
                ->assertOk();
        }

        return $this->withHeaders($this->headers())->postJson("/api/media-library/uploads/{$uploadId}/complete", [
            'stores' => $stores,
            'type' => 'video',
            'file_name' => 'promo.mp4',
            'mime_type' => 'video/mp4',
            'total_size' => 6,
            'total_chunks' => 2,
        ] + $extra);
    }

    public function test_one_upload_is_copied_once_per_store_and_shown_on_every_station_there(): void
    {
        $this->broadcast(['1001', '1002'])->assertStatus(202)->assertJsonPath('broadcast.status', 'pending');

        $broadcast = MediaBroadcast::sole();
        $this->assertSame('done', $broadcast->status);
        $this->assertSame(['1001', '1002'], $broadcast->stores_done);
        $this->assertSame(3, $broadcast->stations_count);
        $this->assertNull($broadcast->master_path);

        // Both standard stations of 1001 and the one of 1002; the Drive Thru was not asked for.
        $rows = StationMedia::orderBy('station_id')->get();
        $this->assertEqualsCanonicalizing([$this->a1->id, $this->a2->id, $this->b1->id], $rows->pluck('station_id')->all());
        $this->assertFalse($rows->contains('station_id', $this->aDrive->id));

        // One file per store, shared by that store's stations; the master is gone.
        $paths = $rows->pluck('path')->unique()->values();
        $this->assertCount(2, $paths);
        foreach ($paths as $path) {
            $this->assertSame('aaaabb', Storage::disk('public')->get($path));
        }
        $this->assertSame($rows->firstWhere('station_id', $this->a1->id)->path, $rows->firstWhere('station_id', $this->a2->id)->path);
        $this->assertSame([], Storage::disk('public')->files('station-media/broadcasts'));
        $this->assertSame([], Storage::disk('local')->allFiles('station-media/broadcast-uploads'));

        // Every station heard about it, with its full list.
        $this->assertEqualsCanonicalizing(['make-1001', 'front-1001', 'make-1002'], array_column($this->pushed, 'room'));
        $this->assertSame('media-update', $this->pushed[0]['data']['type']);
        $this->assertSame('station-media', $this->pushed[0]['topic']);
    }

    public function test_it_can_become_the_primary_and_include_the_drive_thru(): void
    {
        $old = StationMedia::create([
            'station_id' => $this->a1->id, 'type' => 'image', 'is_primary' => true,
            'storage_disk' => 'public', 'path' => 'station-media/1001/old.jpg',
        ]);

        $this->broadcast(['1001'], ['is_primary' => true, 'include_drive_thru' => true])->assertStatus(202);

        $this->assertFalse($old->fresh()->is_primary);
        $new = StationMedia::whereNotNull('broadcast_id')->get();
        $this->assertCount(3, $new);
        $this->assertTrue($new->every(fn ($m) => $m->is_primary));
        $this->assertTrue($new->contains('station_id', $this->aDrive->id));
    }

    public function test_only_the_chosen_screens_get_it(): void
    {
        $this->broadcast(['1001', '1002'], ['stations' => [$this->a2->id, $this->aDrive->id, $this->b1->id]])->assertStatus(202);

        $this->assertEqualsCanonicalizing(
            [$this->a2->id, $this->aDrive->id, $this->b1->id],
            StationMedia::pluck('station_id')->all(),
        );
        $this->assertSame(3, MediaBroadcast::sole()->stations_count);
        $this->assertEqualsCanonicalizing(['front-1001', 'drivethru-1001', 'make-1002'], array_column($this->pushed, 'room'));
    }

    public function test_a_chosen_screen_must_be_at_a_chosen_store(): void
    {
        $other = Station::create(['store_id' => 9, 'name' => 'Make line', 'room_name' => 'make-1003', 'type' => Station::TYPE_STANDARD]);

        $this->broadcast(['1001'], ['stations' => [$this->a1->id, $other->id]])->assertStatus(422);

        $this->assertSame(0, MediaBroadcast::count());
        $this->assertSame(0, StationMedia::count());
    }

    public function test_a_store_without_stations_is_reported_and_the_rest_still_get_it(): void
    {
        Station::where('store_id', 7)->delete();

        $this->broadcast(['1001', '1002'])->assertStatus(202);

        $broadcast = MediaBroadcast::sole();
        $this->assertSame('done', $broadcast->status);
        $this->assertSame([['store' => '1001', 'error' => 'The store has no stations.']], $broadcast->failures);
        $this->assertSame([$this->b1->id], StationMedia::pluck('station_id')->all());
    }

    public function test_chunks_must_name_one_of_the_uploads_stores_and_its_owner(): void
    {
        $uploadId = $this->withHeaders($this->headers())
            ->postJson('/api/media-library/uploads', ['stores' => ['1001'], 'total_chunks' => 1])
            ->json('upload_id');

        // A store the upload was not started for (pizzasys may allow it there, the upload does not).
        $this->withHeaders($this->headers())
            ->post("/api/media-library/uploads/{$uploadId}/chunks/0?store=1002", ['chunk' => $this->chunk('x')])
            ->assertForbidden();

        // Completing for a store that was not part of the upload.
        $this->withHeaders($this->headers())->postJson("/api/media-library/uploads/{$uploadId}/complete", [
            'stores' => ['1001', '1002'], 'type' => 'image', 'file_name' => 'a.jpg', 'total_size' => 1, 'total_chunks' => 1,
        ])->assertStatus(422);

        $this->assertSame(0, MediaBroadcast::count());
    }

    public function test_an_upload_belongs_to_whoever_started_it(): void
    {
        $uploadId = $this->withHeaders($this->headers())
            ->postJson('/api/media-library/uploads', ['stores' => ['1001'], 'total_chunks' => 1])
            ->json('upload_id');

        $meta = json_decode(Storage::disk('local')->get("station-media/broadcast-uploads/{$uploadId}/meta.json"), true);
        $meta['user_id'] = 99;
        Storage::disk('local')->put("station-media/broadcast-uploads/{$uploadId}/meta.json", json_encode($meta));

        $this->withHeaders($this->headers())
            ->post("/api/media-library/uploads/{$uploadId}/chunks/0?store=1001", ['chunk' => $this->chunk('x')])
            ->assertNotFound();
    }

    public function test_the_library_lists_every_station_of_the_stores_asked_and_their_recent_uploads(): void
    {
        $this->broadcast(['1001', '1002']);

        $res = $this->withHeaders($this->headers())
            ->getJson('/api/media-library?stores[]=1001')
            ->assertOk();

        $this->assertSame(['1001'], array_column($res->json('stores'), 'store_number'));
        $stations = $res->json('stores.0.stations');
        $this->assertSame(['Make line', 'Front', 'Drive Through'], array_column($stations, 'name'));
        $this->assertCount(1, $stations[0]['media']);
        $this->assertSame(MediaBroadcast::sole()->id, $stations[0]['media'][0]['broadcast_id']);

        // The upload is shown cut down to the stores asked for.
        $res->assertJsonPath('broadcasts.0.stores', ['1001'])->assertJsonPath('broadcasts.0.status', 'done');

        $this->withHeaders($this->headers())->getJson('/api/media-library?stores[]=4040')->assertNotFound();
    }

    public function test_make_primary_and_delete_across_stores(): void
    {
        $this->broadcast(['1001', '1002']);
        $ids = StationMedia::pluck('id')->all();
        $this->pushed = [];

        $this->withHeaders($this->headers())
            ->postJson('/api/media-library/media/primary', ['stores' => ['1001', '1002'], 'ids' => $ids])
            ->assertOk();
        $this->assertTrue(StationMedia::all()->every(fn ($m) => $m->is_primary));
        $this->assertCount(3, $this->pushed);

        // Deleting 1001's two rows removes its shared copy; 1002's copy stays.
        $a = StationMedia::whereIn('station_id', [$this->a1->id, $this->a2->id])->get();
        $b = StationMedia::where('station_id', $this->b1->id)->sole();

        $this->withHeaders($this->headers())
            ->deleteJson('/api/media-library/media', ['stores' => ['1001'], 'ids' => [$a[0]->id]])
            ->assertOk();
        Storage::disk('public')->assertExists($a[1]->path); // still used by the other station

        $this->withHeaders($this->headers())
            ->deleteJson('/api/media-library/media', ['stores' => ['1001'], 'ids' => [$a[1]->id]])
            ->assertOk();
        Storage::disk('public')->assertMissing($a[1]->path);
        Storage::disk('public')->assertExists($b->path);
    }

    public function test_media_at_a_store_the_request_does_not_name_is_refused(): void
    {
        $this->broadcast(['1001', '1002']);
        $atB = StationMedia::where('station_id', $this->b1->id)->sole();

        $this->withHeaders($this->headers())
            ->deleteJson('/api/media-library/media', ['stores' => ['1001'], 'ids' => [$atB->id]])
            ->assertNotFound();
        $this->withHeaders($this->headers())
            ->postJson('/api/media-library/media/primary', ['stores' => ['1001'], 'ids' => [$atB->id]])
            ->assertNotFound();

        $this->assertNotNull($atB->fresh());
    }

    public function test_two_primaries_for_one_station_are_refused(): void
    {
        $one = StationMedia::create(['station_id' => $this->a1->id, 'type' => 'image', 'storage_disk' => 'public', 'path' => 'x/1.jpg']);
        $two = StationMedia::create(['station_id' => $this->a1->id, 'type' => 'image', 'storage_disk' => 'public', 'path' => 'x/2.jpg']);

        $this->withHeaders($this->headers())
            ->postJson('/api/media-library/media/primary', ['stores' => ['1001'], 'ids' => [$one->id, $two->id]])
            ->assertStatus(422);
    }

    public function test_pizzasys_is_asked_about_every_store(): void
    {
        $this->withHeaders($this->headers())->getJson('/api/media-library?stores[]=1001&stores[]=1002')->assertOk();

        Http::assertSent(fn ($request) => $request['path'] === '/api/media-library'
            && $request['store_context']['query']['stores'] === ['1001', '1002']);

        $this->tokenAuthorized = false;
        $this->withHeaders($this->headers())->getJson('/api/media-library?stores[]=1001')->assertForbidden();
        $this->withHeaders($this->headers())->postJson('/api/media-library/uploads', ['stores' => ['1001'], 'total_chunks' => 1])->assertForbidden();
    }

    public function test_the_per_station_delete_keeps_a_file_other_stations_share(): void
    {
        $this->broadcast(['1001']);
        $rows = StationMedia::orderBy('id')->get();

        $this->withHeaders($this->headers())
            ->deleteJson("/api/1001/stations/{$this->a1->id}/media/bulk", ['ids' => [$rows[0]->id]])
            ->assertOk();

        Storage::disk('public')->assertExists($rows[1]->path);
    }

    public function test_a_stalled_broadcast_is_finished_by_the_resume_command(): void
    {
        Storage::disk('public')->put('station-media/broadcasts/x.mp4', 'zz');
        $broadcast = MediaBroadcast::create([
            'type' => 'video', 'file_name' => 'x.mp4', 'size_bytes' => 2,
            'master_path' => 'station-media/broadcasts/x.mp4',
            'stores' => ['1001', '1002'], 'stores_done' => ['1001'], 'status' => 'copying',
        ]);
        MediaBroadcast::whereKey($broadcast->id)->update(['updated_at' => now()->subMinutes(20)]);

        $this->artisan('screens:media-broadcasts:resume')->assertSuccessful();

        $this->assertSame('done', $broadcast->fresh()->status);
        // 1001 counted as done already: only 1002 was copied now.
        $this->assertSame([$this->b1->id], StationMedia::pluck('station_id')->all());
    }
}
