<?php

namespace App\Services;

use App\Models\MediaBroadcast;
use App\Models\Station;
use App\Models\StationMedia;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Copies a broadcast's master file to every store it was sent to: ONE copy per store, which
 * the chosen stations of that store point at (no choice = every station, the Drive Thru only
 * when asked). Optionally made the
 * primary media of those stations. Each store's stations hear about it at once (StationMediaPush).
 *
 * Safe to run again on an unfinished broadcast: stores already done are skipped.
 */
class MediaBroadcaster
{
    public const DISK = 'public';

    public function __construct(private StationMediaPush $push)
    {
    }

    public function run(MediaBroadcast $broadcast): void
    {
        if ($broadcast->isFinished()) {
            return;
        }

        $broadcast->update(['status' => MediaBroadcast::STATUS_COPYING]);

        $disk = Storage::disk(self::DISK);
        $master = (string) $broadcast->master_path;

        if ($master === '' || !$disk->exists($master)) {
            $broadcast->update([
                'status' => MediaBroadcast::STATUS_FAILED,
                'failures' => [['store' => null, 'error' => 'The uploaded file is gone.']],
                'finished_at' => now(),
            ]);
            return;
        }

        $done = (array) ($broadcast->stores_done ?? []);
        $failures = (array) ($broadcast->failures ?? []);
        $stationsCount = (int) $broadcast->stations_count;

        foreach ((array) $broadcast->stores as $storeNumber) {
            if (in_array($storeNumber, $done, true)) {
                continue;
            }

            try {
                $stationsCount += $this->copyToStore($broadcast, (string) $storeNumber, $master);
            } catch (\Throwable $e) {
                $failures[] = ['store' => $storeNumber, 'error' => $e->getMessage()];
            }

            $done[] = $storeNumber;
            $broadcast->update([
                'stores_done' => $done,
                'failures' => $failures ?: null,
                'stations_count' => $stationsCount,
            ]);
        }

        $disk->delete($master);
        $everyStoreFailed = count($failures) > 0 && count($failures) >= count((array) $broadcast->stores);

        $broadcast->update([
            'status' => $everyStoreFailed ? MediaBroadcast::STATUS_FAILED : MediaBroadcast::STATUS_DONE,
            'master_path' => null,
            'finished_at' => now(),
        ]);
    }

    /** @return int how many stations got it */
    private function copyToStore(MediaBroadcast $broadcast, string $storeNumber, string $master): int
    {
        $store = Store::where('store_number', $storeNumber)->first();
        if (!$store) {
            throw new \RuntimeException('Store not found.');
        }

        $chosen = $broadcast->stations;
        $stations = Station::where('store_id', $store->id)
            ->when(
                $chosen !== null,
                fn ($q) => $q->whereIn('id', $chosen),
                fn ($q) => $q->when(!$broadcast->include_drive_thru, fn ($q) => $q->where('type', '!=', Station::TYPE_DRIVE_THROUGH)),
            )
            ->orderBy('id')
            ->get();

        if ($stations->isEmpty()) {
            throw new \RuntimeException($chosen !== null ? 'None of the chosen screens are at this store any more.' : 'The store has no stations.');
        }

        $extension = pathinfo($master, PATHINFO_EXTENSION);
        $copy = 'station-media/' . $storeNumber . '/shared/broadcast-' . $broadcast->id . ($extension !== '' ? '.' . $extension : '');

        $disk = Storage::disk(self::DISK);
        if (!$disk->exists($copy) && !$disk->copy($master, $copy)) {
            throw new \RuntimeException('The file could not be copied.');
        }

        DB::transaction(function () use ($broadcast, $stations, $copy) {
            foreach ($stations as $station) {
                if ($broadcast->is_primary) {
                    StationMedia::where('station_id', $station->id)->update(['is_primary' => false]);
                }

                StationMedia::firstOrCreate(
                    ['station_id' => $station->id, 'broadcast_id' => $broadcast->id],
                    [
                        'type' => $broadcast->type,
                        'is_primary' => $broadcast->is_primary,
                        'storage_disk' => self::DISK,
                        'path' => $copy,
                        'file_name' => $broadcast->file_name,
                        'mime_type' => $broadcast->mime_type,
                        'size_bytes' => $broadcast->size_bytes,
                        'duration_seconds' => $broadcast->duration_seconds,
                        'width' => $broadcast->width,
                        'height' => $broadcast->height,
                    ],
                );
            }
        });

        $this->push->push($stations);

        return $stations->count();
    }
}
