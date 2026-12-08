<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One upload sent to many stores. See the media_broadcasts migration and MediaBroadcaster.
 */
class MediaBroadcast extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_COPYING = 'copying';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'user_name',
        'type',
        'file_name',
        'mime_type',
        'size_bytes',
        'duration_seconds',
        'width',
        'height',
        'is_primary',
        'include_drive_thru',
        'master_path',
        'stores',
        'stations',
        'stores_done',
        'failures',
        'status',
        'stations_count',
        'finished_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'size_bytes' => 'integer',
        'duration_seconds' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'is_primary' => 'boolean',
        'include_drive_thru' => 'boolean',
        'stores' => 'array',
        'stations' => 'array',
        'stores_done' => 'array',
        'failures' => 'array',
        'stations_count' => 'integer',
        'finished_at' => 'datetime',
    ];

    protected $hidden = [
        'master_path',
    ];

    public function media()
    {
        return $this->hasMany(StationMedia::class, 'broadcast_id');
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_DONE, self::STATUS_FAILED], true);
    }
}
