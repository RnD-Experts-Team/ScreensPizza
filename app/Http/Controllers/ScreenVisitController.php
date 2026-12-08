<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\MintsLivekitTokens;
use App\Models\ScreenVisit;
use App\Models\Station;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What holders of the drive-thru permission (config livekit.drive_thru_permission) get:
 *
 *  - the Drive Thru, as it has always worked (the store's shared manager identity, voice only);
 *  - TIMED VISITS to the store's other stations: one visit covers every station they join, lasts
 *    livekit.visit_minutes, and gets its own LiveKit identity, so joining never kicks a manager
 *    or another visitor out of a room, and they are never kicked by them. At the deadline the
 *    browser leaves and screens:end-visits removes the identity from the rooms anyway. Extending
 *    adds livekit.visit_extend_minutes and is allowed only in the last
 *    livekit.visit_extend_window_seconds, so extensions can't be stacked up ahead of time.
 *
 * The auth rules (pizzasys, Screens) require the permission on all three routes.
 */
class ScreenVisitController extends Controller
{
    use MintsLivekitTokens;

    /** POST /{storeId}/tokens/drive-thru: the store's Drive Thru station. */
    public function driveThru(Request $request, string $storeNumber): JsonResponse
    {
        $store = Store::where('store_number', $storeNumber)->firstOrFail();
        $station = Station::where('store_id', $store->id)
            ->where('type', Station::TYPE_DRIVE_THROUGH)
            ->with('media')
            ->first();

        if (!$station) {
            return response()->json(['error' => 'no_drive_thru', 'message' => 'This store has no Drive Thru station.'], 404);
        }

        // The identity the Drive Thru has always used, so it works exactly as before.
        $identity = 'supervisor:' . $store->id;
        $attributes = ['user_id' => (string) $request->attributes->get('authz_user_id')];
        $entry = $this->supervisorRoomEntry($station, $identity, 4 * 60 * 60, $attributes, 'drive_thru', $storeNumber);

        return response()->json([
            'server_url' => config('livekit.host'),
            'storeId' => $storeNumber,
            'store_id' => (int) $store->id,
            'identity' => $identity,
            'station' => ['id' => $station->id, 'name' => $station->name, 'room_name' => $station->room_name],
            'rooms' => [$station->room_name],
            'tokens' => [$entry],
            'permissions' => $this->supervisorPermissions(),
        ]);
    }

    /**
     * POST /{storeId}/tokens/visit[?stations[]=1&stations[]=2]: tokens for the store's stations
     * (never the Drive Thru) inside the caller's visit. A visit still running at this store is
     * reused with its own deadline, so asking again (a retry, a second tab, other stations)
     * never restarts the clock; only once it has ended does joining start a new one.
     */
    public function start(Request $request, string $storeNumber): JsonResponse
    {
        $store = Store::where('store_number', $storeNumber)->firstOrFail();
        $userId = (int) $request->attributes->get('authz_user_id');

        $query = Station::where('store_id', $store->id)
            ->where('type', '!=', Station::TYPE_DRIVE_THROUGH)
            ->with('media');
        if ($request->filled('stations')) {
            $query->whereIn('id', LivekitTokenController::stationIdsFrom($request));
        }
        $stations = $query->get();
        $rooms = $stations->pluck('room_name')->values()->all();

        $visit = ScreenVisit::active()
            ->where('store_id', $store->id)
            ->where('user_id', $userId)
            ->latest('id')
            ->first();

        if ($visit) {
            // Every room it was ever given, so the sweep removes the identity from all of them.
            $visit->rooms = array_values(array_unique(array_merge($visit->rooms ?? [], $rooms)));
            $visit->save();
        } else {
            $now = now();
            $visit = ScreenVisit::create([
                'store_id' => $store->id,
                'user_id' => $userId,
                'rooms' => $rooms,
                'started_at' => $now,
                'expires_at' => $now->copy()->addMinutes((int) config('livekit.visit_minutes')),
            ]);
        }

        $identity = $visit->identity();
        // The token can't be used to join after the deadline. A connected room outlives its
        // token (LiveKit refreshes it), which is why extensions need no new token and why the
        // sweep removes the identity at the deadline.
        $ttl = $visit->secondsLeft() + 60;
        $attributes = ['user_id' => (string) $userId];

        $tokens = $stations
            ->map(fn (Station $station) => $this->supervisorRoomEntry(
                $station, $identity, $ttl, $attributes, 'visit', $storeNumber, ['visit_id' => $visit->id],
            ))
            ->values();

        return response()->json([
            'server_url' => config('livekit.host'),
            'storeId' => $storeNumber,
            'store_id' => (int) $store->id,
            'identity' => $identity,
            'rooms' => $rooms,
            'tokens' => $tokens,
            'permissions' => $this->supervisorPermissions(),
            'visit' => $visit->toPayload(),
        ]);
    }

    /**
     * POST /{storeId}/tokens/visit/{visit}/extend: adds livekit.visit_extend_minutes to the
     * deadline. Only the visitor, only while it runs, only in the last extend window.
     */
    public function extend(Request $request, string $storeNumber, int $visit): JsonResponse
    {
        $store = Store::where('store_number', $storeNumber)->firstOrFail();
        $userId = (int) $request->attributes->get('authz_user_id');

        $model = ScreenVisit::where('id', $visit)
            ->where('store_id', $store->id)
            ->where('user_id', $userId)
            ->first();

        if (!$model) {
            return response()->json(['error' => 'not_found', 'message' => 'Visit not found.'], 404);
        }

        if (!$model->isActive()) {
            return response()->json([
                'error' => 'ended',
                'message' => 'This visit has ended. Join the stations again.',
                'visit' => $model->toPayload(),
            ], 410);
        }

        $window = (int) config('livekit.visit_extend_window_seconds');
        $left = $model->secondsLeft();
        if ($left > $window) {
            return response()->json([
                'error' => 'too_early',
                'message' => "You can extend in the last {$window} seconds of your time.",
                'opens_in' => $left - $window,
                'visit' => $model->toPayload(),
            ], 409);
        }

        $model->expires_at = $model->expires_at->copy()->addMinutes((int) config('livekit.visit_extend_minutes'));
        $model->extensions++;
        $model->save();

        return response()->json(['visit' => $model->toPayload()]);
    }
}
