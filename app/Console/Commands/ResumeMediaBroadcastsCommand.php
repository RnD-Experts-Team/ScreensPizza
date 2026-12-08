<?php

namespace App\Console\Commands;

use App\Jobs\CopyMediaBroadcast;
use App\Models\MediaBroadcast;
use Illuminate\Console\Command;

/**
 * Finishes media broadcasts the server stopped half-way (a deploy or a crash while the copies were
 * being made after the upload's response). A broadcast counts as stalled when it is unfinished and
 * has not moved for 10 minutes; stores already done are skipped. Scheduled (routes/console.php).
 */
class ResumeMediaBroadcastsCommand extends Command
{
    protected $signature = 'screens:media-broadcasts:resume';

    protected $description = 'Finish copying media broadcasts that stopped half-way';

    public function handle(): int
    {
        $stalled = MediaBroadcast::whereIn('status', [MediaBroadcast::STATUS_PENDING, MediaBroadcast::STATUS_COPYING])
            ->where('updated_at', '<', now()->subMinutes(10))
            ->orderBy('id')
            ->pluck('id');

        foreach ($stalled as $id) {
            CopyMediaBroadcast::dispatchSync((int) $id);
            $this->info("Media broadcast {$id} resumed.");
        }

        return self::SUCCESS;
    }
}
