<?php
namespace App\Http\Controllers;

use App\Models\Station;
use App\Models\StationWitnessSegment;
use App\Models\Store;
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
 * The station page also reports what it witnessed (StationWitnessSegment): the report checks
 * a manager's present and talking time against it.
 *
 * join() and witness() are public: the key and device secret are the credentials.
 * index(), rotate() and resetDevice() are HQ only (pizzasys rule: unscoped `screens manager`).
 */
class StationLinkController extends Controller
{
    /** A row ending longer ago than this is not accepted: nothing is back-filled. */
    public const MAX_AGE_DAYS = 7;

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
     * The station page reports what it saw, in batches. Open segments are re-sent with a later
     * ended_at; the browser-made id turns that into an update. `sent_at` moves a batch from a
     * PC with a wrong clock onto server time, as in ScreenUsageController::store().
     */
    public function witness(Request $request)
    {
        $data = $request->validate([
            'key' => 'required|string|min:32|max:128',
            'device' => 'required|string|min:32|max:128',
            'sent_at' => 'nullable|date',
            'segments' => 'required|array|min:1|max:500',
            'segments.*.id' => 'required|ulid',
            'segments.*.kind' => ['required', Rule::in(array_keys(StationWitnessSegment::STATES))],
            'segments.*.state' => 'nullable|string|max:16',
            'segments.*.started_at' => 'required|date',
            'segments.*.ended_at' => 'required|date',
        ]);

        $station = $this->authenticate($request, bind: false);
        if ($station === null) {
            return response()->json(['error' => 'device_mismatch'], 403);
        }

        $now = now();
        $skew = isset($data['sent_at']) ? Carbon::parse($data['sent_at'])->diffInSeconds($now, false) : 0;
        $skew = abs($skew) > 5 ? (int) round($skew) : 0;
        $oldest = $now->copy()->subDays(self::MAX_AGE_DAYS);

        $rows = [];
        foreach ($data['segments'] as $segment) {
            $state = $segment['state'] ?? null;
            if (!in_array($state, StationWitnessSegment::STATES[$segment['kind']], true)) {
                continue;
            }

            $startedAt = Carbon::parse($segment['started_at'])->utc()->addSeconds($skew);
            $endedAt = Carbon::parse($segment['ended_at'])->utc()->addSeconds($skew);
            $duration = $startedAt->diffInSeconds($endedAt, false);
            if ($duration < 0 || $duration > 86400 || $endedAt->gt($now->copy()->addMinute()) || $endedAt->lt($oldest)) {
                continue;
            }

            $rows[] = [
                'id' => strtolower($segment['id']),
                'store_id' => $station->store_id,
                'station_id' => $station->id,
                'kind' => $segment['kind'],
                'state' => $state,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            // A row can only be extended by the station that made it.
            $foreign = StationWitnessSegment::whereIn('id', array_column($rows, 'id'))
                ->where('station_id', '!=', $station->id)->pluck('id')->all();
            $rows = array_values(array_filter($rows, fn (array $r) => !in_array($r['id'], $foreign, true)));
        }
        if ($rows !== []) {
            StationWitnessSegment::upsert($rows, ['id'], ['ended_at', 'updated_at']);
        }

        Station::whereKey($station->id)->update(['last_seen_at' => $now]);

        return response()->noContent();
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
