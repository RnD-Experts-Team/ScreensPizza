<?php

namespace App\Jobs;

use App\Models\MediaBroadcast;
use App\Services\MediaBroadcaster;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

/**
 * Runs MediaBroadcaster after the upload's response is sent (dispatched ->afterResponse(), so
 * no queue worker is needed and the uploader is not kept waiting while the copies are made).
 * `php artisan screens:media-broadcasts:resume` finishes any the server stopped half-way.
 */
class CopyMediaBroadcast
{
    use Dispatchable;

    public function __construct(public int $broadcastId)
    {
    }

    public function handle(MediaBroadcaster $broadcaster): void
    {
        @set_time_limit(0);
        ignore_user_abort(true);

        // One copier per broadcast: the resume command may find it while the upload's own run is
        // still going. The lock outlives any single store's copy; a crash frees it when it expires.
        $lock = Cache::lock('media-broadcast:' . $this->broadcastId, 3600);
        if (!$lock->get()) {
            return;
        }

        try {
            $broadcast = MediaBroadcast::find($this->broadcastId);
            if ($broadcast) {
                $broadcaster->run($broadcast);
            }
        } finally {
            $lock->release();
        }
    }
}
