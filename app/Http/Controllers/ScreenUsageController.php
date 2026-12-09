<?php
namespace App\Http\Controllers;

use App\Models\ScreenControlEvent;
use App\Models\ScreenUsageSegment;
use App\Models\Station;
use App\Models\Store;
use App\Services\ScreenUsageReport;
use Illuminate\Http\Request;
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
        $skew = isset($data['sent_at']) ? Carbon::parse($data['sent_at'])->diffInSeconds(self::receivedAt(), false) : 0;
        $skew = abs($skew) > self::SKEW_MIN_SECONDS ? (int) round($skew) : 0;

        // A bad row (station deleted meanwhile, clock skew) is skipped, not
        // fatal: failing the batch would make the browser resend it forever.
        foreach ($data['segments'] as $segment) {
            $startedAt = Carbon::parse($segment['started_at'])->utc()->addSeconds($skew);
            $endedAt = Carbon::parse($segment['ended_at'])->utc()->addSeconds($skew);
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
            ->where('ended_at', '>', Carbon::parse($data['from'])->utc())
            ->orderBy('started_at')
            ->get(['id', 'station_id', 'kind', 'state', 'surface', 'started_at', 'ended_at', 'talking_seconds']);

        $verifyFrom = ScreenUsageReport::verifyFrom();
        $factsFrom = ScreenUsageReport::factsFrom();
        // The LiveKit room of every station in the answer: the browser's own unsent segments name the room.
        $stationIds = $segments->pluck('station_id')->filter()->unique()->values();
        $rooms = Station::whereIn('id', $stationIds)->pluck('room_name', 'id');
        $reporting = $stationIds->isEmpty() ? [] : array_intersect_key(
            $report->reportingDays(Station::whereIn('id', $stationIds)->distinct()->pluck('store_id')->all(),
                Carbon::parse($data['from'])->getTimestamp(), Carbon::parse($data['to'])->getTimestamp()),
            $stationIds->flip()->all(),
        );

        return response()->json([
            'now' => now()->getTimestampMs(),
            'verify_from' => $verifyFrom === null ? null : $verifyFrom * 1000,
            'facts_from' => $factsFrom === null ? null : $factsFrom * 1000,
            'shift_gap_seconds' => ScreenUsageReport::SHIFT_GAP,
            'shift_max_seconds' => ScreenUsageReport::SHIFT_MAX,
            'rooms' => (object) $rooms->all(),
            'reporting_days' => (object) array_map(fn (array $days) => array_map(fn (array $d) => [$d[0] * 1000, $d[1] * 1000], $days), $reporting),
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
        ]);
    }
}
