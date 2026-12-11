<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Station extends Model
{
    public const TYPE_STANDARD = 'standard';
    public const TYPE_DRIVE_THROUGH = 'drive_through';

    protected $fillable = [
        'store_id',
        'name',
        'room_name',
        'type',
    ];

    /** The secret link and its device never leave the server; the station list is public. */
    protected $hidden = [
        'link_hash',
        'link_created_at',
        'device_hash',
        'device_bound_at',
        'device_info',
        'last_seen_at',
        'last_witness_at',
        'rejected_joins',
        'last_rejected_at',
        'last_rejected_info',
    ];

    protected $casts = [
        'link_created_at' => 'datetime',
        'device_bound_at' => 'datetime',
        'device_info' => 'array',
        'last_seen_at' => 'datetime',
        'last_witness_at' => 'datetime',
        'rejected_joins' => 'integer',
        'last_rejected_at' => 'datetime',
        'last_rejected_info' => 'array',
    ];

    public function isDriveThrough(): bool
    {
        return $this->type === self::TYPE_DRIVE_THROUGH;
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    /** The StationKiosk kit's last heartbeat. */
    public function kit()
    {
        return $this->hasOne(StationKit::class);
    }

    public function media()
    {
        return $this->hasMany(StationMedia::class)
            ->orderByDesc('is_primary')
            ->orderBy('id');
    }
}
