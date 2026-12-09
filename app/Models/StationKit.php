<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The StationKiosk kit on a station PC, as its last heartbeat reported it (KioskController):
 * kit version, when, the watchdog's facts (screen, speakers, mic) and the updater's state.
 */
class StationKit extends Model
{
    public const UPDATER_STATES = ['ok', 'applying', 'rolled_back', 'verify_failed', 'error'];

    protected $primaryKey = 'station_id';
    public $incrementing = false;

    protected $fillable = ['station_id', 'kit_version', 'last_heartbeat_at', 'facts', 'updater_state', 'updater_note'];

    protected $casts = [
        'last_heartbeat_at' => 'datetime',
        'facts' => 'array',
    ];
}
