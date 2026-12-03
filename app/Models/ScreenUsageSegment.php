<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ScreenUsageSegment extends Model
{
    use HasUlids;

    /**
     * tab (hidden): the Screen Project tab is hidden. device (virtual): the camera is a
     * virtual one. liveness (static): the face has not moved at all, as a photo.
     */
    public const KINDS = ['session', 'main', 'camera', 'mic', 'talk_all', 'tab', 'device', 'liveness'];
    /** camera `unverified`: on and uncovered, but the face detector could not run. Never present. */
    public const STATES = ['visible', 'no_face', 'covered', 'unverified', 'open', 'dead', 'hidden', 'virtual', 'static'];
    public const SURFACES = ['page', 'pip'];

    protected $fillable = [
        'id',
        'store_id',
        'station_id',
        'user_id',
        'user_name',
        'kind',
        'state',
        'surface',
        'started_at',
        'ended_at',
        'talking_seconds',
        'end_reason',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'talking_seconds' => 'integer',
    ];
}
