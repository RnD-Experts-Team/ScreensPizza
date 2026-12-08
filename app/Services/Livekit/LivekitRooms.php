<?php

namespace App\Services\Livekit;

use Agence104\LiveKit\RoomServiceClient;

/**
 * The LiveKit room calls this service makes (bound in the container, so tests swap it).
 */
class LivekitRooms
{
    /** Removes a participant from a room. Throws when LiveKit refuses (e.g. not in the room). */
    public function removeParticipant(string $room, string $identity): void
    {
        (new RoomServiceClient(
            self::apiUrl((string) config('livekit.host')),
            config('livekit.api_key'),
            config('livekit.api_secret'),
        ))->removeParticipant($room, $identity);
    }

    /**
     * Sends a reliable data message to everyone in a room (the station screens listen on it).
     * Throws when LiveKit refuses, e.g. no such room because the station is offline.
     */
    public function sendData(string $room, string $data, string $topic): void
    {
        (new RoomServiceClient(
            self::apiUrl((string) config('livekit.host')),
            config('livekit.api_key'),
            config('livekit.api_secret'),
        ))->sendData($room, $data, 0 /* DataPacket.Kind RELIABLE */, [], $topic);
    }

    /**
     * The server API is plain HTTP(S) at the same host the browsers reach over WebSocket:
     * wss://lk.example.com → https://lk.example.com.
     */
    public static function apiUrl(string $host): string
    {
        return (string) preg_replace(['#^wss://#i', '#^ws://#i'], ['https://', 'http://'], $host);
    }
}
