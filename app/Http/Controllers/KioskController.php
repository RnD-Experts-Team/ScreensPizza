<?php
namespace App\Http\Controllers;

use App\Models\Station;
use App\Models\StationKit;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The StationKiosk kit on the station PCs.
 *
 * release() and installer() are public: the kit's updater (a SYSTEM task) and the first-install
 * line in MeshCentral fetch them with no credentials. What they serve is checked on the PC
 * against its sha256 and the release signature, so serving it openly gives nothing away.
 * heartbeat() takes the station's link key, as the station page does. stations() is HQ only
 * (pizzasys rule: unscoped).
 */
class KioskController extends Controller
{
    /** @return array{version: string, sha256: string, signature: string}|null */
    private function currentRelease(): ?array
    {
        $file = config('kiosk.releases_path').DIRECTORY_SEPARATOR.'current.json';
        if (!is_file($file)) {
            return null;
        }
        // The signing script writes it from PowerShell: it may start with a UTF-8 BOM.
        $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file)), true);
        foreach (['version', 'sha256', 'signature'] as $key) {
            if (!is_array($data) || !is_string($data[$key] ?? null) || $data[$key] === '') {
                return null;
            }
        }

        return ['version' => $data['version'], 'sha256' => strtolower($data['sha256']), 'signature' => $data['signature']];
    }

    /** -1, 0 or 1: dotted versions compared as integers, part by part (2026.12.9.1 < 2026.12.10). */
    public static function compareVersions(string $a, string $b): int
    {
        $x = array_map('intval', explode('.', $a));
        $y = array_map('intval', explode('.', $b));
        $n = max(count($x), count($y));

        return array_pad($x, $n, 0) <=> array_pad($y, $n, 0);
    }

    /** GET /kiosk/release: the version the kits should run, and how to check its installer. */
    public function release()
    {
        $release = $this->currentRelease();
        if ($release === null) {
            return response()->json(['error' => 'no_release'], 404);
        }

        return response()->json($release + ['url' => url('/api/kiosk/release/installer')])
            ->header('Cache-Control', 'no-store');
    }

    /** GET /kiosk/release/installer: the installer's bytes, unchanged (the sha256 is over them). */
    public function installer()
    {
        $file = config('kiosk.releases_path').DIRECTORY_SEPARATOR.'Install-StationKiosk.ps1';
        if ($this->currentRelease() === null || !is_file($file)) {
            return response()->json(['error' => 'no_release'], 404);
        }

        return response((string) file_get_contents($file), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * POST /kiosk/heartbeat, every 60 s from the kit's watchdog: its version, its facts (the
     * watchdog's /facts, with `page` and, from kit 2026.12.31.1, `wifi`) and the updater's state.
     * Overwrites the station's one row. The answer says what is asked of the station: `wifi_harden`.
     */
    public function heartbeat(Request $request)
    {
        $data = $request->validate([
            'key' => 'required|string|min:32|max:128',
            'kit' => ['required', 'string', 'max:32', 'regex:/^\d{1,9}(\.\d{1,9}){0,5}$/'],
            'facts' => 'nullable|array',
            'updater' => 'nullable|array',
            'updater.state' => ['nullable', 'string', Rule::in(StationKit::UPDATER_STATES)],
            'updater.note' => 'nullable|string|max:2000',
        ]);

        $station = Station::where('link_hash', hash('sha256', $data['key']))->first(['id', 'store_id']);
        if ($station === null) {
            return response()->json(['error' => 'unknown_link'], 404);
        }

        // The facts are a small fixed shape; anything bigger is not them.
        $facts = $data['facts'] ?? null;
        if ($facts !== null && strlen((string) json_encode($facts)) > 16384) {
            return response()->json(['error' => 'facts_too_large'], 422);
        }

        StationKit::updateOrCreate(['station_id' => $station->id], [
            'kit_version' => $data['kit'],
            'last_heartbeat_at' => now(),
            'facts' => $facts,
            'updater_state' => $data['updater']['state'] ?? null,
            'updater_note' => isset($data['updater']['note']) ? mb_substr($data['updater']['note'], 0, 500) : null,
        ]);

        // What ScreensPizza asks of this station. Kits before 2026.12.31.1 read the status only.
        return response()->json(['wifi_harden' => $this->wifiHardenAsked((int) $station->store_id)]);
    }

    /** Is this store's Wi-Fi hardening switched on (config kiosk.wifi_harden_stores)? */
    private function wifiHardenAsked(int $storeId): bool
    {
        $stores = (array) config('kiosk.wifi_harden_stores', []);
        if ($stores === []) {
            return false;
        }

        return in_array('*', $stores, true)
            || in_array((string) Store::whereKey($storeId)->value('store_number'), $stores, true);
    }

    /**
     * GET /kiosk/stations?stores[]=: every station of those stores (store numbers) with the state
     * of its kit, for the Stations kit list. kit_current: its version is not older than the
     * current release (with no release, any kit that reports is current).
     */
    public function stations(Request $request)
    {
        $data = $request->validate([
            'stores' => 'required|array|min:1|max:500',
            'stores.*' => 'string',
        ]);

        $stores = Store::whereIn('store_number', $data['stores'])->pluck('store_number', 'id');
        $current = $this->currentRelease()['version'] ?? null;
        $online = now()->subSeconds((int) config('kiosk.online_seconds'));

        $stations = Station::with('kit')->whereIn('store_id', $stores->keys())
            ->orderBy('store_id')->orderBy('name')->get()
            ->map(function (Station $s) use ($stores, $current, $online) {
                $kit = $s->kit;
                $version = $kit?->kit_version;

                return [
                    'store' => (string) $stores[$s->store_id],
                    'station_id' => $s->id,
                    'name' => $s->name,
                    'type' => $s->type,
                    // The secret link exists and a device has opened it.
                    'linked' => $s->link_hash !== null && $s->device_bound_at !== null,
                    'kit' => $version,
                    'kit_current' => $version !== null && ($current === null || self::compareVersions($version, $current) >= 0),
                    'last_seen' => $kit?->last_heartbeat_at?->toIso8601String(),
                    'online' => $kit?->last_heartbeat_at !== null && $kit->last_heartbeat_at->gt($online),
                    'facts' => $kit?->facts,
                    'updater' => $kit === null || ($kit->updater_state === null && $kit->updater_note === null)
                        ? null : ['state' => $kit->updater_state, 'note' => $kit->updater_note],
                ];
            });

        return response()->json(['current_version' => $current, 'stations' => $stations->values()]);
    }
}
