<?php

namespace Tests\Feature;

use App\Models\Station;
use App\Models\Store;
use App\Models\User;
use App\Services\ScreenUsageReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The live counter's parity with the report. tests/fixtures/live-parity.json holds whole shifts
 * as the browsers send them (a manager page's segments and two stations' witness journals,
 * millisecond times, clocks off) and the numbers this server gives for them: the report's
 * settled totals at several moments and the GET /usage/mine answers the page reads. The
 * dashboard's lib/screen-usage/mirror.test.ts runs the page's own code over the same payloads
 * and must reach the same numbers; this test keeps the server's side of the file true.
 *
 * The shifts come from tests/fixtures/live-parity-gen.mjs. After a change to the report's rules,
 * regenerate the numbers (PARITY_WRITE=1 vendor/bin/phpunit --filter LiveParityTest) and copy
 * the file to the dashboard's lib/screen-usage/fixtures/, where the page must reach them too.
 */
class LiveParityTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private const FIXTURE = __DIR__.'/../fixtures/live-parity.json';
    private const BATCH = 400;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_report_still_gives_the_numbers_in_the_parity_file(): void
    {
        $scenarios = json_decode(file_get_contents(self::FIXTURE), true);
        $write = (bool) getenv('PARITY_WRITE');

        foreach ($scenarios as $i => $scenario) {
            $result = $this->run_scenario($scenario);
            if ($write) {
                $scenarios[$i]['expected'] = $result;
            } else {
                $this->assertSame($scenario['expected'], $result, "scenario {$scenario['seed']}");
            }
            $this->refreshTables();
        }

        if ($write) {
            file_put_contents(self::FIXTURE, json_encode($scenarios, JSON_UNESCAPED_SLASHES)."\n");
        }
    }

    private function refreshTables(): void
    {
        foreach (['screen_usage_segments', 'screen_usage_pushes', 'station_links', 'stations', 'stores', 'users'] as $table) {
            if (\Schema::hasTable($table)) {
                \DB::table($table)->delete();
            }
        }
    }

    private function run_scenario(array $scenario): array
    {
        $this->fakeAuthServer();
        config(['livekit.facts_from' => '2026-12-01 00:00:00', 'livekit.verify_from' => '2026-11-01 00:00:00',
            'livekit.strict_from' => '2026-12-10 05:00:00',
            'livekit.host' => 'wss://livekit.test', 'livekit.api_key' => 'key', 'livekit.api_secret' => str_repeat('s', 40)]);
        User::factory()->create(['id' => 42, 'name' => 'Maria Manager']);
        User::factory()->create(['id' => 43, 'name' => 'Other Manager']);
        Store::create(['id' => 7, 'store_number' => '1001']);
        $now = Carbon::parse($scenario['now']);

        // Each station joins its link, then pushes what ended before the cut, at the cut.
        $links = [];
        foreach ($scenario['stations'] as $k => $st) {
            $station = Station::create(['store_id' => 7, 'name' => "Station {$k}", 'room_name' => $st['room'], 'type' => Station::TYPE_STANDARD]);
            Carbon::setTestNow($now);
            $key = $this->postJson("/api/station-links/{$station->id}", [], $this->headers())->assertOk()->json('key');
            $device = str_repeat((string) ($k + 1), 64);
            $this->postJson('/api/station-link/join', ['key' => $key, 'device' => $device])->assertOk();
            $links[$k] = [$key, $device];
        }
        foreach ($scenario['stations'] as $k => $st) {
            // The cut on the server's clock: the station's clock less its own skew, as the page knows it.
            Carbon::setTestNow(Carbon::parse($scenario['untils'][2]));
            $this->witness($links[$k], $st['first_sent_at'], $st['first']);
        }
        $first = $this->mine();

        Carbon::setTestNow($now);
        foreach (array_chunk($scenario['page'], self::BATCH) as $batch) {
            $this->postJson('/api/1001/usage/segments', ['sent_at' => $scenario['page_sent_at'],
                'clock_offset_ms' => $this->offsetMs($scenario['page_sent_at']), 'segments' => $batch], $this->headers())
                ->assertNoContent();
        }
        foreach ($scenario['stations'] as $k => $st) {
            $this->witness($links[$k], $st['sent_at'], $st['rest']);
        }
        $final = $this->mine();

        $report = app(ScreenUsageReport::class);
        $shift = $report->currentShift(42, $now->getTimestamp());
        $this->assertNotNull($shift);
        $settled = [];
        foreach ($scenario['untils'] as $until) {
            $settled[$until] = $report->settledTotals(42, $shift, Carbon::parse($until)->getTimestamp());
        }

        return ['shift' => ['since' => $shift['start'] * 1000, 'end' => $shift['end'] * 1000], 'settled' => $settled, 'mine_first' => $first, 'mine_final' => $final];
    }

    /** What a browser measures and sends: the server's clock minus its own, in ms (here the test's clock minus `sent_at`). */
    private function offsetMs(string $sentAt): int
    {
        return (int) round(Carbon::parse($sentAt)->diffInMilliseconds(now(), false));
    }

    private function witness(array $link, string $sentAt, array $rows): void
    {
        foreach (array_chunk($rows, self::BATCH) as $batch) {
            $this->postJson('/api/station-link/witness', ['key' => $link[0], 'device' => $link[1], 'sent_at' => $sentAt,
                'clock_offset_ms' => $this->offsetMs($sentAt), 'segments' => $batch])
                ->assertNoContent();
        }
    }

    /** What the page reads: its rows (sorted by id, so the file is stable), rooms and the rules' inputs. */
    private function mine(): array
    {
        $now = Carbon::now();
        $mine = $this->getJson('/api/usage/mine?'.http_build_query([
            'from' => $now->copy()->subDay()->toIso8601String(), 'to' => $now->copy()->addMinute()->toIso8601String(),
        ]), $this->headers())->assertOk()->json();
        $segments = $mine['segments'];
        usort($segments, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return [
            'segments' => array_map(fn ($s) => array_intersect_key($s, array_flip(['id', 'station_id', 'kind', 'state', 'surface', 'started_at', 'ended_at', 'talking_seconds'])), $segments),
            'rooms' => $mine['rooms'],
            'reporting_days' => $mine['reporting_days'],
            'verify_from' => $mine['verify_from'],
            'facts_from' => $mine['facts_from'],
            'strict_from' => $mine['strict_from'],
            'hear_days' => $mine['hear_days'],
            'speak_days' => $mine['speak_days'],
        ];
    }
}
