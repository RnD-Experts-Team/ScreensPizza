<?php

namespace App\Console\Commands;

use App\Models\ScreenVisit;
use App\Services\Livekit\LivekitRooms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Cuts off timed visits whose deadline has passed: removes the visit's identity from every room
 * it was given. The browser leaves on its own at the deadline; this is what makes it hold for a
 * browser that doesn't (an old page, a closed laptop that wakes up, a tampered one).
 *
 * The scheduler starts it once a minute in the background with --minute, and it sweeps every
 * SWEEP_EVERY seconds until the minute is up (routes/console.php). The schedule itself holds
 * nothing shorter than a minute on purpose: a sub-minute task keeps `schedule:run` busy for
 * its whole minute, and with the workers' "schedule:run; sleep 60" loop that leaves every
 * other minute unchecked, so a once-a-day task can be missed every day.
 */
class EndScreenVisitsCommand extends Command
{
    /** Seconds between sweeps with --minute. */
    public const SWEEP_EVERY = 15;

    /** With --minute, no sweep starts later than this after the first, so the run ends inside its minute. */
    public const LAST_SWEEP_BY = 45;

    protected $signature = 'screens:end-visits
                            {--minute : Sweep every 15 seconds for a minute (how the scheduler runs it)}';

    protected $description = 'Remove timed station visits whose time is up from their LiveKit rooms';

    public function handle(LivekitRooms $rooms): int
    {
        if (!$this->option('minute')) {
            $this->sweep($rooms);

            return self::SUCCESS;
        }

        $start = now();
        for ($offset = 0; $offset <= self::LAST_SWEEP_BY; $offset += self::SWEEP_EVERY) {
            $at = $start->copy()->addSeconds($offset);
            if (now()->lt($at)) {
                Sleep::until($at);
            }
            $this->sweep($rooms);
        }

        return self::SUCCESS;
    }

    /** One pass: ends every visit that is due now. */
    private function sweep(LivekitRooms $rooms): void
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
    }
}
