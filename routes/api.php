<?php

use App\Http\Controllers\KioskController;
use App\Http\Controllers\StationController;
use App\Http\Controllers\StationLinkController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\LivekitAdminController;
use App\Http\Controllers\LivekitParticipantController;
use App\Http\Controllers\LivekitTokenController;
use App\Http\Controllers\MediaLibraryController;
use App\Http\Controllers\StationMediaController;
use App\Http\Controllers\ScreenPlaybackController;
use App\Http\Controllers\ScreenUsageController;
use App\Http\Controllers\ScreenUsageReportController;
use App\Http\Controllers\ScreenVisitController;
use App\Http\Controllers\ReportDatasetController;
use App\Reports\ReportDatasets;
use Illuminate\Support\Facades\Route;

// Rate limits (AppServiceProvider): `throttle:api` covers every route, ahead of
// the pizzasys call. The two public routes and uploads add their own tier on
// top. The usage heartbeat and upload chunks REPLACE it with their own tier,
// since the general limit is lower and would cap them.

// The report dataset contract (the same in every service). One literal query route per
// dataset (never a {key} parameter), so each dataset has its own pizzasys auth rule.
// At the API root; the body's `stores` are store codes. On the general limit.
Route::get('report-datasets', [ReportDatasetController::class, 'catalog'])->middleware(['throttle:api', 'auth.token.store']);
foreach (ReportDatasets::DATASETS as $dataset) {
    Route::post('report-datasets/'.$dataset::KEY.'/query', [ReportDatasetController::class, 'query'])
        ->defaults('dataset', $dataset::KEY)->middleware(['throttle:api', 'auth.token.store']);
}

// Screen Project monitoring across stores (stores[] = store numbers, checked by the auth server).
Route::middleware(['throttle:api', 'auth.token.store'])->group(function () {
    Route::get('/usage/report', [ScreenUsageReportController::class, 'report']);
    Route::get('/usage/timeline', [ScreenUsageReportController::class, 'timeline']);
    // The store dashboards' slice of it (DSPR V1, Business Reports), under their report permission.
    Route::get('/usage/boots-on-the-ground', [ScreenUsageReportController::class, 'bootsOnTheGround']);
    // The signed-in person's own segments, for the live "Today" view on the Screens page.
    Route::get('/usage/mine', [ScreenUsageController::class, 'mine']);
    // Suspected playback on a manager's mic (a song, a recording): the flags and their clips, for review.
    Route::get('/usage/playback', [ScreenPlaybackController::class, 'index']);
    Route::get('/usage/playback/clip', [ScreenPlaybackController::class, 'clip']);
});
// The same numbers as CSV for Excel, per manager (/usage/export) or cut by the station in the main tile
// (/usage/export/stations): ?start_date=&end_date=[&stores=a,b][&tz=], no stores = every store.
// A shared secret (X-Secret-Key), not a user token: its own rate limit and no pizzasys auth rule.
Route::get('/usage/export', [ScreenUsageReportController::class, 'export'])->middleware(['throttle:service-secret', 'auth.secret.key']);
Route::get('/usage/export/stations', [ScreenUsageReportController::class, 'exportStations'])->middleware(['throttle:service-secret', 'auth.secret.key']);
// The Boots on the Ground workbook as JSON: ?date=[&stores=a,b][&tz=], week/period/quarter/year
// video and voice hours with their comparisons (LC_PIZZA_DATA's ranges) and the week's detail.
Route::get('/usage/export/boots-on-the-ground', [ScreenUsageReportController::class, 'bootsOnTheGroundExport'])->middleware(['throttle:service-secret', 'auth.secret.key']);
// One work day per manager: ?date=[&stores=a,b], name, email, present and talking hours in
// total and per station. Shift-based in the stores' clock, so overnight hours count for the day the shift started.
Route::get('/usage/export/daily', [ScreenUsageReportController::class, 'daily'])->middleware(['throttle:service-secret', 'auth.secret.key']);

