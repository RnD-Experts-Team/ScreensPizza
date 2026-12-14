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
 * The strict rules (livekit.strict_from): present needs a station to confirm the manager's video
 * (st_video on a fact-reporting station, else st_display) and a still face never counts; talking
 * is the manager's own speaking (`speak`) while their audio arrives at the station (st_hear on the
 * days it sends it, else st_online) and its speaker is not proven silent, whatever the camera.
 */
class StrictRulesTest extends TestCase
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
        $this->t0 = Carbon::parse('2026-12-16 15:00:00', 'UTC');
        config(['livekit.facts_from' => '2026-12-01 00:00:00', 'livekit.verify_from' => '2026-11-01 00:00:00',
            'livekit.strict_from' => '2026-12-15 05:00:00']);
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

    /** Connected for the hour with the station in the main tile, a face and an open mic. */
    private function manager(int $talking = 1200): void
    {
        $this->row('session', null, 0, 60);
        $this->row('main', null, 0, 60);
        $this->row('camera', 'visible', 0, 60);
        $this->row('mic', 'open', 0, 60, $talking);
    }

    private function user(): array
    {
        $q = http_build_query(['stores' => ['1001'], 'from' => '2026-12-16T00:00:00Z', 'to' => '2026-12-17T12:00:00Z', 'tz' => 'UTC']);

        return $this->getJson('/api/usage/report?'.$q, $this->headers())->assertOk()->json('users.0');
    }

    public function test_a_face_counts_only_while_a_station_confirms_the_managers_video(): void
    {
        $this->manager();
        $this->saw('st_online', null, 0, 60);
        // A fact-reporting station: video arrived 0-40, not after (the manager's camera froze).
        $this->saw('st_video', 'receiving', 0, 40);

        $user = $this->user();
        $this->assertSame(40 * 60, $user['present']);
    }

    public function test_a_face_no_station_reported_on_is_not_present(): void
    {
        $this->manager();

        $user = $this->user();
        $this->assertSame(0, $user['present']);
        $this->assertSame(3600, $user['present_unconfirmed']);
    }

    public function test_on_a_station_still_on_the_old_page_its_display_report_confirms(): void
    {
        $this->manager();
        // No st_talk / st_video at all: not a fact-reporting station that day.
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_display', 'shown', 0, 30);

        $this->assertSame(30 * 60, $this->user()['present']);
    }

    public function test_a_still_face_is_not_present(): void
    {
        $this->manager();
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 0, 60);
        // A photo in front of the camera for the last 20 minutes.
        $this->row('liveness', 'static', 40, 60);

        $user = $this->user();
        $this->assertSame(40 * 60, $user['present']);
        $this->assertSame(20 * 60, $user['static_face']);
    }

    public function test_talking_is_the_managers_speaking_while_their_audio_reaches_the_station(): void
    {
        $this->manager();
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 0, 60);
        // The station's audio-arriving report: 0-50 (then the manager's mic went off the air).
        $this->saw('st_hear', 'receiving', 0, 50);
        $this->saw('st_audio', 'heard', 0, 60);
        // The manager spoke 0-10, 20-30 and 45-55; the TV near the mic made the station "hear" voice all hour.
        $this->row('speak', null, 0, 10);
        $this->row('speak', null, 20, 30);
        $this->row('speak', null, 45, 55);
        $this->saw('st_talk', 'speaking', 0, 60);

        $user = $this->user();
        // 10 + 10 + 5 (45-50; 50-55 never arrived). The station's own voice detection no longer counts.
        $this->assertSame(25 * 60, $user['talking']);
    }

    public function test_a_silent_station_speaker_takes_talking_away(): void
    {
        $this->manager();
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 0, 60);
        $this->saw('st_hear', 'receiving', 0, 60);
        $this->saw('st_audio', 'silent', 5, 10);
        $this->row('speak', null, 0, 10);

        $user = $this->user();
        $this->assertSame(5 * 60, $user['talking']);
        $this->assertSame(5 * 60, $user['talking_unheard']);
    }

    public function test_talking_does_not_need_the_camera(): void
    {
        $this->row('session', null, 0, 60);
        $this->row('main', null, 0, 60);
        $this->row('mic', 'open', 0, 60, 600);
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_hear', 'receiving', 0, 60);
        $this->row('speak', null, 0, 10);

        $user = $this->user();
        $this->assertSame(0, $user['present']);
        $this->assertSame(10 * 60, $user['talking']);
    }

    public function test_on_a_station_without_audio_reports_its_connection_stands_in(): void
    {
        $this->manager();
        // An older station page: no st_hear; it reports the manager connected 0-30.
        $this->saw('st_online', null, 0, 30);
        $this->row('speak', null, 0, 60);

        $this->assertSame(30 * 60, $this->user()['talking']);
    }

    public function test_talk_to_all_counts_once_across_stations(): void
    {
        $this->manager();
        foreach ([$this->station, $this->other] as $station) {
            $this->saw('st_online', null, 0, 60, $station);
            $this->saw('st_hear', 'receiving', 0, 60, $station);
        }
        $this->row('speak', null, 0, 10, 0, 'page', $this->station);
        $this->row('speak', null, 0, 10, 0, 'page', $this->other);

        $this->assertSame(10 * 60, $this->user()['talking']);
    }

    public function test_a_day_the_managers_page_sent_no_speak_rows_keeps_the_fact_rules(): void
    {
        $this->manager();
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 0, 60);
        $this->saw('st_talk', 'speaking', 0, 15);

        $this->assertSame(15 * 60, $this->user()['talking']);
    }

    public function test_before_strict_from_the_fact_rules_stand(): void
    {
        config(['livekit.strict_from' => '2026-12-20 00:00:00']);
        $this->manager();
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 30, 60);
        $this->saw('st_talk', 'speaking', 0, 15);
        // A still face: only a flag before the strict rules.
        $this->row('liveness', 'static', 0, 60);

        $user = $this->user();
        // Before: present only loses what the station proved (no video 0-30), and never for a still face.
        $this->assertSame(30 * 60, $user['present']);
        $this->assertSame(15 * 60, $user['talking']);
    }

    public function test_strict_talking_starts_at_the_first_speak_row_not_the_whole_day(): void
    {
        $this->manager();
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_video', 'receiving', 0, 60);
        // An older page until minute 30 (only the station's voice detection), then the new page.
        $this->saw('st_talk', 'speaking', 0, 10);
        $this->saw('st_hear', 'receiving', 30, 60);
        $this->row('speak', null, 40, 45);
        $this->saw('st_talk', 'speaking', 40, 60);

        // 10 minutes by the fact rules before the first speak row (minute 40), then 5 by the strict rule.
        $this->assertSame(15 * 60, $this->user()['talking']);
    }

    public function test_a_station_counts_audio_arriving_only_from_its_first_hear_row(): void
    {
        $this->manager();
        $this->saw('st_video', 'receiving', 0, 60);
        // The station's update arrived at minute 30: before it, its connection stands in.
        $this->saw('st_online', null, 0, 60);
        $this->saw('st_hear', 'receiving', 30, 40);
        $this->row('speak', null, 0, 60);

        // 0-30 on st_online, 30-40 on st_hear, nothing 40-60 (audio no longer arrived).
        $this->assertSame(40 * 60, $this->user()['talking']);
    }
}
