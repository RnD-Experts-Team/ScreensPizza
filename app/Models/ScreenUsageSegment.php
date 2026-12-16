<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One table, two writers.
 *
 * The manager's browser (POST /{storeId}/usage/segments, the manager's token) writes how the
 * manager used Screen Project: KINDS / STATES on SURFACES.
 *
 * The station page (POST /station-link/witness, the station's link and device) writes what the
 * station saw WHILE that manager was connected to it: STATION_KINDS on SURFACE_STATION, with
 * the manager's user_id. The manager's endpoint only accepts KINDS and SURFACES, so a manager
 * cannot write a station row.
 */
class ScreenUsageSegment extends Model
{
    use HasUlids;

    /**
     * tab (hidden): the Screen Project tab is hidden. device (virtual): the camera is a
     * virtual one. liveness (static): the face has not moved at all, as a photo.
     * share (screen / audio / link): the manager shared to the station (`room`).
     * control: a remote change the manager made to a station, a moment (started = ended);
     * these are not kept here but in screen_control_events (ScreenControlEvent).
     */
    /** speak: the manager's own LiveKit speaking detection, per station room their mic is published to. */
    public const KINDS = ['session', 'main', 'camera', 'mic', 'talk_all', 'tab', 'device', 'liveness', 'share', 'control', 'speak'];
    /** camera `unverified`: on and uncovered, but the face detector could not run. Never present. */
    public const STATES = ['visible', 'no_face', 'covered', 'unverified', 'open', 'dead', 'hidden', 'virtual', 'static',
        'screen', 'audio', 'link'];
    public const SURFACES = ['page', 'pip'];

    public const SURFACE_STATION = 'station';
    /**
     * Station rows, kind => states: st_online (the manager is connected to the station),
     * st_display (its page really on screen, or not), st_audio (its speaker really audible in
     * the room, or not), st_camera (its camera), st_mic (only trouble is recorded). Camera and
     * mic `off`: switched off from the dashboard by a manager (who: screen_control_events).
     * st_talk (the manager's voice arriving at the station at speaking level) and st_video (the
     * manager's camera arriving and moving there) are measured per manager, like st_online, and
     * so is st_hear (the manager's microphone audio arriving and decoded there, at any level).
     */
    public const STATION_KINDS = [
        'st_online' => [null],
        'st_display' => ['shown', 'hidden'],
        'st_audio' => ['heard', 'silent'],
        'st_camera' => ['ok', 'covered', 'missing', 'off'],
        'st_mic' => ['missing', 'dead', 'off'],
        'st_talk' => ['speaking'],
        'st_video' => ['receiving'],
        'st_hear' => ['receiving'],
    ];

    /** The longest a row can be: both writers refuse longer ones (ScreenUsageController::store, StationLinkController::witness). */
    public const MAX_ROW_SECONDS = 86400;

    /**
     * The earliest start a row overlapping a range from $from can have. Range queries ask
     * `started_at < to AND ended_at > from`; only started_at is indexed, so without this floor
     * the database reads every older row of the store or user. Add it as `started_at >= floor`.
     */
    public static function overlapFloor(\DateTimeInterface|string|int $from): \Illuminate\Support\Carbon
    {
        $at = is_int($from) ? \Illuminate\Support\Carbon::createFromTimestamp($from, 'UTC') : \Illuminate\Support\Carbon::parse($from)->utc();

        return $at->copy()->subSeconds(self::MAX_ROW_SECONDS);
    }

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
