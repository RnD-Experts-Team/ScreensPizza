<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class StationWitnessSegment extends Model
{
    use HasUlids;

    /** kind => the states it can be in (null: the kind has no state). */
    public const STATES = [
        'online' => [null],
        'display' => ['shown', 'hidden'],
        'audio' => ['heard', 'silent'],
        // missing: unplugged, or the capture ended and cannot be restarted.
        'camera' => ['ok', 'covered', 'missing'],
        // Only trouble is recorded: missing (unplugged) or dead (no signal at all).
        'mic' => ['missing', 'dead'],
    ];

    protected $fillable = ['id', 'store_id', 'station_id', 'kind', 'state', 'started_at', 'ended_at'];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];
}
