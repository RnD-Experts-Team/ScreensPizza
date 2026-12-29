<?php
namespace App\Http\Controllers;

use App\Models\ScreenPlaybackFlag;
use App\Models\Station;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Suspected playback on a manager's mic: a talking stretch that ran long with almost no gaps
 * (a song or a recording next to the mic, not a person speaking). The manager's own page
 * measures it and reports the flag with a short clip of the mic; HQ reads the flags and
 * listens to the clips in the monitoring report. A flag changes no counted time.
 */
class ScreenPlaybackController extends Controller
{
    /** As ScreenUsageController::store(): a smaller gap is delay, not a wrong clock. */
    private const SKEW_MIN_SECONDS = 60;
    private const LIST_MAX_DAYS = 31;
    private const LIST_LIMIT = 2000;

    /** What the file really is (finfo) => what it is served as. Audio-only WebM / MP4 are often detected as video. */
    private const CLIP_TYPES = [
        'audio/webm' => 'audio/webm',
        'video/webm' => 'audio/webm',
        'audio/ogg' => 'audio/ogg',
        'application/ogg' => 'audio/ogg',
        'audio/mp4' => 'audio/mp4',
        'video/mp4' => 'audio/mp4',
        'audio/x-m4a' => 'audio/mp4',
    ];

    /**
     * The manager's page reports one flag: first when it is raised (with the clip), again when
     * the stretch ends (the later ended_at). Who and which store come from the token.
     */
    public function store(Request $request, string $StoreId)
    {
        $store = Store::where('store_number', $StoreId)->firstOrFail(['id']);

        $data = $request->validate([
            'id' => 'required|ulid',
            'room' => 'nullable|string',
            'started_at' => 'required|date',
            'ended_at' => 'required|date',
            'quiet_permille' => 'required|integer|between:0,1000',
            'sent_at' => 'nullable|date',
            'clock_offset_ms' => 'nullable|integer|between:-86400000,86400000',
            'file' => 'nullable|file|max:' . ScreenPlaybackFlag::CLIP_MAX_KB,
        ]);

        $userId = (int) $request->attributes->get('authz_user_id');
        $now = now();
        $skew = match (true) {
            isset($data['clock_offset_ms']) => $data['clock_offset_ms'] / 1000,
            isset($data['sent_at']) => Carbon::parse($data['sent_at'])->diffInSeconds($now, false),
            default => 0,
        };
        $skew = abs($skew) > self::SKEW_MIN_SECONDS ? (int) round($skew) : 0;
        $startedAt = Carbon::createFromTimestamp(StationLinkController::seconds($data['started_at']) + $skew, 'UTC');
        $endedAt = Carbon::createFromTimestamp(StationLinkController::seconds($data['ended_at']) + $skew, 'UTC');
        $duration = $startedAt->diffInSeconds($endedAt, false);
        if ($duration < 0 || $duration > 86400 || $endedAt->gt($now->copy()->addMinute())
            || $endedAt->lt($now->copy()->subDays(StationLinkController::MAX_AGE_DAYS))) {
            abort(422, 'The flag is outside the accepted time.');
        }

        $stationId = null;
        if (($data['room'] ?? null) !== null) {
            $stationId = Station::where('store_id', $store->id)->where('room_name', $data['room'])->value('id');
            if ($stationId === null) {
                abort(422, 'Unknown station.');
            }
        }

        $id = strtolower($data['id']);
        $flag = ScreenPlaybackFlag::find($id);
        // A re-send updates the sender's own flag only.
        if ($flag !== null && $flag->user_id !== $userId) {
            abort(403);
        }
        $flag ??= new ScreenPlaybackFlag(['id' => $id, 'user_id' => $userId, 'started_at' => $startedAt]);
        $flag->fill([
            'store_id' => $store->id,
            'station_id' => $stationId,
            'user_name' => $request->attributes->get('authz_user_name'),
            'ended_at' => $flag->exists && $flag->ended_at->gt($endedAt) ? $flag->ended_at : $endedAt,
            'quiet_permille' => $data['quiet_permille'],
        ]);

        // One clip per flag: the first one sent is kept.
        // The field is named `file`: the auth middleware leaves that name out of what it sends to pizzasys.
        $clip = $request->file('file');
        if ($clip !== null && $flag->clip_path === null) {
            $served = self::CLIP_TYPES[(string) $clip->getMimeType()] ?? null;
            if ($served === null) {
                abort(422, 'The clip is not an audio recording.');
            }
            $flag->clip_path = $clip->storeAs(ScreenPlaybackFlag::CLIP_DIR, $id, ScreenPlaybackFlag::DISK);
            $flag->clip_mime = $served;
            $flag->clip_at = $now;
        }
        $flag->save();

        return response()->noContent();
    }