// A station opens from its secret link: the key (and the device it is bound to) are the
// credentials, no bearer token. join mints the LiveKit session; witness takes what the station
// page saw (its page on screen, its speaker audible), which the report checks managers against.
Route::post('/station-link/join', [StationLinkController::class, 'join'])->middleware('throttle:station-link');
Route::post('/station-link/witness', [StationLinkController::class, 'witness'])->middleware('throttle:station-witness');
// HQ only (unscoped pizzasys rule): the state of a store's links, make/replace one, free it for a new device.
Route::middleware(['throttle:api', 'auth.token.store'])->group(function () {
    Route::get('/station-links', [StationLinkController::class, 'index']);
    Route::post('/station-links/{station}', [StationLinkController::class, 'rotate'])->whereNumber('station');
    Route::post('/station-links/{station}/reset-device', [StationLinkController::class, 'resetDevice'])->whereNumber('station');
});

// The StationKiosk kit on the station PCs. The release and its installer are public (the PC
// checks them against the sha256 and signature); the heartbeat takes the station's link key.
// HQ only (unscoped pizzasys rule): every station's kit. Ahead of `{storeId}`, whose
// /{storeId}/stations would otherwise take /kiosk/stations.
Route::get('/kiosk/release', [KioskController::class, 'release'])->middleware('throttle:kiosk-release');
Route::get('/kiosk/release/installer', [KioskController::class, 'installer'])->middleware('throttle:kiosk-release');
Route::post('/kiosk/heartbeat', [KioskController::class, 'heartbeat'])->middleware('throttle:kiosk-heartbeat');
Route::get('/kiosk/stations', [KioskController::class, 'stations'])->middleware(['throttle:api', 'auth.token.store']);

// The media library across stores (`screens media`, checked by pizzasys at every store named:
// `stores` in the query or body, `store` on a chunk). One upload is copied to each chosen store
// by the server itself (MediaLibraryController, MediaBroadcaster).
Route::prefix('media-library')->middleware(['throttle:api', 'auth.token.store'])->group(function () {
    Route::get('/', [MediaLibraryController::class, 'index']);
    Route::post('/uploads', [MediaLibraryController::class, 'initUpload'])->middleware('throttle:api-upload');
    Route::post('/uploads/{upload}/chunks/{chunkIndex}', [MediaLibraryController::class, 'uploadChunk'])->whereUuid('upload')->whereNumber('chunkIndex')->withoutMiddleware('throttle:api')->middleware('throttle:api-upload-chunk');
    Route::post('/uploads/{upload}/complete', [MediaLibraryController::class, 'completeUpload'])->whereUuid('upload')->middleware('throttle:api-upload');
    Route::post('/media/primary', [MediaLibraryController::class, 'setPrimary']);
    Route::delete('/media', [MediaLibraryController::class, 'destroy']);
});

