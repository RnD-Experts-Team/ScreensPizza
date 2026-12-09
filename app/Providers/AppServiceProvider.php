<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Rate limits, applied by ObservableThrottleRequests (the `throttle` alias).
     *
     * Every throttle runs BEFORE auth.token.store - the framework sorts it ahead
     * of the api group's SubstituteBindings - so a throttled request never costs
     * a pizzasys round-trip. That also means no user id exists yet: limits are
     * keyed on a hash of the bearer token, or the IP when there is none, and
     * {storeId} / {station} are the raw strings from the path.
     *
     * Phase 1: the real limits are generous and the `target:` limits are the
     * numbers we expect to end on - they only log when passed. Phase 2 sets the
     * real limits from those logs and drops the targets.
     */
    private function configureRateLimiting(): void
    {
        // Every route: per token, reads and writes counted apart, plus a
        // per-IP ceiling for floods of made-up tokens (a store's staff share
        // one NAT address, hence the size).
        RateLimiter::for('api', function (Request $request) {
            $token = self::tokenKey($request);
            $kind = $request->isMethodSafe() ? 'r:' : 'w:';
            $ip = 'ip:'.$request->ip();

            return [
                Limit::perMinute($request->isMethodSafe() ? 600 : 300)->by($kind.$token),
                Limit::perMinute(5000)->by($ip),
                Limit::perMinute($request->isMethodSafe() ? 120 : 60)->by('target:'.$kind.$token),
                Limit::perMinute(1200)->by('target:'.$ip),
            ];
        });

        // The usage heartbeat (every 30s) and its flush (every 5 min).
        // Poll routes drop `throttle:api` (withoutMiddleware) - its read limit
        // would cap them - so they carry the per-IP ceiling themselves. Keyed
        // apart from tokenKey(), which is also `ip:` when there is no bearer.
        RateLimiter::for('api-poll', fn (Request $request) => [
            Limit::perMinute(1200)->by(self::tokenKey($request)),
            Limit::perMinute(5000)->by('ceiling:ip:'.$request->ip()),
            Limit::perMinute(300)->by('target:'.self::tokenKey($request)),
        ]);

        RateLimiter::for('api-upload', fn (Request $request) => [
            Limit::perMinute(60)->by(self::tokenKey($request)),
            Limit::perMinute(20)->by('target:'.self::tokenKey($request)),
        ]);

        // Chunks drop `throttle:api` too, for the same reason as the pollers.
        RateLimiter::for('api-upload-chunk', fn (Request $request) => [
            Limit::perMinute(2000)->by(self::tokenKey($request)),
            Limit::perMinute(5000)->by('ceiling:ip:'.$request->ip()),
            Limit::perMinute(600)->by('target:'.self::tokenKey($request)),
        ]);

        // The station list a screen reads before it has any token.
        RateLimiter::for('api-public', fn (Request $request) => [
            Limit::perMinute(60)->by('ip:'.$request->ip()),
            Limit::perMinute(20)->by('target:m:ip:'.$request->ip()),
            Limit::perHour(100)->by('target:h:ip:'.$request->ip()),
        ]);

        // Unauthenticated, takes the store's station password and mints a
        // LiveKit token: the brute-force target. Per station, so guessing at
        // one screen does not lock out the rest of the store.
        RateLimiter::for('station-token', function (Request $request) {
            $key = $request->ip().'|'.$request->route('storeId').'|'.$request->route('station');

            return [
                Limit::perMinute(10)->by('m:'.$key),
                Limit::perHour(60)->by('h:'.$key),
                Limit::perMinute(5)->by('target:m:'.$key),
                Limit::perHour(20)->by('target:h:'.$key),
            ];
        });

        // Unauthenticated, takes a station's secret link key (192 random bits, so guessing is
        // hopeless; the limit is against floods). Keyed per link only: every station reaches
        // this through the dashboard's proxy, so they all share its one IP address, and a
        // per-IP limit would throttle the whole fleet when it reconnects after a deploy.
        RateLimiter::for('station-link', fn (Request $request) => [
            Limit::perMinute(20)->by('link:'.hash('sha256', (string) $request->input('key'))),
        ]);

        // The station page's witness pushes: one a minute, plus one after each state change.
        RateLimiter::for('station-witness', fn (Request $request) => [
            Limit::perMinute(60)->by('witness:'.hash('sha256', (string) $request->input('key'))),
        ]);

        // The kit release and its installer, public: each station's updater asks hourly and at
        // boot, and a MeshCentral install line fetches the installer. Per IP, as a store's PCs
        // share one address.
        RateLimiter::for('kiosk-release', fn (Request $request) => [
            Limit::perMinute(60)->by('kiosk:ip:'.$request->ip()),
        ]);

        // The kit heartbeat: every station's watchdog once a minute (about 150 stations). Per
        // link, a few times its pace; and a ceiling per IP about 8 times the whole fleet's, in case
        // every kit reaches us through one address, which still stops a flood of made-up keys.
        RateLimiter::for('kiosk-heartbeat', fn (Request $request) => [
            Limit::perMinute(6)->by('kit:'.hash('sha256', (string) $request->input('key'))),
            Limit::perMinute(1200)->by('kit:ip:'.$request->ip()),
        ]);

        // auth.secret.key routes (the Excel export): per secret and IP, as in LC_PIZZA_DATA.
        // The secret is read the way CheckSecretKeyMiddleware reads it, and only its hash is kept.
        RateLimiter::for('service-secret', function (Request $request) {
            $secret = (string) $request->header('X-Secret-Key', '');
            if ($secret === '') {
                $secret = (string) $request->input('X-Secret-Key', $request->input('x_secret_key', ''));
            }

            $key = 's:'.hash('sha256', $secret).'|'.$request->ip();

            return [
                Limit::perMinute(60)->by($key),
                Limit::perMinute(10)->by('target:m:'.$key),
                Limit::perHour(60)->by('target:h:'.$key),
            ];
        });
    }

    /**
     * The caller's bearer token, hashed - never stored or logged raw - or the
     * IP when there is no token.
     */
    private static function tokenKey(Request $request): string
    {
        $token = (string) $request->bearerToken();

        return $token !== '' ? 't:'.hash('sha256', $token) : 'ip:'.$request->ip();
    }
}
