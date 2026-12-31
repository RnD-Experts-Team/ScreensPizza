<?php
namespace App\Http\Controllers;

use App\Models\Station;
use App\Models\ScreenUsageSegment;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Stations open from a secret link instead of the store's shared password.
 *
 * The link's key is random and only its SHA-256 is stored. The first device that opens the
 * link becomes the station: the page makes its own device secret, and from then on the link
 * only works together with that secret. Any other device (a phone, a second PC) is refused
 * and counted, so it neither joins the room nor kicks the real station out.
 *
 * The station page also reports what it witnessed, into screen_usage_segments on the `station`
 * surface with the user_id of the manager connected to it: a manager's present and talking
 * time is checked against those rows.
 *
 * join() and witness() are public: the key and device secret are the credentials.
 * index(), rotate() and resetDevice() are HQ only (pizzasys rule: unscoped `screens manager`).
 */
class StationLinkController extends Controller
{
    /**
     * Below this, a gap between the client's `sent_at` and the moment the request arrived is
     * network or server delay, not a wrong clock: a slow request (a queued worker, the Next
     * proxy, a slow link) must never shift good timestamps. Wrong PC clocks are off by minutes or hours.
     */
    private const SKEW_MIN_SECONDS = 60;

    /**
     * A clock offset the page measured itself (a round trip to the server, `clock_offset_ms`) is
     * exact to about a second, so it is applied from this size up. Station PCs whose Windows time
     * service was stopped ran 30 to 50 s behind (Store 17, 2026-12-31): under the 60 s rule their
     * "video received" rows sat that far away from the manager's rows and the time did not count.
     * Below it nothing is shifted: a second or two of jitter between two batches is not worth it.
     */
    public const MEASURED_SKEW_MIN_SECONDS = 5;

    /**
     * Seconds to add to a client's timestamps: its measured offset when it sent one, otherwise
     * arrival minus `sent_at` (only when that is too large to be delay).
     */
    public static function skewSeconds(array $data, Carbon $receivedAt): int
    {
        if (isset($data['clock_offset_ms'])) {
            $skew = $data['clock_offset_ms'] / 1000;

            return abs($skew) >= self::MEASURED_SKEW_MIN_SECONDS ? (int) round($skew) : 0;
        }
        if (! isset($data['sent_at'])) {
            return 0;
        }
        $skew = Carbon::parse($data['sent_at'])->diffInSeconds($receivedAt, false);

        return abs($skew) > self::SKEW_MIN_SECONDS ? (int) round($skew) : 0;
    }

    /** When the request reached PHP (public/index.php), before middleware, auth calls and DB queries. */
    private static function receivedAt(): Carbon
    {
        return defined('LARAVEL_START') ? Carbon::createFromTimestampMs((int) round(LARAVEL_START * 1000)) : now();
    }

    /** A row ending longer ago than this is not accepted: nothing is back-filled. */
    public const MAX_AGE_DAYS = 7;

    /**
     * The page's batch caps (station and manager pages alike): at most 500 rows a push, 120 in a
     * keepalive push (its body is limited to 64 KB). A batch of exactly one of these sizes may have
     * left rows behind in the page's journal, so it does not move the sender's push time forward
     * (last_witness_at, screen_usage_pushes). A batch that size which was in fact complete only
     * delays the live counter until the next, smaller push.
     */
    public const CAPPED_BATCH_SIZES = [120, 500];

    private function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** @return array<string, mixed> */
    private function deviceInfo(Request $request): array
    {
        $info = $request->input('info');
        $info = is_array($info) ? $info : [];

        return array_filter([
            'ua' => isset($info['ua']) ? mb_substr((string) $info['ua'], 0, 300) : null,
            'screen_w' => isset($info['screen_w']) ? (int) $info['screen_w'] : null,
            'screen_h' => isset($info['screen_h']) ? (int) $info['screen_h'] : null,
            'touch' => isset($info['touch']) ? (int) $info['touch'] : null,
            'mobile' => isset($info['mobile']) ? (bool) $info['mobile'] : null,
            'screens' => isset($info['screens']) ? (int) $info['screens'] : null,
            'screen_label' => isset($info['screen_label']) ? mb_substr((string) $info['screen_label'], 0, 120) : null,
            // Through the dashboard's proxy this is the dashboard server, not the station.
            'ip' => $request->ip(),
        ], fn ($v) => $v !== null);
    }

