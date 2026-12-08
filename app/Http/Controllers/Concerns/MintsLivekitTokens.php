<?php

namespace App\Http\Controllers\Concerns;

use App\Models\LivekitIssuedToken;
use App\Models\Station;
use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\AccessTokenOptions;
use Agence104\LiveKit\VideoGrant;
use Carbon\Carbon;

trait MintsLivekitTokens
{
    protected function storeIssuedToken(
        string $scope,
        string $identity,
        ?string $room,
        string $jwt,
        int $ttlSeconds,
        array $metadata = []
    ): void {
        // Two tokens for the same identity and room minted in the same second are the same
        // JWT (a station rejoining at once): one registry row, not a unique-key error.
        LivekitIssuedToken::updateOrCreate(['token_hash' => hash('sha256', $jwt)], [
            'scope' => $scope,
            'identity' => $identity,
            'room' => $room,
            'issued_at' => now(),
            'expires_at' => Carbon::now()->addSeconds($ttlSeconds),
            'metadata' => $metadata,
        ]);
    }

    protected function stationMediaPayload(Station $station): array
    {
        $station->loadMissing('media');

        return $station->media
            ->map(function ($media) {
                return $media->toArray();
            })
            ->values()
            ->all();
    }

    /**
     * A manager's token for one station room: full room control, voice only (no camera) on
     * the Drive Thru. `attributes` carries the user id the station's witness reads.
     *
     * @param  array<string, string>  $attributes
     * @return array{room: string, token: string, media: array, can_publish_camera: bool}
     */
    protected function supervisorRoomEntry(
        Station $station,
        string $identity,
        int $ttl,
        array $attributes,
        string $scope,
        string $storeNumber,
        array $extraMetadata = [],
    ): array {
        $room = $station->room_name;
        $isDriveThrough = $station->isDriveThrough();

        $grant = (new VideoGrant())
            ->setRoomJoin(true)
            ->setRoomName($room)
            ->setRoomAdmin(true)
            ->setRoomList(true)
            ->setRoomRecord(true)
            ->setIngressAdmin(true)
            ->setCanPublish(true)
            ->setCanSubscribe(true)
            ->setCanPublishData(true)
            ->setCanUpdateOwnMetadata(true)
            ->setCanSubscribeMetrics(true);

        if ($isDriveThrough) {
            // Drive Through: authenticated staff share voice only, never camera.
            $grant->setCanPublishSources(['microphone']);
        }

        $token = (new AccessToken(
            config('livekit.api_key'),
            config('livekit.api_secret')
        ))
            ->init(
                (new AccessTokenOptions())
                    ->setIdentity($identity)
                    ->setTtl($ttl)
                    ->setAttributes($attributes)
            )
            ->setGrant($grant)
            ->toJwt();

        $this->storeIssuedToken($scope, $identity, $room, $token, $ttl, array_merge([
            'store_id' => (int) $station->store_id,
            'store_number' => $storeNumber,
            'room_admin' => true,
            'room_join' => true,
            'room_list' => true,
            'room_record' => true,
            'ingress_admin' => true,
            'can_subscribe' => true,
            'can_publish' => true,
            'can_publish_data' => true,
            'can_update_own_metadata' => true,
            'can_subscribe_metrics' => true,
            'can_publish_camera' => !$isDriveThrough,
        ], $extraMetadata));

        return [
            'room' => $room,
            'token' => $token,
            'media' => $this->stationMediaPayload($station),
            'can_publish_camera' => !$isDriveThrough,
        ];
    }

    /** The permissions block the supervisor-style responses carry. */
    protected function supervisorPermissions(): array
    {
        return [
            'room_admin' => true,
            'room_join' => true,
            'room_list' => true,
            'room_record' => true,
            'ingress_admin' => true,
            'can_subscribe' => true,
            'can_publish' => true,
            'can_publish_data' => true,
            'can_update_own_metadata' => true,
            'can_subscribe_metrics' => true,
        ];
    }
}
