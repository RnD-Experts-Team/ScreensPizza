<?php
namespace App\Http\Controllers;

use App\Models\ScreenControlEvent;
use App\Models\ScreenUsageSegment;
use App\Models\Station;
use App\Models\Store;
use App\Services\ScreenUsageReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class ScreenUsageController extends Controller
{
    /**
     * Below this, a gap between the client's `sent_at` and the moment the request arrived is
     * network or server delay, not a wrong clock: a slow request (a queued worker, the Next
     * proxy, a slow link) must never shift good timestamps. Wrong PC clocks are off by minutes or hours.
     */
    private const SKEW_MIN_SECONDS = 60;

    /** When the request reached PHP (public/index.php), before middleware, auth calls and DB queries. */
    private static function receivedAt(): Carbon
    {
        return defined('LARAVEL_START') ? Carbon::createFromTimestampMs((int) round(LARAVEL_START * 1000)) : now();
    }

    protected function resolveStoreId(string $storeNumber): int
    {
        $store = Store::where('store_number', $storeNumber)->firstOrFail(['id']);
        return (int) $store->id;
    }

    /**
     * The manager's browser reports its usage segments in batches. Open
     * segments are re-sent with a later ended_at; the client-made id turns
     * that into an update. Who and which store always come from the token.
     *
     * `sent_at` is the browser's clock when it built the batch: a PC whose
     * clock is off shifts every timestamp by the same amount, so the batch is
     * moved back onto server time instead of being dropped or misplaced.
     */
    public function store(Request $request, string $StoreId)
    {
        $storeId = $this->resolveStoreId($StoreId);

        $data = $request->validate([
            'sent_at' => 'nullable|date',
            // The client's own measure of the server's clock minus its own (ms, from a round trip):
            // trusted over arrival − sent_at, which a request held up in a busy server inflates.
            'clock_offset_ms' => 'nullable|integer|between:-86400000,86400000',
            'segments' => 'required|array|min:1|max:500',
            'segments.*.id' => 'required|ulid',
            'segments.*.room' => 'nullable|string',
            'segments.*.kind' => ['required', Rule::in(ScreenUsageSegment::KINDS)],
            'segments.*.state' => ['nullable', Rule::in(ScreenUsageSegment::STATES)],
            'segments.*.surface' => ['required', Rule::in(ScreenUsageSegment::SURFACES)],
            'segments.*.started_at' => 'required|date',
            'segments.*.ended_at' => 'required|date',
            'segments.*.talking_seconds' => 'nullable|integer|min:0',
            'segments.*.end_reason' => 'nullable|string|max:32',
            // kind `control` only: what the manager changed on the station, and to what.
            'segments.*.action' => ['nullable', Rule::in(array_keys(ScreenControlEvent::ACTIONS))],
            'segments.*.value' => 'nullable|string|max:120',
        ]);

        $stationIds = Station::where('store_id', $storeId)->pluck('id', 'room_name');
        $now = now();
        $rows = [];
        $controls = [];
        $userId = (int) $request->attributes->get('authz_user_id');
        $userName = $request->attributes->get('authz_user_name');

        // Seconds to add to the client's timestamps (a PC with a wrong clock), measured from arrival.
        $skew = match (true) {
            isset($data['clock_offset_ms']) => $data['clock_offset_ms'] / 1000,
            isset($data['sent_at']) => Carbon::parse($data['sent_at'])->diffInSeconds(self::receivedAt(), false),
            default => 0,
        };
        $skew = abs($skew) > self::SKEW_MIN_SECONDS ? (int) round($skew) : 0;

        // A bad row (station deleted meanwhile, clock skew) is skipped, not
        // fatal: failing the batch would make the browser resend it forever.
        foreach ($data['segments'] as $segment) {
            // Both ends to the nearest second, as the station's rows: flooring both could turn a short stretch into 0 s.
            $startedAt = Carbon::createFromTimestamp(StationLinkController::seconds($segment['started_at']) + $skew, 'UTC');
            $endedAt = Carbon::createFromTimestamp(StationLinkController::seconds($segment['ended_at']) + $skew, 'UTC');
            $duration = $startedAt->diffInSeconds($endedAt, false);

            // Nothing is back-filled: a row ending more than a week ago is not accepted (a
            // journal left by a closed tab is pushed by the next page load, days later at most).
            if ($duration < 0 || $duration > 86400 || $endedAt->gt($now->copy()->addMinute())
                || $endedAt->lt($now->copy()->subDays(StationLinkController::MAX_AGE_DAYS))) {
                continue;
            }

            $room = $segment['room'] ?? null;
            if ($segment['kind'] !== 'talk_all' && !isset($stationIds[$room])) {
                continue;
            }

            // A remote change to a station: a moment in the control log, not a segment.
            if ($segment['kind'] === 'control') {
                if (!empty($segment['action'])) {
                    $controls[] = [
                        'id' => strtolower($segment['id']),
                        'store_id' => $storeId,
                        'station_id' => $stationIds[$room],
                        'user_id' => $userId,
                        'user_name' => $userName,
                        'action' => $segment['action'],
                        'value' => $segment['value'] ?? null,
                        'happened_at' => $startedAt,
                        'created_at' => $now,
                    ];
                }
                continue;
            }

            $rows[] = [
                'id' => strtolower($segment['id']),
                'store_id' => $storeId,
                'station_id' => $room !== null ? ($stationIds[$room] ?? null) : null,
                'user_id' => (int) $request->attributes->get('authz_user_id'),
                'user_name' => $request->attributes->get('authz_user_name'),
                'kind' => $segment['kind'],
                'state' => $segment['state'] ?? null,
                'surface' => $segment['surface'],
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'talking_seconds' => min((int) ($segment['talking_seconds'] ?? 0), (int) $duration),
                'end_reason' => $segment['end_reason'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            // A re-send extends the sender's own row only: never a station's row, never another manager's.
            $taken = ScreenUsageSegment::whereIn('id', array_column($rows, 'id'))
                ->where(fn ($q) => $q->where('user_id', '!=', (int) $request->attributes->get('authz_user_id'))
                    ->orWhere('surface', ScreenUsageSegment::SURFACE_STATION))
                ->pluck('id')->all();
            $rows = array_values(array_filter($rows, fn (array $r) => !in_array($r['id'], $taken, true)));
        }

        if ($rows !== []) {
            ScreenUsageSegment::upsert($rows, ['id'], ['ended_at', 'talking_seconds', 'end_reason', 'updated_at']);
        }
        // A re-sent event is already there: kept as it was.
        if ($controls !== []) {
            ScreenControlEvent::insertOrIgnore($controls);
        }

        // This push's moment on the clock its rows are stored in, as stations.last_witness_at
        // (StationLinkController::witness()): the page sends this store's whole journal, its open
        // segments ending at `sent_at`, so anything it sends later was opened after it. Never moved
        // back by a push that arrives late, and not moved by a batch cut at the page's cap.
        if (!in_array(count($data['segments']), StationLinkController::CAPPED_BATCH_SIZES, true)) {
            $mark = Carbon::createFromTimestamp(isset($data['sent_at']) ? StationLinkController::seconds($data['sent_at']) + $skew : $now->getTimestamp(), 'UTC');
            $key = ['user_id' => $userId, 'store_id' => $storeId];
            DB::table('screen_usage_pushes')->insertOrIgnore($key + ['pushed_at' => $mark]);
            DB::table('screen_usage_pushes')->where($key)->where('pushed_at', '<', $mark)->update(['pushed_at' => $mark]);
        }

        return response()->noContent();
    }

    /**
     * The signed-in person's own segments over [from, to), at every store, for
     * the live "this shift" view on the Screens page, and what the stations
     * reported while this person was connected to them (surface `station`), so
     * the browser can apply the same two-way verification as the report. The
     * browser adds what it has not sent yet and counts both with the report's
     * rules. Read-only: it can show a person their numbers, never change them.
     *
     * `now` (server clock, ms) lets the browser line its unsent segments up
     * with the saved ones the same way the clock-skew fix in store() does.
     * `verify_from` and `facts_from` (ms or null) and the shift rules come from the report.
     * `reporting_days` (station id => [start, end) ms) are the days each station in the answer
     * reported facts (ScreenUsageReport::reportingDays()): elsewhere its st_online proves nothing.
     * `settled` (see settled()) is the current shift counted by the report itself up to the moment
     * everything has arrived, whatever [from, to) asks for: the live counter shows it as it is.
     */
    public function mine(Request $request, ScreenUsageReport $report)
    {
        $data = $request->validate([
            'from' => 'required|date',
            'to' => 'required|date|after:from',
        ]);

        $segments = ScreenUsageSegment::query()
            ->where('user_id', (int) $request->attributes->get('authz_user_id'))
            ->where('started_at', '<', Carbon::parse($data['to'])->utc())
            ->where('ended_at', '>', Carbon::parse($data['from'])->utc())->where('started_at', '>=', ScreenUsageSegment::overlapFloor(Carbon::parse($data['from'])->utc()))
            ->orderBy('started_at')
            ->get(['id', 'station_id', 'kind', 'state', 'surface', 'started_at', 'ended_at', 'talking_seconds']);

        $verifyFrom = ScreenUsageReport::verifyFrom();
        $factsFrom = ScreenUsageReport::factsFrom();
        // The LiveKit room of every station in the answer: the browser's own unsent segments name the room.
        $stationIds = $segments->pluck('station_id')->filter()->unique()->values();
        $rooms = Station::whereIn('id', $stationIds)->pluck('room_name', 'id');
        $storeIds = $stationIds->isEmpty() ? [] : Station::whereIn('id', $stationIds)->distinct()->pluck('store_id')->all();
        $range = [Carbon::parse($data['from'])->getTimestamp(), Carbon::parse($data['to'])->getTimestamp()];
        $reporting = $storeIds === [] ? [] : array_intersect_key($report->reportingDays($storeIds, ...$range), $stationIds->flip()->all());
        $hearing = $storeIds === [] ? [] : array_intersect_key($report->hearDays($storeIds, ...$range), $stationIds->flip()->all());
        $strictFrom = ScreenUsageReport::strictFrom();
        $userId = (int) $request->attributes->get('authz_user_id');
        $speaking = $report->speakDays([$userId], ...$range)[$userId] ?? [];
        $ms = fn (array $byStation) => (object) array_map(fn (array $days) => array_map(fn (array $d) => [$d[0] * 1000, $d[1] * 1000], $days), $byStation);

        return response()->json([
            'now' => now()->getTimestampMs(),
            'verify_from' => $verifyFrom === null ? null : $verifyFrom * 1000,
            'facts_from' => $factsFrom === null ? null : $factsFrom * 1000,
            'strict_from' => $strictFrom === null ? null : $strictFrom * 1000,
            'shift_gap_seconds' => ScreenUsageReport::SHIFT_GAP,
            'shift_max_seconds' => ScreenUsageReport::SHIFT_MAX,
            'rooms' => (object) $rooms->all(),
            'reporting_days' => $ms($reporting),
            // The days each station sends st_hear (ScreenUsageReport::hearDays()), for the strict talking rule.
            'hear_days' => $ms($hearing),
            // From this person's first `speak` row of each work day (ScreenUsageReport::speakDays()).
            'speak_days' => array_map(fn (array $d) => [$d[0] * 1000, $d[1] * 1000], $speaking),
            'segments' => $segments->map(fn ($s) => [
                'id' => $s->id,
                'station_id' => $s->station_id,
                'kind' => $s->kind,
                'state' => $s->state,
                'surface' => $s->surface,
                'started_at' => $s->started_at->toIso8601String(),
                'ended_at' => $s->ended_at->toIso8601String(),
                'talking_seconds' => $s->talking_seconds,
            ])->values(),
            'settled' => $this->settledCached($report, (int) $request->attributes->get('authz_user_id')),
        ]);
    }

    /**
     * One manager's settled totals are reused for livekit.settled_cache_seconds: every open page asks every minute, and
     * counting a whole shift is the costliest part of the answer. The page counts what follows
     * them itself, so a total a few seconds old changes nothing it shows.
     */
    private function settledCached(ScreenUsageReport $report, int $userId): ?array
    {
        $compute = fn () => $this->settled($report, $userId, now()->getTimestamp());
        $ttl = (int) config('livekit.settled_cache_seconds', 20);
        if ($ttl <= 0) {
            return $compute();
        }
        try {
            return Cache::remember("screens:settled:{$userId}", $ttl, fn () => ['v' => $compute()])['v'];
        } catch (\Throwable) {
            return $compute();
        }
    }

    /** A connection ended less than this long ago still holds the live counter back (see settled()). */
    private const SETTLE_RECENT_SECONDS = 120;

    /**
     * A connected station that has sent nothing for this long is not waited for any more (see
     * settled()). A station that is down (its PC off, its page closed) never pushes, and it used
     * to hold every connected manager's counter at the start of their connection for as long as
     * its tile stayed open: Store 2's Register, 2026-12-29, froze a manager's counter at 3 min
     * for over an hour while the report said 51 min. Long enough for a station that only lost
     * its link for a moment to push again.
     */
    public const SETTLE_SILENT_SECONDS = 300;

    /**
     * `until` is held this far behind the push times, for the rows the pages date earlier than
     * the moment they send them:
     *  - a talk stretch closes 1.5 s after its last voiced sample, ending at that sample + 100 ms,
     *    so a push can show it open up to 1.5 s longer than it ends;
     *  - a talk stretch opens back-dated to the first voiced sample of its 500 ms window (0.4 s);
     *  - video is judged over the last 2 s of decoded frames.
     */
    public const SETTLED_MARGIN_SECONDS = 5;

    /**
     * How long a face must stay still before the page flags it (liveness `static`, back-dated to
     * when it stopped moving): b-dashboard usage-probe LIVENESS window, 3 minutes.
     */
    public const STILL_FACE_SECONDS = 180;

    /**
     * The live counter's exact part: this person's numbers for their current shift (the report's
     * shift rules), counted by the report's own code up to `until`, the moment before which
     * everything has arrived. Null when they are not on a shift.
     *
     * `until` is the earliest of: now; this person's own latest push to every store they are
     * connected at, or were in the last 2 minutes (screen_usage_pushes; else their latest push
     * anywhere); and, for every station they are connected to or were in the last 2 minutes,
     * that station's latest witness push (stations.last_witness_at); less SETTLED_MARGIN_SECONDS.
     * A station that has been silent for SETTLE_SILENT_SECONDS is left out: it is down, and its
     * rows, should it ever send any for that time, reach the report late like any late push.
     *
     * Why a row older than `until` cannot arrive later: each page sends its whole journal on
     * every push, its open segments ending at the push moment, and the push time is that moment
     * on the clock the rows are stored in (store(), StationLinkController::witness()), only moved
     * forward, and only by a batch the page did not cut at its cap. A row sent later is one the
     * page opened after that push, so it starts at or after it, less the back-dating the margin
     * covers. Station rows filed under this person exist only while they are connected to that
     * station, so a station that has not pushed during the connection holds `until` at the
     * connection's start, not at its older mark.
     *
     * @return array{since:int, until:int, totals:array<string, int>}|null  times in ms
     */
    private function settled(ScreenUsageReport $report, int $userId, int $now): ?array
    {
        $shift = $report->currentShift($userId, $now);
        if ($shift === null) {
            return null;
        }
        $since = $shift['start'];
        $until = $now;
        $ts = fn ($at) => Carbon::parse($at, 'UTC')->getTimestamp();
        // Under the strict rules a still face is taken away back-dated to where it stopped
        // moving, up to STILL_FACE_SECONDS before the page flags it: the page's time is final
        // only that long before its push.
        $stillWait = ScreenUsageReport::strictFrom() !== null && $now > ScreenUsageReport::strictFrom() ? self::STILL_FACE_SECONDS : 0;

        // Connected now or lately, as the manager saw it (session) or the station did (st_online).
        // Rows are at most a day long (store(), StationLinkController::witness()): the index on
        // (user_id, started_at) bounds the read.
        $recent = $now - self::SETTLE_RECENT_SECONDS;
        $connections = ScreenUsageSegment::query()->toBase()
            ->where('user_id', $userId)
            ->whereIn('kind', ['session', 'st_online'])
            ->whereNotNull('station_id')
            ->where('started_at', '>', Carbon::createFromTimestamp($recent - 86400, 'UTC'))
            ->where('ended_at', '>=', Carbon::createFromTimestamp($recent, 'UTC'))
            ->groupBy('station_id', 'store_id')
            ->selectRaw('station_id, store_id, MIN(started_at) as connected_at')
            ->get();

        // This person's own pushes: to each store they are connected at (one that has not pushed
        // holds `until` at the shift's start), or, connected nowhere, their latest one.
        $pushes = DB::table('screen_usage_pushes')->where('user_id', $userId)->pluck('pushed_at', 'store_id');
        if ($connections->isNotEmpty()) {
            foreach ($connections->pluck('store_id')->unique() as $storeId) {
                $until = min($until, isset($pushes[$storeId]) ? $ts($pushes[$storeId]) - $stillWait : $since);
            }
        } elseif ($pushes->isNotEmpty()) {
            $until = min($until, $pushes->map($ts)->max() - $stillWait);
        }

        foreach ($connections->groupBy('station_id') as $stationId => $rows) {
            $marks ??= Station::whereIn('id', $connections->pluck('station_id')->unique())->pluck('last_witness_at', 'id');
            $mark = $marks[$stationId] ?? null;
            $heard = max($ts($rows->min('connected_at')), $mark === null ? PHP_INT_MIN : $ts($mark));
            // Silent since then for too long: a station that is down holds nothing back.
            if ($now - $heard >= self::SETTLE_SILENT_SECONDS) {
                continue;
            }
            $until = min($until, $heard);
        }
        // Nothing past the shift's latest connected moment is final: the report counts only time inside
        // the shift, and a new connection that has no length yet does not extend it until it does, so
        // station rows just after the old end would only count later (end-to-end test: 225 s, then 227 s).
        // The margin is for rows back-dated before a push; past the shift's end no push is waited for.
        $until = max($since, $until - self::SETTLED_MARGIN_SECONDS);
        $until = min($until, $shift['end']);

        return [
            'since' => $since * 1000,
            'until' => $until * 1000,
            'totals' => $report->settledTotals($userId, $shift, $until),
        ];
    }
}