    /** The flags of these stores over [from, to), newest first, for the monitoring report. */
    public function index(Request $request)
    {
        $data = $request->validate([
            'stores' => 'required|array|min:1|max:500',
            'stores.*' => 'string',
            'users' => 'nullable|array|max:500',
            'users.*' => 'integer',
            'from' => 'required|date',
            'to' => 'required|date|after:from',
        ]);
        $stores = $this->stores($data['stores']);
        $from = Carbon::parse($data['from'])->utc();
        $to = Carbon::parse($data['to'])->utc();
        if ($from->diffInDays($to) > self::LIST_MAX_DAYS) {
            abort(422, 'Range cannot exceed ' . self::LIST_MAX_DAYS . ' days.');
        }

        $flags = ScreenPlaybackFlag::whereIn('store_id', array_keys($stores))
            ->when(!empty($data['users']), fn ($q) => $q->whereIn('user_id', $data['users']))
            ->where('started_at', '>=', $from)
            ->where('started_at', '<', $to)
            ->orderByDesc('started_at')
            ->limit(self::LIST_LIMIT)
            ->get();
        $stations = Station::whereIn('id', $flags->pluck('station_id')->filter()->unique())->pluck('name', 'id');

        return response()->json([
            'clip_days' => ScreenPlaybackFlag::CLIP_DAYS,
            'flags' => $flags->map(fn (ScreenPlaybackFlag $f) => [
                'id' => $f->id,
                'store' => $stores[$f->store_id] ?? null,
                'station' => $f->station_id ? ($stations[$f->station_id] ?? "#{$f->station_id}") : null,
                'user_id' => $f->user_id,
                'user_name' => $f->user_name,
                'started_at' => $f->started_at->toIso8601String(),
                'ended_at' => $f->ended_at->toIso8601String(),
                'seconds' => (int) $f->started_at->diffInSeconds($f->ended_at),
                'quiet_permille' => $f->quiet_permille,
                'has_clip' => $f->clip_path !== null,
            ])->values(),
        ]);
    }

    /** One flag's clip. `stores` must hold the flag's store (the auth server checks the caller at each). */
    public function clip(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|ulid',
            'stores' => 'required|array|min:1|max:500',
            'stores.*' => 'string',
        ]);
        $stores = $this->stores($data['stores']);
        $flag = ScreenPlaybackFlag::whereKey(strtolower($data['id']))->whereIn('store_id', array_keys($stores))->first();
        $disk = Storage::disk(ScreenPlaybackFlag::DISK);
        if ($flag === null || $flag->clip_path === null || !$disk->exists($flag->clip_path)) {
            abort(404, 'No clip.');
        }

        return response($disk->get($flag->clip_path), 200, [
            'Content-Type' => $flag->clip_mime ?? 'audio/webm',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** @return array<int, string> store id => store number */
    private function stores(array $numbers): array
    {
        $stores = Store::whereIn('store_number', $numbers)->pluck('store_number', 'id')->all();
        if ($stores === []) {
            abort(404, 'None of the stores were found.');
        }

        return $stores;
    }
}
