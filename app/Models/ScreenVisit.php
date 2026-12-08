<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One timed visit to a store's stations by a holder of the drive-thru permission
 * (config livekit.drive_thru_permission). It lasts livekit.visit_minutes; each extension,
 * allowed only in the last livekit.visit_extend_window_seconds, adds livekit.visit_extend_minutes.
 * At expires_at the sweep (screens:end-visits) removes its identity from every room in `rooms`.
 */
class ScreenVisit extends Model
{
    protected $fillable = ['store_id', 'user_id', 'rooms', 'started_at', 'expires_at', 'extensions', 'ended_at'];

    protected $casts = [
        'rooms' => 'array',
        'started_at' => 'datetime',
        'expires_at' => 'datetime',
        'ended_at' => 'datetime',
        'extensions' => 'integer',
    ];

    /**
     * The visit's own LiveKit identity. It keeps the managers' `supervisor:` prefix, which the
     * station's witness and the usage relay look for, and is unique per visit, so it never
     * replaces (kicks) a manager or another visitor in the room.
     */
    public function identity(): string
    {
        return 'supervisor:' . $this->store_id . ':visit:' . $this->id;
    }

    public function isActive(): bool
    {
        return $this->ended_at === null && $this->expires_at->isFuture();
    }

    /** Seconds left, never negative. */
    public function secondsLeft(): int
    {
        return max(0, (int) now()->diffInSeconds($this->expires_at, false));
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->where('expires_at', '>', now());
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->where('expires_at', '<=', now());
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'started_at' => $this->started_at->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            // The browser counts down from this, not from expires_at, so its clock doesn't matter.
            'expires_in' => $this->secondsLeft(),
            'extensions' => $this->extensions,
            'extend_minutes' => (int) config('livekit.visit_extend_minutes'),
            'extend_window' => (int) config('livekit.visit_extend_window_seconds'),
        ];
    }
}
