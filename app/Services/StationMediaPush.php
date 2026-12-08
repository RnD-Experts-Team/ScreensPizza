<?php

namespace App\Services;

use App\Models\Station;
use App\Services\Livekit\LivekitRooms;
use Illuminate\Support\Facades\Log;

/**
 * Tells station screens that their media changed, the same "media-update" message a supervisor's
 * media library sheet sends from the browser (topic "station-media", the full list, primary first).
 * A station that is offline gets it from its next token instead, so a failure is only logged.
 */
class StationMediaPush
{
    public function __construct(private LivekitRooms $rooms)
    {
    }

    /** @param  iterable<Station>  $stations */
    public function push(iterable $stations): void
    {
        foreach ($stations as $station) {
            $media = $station->media()->get()->map(fn ($m) => $m->toArray())->values()->all();

            try {
                $this->rooms->sendData(
                    $station->room_name,
                    (string) json_encode(['type' => 'media-update', 'media' => $media]),
                    'station-media',
                );
            } catch (\Throwable $e) {
                Log::info('Station media push skipped', ['room' => $station->room_name, 'reason' => $e->getMessage()]);
            }
        }
    }
}
