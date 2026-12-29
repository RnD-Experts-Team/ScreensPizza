<?php

namespace App\Console\Commands;

use App\Models\ScreenPlaybackFlag;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes the audio clips of suspected-playback flags older than ScreenPlaybackFlag::CLIP_DAYS.
 * The flag itself (who, where, when) stays. Scheduled daily (routes/console.php).
 */
class PrunePlaybackClipsCommand extends Command
{
    protected $signature = 'usage:prune-playback-clips';

    protected $description = 'Delete suspected-playback audio clips past their retention';

    public function handle(): int
    {
        $old = ScreenPlaybackFlag::whereNotNull('clip_path')
            ->where('clip_at', '<', now()->subDays(ScreenPlaybackFlag::CLIP_DAYS))
            ->orderBy('clip_at')
            ->limit(5000)
            ->get(['id', 'clip_path']);

        foreach ($old as $flag) {
            Storage::disk(ScreenPlaybackFlag::DISK)->delete($flag->clip_path);
            ScreenPlaybackFlag::whereKey($flag->id)->update(['clip_path' => null, 'clip_mime' => null]);
        }
        $this->info("{$old->count()} playback clips deleted.");

        return self::SUCCESS;
    }
}