Route::prefix('{storeId}')->middleware(['throttle:api', 'auth.token.store'])
    ->group(function () {
        Route::get('/stations', [StationController::class, 'index'])->withoutMiddleware('auth.token.store')->middleware('throttle:api-public');
        Route::post('/stations', [StationController::class, 'store']);
        Route::post('/stations/password', [StoreController::class, 'setStationPassword']);
        Route::delete('/stations/{station}', [StationController::class, 'destroy']);
        Route::get('/stations/{station}/media', [StationMediaController::class, 'index']);
        Route::post('/stations/{station}/media/uploads', [StationMediaController::class, 'initUpload'])->middleware('throttle:api-upload');
        Route::post('/stations/{station}/media/uploads/{upload}/chunks/{chunkIndex}', [StationMediaController::class, 'uploadChunk'])->whereUuid('upload')->whereNumber('chunkIndex')->withoutMiddleware('throttle:api')->middleware('throttle:api-upload-chunk');
        Route::post('/stations/{station}/media/uploads/{upload}/complete', [StationMediaController::class, 'completeUpload'])->whereUuid('upload')->middleware('throttle:api-upload');
        Route::post('/stations/{station}/media/uploads/complete-bulk', [StationMediaController::class, 'completeUploadsBulk'])->middleware('throttle:api-upload');
        Route::post('/stations/{station}/media/{media}/primary', [StationMediaController::class, 'setPrimary']);
        Route::delete('/stations/{station}/media/bulk', [StationMediaController::class, 'bulkDelete']);
        // Takes the store's station password, no bearer token.
        Route::post('/tokens/stations/{station}', [LivekitTokenController::class, 'station'])->withoutMiddleware('auth.token.store')->middleware('throttle:station-token');
        Route::post('/tokens/supervisor', [LivekitTokenController::class, 'supervisor']);
        Route::post('/tokens/observer', [LivekitTokenController::class, 'observer']);
        // Holders of the drive-thru permission: the Drive Thru, and timed visits to the other
        // stations (their own identity, cut off at the deadline, extended in the last minute).
        Route::post('/tokens/drive-thru', [ScreenVisitController::class, 'driveThru']);
        Route::post('/tokens/visit', [ScreenVisitController::class, 'start']);
        Route::post('/tokens/visit/{visit}/extend', [ScreenVisitController::class, 'extend'])->whereNumber('visit');
        Route::post('/usage/segments', [ScreenUsageController::class, 'store'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');
        // The manager's page reports a suspected-playback flag, with a short clip of the mic.
        Route::post('/usage/playback', [ScreenPlaybackController::class, 'store'])->middleware('throttle:api-upload');
    });

// // Participant listing/removal
// Route::get('/stations/{room}/participants', [LivekitParticipantController::class, 'list']);
// Route::delete('/stations/{room}/participants/{identity}', [LivekitParticipantController::class, 'remove']);

// Token generation

// Route::post('/tokens/custom', [LivekitTokenController::class, 'custom']);
// Route::post('/tokens/parse', [LivekitTokenController::class, 'parse']);
// Route::get('/tokens', [LivekitTokenController::class, 'index']);
// Route::delete('/tokens/{id}', [LivekitTokenController::class, 'revoke']);

// // LiveKit rooms
// Route::get('/livekit/rooms', [LivekitAdminController::class, 'listRooms']);
// Route::post('/livekit/rooms', [LivekitAdminController::class, 'createRoom']);
// Route::delete('/livekit/rooms/{room}', [LivekitAdminController::class, 'deleteRoom']);
// Route::patch('/livekit/rooms/{room}/metadata', [LivekitAdminController::class, 'updateRoomMetadata']);

// LiveKit participants
// Route::get('/livekit/rooms/{room}/participants', [LivekitAdminController::class, 'listParticipants']);
// Route::get('/livekit/rooms/{room}/participants/{identity}', [LivekitAdminController::class, 'getParticipant']);
// Route::delete('/livekit/rooms/{room}/participants/{identity}', [LivekitAdminController::class, 'removeParticipant']);
// Route::post('/livekit/rooms/{room}/participants/{identity}/forward', [LivekitAdminController::class, 'forwardParticipant']);
// Route::post('/livekit/rooms/{room}/participants/{identity}/move', [LivekitAdminController::class, 'moveParticipant']);
// Route::post('/livekit/rooms/{room}/participants/{identity}/mute-track', [LivekitAdminController::class, 'muteTrack']);
// Route::patch('/livekit/rooms/{room}/participants/{identity}', [LivekitAdminController::class, 'updateParticipant']);
// Route::post('/livekit/rooms/{room}/participants/{identity}/subscriptions', [LivekitAdminController::class, 'updateSubscriptions']);
// Route::post('/livekit/rooms/{room}/send-data', [LivekitAdminController::class, 'sendData']);