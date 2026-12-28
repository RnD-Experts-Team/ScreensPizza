<?php

namespace Tests\Feature;

use App\Models\ScreenPlaybackFlag;
use App\Models\Station;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/** Suspected playback: the manager's page reports a flag with a clip; HQ lists them and plays the clip. */
class PlaybackFlagTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private const ID = '01JG5Z3K8Q0000000000000001';
    /** The EBML header every WebM file starts with: enough for finfo to call it WebM. */
    private const WEBM = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04\x42\x85\x81\x02";

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAuthServer();
        Storage::fake(ScreenPlaybackFlag::DISK);
        Carbon::setTestNow('2026-12-28 15:00:00');
        Store::create(['id' => 7, 'store_number' => '1001']);
        Store::create(['id' => 8, 'store_number' => '1002']);
        Station::create(['store_id' => 7, 'name' => 'Front', 'room_name' => 'front-1001', 'type' => Station::TYPE_STANDARD]);
    }

    private function flag(array $over = [])
    {
        return $this->post('/api/1001/usage/playback', $over + [
            'id' => self::ID,
            'room' => 'front-1001',
            'started_at' => '2026-12-28T14:58:00Z',
            'ended_at' => '2026-12-28T14:59:10Z',
            'quiet_permille' => 12,
            'sent_at' => '2026-12-28T15:00:00Z',
        ], $this->headers());
    }

    /** A real file on disk, so its type is read from its bytes as in a real upload (the fakes go by the name). */
    private function upload(string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'clip');
        file_put_contents($path, $content);

        return new UploadedFile($path, 'clip.webm', null, null, true);
    }

    private function clip(): UploadedFile
    {
        return $this->upload(self::WEBM . str_repeat("\0", 2000));
    }

    public function test_a_flag_is_stored_with_its_clip_under_the_tokens_user(): void
    {
        $this->flag(['file' => $this->clip()])->assertNoContent();

        $flag = ScreenPlaybackFlag::findOrFail(strtolower(self::ID));
        $this->assertSame(42, $flag->user_id);
        $this->assertSame('Maria Manager', $flag->user_name);
        $this->assertSame(7, $flag->store_id);
        $this->assertSame(12, $flag->quiet_permille);
        $this->assertSame('audio/webm', $flag->clip_mime);
        Storage::disk(ScreenPlaybackFlag::DISK)->assertExists($flag->clip_path);
    }

    public function test_a_resend_moves_the_end_and_keeps_the_first_clip(): void
    {
        $this->flag(['file' => $this->clip()])->assertNoContent();
        $path = ScreenPlaybackFlag::firstOrFail()->clip_path;
        $before = Storage::disk(ScreenPlaybackFlag::DISK)->get($path);

        $this->flag(['ended_at' => '2026-12-28T14:59:50Z', 'file' => $this->upload(self::WEBM . 'other')])->assertNoContent();

        $flag = ScreenPlaybackFlag::firstOrFail();
        $this->assertSame(1, ScreenPlaybackFlag::count());
        $this->assertSame('2026-12-28 14:59:50', $flag->ended_at->toDateTimeString());
        $this->assertSame($before, Storage::disk(ScreenPlaybackFlag::DISK)->get($flag->clip_path));
    }

    public function test_a_file_that_is_not_audio_is_refused(): void
    {
        $this->flag(['file' => $this->upload('<html><script>alert(1)</script></html>')])
            ->assertStatus(422);
        $this->assertSame(0, ScreenPlaybackFlag::count());
    }

    public function test_an_unknown_station_or_an_old_flag_is_refused(): void
    {
        $this->flag(['room' => 'nowhere'])->assertStatus(422);
        $this->flag(['started_at' => '2026-12-01T10:00:00Z', 'ended_at' => '2026-12-01T10:02:00Z'])->assertStatus(422);
        $this->assertSame(0, ScreenPlaybackFlag::count());
    }

    public function test_another_users_flag_cannot_be_overwritten(): void
    {
        ScreenPlaybackFlag::create([
            'id' => strtolower(self::ID), 'store_id' => 7, 'user_id' => 99, 'started_at' => '2026-12-28 14:00:00',
            'ended_at' => '2026-12-28 14:02:00', 'quiet_permille' => 5,
        ]);

        $this->flag()->assertForbidden();
        $this->assertSame(99, ScreenPlaybackFlag::firstOrFail()->user_id);
    }

    public function test_the_list_holds_the_stores_flags_and_the_clip_plays(): void
    {
        $this->flag(['file' => $this->clip()])->assertNoContent();

        $list = $this->getJson('/api/usage/playback?' . http_build_query([
            'stores' => ['1001'], 'from' => '2026-12-28T00:00:00Z', 'to' => '2026-12-29T00:00:00Z',
        ]), $this->headers())->assertOk()->json();
        $this->assertSame(ScreenPlaybackFlag::CLIP_DAYS, $list['clip_days']);
        $this->assertCount(1, $list['flags']);
        $this->assertSame(['1001', 'Front', 42, 70, 12, true], [
            $list['flags'][0]['store'], $list['flags'][0]['station'], $list['flags'][0]['user_id'],
            $list['flags'][0]['seconds'], $list['flags'][0]['quiet_permille'], $list['flags'][0]['has_clip'],
        ]);

        $clip = $this->get('/api/usage/playback/clip?' . http_build_query(['id' => self::ID, 'stores' => ['1001']]), $this->headers());
        $clip->assertOk()->assertHeader('Content-Type', 'audio/webm')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith(self::WEBM, $clip->getContent());
    }

    public function test_a_clip_is_not_served_through_another_store(): void
    {
        $this->flag(['file' => $this->clip()])->assertNoContent();

        $this->get('/api/usage/playback/clip?' . http_build_query(['id' => self::ID, 'stores' => ['1002']]), $this->headers())->assertNotFound();
        $other = $this->getJson('/api/usage/playback?' . http_build_query([
            'stores' => ['1002'], 'from' => '2026-12-28T00:00:00Z', 'to' => '2026-12-29T00:00:00Z',
        ]), $this->headers())->assertOk()->json();
        $this->assertSame([], $other['flags']);
    }

    public function test_old_clips_are_pruned_and_the_flag_stays(): void
    {
        $this->flag(['file' => $this->clip()])->assertNoContent();
        $path = ScreenPlaybackFlag::firstOrFail()->clip_path;

        Carbon::setTestNow(now()->addDays(ScreenPlaybackFlag::CLIP_DAYS)->subMinute());
        $this->artisan('usage:prune-playback-clips')->assertSuccessful();
        Storage::disk(ScreenPlaybackFlag::DISK)->assertExists($path);

        Carbon::setTestNow(now()->addMinutes(2));
        $this->artisan('usage:prune-playback-clips')->assertSuccessful();
        Storage::disk(ScreenPlaybackFlag::DISK)->assertMissing($path);
        $this->assertNull(ScreenPlaybackFlag::firstOrFail()->clip_path);
    }
}