    /**
     * The station behind a key + device secret, or null. A wrong device on a bound link is
     * counted on the station before null is returned.
     */
    private function authenticate(Request $request, bool $bind): ?Station
    {
        $station = Station::where('link_hash', $this->hash((string) $request->input('key')))->first();
        if ($station === null) {
            abort(response()->json(['error' => 'unknown_link'], 404));
        }

        $device = $this->hash((string) $request->input('device'));

        if ($station->device_hash === null) {
            if (!$bind) {
                return null;
            }
            // Bind only if still unbound: of two devices racing for a fresh link, one wins.
            $bound = Station::whereKey($station->id)->whereNull('device_hash')->update([
                'device_hash' => $device,
                'device_bound_at' => now(),
                'device_info' => json_encode($this->deviceInfo($request)),
            ]);
            $station->refresh();
            if ($bound === 1) {
                return $station;
            }
        }

        if (hash_equals((string) $station->device_hash, $device)) {
            return $station;
        }

        Station::whereKey($station->id)->update([
            'rejected_joins' => $station->rejected_joins + 1,
            'last_rejected_at' => now(),
            'last_rejected_info' => json_encode($this->deviceInfo($request)),
        ]);

        return null;
    }

    /** The station page asks for its LiveKit session. */
    public function join(Request $request, LivekitTokenController $tokens)
    {
        $request->validate([
            'key' => 'required|string|min:32|max:128',
            'device' => 'required|string|min:32|max:128',
            'info' => 'nullable|array',
        ]);

        $station = $this->authenticate($request, bind: true);
        if ($station === null) {
            return response()->json(['error' => 'device_mismatch'], 423);
        }

        Station::whereKey($station->id)->update(['last_seen_at' => now()]);
        $storeNumber = (string) Store::whereKey($station->store_id)->value('store_number');

        return response()->json($tokens->stationSession($station, $storeNumber) + [
            'station' => $station->only(['id', 'name', 'room_name', 'type']),
        ]);
    }

