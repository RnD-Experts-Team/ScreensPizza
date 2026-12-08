<?php

namespace App\Http\Controllers;

use App\Jobs\CopyMediaBroadcast;
use App\Models\MediaBroadcast;
use App\Models\Station;
use App\Models\StationMedia;
use App\Models\Store;
use App\Services\MediaBroadcaster;
use App\Services\StationMediaPush;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The media library across stores, for holders of `screens media` (a store-scoped permission:
 * pizzasys checks it at EVERY store the request names, see ScreensAuthRulesSeeder).
 *
 *  - GET    /media-library?stores[]=…           every station's media at those stores + recent uploads
 *  - POST   /media-library/uploads              {stores[], total_chunks} → upload_id
 *  - POST   /media-library/uploads/{id}/chunks/{i}?store=X   one chunk (X = one of the upload's stores)
 *  - POST   /media-library/uploads/{id}/complete {stores[], stations[]?, …}  assembles the file ONCE, then
 *           MediaBroadcaster copies it once per store, after the response (202)
 *  - POST   /media-library/media/primary        {stores[], ids[]} make each the primary of its station
 *  - DELETE /media-library/media                {stores[], ids[]} delete them
 *
 * Every store this controller touches must be in the request's `stores`, which is what pizzasys
 * checked: a media id at another store is refused here even when the caller could guess it.
 */
class MediaLibraryController extends Controller
{
    private const MAX_STORES = 200;
    private const RECENT_BROADCASTS = 30;

    public function __construct(private StationMediaPush $push)
    {
    }

    /** @return array<int, string> store id => store number, 404 when one is unknown */
    private function resolveStores(array $numbers): array
    {
        $numbers = array_values(array_unique(array_map('strval', $numbers)));
        $stores = Store::whereIn('store_number', $numbers)->pluck('store_number', 'id')->all();

        $missing = array_diff($numbers, array_values($stores));
        if ($missing !== []) {
            abort(404, 'Store not found: ' . implode(', ', $missing));
        }

        return $stores;
    }

    private function storesRule(): array
    {
        return [
            'stores' => 'required|array|min:1|max:' . self::MAX_STORES,
            'stores.*' => 'required|string|distinct',
        ];
    }

    private function uploadDir(string $uploadId): string
    {
        return 'station-media/broadcast-uploads/' . $uploadId;
    }

    /** The upload's owner and stores, written at init. 404 for anyone else. */
    private function uploadMeta(Request $request, string $uploadId): array
    {
        $file = $this->uploadDir($uploadId) . '/meta.json';
        $meta = Storage::disk('local')->exists($file)
            ? json_decode((string) Storage::disk('local')->get($file), true)
            : null;

        if (!is_array($meta) || (int) ($meta['user_id'] ?? 0) !== (int) $request->attributes->get('authz_user_id')) {
            abort(404, 'Upload not found.');
        }

        return $meta;
    }

    public function index(Request $request)
    {
        $data = $request->validate($this->storesRule());
        $stores = $this->resolveStores($data['stores']);

        $stations = Station::whereIn('store_id', array_keys($stores))
            ->with('media')
            ->orderBy('store_id')
            ->orderByRaw('CASE WHEN type = ? THEN 1 ELSE 0 END', [Station::TYPE_DRIVE_THROUGH])
            ->orderBy('id')
            ->get()
            ->groupBy('store_id');

        $byStore = [];
        foreach ($stores as $storeId => $number) {
            $byStore[] = [
                'store_number' => $number,
                'stations' => ($stations->get($storeId) ?? collect())->map(fn (Station $s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'type' => $s->type,
                    'media' => $s->media->map(fn (StationMedia $m) => $m->toArray())->values(),
                ])->values(),
            ];
        }

        return response()->json([
            'stores' => $byStore,
            'broadcasts' => $this->recentBroadcasts(array_values($stores)),
        ]);
    }

    /** The latest uploads that went to any of these stores, cut down to these stores. */
    private function recentBroadcasts(array $numbers): Collection
    {
        return MediaBroadcast::latest('id')
            ->limit(200)
            ->get()
            ->map(function (MediaBroadcast $b) use ($numbers) {
                $mine = array_values(array_intersect((array) $b->stores, $numbers));
                if ($mine === []) {
                    return null;
                }

                return [
                    'id' => $b->id,
                    'type' => $b->type,
                    'file_name' => $b->file_name,
                    'size_bytes' => $b->size_bytes,
                    'is_primary' => $b->is_primary,
                    'include_drive_thru' => $b->include_drive_thru,
                    'status' => $b->status,
                    'user_name' => $b->user_name,
                    'stores' => $mine,
                    'stores_done' => array_values(array_intersect((array) ($b->stores_done ?? []), $mine)),
                    'failures' => array_values(array_filter(
                        (array) ($b->failures ?? []),
                        fn ($f) => ($f['store'] ?? null) === null || in_array($f['store'], $mine, true),
                    )),
                    'created_at' => $b->created_at?->toIso8601String(),
                    'finished_at' => $b->finished_at?->toIso8601String(),
                ];
            })
            ->filter()
            ->take(self::RECENT_BROADCASTS)
            ->values();
    }

    public function initUpload(Request $request)
    {
        $data = $request->validate($this->storesRule() + [
            'total_chunks' => 'required|integer|min:1',
        ]);
        $this->resolveStores($data['stores']);

        $uploadId = (string) Str::uuid();
        Storage::disk('local')->put($this->uploadDir($uploadId) . '/meta.json', (string) json_encode([
            'user_id' => (int) $request->attributes->get('authz_user_id'),
            'stores' => array_values($data['stores']),
            'total_chunks' => (int) $data['total_chunks'],
        ]));

        return response()->json([
            'upload_id' => $uploadId,
            'total_chunks' => (int) $data['total_chunks'],
        ]);
    }

    public function uploadChunk(Request $request, string $uploadId, int $chunkIndex)
    {
        $meta = $this->uploadMeta($request, $uploadId);

        // pizzasys checked the permission at ?store=; it must be one of the stores chosen at init.
        $store = (string) $request->query('store', '');
        if (!in_array($store, (array) $meta['stores'], true)) {
            abort(403, 'The store is not one this upload was started for.');
        }

        if ($chunkIndex < 0 || $chunkIndex >= (int) $meta['total_chunks']) {
            abort(422, 'Invalid chunk index.');
        }

        $data = $request->validate([
            'chunk' => 'required|file',
        ]);

        Storage::disk('local')->putFileAs($this->uploadDir($uploadId), $data['chunk'], $chunkIndex . '.part');

        return response()->json([
            'upload_id' => $uploadId,
            'chunk_index' => $chunkIndex,
        ]);
    }

    public function completeUpload(Request $request, string $uploadId)
    {
        $data = $request->validate($this->storesRule() + [
            'type' => 'required|string|in:image,video',
            'file_name' => 'required|string|max:255',
            'mime_type' => 'nullable|string|max:100',
            'total_size' => 'required|integer|min:1',
            'total_chunks' => 'required|integer|min:1',
            'duration_seconds' => 'nullable|integer|min:0',
            'width' => 'nullable|integer|min:1',
            'height' => 'nullable|integer|min:1',
            'is_primary' => 'nullable|boolean',
            'include_drive_thru' => 'nullable|boolean',
            // The screens to put it on; leave out for every station of each store.
            'stations' => 'nullable|array|min:1|max:5000',
            'stations.*' => 'required|integer|distinct',
        ]);

        $meta = $this->uploadMeta($request, $uploadId);
        $outside = array_diff($data['stores'], (array) $meta['stores']);
        if ($outside !== []) {
            abort(422, 'These stores were not part of the upload: ' . implode(', ', $outside));
        }
        if ((int) $data['total_chunks'] !== (int) $meta['total_chunks']) {
            abort(422, 'total_chunks does not match the upload.');
        }
        $stores = $this->resolveStores($data['stores']);

        // Every chosen screen must be at one of the chosen stores (what pizzasys checked).
        $stations = isset($data['stations']) ? array_map('intval', $data['stations']) : null;
        if ($stations !== null) {
            $found = Station::whereIn('id', $stations)->whereIn('store_id', array_keys($stores))->count();
            if ($found !== count($stations)) {
                abort(422, 'Some of the chosen screens are not at the chosen stores.');
            }
        }

        $master = $this->assemble($uploadId, $data);

        $broadcast = MediaBroadcast::create([
            'user_id' => (int) $request->attributes->get('authz_user_id'),
            'user_name' => $request->attributes->get('authz_user_name'),
            'type' => $data['type'],
            'file_name' => $data['file_name'],
            'mime_type' => $data['mime_type'] ?? null,
            'size_bytes' => (int) $data['total_size'],
            'duration_seconds' => $data['duration_seconds'] ?? null,
            'width' => $data['width'] ?? null,
            'height' => $data['height'] ?? null,
            'is_primary' => (bool) ($data['is_primary'] ?? false),
            'include_drive_thru' => (bool) ($data['include_drive_thru'] ?? false),
            'master_path' => $master,
            'stores' => array_values($data['stores']),
            'stations' => $stations,
            'status' => MediaBroadcast::STATUS_PENDING,
        ]);

        CopyMediaBroadcast::dispatch($broadcast->id)->afterResponse();

        return response()->json([
            'broadcast' => [
                'id' => $broadcast->id,
                'status' => $broadcast->status,
                'stores' => $broadcast->stores,
            ],
        ], 202);
    }

    /** Joins the chunks into the master file (public disk, beside the copies), once. */
    private function assemble(string $uploadId, array $data): string
    {
        $dir = $this->uploadDir($uploadId);
        $total = (int) $data['total_chunks'];

        for ($i = 0; $i < $total; $i++) {
            if (!Storage::disk('local')->exists($dir . '/' . $i . '.part')) {
                abort(422, 'Missing chunks.');
            }
        }

        $extension = strtolower(pathinfo($data['file_name'], PATHINFO_EXTENSION));
        $extension = preg_match('/^[a-z0-9]{1,8}$/', $extension) ? $extension : ($data['type'] === 'video' ? 'mp4' : 'jpg');
        $master = 'station-media/broadcasts/' . $uploadId . '.' . $extension;

        $disk = Storage::disk(MediaBroadcaster::DISK);
        $fullPath = $disk->path($master);
        if (!is_dir(dirname($fullPath))) {
            mkdir(dirname($fullPath), 0755, true);
        }

        $output = fopen($fullPath, 'wb');
        if ($output === false) {
            abort(500, 'Unable to create output file.');
        }

        try {
            for ($i = 0; $i < $total; $i++) {
                $input = fopen(Storage::disk('local')->path($dir . '/' . $i . '.part'), 'rb');
                if ($input === false) {
                    throw new \RuntimeException('Unable to read chunk: ' . $i);
                }
                stream_copy_to_stream($input, $output);
                fclose($input);
            }
        } finally {
            fclose($output);
        }

        if ((int) (filesize($fullPath) ?: 0) !== (int) $data['total_size']) {
            @unlink($fullPath);
            abort(422, 'Final file size does not match expected size.');
        }

        Storage::disk('local')->deleteDirectory($dir);

        return $master;
    }

    /**
     * The media rows asked for, each at one of the request's stores. 404 when an id is unknown
     * or belongs to a store the request did not name (pizzasys only checked those).
     */
    private function mediaAtStores(array $ids, array $stores): Collection
    {
        $media = StationMedia::whereIn('id', $ids)->with('station')->get();

        foreach ($ids as $id) {
            $item = $media->firstWhere('id', (int) $id);
            if (!$item || !array_key_exists((int) $item->station->store_id, $stores)) {
                abort(404, "Media {$id} not found at these stores.");
            }
        }

        return $media;
    }

    /** One LiveKit call per station: many stores' worth would hold the answer up, so after it. */
    private function pushAfterResponse(Collection $media): void
    {
        $stations = $media->pluck('station')->unique('id')->values();
        app()->terminating(fn () => $this->push->push($stations));
    }

    public function setPrimary(Request $request)
    {
        $data = $request->validate($this->storesRule() + [
            'ids' => 'required|array|min:1|max:1000',
            'ids.*' => 'required|integer|distinct',
        ]);
        $stores = $this->resolveStores($data['stores']);
        $media = $this->mediaAtStores($data['ids'], $stores);

        if ($media->pluck('station_id')->duplicates()->isNotEmpty()) {
            abort(422, 'A station can have one primary media only.');
        }

        foreach ($media as $item) {
            StationMedia::where('station_id', $item->station_id)->update(['is_primary' => false]);
            $item->update(['is_primary' => true]);
        }

        $this->pushAfterResponse($media);

        return response()->json([
            'primary_ids' => $media->pluck('id')->values(),
        ]);
    }

    public function destroy(Request $request)
    {
        $data = $request->validate($this->storesRule() + [
            'ids' => 'required|array|min:1|max:1000',
            'ids.*' => 'required|integer|distinct',
        ]);
        $stores = $this->resolveStores($data['stores']);
        $media = $this->mediaAtStores($data['ids'], $stores);

        foreach ($media as $item) {
            $item->deleteWithFile();
        }

        $this->pushAfterResponse($media);

        return response()->json([
            'deleted_ids' => $media->pluck('id')->values(),
        ]);
    }
}
