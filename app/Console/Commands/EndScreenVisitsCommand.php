<?php

namespace App\Console\Commands;

use App\Models\ScreenVisit;
use App\Services\Livekit\LivekitRooms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Cuts off timed visits whose deadline has passed: removes the visit's identity from every room
 * it was given. The browser leaves on its own at the deadline; this is what makes it hold for a
 * browser that doesn't (an old page, a closed laptop that wakes up, a tampered one).
 * Scheduled every 15 seconds (routes/console.php).
 */
class EndScreenVisitsCommand extends Command
{
    protected $signature = 'screens:end-visits';

    protected $description = 'Remove timed station visits whose time is up from their LiveKit rooms';

    public function handle(LivekitRooms $rooms): int
    {
        $ended = 0;

        ScreenVisit::due()->orderBy('id')->chunkById(100, function ($visits) use ($rooms, &$ended) {
            foreach ($visits as $visit) {
                foreach ($visit->rooms ?? [] as $room) {
                    try {
                        $rooms->removeParticipant($room, $visit->identity());
                    } catch (\Throwable $e) {
                        // Most often: already gone from that room (left, or never joined it).
                        Log::debug('screens:end-visits: not removed', [
                            'visit' => $visit->id,
                            'room' => $room,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
                $visit->ended_at = now();
                $visit->save();
                $ended++;
            }
        });

        if ($ended > 0) {
            $this->info("Ended {$ended} visit(s).");
        }

        return self::SUCCESS;
    }
}
