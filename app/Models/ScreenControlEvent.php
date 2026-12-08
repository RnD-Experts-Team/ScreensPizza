<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One remote change a manager made to a station from the Screens page: its mic or camera on /
 * off, which camera / mic / speaker it uses, its voice or media volume, full screen, which
 * monitor(s) it shows on, a share started or stopped. Sent by the manager's browser with its
 * usage segments (kind `control`), so the id is the browser's and a re-send changes nothing.
 */
class ScreenControlEvent extends Model
{
    use HasUlids;

    /** action => what `value` holds. */
    public const ACTIONS = [
        'station_mic' => 'on | off',
        'station_camera' => 'on | off',
        'camera_device' => 'device label',
        'mic_device' => 'device label',
        'speaker_device' => 'device label',
        'voice_volume' => '0-100',
        'media_volume' => '0-100',
        'fullscreen' => 'on | off',
        'monitor' => '1 | 2 | both',
        'share_start' => 'screen | audio | link: <what>',
        'share_stop' => 'screen | audio | link',
    ];

    public $timestamps = false;

    protected $fillable = ['id', 'store_id', 'station_id', 'user_id', 'user_name', 'action', 'value', 'happened_at', 'created_at'];

    protected $casts = [
        'happened_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
