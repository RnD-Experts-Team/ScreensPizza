<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class StationMedia extends Model
{
    protected $fillable = [
        'station_id',
        'broadcast_id',
        'type',
        'is_primary',
        'storage_disk',
        'path',
        'file_name',
        'mime_type',
        'size_bytes',
        'duration_seconds',
        'width',
        'height',
    ];

    protected $casts = [
        'broadcast_id' => 'integer',
        'is_primary' => 'boolean',
        'size_bytes' => 'integer',
        'duration_seconds' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
    ];

    protected $appends = [
        'url',
    ];

    protected $hidden = [
        'storage_disk',
        'path',
    ];

    public function station()
    {
        return $this->belongsTo(Station::class);
    }

    public function broadcast()
    {
        return $this->belongsTo(MediaBroadcast::class, 'broadcast_id');
    }

    /**
     * Removes the row and its file. A store's copy of a broadcast is shared by every station
     * of that store, so the file goes only with the last row that points at it.
     */
    public function deleteWithFile(): void
    {
        $shared = self::where('storage_disk', $this->storage_disk)
            ->where('path', $this->path)
            ->whereKeyNot($this->getKey())
            ->exists();

        if (!$shared) {
            Storage::disk($this->storage_disk)->delete($this->path);
        }

        $this->delete();
    }

    public function getUrlAttribute(): string
    {
        return Storage::disk($this->storage_disk)->url($this->path);
    }
}