    /**
     * The station page reports what it saw, in batches: who was connected (`manager`, its state
     * is the user id the manager's LiveKit token carries), what it measured of each manager
     * (`talk`: their voice arriving at speaking level, `video`: their camera arriving and moving;
     * the state is the user id too) and its own states (`display`, `audio`, `camera`, `mic`).
     * Open segments are re-sent with a later ended_at.
     *
     * Rows go into screen_usage_segments on the `station` surface, each with the user_id of the
     * manager connected at that time: a `manager` segment becomes an `st_online` row, `talk` and
     * `video` become that manager's `st_talk` (speaking) and `st_video` (receiving) rows, and every
     * state segment is cut by the managers connected during it, one `st_*` row per manager
     * (its id is derived from the two segment ids, so a re-send extends the same row). Time with
     * no manager connected has no user and is not stored.
     *
     * `sent_at` moves a batch from a PC with a wrong clock onto server time, as in
     * ScreenUsageController::store().
     */
    public function witness(Request $request)
    {
        $data = $request->validate([
            'key' => 'required|string|min:32|max:128',
            'device' => 'required|string|min:32|max:128',
            'sent_at' => 'nullable|date',
            // The client's own measure of the server's clock minus its own (ms, from a round trip):
            // trusted over arrival − sent_at, which a request held up in a busy server inflates.
            'clock_offset_ms' => 'nullable|integer|between:-86400000,86400000',
            'segments' => 'required|array|min:1|max:500',
            'segments.*.id' => 'required|ulid',
            'segments.*.kind' => ['required', Rule::in(['manager', 'talk', 'video', 'hear', 'online', 'display', 'audio', 'camera', 'mic'])],
            'segments.*.state' => 'nullable|string|max:16',
            'segments.*.started_at' => 'required|date',
            'segments.*.ended_at' => 'required|date',
        ]);

        $station = $this->authenticate($request, bind: false);
        if ($station === null) {
            return response()->json(['error' => 'device_mismatch'], 403);
        }

        $now = now();
        $skew = self::skewSeconds($data, self::receivedAt());
        $oldest = $now->copy()->subDays(self::MAX_AGE_DAYS)->getTimestamp();
        $latest = $now->copy()->addMinute()->getTimestamp();

        // [id => [user id, from, to]], [id => [user id, kind, state, from, to]] and
        // [[id, kind, state, from, to]], in server-time seconds.
        $managers = [];
        $measured = [];
        $states = [];
        foreach ($data['segments'] as $segment) {
            // Both ends to the nearest second: flooring both could turn a short stretch into 0 s.
            $a = self::seconds($segment['started_at']) + $skew;
            $b = self::seconds($segment['ended_at']) + $skew;
            if ($b < $a || $b - $a > 86400 || $b > $latest || $b < $oldest) {
                continue;
            }
            $id = strtolower($segment['id']);
            $state = $segment['state'] ?? null;
            $kind = 'st_'.$segment['kind'];

            if ($segment['kind'] === 'manager') {
                if ($state !== null && ctype_digit($state)) {
                    $managers[$id] = [(int) $state, $a, $b];
                }
            } elseif (in_array($segment['kind'], ['talk', 'video', 'hear'], true)) {
                // Per manager like `manager`: the state names whose voice / camera it is.
                if ($state !== null && ctype_digit($state)) {
                    $measured[$id] = [(int) $state, $kind, ScreenUsageSegment::STATION_KINDS[$kind][0], $a, $b];
                }
            } elseif ($kind !== 'st_online' && in_array($state, ScreenUsageSegment::STATION_KINDS[$kind], true)) {
                $states[] = [$id, $kind, $state, $a, $b];
            }
        }

        // Managers connected earlier whose segment was already delivered: a long state segment
        // still open now is cut by them too, into the same rows as before.
        if ($states !== []) {
            $earlier = ScreenUsageSegment::query()->toBase()
                ->where('station_id', $station->id)
                ->where('kind', 'st_online')
                ->where('started_at', '<', Carbon::createFromTimestamp(max(array_column($states, 4)), 'UTC'))
                ->where('ended_at', '>', Carbon::createFromTimestamp(min(array_column($states, 3)), 'UTC'))->where('started_at', '>=', ScreenUsageSegment::overlapFloor(Carbon::createFromTimestamp(min(array_column($states, 3)), 'UTC')))
                ->get(['id', 'user_id', 'started_at', 'ended_at']);
            foreach ($earlier as $row) {
                $managers[$row->id] ??= [
                    (int) $row->user_id,
                    Carbon::parse($row->started_at, 'UTC')->getTimestamp(),
                    Carbon::parse($row->ended_at, 'UTC')->getTimestamp(),
                ];
            }
        }

        // user_id is tied to the users table: a manager not replicated here yet is skipped.
        $names = User::whereIn('id', array_unique(array_merge(array_column($managers, 0), array_column($measured, 0))))->pluck('name', 'id');

        $rows = [];
        $row = fn (string $id, int $userId, string $kind, ?string $state, int $a, int $b) => [
            'id' => $id,
            'store_id' => $station->store_id,
            'station_id' => $station->id,
            'user_id' => $userId,
            'user_name' => $names[$userId],
            'kind' => $kind,
            'state' => $state,
            'surface' => ScreenUsageSegment::SURFACE_STATION,
            'started_at' => Carbon::createFromTimestamp($a, 'UTC'),
            'ended_at' => Carbon::createFromTimestamp($b, 'UTC'),
            'talking_seconds' => 0,
            'end_reason' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        foreach ($managers as $managerId => [$userId, $from, $to]) {
            if (!isset($names[$userId])) {
                continue;
            }
            $rows[$managerId] = $row($managerId, $userId, 'st_online', null, $from, $to);
            foreach ($states as [$stateId, $kind, $state, $a, $b]) {
                if (min($b, $to) > max($a, $from)) {
                    // 26 characters, as the table's ids: the same pair always gives the same row.
                    $id = substr(hash('sha256', $stateId.'|'.$managerId), 0, 26);
                    $rows[$id] = $row($id, $userId, $kind, $state, max($a, $from), min($b, $to));
                }
            }
        }
        foreach ($measured as $id => [$userId, $kind, $state, $a, $b]) {
            if (isset($names[$userId])) {
                $rows[$id] = $row($id, $userId, $kind, $state, $a, $b);
            }
        }

        if ($rows !== []) {
            // Only this station's own rows can be extended: never a manager's, never another station's.
            $foreign = ScreenUsageSegment::whereIn('id', array_keys($rows))
                ->where(fn ($q) => $q->where('station_id', '!=', $station->id)->orWhereNull('station_id')
                    ->orWhere('surface', '!=', ScreenUsageSegment::SURFACE_STATION))
                ->pluck('id')->all();
            $rows = array_diff_key($rows, array_flip($foreign));
        }
        if ($rows !== []) {
            ScreenUsageSegment::upsert(array_values($rows), ['id'], ['ended_at', 'updated_at']);
        }

        Station::whereKey($station->id)->update(['last_seen_at' => $now]);

        // The moment this push was made, on the clock its rows are stored in. The page sends its
        // whole journal each time, the open segments ending at that moment (`sent_at`), so every
        // row it sends later is one it opened after it: started at or after this mark (rounding
        // to the nearest second keeps that order). GET /usage/mine counts only up to it.
        // A push that arrives after a later one does not move the mark back, and a batch cut at
        // the page's cap (CAPPED_BATCH_SIZES) does not move it at all: rows may be left behind.
        if (!in_array(count($data['segments']), self::CAPPED_BATCH_SIZES, true)) {
            $mark = Carbon::createFromTimestamp(isset($data['sent_at']) ? self::seconds($data['sent_at']) + $skew : $now->getTimestamp(), 'UTC');
            Station::whereKey($station->id)
                ->where(fn ($q) => $q->whereNull('last_witness_at')->orWhere('last_witness_at', '<', $mark))
                ->update(['last_witness_at' => $mark]);
        }

        return response()->noContent();
    }

    /** A client timestamp as Unix seconds, rounded to the nearest second. */
    public static function seconds(string $at): int
    {
        return (int) round(Carbon::parse($at)->getPreciseTimestamp(3) / 1000);
    }

    /** HQ: every station of a store with the state of its link. */
    public function index(Request $request)
    {
        $data = $request->validate(['store' => 'required|string']);
        $store = Store::where('store_number', $data['store'])->firstOrFail(['id']);

        $stations = Station::where('store_id', $store->id)->orderBy('name')->get()
            ->map(fn (Station $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'room_name' => $s->room_name,
                'type' => $s->type,
                'has_link' => $s->link_hash !== null,
                'link_created_at' => $s->link_created_at?->toIso8601String(),
                'device_bound_at' => $s->device_bound_at?->toIso8601String(),
                'device_info' => $s->device_info,
                'last_seen_at' => $s->last_seen_at?->toIso8601String(),
                'rejected_joins' => $s->rejected_joins,
                'last_rejected_at' => $s->last_rejected_at?->toIso8601String(),
                'last_rejected_info' => $s->last_rejected_info,
            ]);

        return response()->json(['stations' => $stations->values()]);
    }

    /**
     * HQ: make the station's link, or replace it. The old link stops working and the device
     * binding is cleared. The key is returned this once; only its hash is kept.
     */
    public function rotate(Station $station)
    {
        $key = bin2hex(random_bytes(24));

        Station::whereKey($station->id)->update([
            'link_hash' => $this->hash($key),
            'link_created_at' => now(),
            'device_hash' => null,
            'device_bound_at' => null,
            'device_info' => null,
            'rejected_joins' => 0,
            'last_rejected_at' => null,
            'last_rejected_info' => null,
        ]);

        return response()->json(['key' => $key]);
    }

    /** HQ: keep the link but let the next device that opens it become the station. */
    public function resetDevice(Station $station)
    {
        Station::whereKey($station->id)->update([
            'device_hash' => null,
            'device_bound_at' => null,
            'device_info' => null,
        ]);

        return response()->noContent();
    }
}
