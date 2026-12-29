<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Suspected playback on a manager's mic (ScreenPlaybackController): a long talking stretch with
 * almost no gaps. For review only; it changes no counted time. The clip is a few seconds of the
 * mic from the moment the page raised the flag, kept CLIP_DAYS days.
 */
class ScreenPlaybackFlag extends Model
{
    public const DISK = 'local';
    public const CLIP_DIR = 'usage-playback';
    /** Clips are deleted this many days after they were saved (usage:prune-playback-clips). */
    public const CLIP_DAYS = 14;
    /** A clip is about 10 s of Opus (some 40 KB); nothing near this is expected. */
    public const CLIP_MAX_KB = 512;

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id', 'store_id', 'station_id', 'user_id', 'user_name', 'started_at', 'ended_at',
        'quiet_permille', 'clip_path', 'clip_mime', 'clip_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'clip_at' => 'datetime',
        'quiet_permille' => 'integer',
        'user_id' => 'integer',
        'store_id' => 'integer',
    ];
}
