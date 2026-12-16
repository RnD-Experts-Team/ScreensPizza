<?php
namespace App\Services;

use App\Models\ScreenUsageSegment;
use App\Models\Station;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Screen Project monitoring report: how managers used Screen Project across
 * the given stores over [from, to), aggregated here so the dashboard gets
 * numbers, not tens of thousands of raw segments.
 *
 * Every duration is in SECONDS. Days and hours are counted in the viewer's
 * time zone ($tz). Overlapping segments of one manager (the same camera seen
 * by several tiles, a session per connected station) are merged before they
 * are summed, so nothing is counted twice.
 *
 * Definitions:
 *  - on screen  = connected to at least one station (page or mini-player)
 *  - present    = a face in front of the camera (camera state `visible`)
 *  - away       = on screen but not present
 *  - favorite   = the station in the big main tile for the longest
 *
 * From factsFrom() on, only a fault a station proved takes time away (see derive() and
 * factTalk()); earlier time keeps the rules it was counted with.
 */
class ScreenUsageReport
{
    /** Only these kinds of seconds per manager are kept; see build(). */
    private const LISTS = ['session', 'pip', 'visible', 'no_face', 'covered', 'unverified', 'camera', 'mic', 'dead', 'talk_all',
        'tab_hidden', 'virtual', 'static', 'shown', 'hidden', 'share', 'station_off', 'shown_ok'];

    /** The durations and counts of a dailyRows() row, as stored in screen_usage_daily. */
    public const METRICS = ['on_screen', 'present', 'away', 'no_face', 'covered', 'camera_off', 'mic_open',
        'talking', 'silent', 'dead_mic', 'talk_all', 'pip', 'visits', 'kicks', 'present_blocked', 'talking_unheard',
        'present_unconfirmed', 'talking_unconfirmed', 'present_controls_off', 'sharing'];

    /** Work days are counted in the stores' clock. */
    public const WORK_DAY_TIMEZONE = 'America/New_York';

    /** A new shift starts after this long without being connected... */
    public const SHIFT_GAP = 4 * 3600;

    /** ...and no shift runs longer than this: the rest starts the next one. */
    public const SHIFT_MAX = 16 * 3600;

    /**
     * The monitoring report over the work days of [from, to): every work day whose date, in the
     * viewer's clock ($tz), the range touches, each counted whole (see workDayRows()). A day
     * usage:aggregate-daily has stored is read from screen_usage_daily_users; any other day, and
     * on a stored day a manager who also worked at stores outside $stores, is worked out from the
     * segments. Weekday × hour are in $tz; `managers` is everyone seen, whatever $userIds says.
     *
     * @param  array<int, string>  $stores  store id => store number
     * @param  array<int>|null  $userIds  only these managers (null = all)
     */
    public function build(array $stores, Carbon $from, Carbon $to, ?array $userIds, string $tz): array
    {
        $partials = [];
        $dates = self::workDates($from, $to, $tz);
        if ($dates !== null) {
            [$first, $last] = $dates;
            $stored = $this->storedDays($first, $last);

            // A stored manager-day counts as stored only when all its stores are asked for: a
            // manager's time is merged across their stores, and that merge cannot be undone.
            $fallback = [];
            if ($stored !== []) {
                $rows = DB::table('screen_usage_daily_users')
                    ->whereBetween('work_date', [$first, $last])
                    ->select(['work_date', 'user_id', 'stats'])
                    ->cursor();
                foreach ($rows as $r) {
                    $date = substr((string) $r->work_date, 0, 10);
                    $p = json_decode($r->stats, true);
                    $outside = array_diff($p['stores'], array_keys($stores));
                    if (count($outside) === count($p['stores'])) {
                        continue;
                    }
                    if ($outside === []) {
                        $partials[] = [$date, (int) $r->user_id, $p];
                    } else {
                        $fallback[$date][] = (int) $r->user_id;
                    }
                }
            }

            for ($day = CarbonImmutable::parse($first); $day->toDateString() <= $last; $day = $day->addDay()) {
                $date = $day->toDateString();
                if (isset($stored[$date]) && !isset($fallback[$date])) {
                    continue;
                }
                $users = isset($stored[$date]) ? $fallback[$date] : null;
                $storeKey = implode(',', array_keys($stores));
                $userKey = $users === null ? '*' : implode(',', $users);
                $numbers = $this->cachedDay("collect:{$storeKey}:{$userKey}", $date, fn () => $this->collectWorkDay($stores, $date, $users));
                foreach ($numbers as $uid => $p) {
                    $partials[] = [$date, $uid, $p];
                }
            }
        }

        // One order whichever way each day was read, so ties come out the same.
        usort($partials, fn (array $x, array $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);

        $report = $this->finalize($stores, $partials, $userIds, $tz);

        // What each station itself witnessed over the range, and the state of its link.
        $witness = $this->witnessCached(array_keys($stores), $from->getTimestamp(), $to->getTimestamp());
        $links = Station::whereIn('id', array_column($report['screens'], 'station_id'))->get()->keyBy('id');
        $report['screens'] = array_map(function (array $screen) use ($witness, $links) {
            $w = $witness[$screen['station_id']] ?? [];
            $link = $links[$screen['station_id']] ?? null;

            return $screen + [
                'online' => $this->total($w['online'] ?? []),
                'shown' => $this->total($w['shown'] ?? []),
                'hidden' => $this->total($w['hidden'] ?? []),
                'heard' => $this->total($w['heard'] ?? []),
                'silent' => $this->total($w['silent'] ?? []),
                'covered' => $this->total($w['covered'] ?? []),
                'camera_missing' => $this->total($w['camera_missing'] ?? []),
                'mic_missing' => $this->total($w['mic_missing'] ?? []),
                // Switched off from the dashboard by a manager (who: the control log).
                'camera_switched_off' => $this->total($w['camera_switched_off'] ?? []),
                'mic_switched_off' => $this->total($w['mic_switched_off'] ?? []),
                // Managers' voice at speaking level and their video arriving, measured there.
                'talk' => $this->total($w['talk'] ?? []),
                'video' => $this->total($w['video'] ?? []),
                // Online with no verdict on the page or the speaker: the check could not run.
                'unchecked_display' => $this->total($this->subtract($this->subtract($w['online'] ?? [], $w['shown'] ?? []), $w['hidden'] ?? [])),
                'unchecked_audio' => $this->total($this->subtract($this->subtract($w['online'] ?? [], $w['heard'] ?? []), $w['silent'] ?? [])),
                'device_bound_at' => $link?->device_bound_at?->toIso8601String(),
                'rejected_joins' => (int) ($link?->rejected_joins ?? 0),
                'last_rejected_at' => $link?->last_rejected_at?->toIso8601String(),
            ];
        }, $report['screens']);

        return ['range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'tz' => $tz]] + $report;
    }

    /**
     * What the stations themselves reported over [fromTs, toTs) while a manager was connected
     * (the `station` surface rows of screen_usage_segments): per station, the merged intervals
     * it was `online`, its page `shown` / `hidden`, its speaker `heard` / `silent`, its camera
     * `covered` / missing and its mic missing. A station with no rows has not witnessed
     * anything (it still runs the old page): time there is neither delivered nor blocked.
     *
     * @param  array<int>  $storeIds
     * @return array<int, array<string, list<array{0:int,1:int}>>>  station id => key => intervals
     */
    /**
     * Work out a work day's numbers once and reuse them (livekit.report_cache_seconds; 0: never):
     * the monitoring page, its exports and Boots on the Ground ask for the same days again and
     * again, and a day not yet stored is read from every row it has. A day that can no longer
     * change (latestFinalWorkDay()) is kept a week. The key carries the rules' settings, so a
     * change of facts_from / strict_from / verify_from is never served from the old numbers.
     */
    private function cachedDay(string $what, string $date, callable $compute): mixed
    {
        $ttl = (int) config('livekit.report_cache_seconds', 60);
        if ($ttl <= 0) {
            return $compute();
        }
        $final = $date <= self::latestFinalWorkDay(self::WORK_DAY_TIMEZONE);
        $rules = implode('|', [self::verifyFrom(), self::factsFrom(), self::strictFrom()]);
        $key = 'screens:report:'.hash('sha256', $what.'|'.$date.'|'.$rules);
        try {
            return Cache::remember($key, $final ? 7 * 86400 : $ttl, fn () => ['v' => $compute()])['v'];
        } catch (\Throwable) {
            return $compute();
        }
    }

    /**
     * witness() over the range, built from each store's whole work days (cachedDay()), clipped to
     * the range: the same days are asked for by every load of the monitoring page.
     *
     * @param  array<int>  $storeIds
     */
    private function witnessCached(array $storeIds, int $fromTs, int $toTs): array
    {
        $lists = [];
        for ($t = $this->workDayOf($fromTs)[0]; $t < $toTs; $t = $this->workDayOf($t)[1]) {
            [$dayStart, $dayEnd] = $this->workDayOf($t);
            $date = (new DateTimeImmutable('@'.$dayStart))->setTimezone(new DateTimeZone(self::WORK_DAY_TIMEZONE))->format('Y-m-d');
            foreach ($storeIds as $storeId) {
                $day = $this->cachedDay("witness:{$storeId}", $date, fn () => $this->witness([$storeId], $dayStart, $dayEnd));
                foreach ($day as $station => $byKey) {
                    foreach ($byKey as $key => $ivs) {
                        $lists[$station][$key] = array_merge($lists[$station][$key] ?? [], $this->intersect($ivs, [[$fromTs, $toTs]]));
                    }
                }
            }
        }

        foreach ($lists as $station => $byKey) {
            $lists[$station] = array_filter(array_map([$this, 'merge'], $byKey));
        }

        return array_filter($lists);
    }

    private function witness(array $storeIds, int $fromTs, int $toTs): array
    {
        $out = [];
        $query = ScreenUsageSegment::query()->toBase()
            ->where('surface', ScreenUsageSegment::SURFACE_STATION)
            ->whereIn('store_id', $storeIds)
            ->where('started_at', '<', Carbon::createFromTimestamp($toTs, 'UTC'))
            ->where('ended_at', '>', Carbon::createFromTimestamp($fromTs, 'UTC'))->where('started_at', '>=', ScreenUsageSegment::overlapFloor(Carbon::createFromTimestamp($fromTs, 'UTC')))
            ->select(['station_id', 'kind', 'state', 'started_at', 'ended_at']);

        foreach ($query->cursor() as $s) {
            $key = match ($s->kind) {
                'st_online' => 'online',
                'st_camera' => ['covered' => 'covered', 'missing' => 'camera_missing', 'off' => 'camera_switched_off'][$s->state] ?? null,
                'st_mic' => $s->state === 'off' ? 'mic_switched_off' : 'mic_missing',
                'st_display', 'st_audio' => $s->state,
                'st_talk' => 'talk',
                'st_video' => 'video',
                default => null,
            };
            if ($key === null) {
                continue;
            }
            $a = max(Carbon::parse($s->started_at, 'UTC')->getTimestamp(), $fromTs);
            $b = min(Carbon::parse($s->ended_at, 'UTC')->getTimestamp(), $toTs);
            if ($b > $a) {
                $out[(int) $s->station_id][$key][] = [$a, $b];
            }
        }

        foreach ($out as $station => $lists) {
            $lists = array_map([$this, 'merge'], $lists);
            // One answer per moment: a page reported both ways counts as hidden, a speaker as silent.
            if (isset($lists['shown'], $lists['hidden'])) {
                $lists['shown'] = $this->subtract($lists['shown'], $lists['hidden']);
            }
            if (isset($lists['heard'], $lists['silent'])) {
                $lists['heard'] = $this->subtract($lists['heard'], $lists['silent']);
            }
            $out[$station] = $lists;
        }

        return $out;
    }

    /**
     * How the talking of one mic span [a, b) said to one station splits up, as shares of the span:
     * heard (the station's speaker was proven audible), unheard (it was proven silent) and
     * unconfirmed (from verifyFrom() on: the station did not report this manager connected).
     * What is left is counted as talking without proof either way.
     *
     * @param  array<string, list<array{0:int,1:int}>>  $audio  state => intervals (st_audio)
     * @param  list<array{0:int,1:int}>  $online  the station's st_online intervals for this manager
     * @return array{0: float, 1: float, 2: float}
     */
    private function talkSplit(int $a, int $b, array $audio, array $online): array
    {
        if ($b <= $a) {
            return [0.0, 0.0, 0.0];
        }
        $span = [[$a, $b]];
        $unconfirmed = $this->subtract($this->intersect($span, $this->verifiedPart()), $this->merge($online));
        $silent = $this->subtract($this->intersect($span, $this->merge($audio['silent'] ?? [])), $unconfirmed);
        $heard = $this->subtract($this->subtract($this->intersect($span, $this->merge($audio['heard'] ?? [])), $silent), $unconfirmed);
        $len = $b - $a;

        return [$this->total($heard) / $len, $this->total($silent) / $len, $this->total($unconfirmed) / $len];
    }

    /**
     * From this moment on a manager's time counts only where a station confirmed it (two-way
     * verification): config livekit.verify_from (UTC). Earlier days keep the rules they were
     * counted with, so history is not rewritten. null: never.
     */
    public static function verifyFrom(): ?int
    {
        $from = config('livekit.verify_from');

        return $from ? Carbon::parse($from, 'UTC')->getTimestamp() : null;
    }

    /** @return list<array{0:int,1:int}> the time verification applies to */
    private function verifiedPart(): array
    {
        $from = self::verifyFrom();

        return $from === null ? [] : [[$from, PHP_INT_MAX]];
    }

    /**
     * From this moment on the report counts from facts (config livekit.facts_from, UTC): present
     * and talking are taken away only where a station proved a fault, and talking is what the
     * stations heard arriving. Earlier time keeps the rules above. null: never.
     */
    public static function factsFrom(): ?int
    {
        $from = config('livekit.facts_from');

        return $from ? Carbon::parse($from, 'UTC')->getTimestamp() : null;
    }

    /** @return list<array{0:int,1:int}> the time the fact rules apply to */
    private function factsPart(): array
    {
        $from = self::factsFrom();

        return $from === null ? [] : [[$from, PHP_INT_MAX]];
    }

    /**
     * From this moment on the strict rules apply (config livekit.strict_from, UTC; never before
     * factsFrom()): see derive() for present and factTalk() for talking. null: never.
     */
    public static function strictFrom(): ?int
    {
        $from = config('livekit.strict_from');
        if (! $from || self::factsFrom() === null) {
            return null;
        }

        return max(Carbon::parse($from, 'UTC')->getTimestamp(), self::factsFrom());
    }

    /** @return list<array{0:int,1:int}> the time the strict rules apply to */
    private function strictPart(): array
    {
        $from = self::strictFrom();

        return $from === null ? [] : [[$from, PHP_INT_MAX]];
    }

    /** [start, end) of the stores' work day holding $ts. */
    private function workDayOf(int $ts): array
    {
        $start = (new DateTimeImmutable('@'.$ts))->setTimezone(new DateTimeZone(self::WORK_DAY_TIMEZONE))->setTime(0, 0);

        return [$start->getTimestamp(), $start->modify('+1 day')->getTimestamp()];
    }

    /**
     * The strict talking inputs one manager's rows give (collect(), dailyRows()): `speak` and
     * `hear` by station, the raw st_online by station, `speak_days` (speakDays(): from the
     * first `speak` row of each of the manager's work days to the day's end; before it, and on
     * days with none, an older page: the fact rules) and `hear_days` (hearDays()).
     *
     * @return array{speak: array<int, list>, hear: array<int, list>, online_raw: array<int, list>, speak_days: list, hear_days: array<int, list>}
     */
    private function strictInputs(array $speak, array $hear, array $onlineRaw, array $speakDays, array $hearDays): array
    {
        return ['speak' => $speak, 'hear' => $hear, 'online_raw' => $onlineRaw, 'speak_days' => $speakDays, 'hear_days' => $hearDays];
    }

    /**
     * For each manager, from the first `speak` row their page sent on each work day (any store,
     * any shift) to the end of that day: the time the strict talking rule applies to them. A page
     * loaded before the update sends none, so its time keeps the fact rules until then.
     *
     * @param  array<int>  $userIds
     * @return array<int, list<array{0:int,1:int}>>  user id => merged intervals
     */
    public function speakDays(array $userIds, int $fromTs, int $toTs): array
    {
        if ($userIds === [] || self::strictFrom() === null || $toTs <= self::strictFrom()) {
            return [];
        }
        $query = ScreenUsageSegment::query()->toBase()
            ->where('kind', 'speak')
            ->whereIn('user_id', $userIds)
            ->where('started_at', '<', Carbon::createFromTimestamp($toTs + 86400, 'UTC'))
            ->where('ended_at', '>', Carbon::createFromTimestamp(max($fromTs, self::strictFrom()) - 86400, 'UTC'))->where('started_at', '>=', ScreenUsageSegment::overlapFloor(Carbon::createFromTimestamp(max($fromTs, self::strictFrom()) - 86400, 'UTC')))
            ->select(['user_id', 'started_at', 'ended_at']);

        return $this->fromFirstEvidence($query->cursor(), 'user_id');
    }

    /**
     * Rows (with $key, started_at, ended_at) as, per $key, [first start of each work day, day end).
     * A row running into the next day is evidence there from that day's start.
     *
     * @return array<int, list<array{0:int,1:int}>>
     */
    private function fromFirstEvidence(iterable $rows, string $key): array
    {
        $first = [];
        foreach ($rows as $r) {
            $a = Carbon::parse($r->started_at, 'UTC')->getTimestamp();
            $b = Carbon::parse($r->ended_at, 'UTC')->getTimestamp();
            for ($t = $a; $t < max($b, $a + 1); ) {
                [$dayStart, $dayEnd] = $this->workDayOf($t);
                $id = (int) $r->{$key};
                $first[$id][$dayStart] = [min($first[$id][$dayStart][0] ?? PHP_INT_MAX, $t), $dayEnd];
                $t = $dayEnd;
            }
        }

        return array_map(fn (array $days) => $this->merge(array_values($days)), $first);
    }

    /**
     * One mic span [a, b) with its talking seconds, as [a, b, talk, under the fact rules] pieces:
     * itself when it lies on one side of factsFrom(), else cut there with the talk pro-rated.
     *
     * @return list<array{0:int,1:int,2:float|int,3:bool}>
     */
    private function splitAtFacts(int $a, int $b, float|int $talk): array
    {
        $from = self::factsFrom();
        if ($from === null || $b <= $from) {
            return [[$a, $b, $talk, false]];
        }
        if ($a >= $from) {
            return [[$a, $b, $talk, true]];
        }

        return [[$a, $from, $talk * (($from - $a) / ($b - $a)), false], [$from, $b, $talk * (($b - $from) / ($b - $a)), true]];
    }

    /**
     * Face time, from factsFrom() on, that the station in the manager's main tile proved it did
     * not deliver: its page hidden, or the manager connected there with no video arriving. A
     * station that sent nothing (no st_online, or st_online on a day it reported no facts:
     * reportedOnline()) proves nothing, and time with no main tile has no station to prove it.
     *
     * @param  array{main?: array<int, list>, hidden?: array<int, list>, online?: array<int, list>, video?: array<int, list>}  $facts  station id => intervals
     */
    private function proven(array $face, array $facts): array
    {
        $out = [];
        foreach ($facts['main'] ?? [] as $station => $main) {
            $noVideo = $this->subtract($this->merge($facts['online'][$station] ?? []), $this->merge($facts['video'][$station] ?? []));
            $bad = $this->merge(array_merge($facts['hidden'][$station] ?? [], $noVideo));
            $out = array_merge($out, $this->intersect($this->intersect($face, $this->merge($main)), $bad));
        }

        return $this->intersect($this->merge($out), $this->factsPart());
    }

    /**
     * Talking from factsFrom() on. At each station it is the manager's voice arriving at speaking
     * level (st_talk) minus the time its speaker was proven silent (st_audio); where a station
     * sent no st_online for the manager, or did on a day it reported no facts (reportedOnline(),
     * the old page), the manager's own mic talking there counts instead,
     * spread evenly over its span. Stations are joined by moment, taking the most at each, so
     * Talk to All heard at five stations counts once. `talk` are [a, b, share of each second]
     * pieces, `unheard` the voice that arrived only where the speaker was silent, `heard` the
     * voice that arrived where it was proven audible.
     *
     * @param  array<int, list<array{0:int,1:int}>>  $talk  station id => st_talk
     * @param  array<int, array<string, list<array{0:int,1:int}>>>  $audio  station id => state => st_audio
     * @param  array<int, list<array{0:int,1:int}>>  $online  station id => reportedOnline()
     * @param  list<array{0:int,1:int,2:float|int,3:int|null}>  $spans  [a, b, talk, station] mic spans on the fact side
     * @return array{talk: list<array{0:int,1:int,2:float}>, unheard: list<array{0:int,1:int}>, heard: list<array{0:int,1:int}>}
     */
    private function factTalk(array $talk, array $audio, array $online, array $spans, array $strict = []): array
    {
        // Strict talking (strictFrom() on, on the days the manager's page sent `speak` rows):
        // their own speaking at each station while their audio arrived there (st_hear on the
        // days the station sends it, else st_online) and its speaker was not proven silent. Not
        // tied to the camera. The fact rules below keep the rest of the time.
        $strictTalk = $strict === [] ? [] : $this->intersect($this->strictPart(), $strict['speak_days']);
        $strictCounted = [];
        $strictLost = [];
        $strictHeard = [];
        foreach ($strict === [] ? [] : $strict['speak'] as $station => $ivs) {
            $spoke = $this->intersect($this->merge($ivs), $strictTalk);
            $hearDays = $strict['hear_days'][$station] ?? [];
            $arrive = $this->merge(array_merge(
                $this->intersect($this->merge($strict['hear'][$station] ?? []), $hearDays),
                $this->subtract($this->merge($strict['online_raw'][$station] ?? []), $hearDays),
            ));
            $silent = $this->merge($audio[$station]['silent'] ?? []);
            $reached = $this->intersect($spoke, $arrive);
            $strictCounted = array_merge($strictCounted, $this->subtract($reached, $silent));
            $strictLost = array_merge($strictLost, $this->intersect($reached, $silent));
            $strictHeard = array_merge($strictHeard, $this->intersect($reached, $this->subtract($this->merge($audio[$station]['heard'] ?? []), $silent)));
        }
        $strictCounted = $this->merge($strictCounted);

        $after = $this->subtract($this->factsPart(), $strictTalk);
        $arrived = [];
        $lost = [];
        $heard = [];
        foreach ($talk as $station => $ivs) {
            $ivs = $this->intersect($this->merge($ivs), $after);
            $silent = $this->merge($audio[$station]['silent'] ?? []);
            $arrived = array_merge($arrived, $this->subtract($ivs, $silent));
            $lost = array_merge($lost, $this->intersect($ivs, $silent));
            $heard = array_merge($heard, $this->intersect($ivs, $this->subtract($this->merge($audio[$station]['heard'] ?? []), $silent)));
        }
        $arrived = $this->merge($arrived);

        $pieces = array_map(fn (array $iv) => [$iv[0], $iv[1], 1.0], $arrived);
        foreach ($spans as [$a, $b, $said, $station]) {
            $share = $b > $a ? min(1.0, $said / ($b - $a)) : 0.0;
            if ($share <= 0) {
                continue;
            }
            $unreported = $station === null ? [[$a, $b]] : $this->subtract([[$a, $b]], $this->merge($online[$station] ?? []));
            foreach ($this->subtract($unreported, $strictTalk) as [$x, $y]) {
                $pieces[] = [$x, $y, $share];
            }
        }
        foreach ($strictCounted as [$a, $b]) {
            $pieces[] = [$a, $b, 1.0];
        }

        return [
            'talk' => $this->most($pieces),
            'unheard' => $this->merge(array_merge($this->subtract($this->merge($lost), $arrived), $this->subtract($this->merge($strictLost), $strictCounted))),
            'heard' => $this->merge(array_merge($heard, $strictHeard)),
        ];
    }

    /**
     * Overlapping [a, b, share] pieces as non-overlapping ones holding the largest share at
     * each moment.
     *
     * @param  list<array{0:int,1:int,2:float}>  $pieces
     * @return list<array{0:int,1:int,2:float}>
     */
    private function most(array $pieces): array
    {
        usort($pieces, fn ($x, $y) => $x[0] <=> $y[0]);
        $points = array_values(array_unique(array_merge(array_column($pieces, 0), array_column($pieces, 1))));
        sort($points);

        $out = [];
        $active = [];
        $next = 0;
        for ($k = 0; $k < count($points) - 1; $k++) {
            [$p, $q] = [$points[$k], $points[$k + 1]];
            while ($next < count($pieces) && $pieces[$next][0] <= $p) {
                $active[] = $pieces[$next++];
            }
            $active = array_values(array_filter($active, fn ($t) => $t[1] > $p));
            if ($active === []) {
                continue;
            }
            $share = max(array_column($active, 2));
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last][1] === $p && $out[$last][2] === $share) {
                $out[$last][1] = $q;
            } else {
                $out[] = [$p, $q, $share];
            }
        }

        return $out;
    }

    /** @param list<array{0:int,1:int,2:float}> $pieces */
    private function shareTotal(array $pieces): float
    {
        $sum = 0.0;
        foreach ($pieces as [$a, $b, $share]) {
            $sum += ($b - $a) * $share;
        }

        return $sum;
    }

    /**
     * The days, in the stores' clock, on which each station runs the fact-reporting page: it sent
     * at least one st_talk or st_video row that day, for any manager. A station still on the old
     * page never sends them, and its st_online alone must not take a manager's time away.
     *
     * @param  array<int>  $storeIds
     * @return array<int, list<array{0:int,1:int}>>  station id => merged day intervals
     */
    public function reportingDays(array $storeIds, int $fromTs, int $toTs): array
    {
        return $this->stationDays($storeIds, $fromTs, $toTs, ['st_talk', 'st_video']);
    }

    /**
     * For each station, from its first st_hear row of each work day (any manager) to the day's
     * end: the page that tells whether a manager's audio arrives runs there, so st_hear decides;
     * before it (an older page, or the update not loaded yet) st_online stands in.
     *
     * @param  array<int>  $storeIds
     * @return array<int, list<array{0:int,1:int}>>  station id => merged day intervals
     */
    public function hearDays(array $storeIds, int $fromTs, int $toTs): array
    {
        if ($storeIds === [] || self::strictFrom() === null || $toTs <= self::strictFrom()) {
            return [];
        }
        $query = ScreenUsageSegment::query()->toBase()
            ->where('surface', ScreenUsageSegment::SURFACE_STATION)
            ->where('kind', 'st_hear')
            ->whereIn('store_id', $storeIds)
            ->where('started_at', '<', Carbon::createFromTimestamp($toTs + 86400, 'UTC'))
            ->where('ended_at', '>', Carbon::createFromTimestamp(max($fromTs, self::strictFrom()) - 86400, 'UTC'))->where('started_at', '>=', ScreenUsageSegment::overlapFloor(Carbon::createFromTimestamp(max($fromTs, self::strictFrom()) - 86400, 'UTC')))
            ->select(['station_id', 'started_at', 'ended_at']);

        return $this->fromFirstEvidence($query->cursor(), 'station_id');
    }

    /**
     * @param  array<int>  $storeIds
     * @param  list<string>  $kinds
     * @return array<int, list<array{0:int,1:int}>>  station id => merged day intervals
     */
    private function stationDays(array $storeIds, int $fromTs, int $toTs, array $kinds): array
    {
        if (self::factsFrom() === null || $toTs <= self::factsFrom()) {
            return [];
        }
        $zone = new DateTimeZone(self::WORK_DAY_TIMEZONE);
        $day = function (int $ts) use ($zone): array {
            $start = (new DateTimeImmutable('@'.$ts))->setTimezone($zone)->setTime(0, 0);

            return [$start->getTimestamp(), $start->modify('+1 day')->getTimestamp()];
        };
        // A day either side: the days the range touches are counted whole.
        $lo = max($fromTs, self::factsFrom()) - 86400;
        $hi = $toTs + 86400;

        $out = [];
        $query = ScreenUsageSegment::query()->toBase()
            ->where('surface', ScreenUsageSegment::SURFACE_STATION)
            ->whereIn('kind', $kinds)
            ->whereIn('store_id', $storeIds)
            ->where('started_at', '<', Carbon::createFromTimestamp($hi, 'UTC'))
            ->where('ended_at', '>', Carbon::createFromTimestamp($lo, 'UTC'))->where('started_at', '>=', ScreenUsageSegment::overlapFloor(Carbon::createFromTimestamp($lo, 'UTC')))
            ->select(['station_id', 'started_at', 'ended_at']);
        foreach ($query->cursor() as $r) {
            // A row is at most a day long (witness()), so its first and last days cover it.
            $out[(int) $r->station_id][] = $day(Carbon::parse($r->started_at, 'UTC')->getTimestamp());
            $out[(int) $r->station_id][] = $day(max(Carbon::parse($r->ended_at, 'UTC')->getTimestamp() - 1, 0));
        }

        return array_map([$this, 'merge'], $out);
    }

    /**
     * A manager's st_online, per station, only on the days the station reports facts
     * (reportingDays()): the time its silence about video or voice proves something. Elsewhere
     * the station counts as having sent nothing.
     *
     * @param  array<int, list<array{0:int,1:int}>>  $online  station id => st_online
     * @param  array<int, list<array{0:int,1:int}>>  $reporting  reportingDays()
     */
    private function reportedOnline(array $online, array $reporting): array
    {
        $out = [];
        foreach ($online as $station => $ivs) {
            if (isset($reporting[$station])) {
                $out[$station] = $this->intersect($this->merge($ivs), $reporting[$station]);
            }
        }

        return $out;
    }

    /**
     * factTalk() over one store's stations only.
     *
     * @param  array<int, int>  $storeOf  station id => store id
     */
    private function storeFactTalk(int $storeId, array $storeOf, array $talk, array $audio, array $online, array $spans, array $strict = []): array
    {
        $mine = fn (array $byStation) => array_filter($byStation, fn ($station) => ($storeOf[$station] ?? null) === $storeId, ARRAY_FILTER_USE_KEY);
        if ($strict !== []) {
            $strict = ['speak' => $mine($strict['speak']), 'hear' => $mine($strict['hear']), 'online_raw' => $mine($strict['online_raw']),
                'speak_days' => $strict['speak_days'], 'hear_days' => $strict['hear_days']];
        }

        return $this->factTalk($mine($talk), $mine($audio), $mine($online), array_values(array_filter($spans, fn ($s) => $s[4] === $storeId)), $strict);
    }

    private function intersect(array $a, array $b): array
    {
        return $b === [] ? [] : $this->subtract($a, $this->subtract($a, $b));
    }

    /**
     * The work days a range covers: from the date of $from to the date of its last second, both
     * in the viewer's clock. Null for an empty range.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function workDates(Carbon $from, Carbon $to, string $tz): ?array
    {
        if ($to->lte($from)) {
            return null;
        }

        return [$from->copy()->setTimezone($tz)->toDateString(), $to->copy()->subSecond()->setTimezone($tz)->toDateString()];
    }

    /** @return array<string, int> the stored work days in $start..$end, as keys */
    private function storedDays(string $start, string $end): array
    {
        return DB::table('screen_usage_aggregated_days')->whereBetween('work_date', [$start, $end])
            ->pluck('work_date')->map(fn ($d) => substr((string) $d, 0, 10))->flip()->all();
    }

    /**
     * collect() for one work day: each manager's shifts that started on $date, whole.
     *
     * @param  array<int, string>  $stores  store id => store number
     * @param  array<int>|null  $userIds  only these managers (null = all)
     * @return array<int, array<string, mixed>> user id => their numbers
     */
    public function collectWorkDay(array $stores, string $date, ?array $userIds = null): array
    {
        $shifts = $this->shiftsStartingOn($date, self::WORK_DAY_TIMEZONE);
        if ($userIds !== null) {
            $shifts = array_intersect_key($shifts, array_flip($userIds));
        }
        if ($shifts === []) {
            return [];
        }

        $all = array_merge([], ...array_values($shifts));

        return $this->collect(
            $stores,
            Carbon::createFromTimestamp(min(array_column($all, 0)), 'UTC'),
            Carbon::createFromTimestamp(max(array_column($all, 1)), 'UTC'),
            ['date' => $date, 'shifts' => $shifts],
        );
    }

    /**
     * Each manager's numbers for one work day, the way the report counts them: their segments
     * inside their shifts, merged across the stores asked for so nothing is counted twice, then
     * every figure in seconds. Presence is also kept by UTC hour ('Y-m-d H') for the weekday ×
     * hour grid, so it can be read in any viewer's clock.
     *
     * @param  array<int, string>  $stores  store id => store number
     * @param  array{date: string, shifts: array<int, list<array{0:int,1:int}>>}  $workDay
     * @return array<int, array<string, mixed>> user id => their numbers
     */
    private function collect(array $stores, Carbon $from, Carbon $to, array $workDay): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to->getTimestamp();
        $utc = new DateTimeZone('UTC');

        $users = [];
        $reporting = $this->reportingDays(array_keys($stores), $fromTs, $toTs);
        $hearing = $this->hearDays(array_keys($stores), $fromTs, $toTs);
        $speaking = $this->speakDays(array_keys($workDay['shifts']), $fromTs, $toTs);
        $query = ScreenUsageSegment::query()->toBase()
            ->whereIn('store_id', array_keys($stores))
            ->whereIn('user_id', array_keys($workDay['shifts']))
            ->where('started_at', '<', $to)
            ->where('ended_at', '>', $from)->where('started_at', '>=', ScreenUsageSegment::overlapFloor($from))
            ->orderBy('started_at')
            ->select(['user_id', 'user_name', 'store_id', 'station_id', 'kind', 'state', 'surface', 'started_at', 'ended_at', 'talking_seconds', 'end_reason']);

        foreach ($query->cursor() as $s) {
            $start = Carbon::parse($s->started_at, 'UTC')->getTimestamp();
            $end = Carbon::parse($s->ended_at, 'UTC')->getTimestamp();
            $a = max($start, $fromTs);
            $b = min($end, $toTs);
            $uid = (int) $s->user_id;
            $pieces = $b <= $a ? [] : array_filter(
                $this->subtract([[$a, $b]], $this->subtract([[$a, $b]], $workDay['shifts'][$uid] ?? [])),
                fn (array $p) => $p[1] > $p[0],
            );
            if ($pieces === []) {
                continue;
            }

            $u = &$users[$uid];
            if ($u === null) {
                $u = ['name' => null, 'stores' => [], 'last_seen' => 0, 'kicks' => 0, 'talking' => 0.0, 'talk_all_talking' => 0.0,
                    'lists' => array_fill_keys(self::LISTS, []), 'by_store' => [], 'main' => [], 'station_mic' => [], 'station_cam' => [],
                    'st_audio' => [], 'st_online' => [], 'mic_spans' => [], 'shown_by' => [], 'off_by' => [],
                    'st_talk' => [], 'st_video' => [], 'hidden_by' => [], 'mic_facts' => [], 'store_of' => [], 'speak' => [], 'st_hear' => []];
            }
            $u['name'] = $s->user_name ?: $u['name'];
            $storeId = (int) $s->store_id;
            $station = $s->station_id !== null ? (int) $s->station_id : null;
            if ($station !== null) {
                $u['store_of'][$station] = $storeId;
            }

            foreach ($pieces as [$a, $b]) {
                $iv = [$a, $b];
                $u['stores'][$storeId] = true;
                $u['last_seen'] = max($u['last_seen'], $b);
                // Talking seconds, pro-rated when only part of the segment is counted.
                $talk = $end > $start ? $s->talking_seconds * (($b - $a) / ($end - $start)) : 0;

                switch ($s->kind) {
                    case 'session':
                        $u['lists']['session'][] = $iv;
                        $u['by_store'][$storeId]['session'][] = $iv;
                        if ($s->surface === 'pip') {
                            $u['lists']['pip'][] = $iv;
                        }
                        if ($s->end_reason === 'duplicate_identity' && $end <= $b) {
                            $u['kicks']++;
                            $u['by_store'][$storeId]['kicks'] = ($u['by_store'][$storeId]['kicks'] ?? 0) + 1;
                        }
                        break;
                    case 'main':
                        if ($station !== null) {
                            $u['main'][$station][] = $iv;
                        }
                        break;
                    case 'camera':
                        $u['lists']['camera'][] = $iv;
                        if (in_array($s->state, ['visible', 'no_face', 'covered', 'unverified'], true)) {
                            $u['lists'][$s->state][] = $iv;
                        }
                        if ($s->state === 'visible') {
                            $u['by_store'][$storeId]['visible'][] = $iv;
                        }
                        if ($station !== null) {
                            $u['station_cam'][$station][] = $iv;
                        }
                        break;
                    case 'mic':
                        $u['lists']['mic'][] = $iv;
                        if ($s->state === 'dead') {
                            $u['lists']['dead'][] = $iv;
                        }
                        // Talk from factsFrom() on is counted by factTalk(), from what the stations heard.
                        foreach ($this->splitAtFacts($a, $b, $talk) as [$x, $y, $said, $facts]) {
                            if ($facts) {
                                $u['mic_facts'][] = [$x, $y, $said, $station, $storeId];
                                continue;
                            }
                            $u['talking'] += $said;
                            $u['by_store'][$storeId]['talking'] = ($u['by_store'][$storeId]['talking'] ?? 0) + $said;
                            if ($station !== null) {
                                $u['mic_spans'][] = [$x, $y, $said, $station, $storeId];
                            }
                        }
                        if ($station !== null) {
                            $u['station_mic'][$station][] = $iv;
                        }
                        break;
                    // What the station saw while this manager was connected to it.
                    case 'st_display':
                        $u['lists'][$s->state === 'hidden' ? 'hidden' : 'shown'][] = $iv;
                        if ($s->state !== 'hidden' && $station !== null) {
                            $u['shown_by'][$station][] = $iv;
                        }
                        if ($s->state === 'hidden' && $station !== null) {
                            $u['hidden_by'][$station][] = $iv;
                        }
                        break;
                    case 'st_talk':
                        if ($station !== null) {
                            $u['st_talk'][$station][] = $iv;
                        }
                        break;
                    case 'st_video':
                        if ($station !== null) {
                            $u['st_video'][$station][] = $iv;
                        }
                        break;
                    case 'st_hear':
                        if ($station !== null) {
                            $u['st_hear'][$station][] = $iv;
                        }
                        break;
                    case 'speak':
                        if ($station !== null) {
                            $u['speak'][$station][] = $iv;
                        }
                        break;
                    case 'st_camera':
                    case 'st_mic':
                        if ($s->state === 'off' && $station !== null) {
                            $u['off_by'][$station][] = $iv;
                        }
                        break;
                    case 'share':
                        $u['lists']['share'][] = $iv;
                        break;
                    case 'st_audio':
                        if ($station !== null) {
                            $u['st_audio'][$station][$s->state][] = $iv;
                        }
                        break;
                    case 'st_online':
                        if ($station !== null) {
                            $u['st_online'][$station][] = $iv;
                        }
                        break;
                    case 'tab':
                        $u['lists']['tab_hidden'][] = $iv;
                        break;
                    case 'device':
                        $u['lists']['virtual'][] = $iv;
                        break;
                    case 'liveness':
                        $u['lists']['static'][] = $iv;
                        break;
                    case 'talk_all':
                        $u['lists']['talk_all'][] = $iv;
                        $u['talk_all_talking'] += $talk;
                        break;
                }
            }
            unset($u);
        }

        $out = [];
        foreach ($users as $uid => $u) {
            $mains = [];
            foreach ($u['main'] as $station => $ivs) {
                foreach ($ivs as [$a, $b]) {
                    $mains[] = [$a, $b, $station];
                }
            }
            $reported = $this->reportedOnline($u['st_online'], $reporting);
            $sets = $this->derive($this->withControls($u['lists'], $u['shown_by'], $u['off_by']),
                ['main' => $this->mainTiles($mains), 'hidden' => $u['hidden_by'], 'online' => $reported, 'video' => $u['st_video'],
                    'display' => $this->displayBy($u['shown_by'], $u['hidden_by']), 'reporting' => $reporting]);
            $strict = $this->strictInputs($u['speak'], $u['st_hear'], $u['st_online'], $speaking[$uid] ?? [], $hearing);
            $t = fn (array $ivs) => $this->total($ivs);

            // Talking checked against the station it was said to: heard while its speaker was
            // really audible in the room, unheard while it was not, unconfirmed while the station
            // did not report this manager connected. Unheard and unconfirmed talk do not count.
            $heard = 0.0;
            $unheard = 0.0;
            $unconfirmedTalk = 0.0;
            $lostByStore = [];
            foreach ($u['mic_spans'] as [$a, $b, $talk, $station, $storeId]) {
                [$h, $un, $uc] = $this->talkSplit($a, $b, $u['st_audio'][$station] ?? [], $u['st_online'][$station] ?? []);
                $heard += $talk * $h;
                $unheard += $talk * $un;
                $unconfirmedTalk += $talk * $uc;
                $lostByStore[$storeId] = ($lostByStore[$storeId] ?? 0) + $talk * ($un + $uc);
            }
            $talkNet = max(0.0, $u['talking'] - $unheard - $unconfirmedTalk);

            // From factsFrom() on: what the stations heard arriving (factTalk()).
            $facts = $this->factTalk($u['st_talk'], $u['st_audio'], $reported, $u['mic_facts'], $strict);
            $talkFacts = $this->shareTotal($facts['talk']);
            $heard += $t($facts['heard']);
            $unheard += $t($facts['unheard']);
            $perStation = fn (array $byStation) => array_map(fn (array $ivs) => $t($this->merge($ivs)), $byStation);
            $micOpen = $t($sets['mic_open']);

            $hours = [];
            foreach (['present', 'away'] as $metric) {
                $this->bucket($sets[$metric], $utc, function (string $d, int $wd, int $h, int $sec) use (&$hours, $metric) {
                    $key = sprintf('%s %02d', $d, $h);
                    $hours[$key][$metric] = ($hours[$key][$metric] ?? 0) + $sec;
                });
            }

            $byStore = [];
            foreach ($u['by_store'] as $storeId => $s) {
                $byStore[$storeId] = [
                    'on_screen' => $t($this->merge($s['session'] ?? [])),
                    'present' => $t($this->subtract($this->subtract($this->subtract($this->subtract($this->merge($s['visible'] ?? []), $sets['present_blocked']),
                        $sets['present_unconfirmed']), $sets['present_controls_off']), $sets['present_static'])),
                    'talking' => max(0, ($s['talking'] ?? 0) - ($lostByStore[$storeId] ?? 0)),
                    'kicks' => $s['kicks'] ?? 0,
                ];
            }
            if ($talkFacts > 0) {
                foreach (array_keys($byStore) as $storeId) {
                    $byStore[$storeId]['talking'] += $this->shareTotal($this->storeFactTalk($storeId, $u['store_of'], $u['st_talk'],
                        $u['st_audio'], $reported, $u['mic_facts'], $strict)['talk']);
                }
            }

            $out[$uid] = [
                'name' => $u['name'],
                'stores' => array_keys($u['stores']),
                'last_seen' => $u['last_seen'],
                'kicks' => $u['kicks'],
                'visits' => count($sets['on_screen']),
                'm' => [
                    'on_screen' => $t($sets['on_screen']),
                    'present' => $t($sets['present']),
                    'away' => $t($sets['away']),
                    'no_face' => $t($sets['no_face']),
                    'covered' => $t($sets['covered']),
                    'camera_off' => $t($sets['camera_off']),
                    'mic_open' => $micOpen,
                    // The fact side is not capped at the manager's mic time: a missing mic segment
                    // must not take away voice the station heard.
                    'talking' => $talkFacts > 0 ? min($micOpen, $talkNet) + $talkFacts : min($micOpen, $talkNet),
                    'talk_raw' => $talkFacts > 0 ? $talkNet + $talkFacts : $talkNet,
                    'dead_mic' => $t($sets['dead_mic']),
                    'mic_off' => $t($sets['mic_off']),
                    'talk_all' => $t($sets['talk_all']),
                    'talk_all_talking' => $u['talk_all_talking'],
                    'pip' => $t($sets['pip']),
                    'present_delivered' => $t($sets['present_delivered']),
                    'present_blocked' => $t($sets['present_blocked']),
                    'talking_heard' => $heard,
                    'talking_unheard' => $unheard,
                    'present_unconfirmed' => $t($sets['present_unconfirmed']),
                    'talking_unconfirmed' => $unconfirmedTalk,
                    'present_controls_off' => $t($sets['present_controls_off']),
                    'sharing' => $t($sets['sharing']),
                    'unverified' => $t($sets['unverified']),
                    'present_tab_hidden' => $t($sets['present_tab_hidden']),
                    'virtual_cam' => $t($sets['virtual_cam']),
                    'static_face' => $t($sets['static_face']),
                ],
                'main' => $perStation($u['main']),
                'station_mic' => $perStation($u['station_mic']),
                'station_cam' => $perStation($u['station_cam']),
                'by_store' => $byStore,
                'hours' => $hours,
            ];
        }

        return $out;
    }

    /**
     * The report out of collect()'s numbers, any number of work days and managers: KPIs,
     * managers, stores, screens, days, weekday × hour in $tz, camera, mic.
     *
     * @param  array<int, string>  $stores  store id => store number
     * @param  list<array{0: string, 1: int, 2: array<string, mixed>}>  $partials  [work date, user id, numbers]
     * @param  array<int>|null  $userIds  only these managers (null = all)
     */
    private function finalize(array $stores, array $partials, ?array $userIds, string $tz): array
    {
        $zone = new DateTimeZone($tz);
        $utc = new DateTimeZone('UTC');

        $stations = Station::whereIn('store_id', array_keys($stores))
            ->where('type', Station::TYPE_STANDARD)
            ->orderBy('store_id')->orderBy('name')
            ->get(['id', 'store_id', 'name'])
            ->keyBy('id');

        // Everyone seen at these stores on these days, for the manager filter (which it ignores).
        $seen = [];
        foreach ($partials as [, $uid, $p]) {
            $seen[$uid] = $p['name'] ?: ($seen[$uid] ?? null);
        }
        $managers = array_map(fn (int $uid, ?string $name) => ['user_id' => $uid, 'name' => $name ?: "#{$uid}"], array_keys($seen), $seen);
        usort($managers, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        $users = [];
        $days = [];
        $hours = ['present' => array_fill(0, 7, array_fill(0, 24, 0)), 'away' => array_fill(0, 7, array_fill(0, 24, 0))];
        $storeRows = [];
        $stationRows = [];

        foreach ($partials as [$date, $uid, $p]) {
            if ($userIds && !in_array($uid, $userIds, true)) {
                continue;
            }

            $u = &$users[$uid];
            $u ??= ['name' => null, 'stores' => [], 'last_seen' => 0, 'kicks' => 0, 'visits' => 0, 'm' => [], 'main' => []];
            $u['name'] = $p['name'] ?: $u['name'];
            foreach ($p['stores'] as $storeId) {
                $u['stores'][$storeId] = true;
            }
            $u['last_seen'] = max($u['last_seen'], $p['last_seen']);
            $u['kicks'] += $p['kicks'];
            $u['visits'] += $p['visits'];
            foreach ($p['m'] as $k => $v) {
                $u['m'][$k] = ($u['m'][$k] ?? 0) + $v;
            }
            foreach ($p['main'] as $station => $sec) {
                $u['main'][$station] = ($u['main'][$station] ?? 0) + $sec;
            }
            unset($u);

            $d = &$days[$date];
            $d['on_screen'] = ($d['on_screen'] ?? 0) + $p['m']['on_screen'];
            $d['present'] = ($d['present'] ?? 0) + $p['m']['present'];
            $d['talking'] = ($d['talking'] ?? 0) + $p['m']['talk_raw'];
            if ($p['m']['on_screen'] > 0) {
                $d['managers'][$uid] = true;
            }
            unset($d);

            foreach ($p['hours'] as $key => $h) {
                $local = (new DateTimeImmutable($key.':00:00', $utc))->setTimezone($zone);
                $wd = (int) $local->format('N') - 1;
                $hour = (int) $local->format('G');
                $hours['present'][$wd][$hour] += $h['present'] ?? 0;
                $hours['away'][$wd][$hour] += $h['away'] ?? 0;
            }

            foreach ($p['by_store'] as $storeId => $s) {
                $r = &$storeRows[$storeId];
                $r ??= ['store' => $stores[$storeId] ?? (string) $storeId, 'managers' => [], 'on_screen' => 0, 'present' => 0, 'talking' => 0, 'kicks' => 0];
                $r['managers'][$uid] = true;
                $r['on_screen'] += $s['on_screen'];
                $r['present'] += $s['present'];
                $r['talking'] += $s['talking'];
                $r['kicks'] += $s['kicks'];
                unset($r);
            }

            foreach (['main' => 'main', 'station_mic' => 'mic', 'station_cam' => 'camera'] as $src => $key) {
                foreach ($p[$src] as $station => $sec) {
                    $stationRows[$station][$key] = ($stationRows[$station][$key] ?? 0) + $sec;
                    if ($key === 'main') {
                        $stationRows[$station]['managers'][$uid] = true;
                    }
                }
            }
        }

        $camera = ['present' => 0, 'blocked' => 0, 'no_face' => 0, 'covered' => 0, 'unverified' => 0, 'off' => 0];
        $mic = ['talking' => 0, 'silent' => 0, 'dead' => 0, 'off' => 0];
        $userRows = [];
        foreach ($users as $uid => $u) {
            $m = $u['m'];
            $talking = (int) round($m['talking']);

            // Favorite screen: the longest in the main tile.
            $mainTotals = $u['main'];
            arsort($mainTotals);
            $favorite = array_key_first($mainTotals);

            $row = [
                'user_id' => $uid,
                'name' => $u['name'] ?: "#{$uid}",
                'stores' => array_values(array_map(fn ($id) => $stores[$id] ?? (string) $id, array_keys($u['stores']))),
                'on_screen' => $m['on_screen'],
                'present' => $m['present'],
                'away' => $m['away'],
                'no_face' => $m['no_face'],
                'covered' => $m['covered'],
                'camera_off' => $m['camera_off'],
                'mic_open' => $m['mic_open'],
                'talking' => $talking,
                'silent' => max(0, $m['mic_open'] - $talking - $m['dead_mic']),
                'dead_mic' => $m['dead_mic'],
                'talk_all' => $m['talk_all'],
                'talk_all_talking' => (int) round($m['talk_all_talking']),
                'pip' => $m['pip'],
                // Days stored before the stations reported have none of these.
                'present_delivered' => $m['present_delivered'] ?? 0,
                'present_blocked' => $m['present_blocked'] ?? 0,
                'talking_heard' => (int) round(min($talking, $m['talking_heard'] ?? 0)),
                'talking_unheard' => (int) round($m['talking_unheard'] ?? 0),
                'present_unconfirmed' => $m['present_unconfirmed'] ?? 0,
                'talking_unconfirmed' => (int) round($m['talking_unconfirmed'] ?? 0),
                'present_controls_off' => $m['present_controls_off'] ?? 0,
                'sharing' => $m['sharing'] ?? 0,
                'unverified' => $m['unverified'] ?? 0,
                'present_tab_hidden' => $m['present_tab_hidden'] ?? 0,
                'virtual_cam' => $m['virtual_cam'] ?? 0,
                'static_face' => $m['static_face'] ?? 0,
                'visits' => $u['visits'],
                'kicks' => $u['kicks'],
                'last_seen' => Carbon::createFromTimestamp($u['last_seen'])->toIso8601String(),
                'favorite' => $favorite === null ? null : [
                    'station_id' => $favorite,
                    'name' => $stations[$favorite]->name ?? "#{$favorite}",
                    'store' => isset($stations[$favorite]) ? ($stores[$stations[$favorite]->store_id] ?? null) : null,
                    'seconds' => $mainTotals[$favorite],
                ],
            ];
            $userRows[] = $row;

            $camera['present'] += $row['present'];
            $camera['no_face'] += $row['no_face'];
            $camera['covered'] += $row['covered'];
            $camera['unverified'] += $row['unverified'];
            $camera['blocked'] += $row['present_blocked'];
            $camera['off'] += $row['camera_off'];
            $mic['talking'] += $row['talking'];
            $mic['dead'] += $row['dead_mic'];
            $mic['silent'] += $row['silent'];
            $mic['off'] += $m['mic_off'];
        }

        usort($userRows, fn ($a, $b) => $b['on_screen'] <=> $a['on_screen']);
        ksort($days);

        $screens = [];
        foreach ($stations as $id => $station) {
            $r = $stationRows[$id] ?? [];
            $screens[] = [
                'station_id' => $id,
                'name' => $station->name,
                'store' => $stores[$station->store_id] ?? null,
                'main' => $r['main'] ?? 0,
                'mic' => $r['mic'] ?? 0,
                'camera' => $r['camera'] ?? 0,
                'managers' => count($r['managers'] ?? []),
            ];
        }
        usort($screens, fn ($a, $b) => $b['main'] <=> $a['main']);

        $sum = fn (string $k) => array_sum(array_column($userRows, $k));

        return [
            'totals' => [
                'managers' => count($userRows),
                'on_screen' => $sum('on_screen'),
                'present' => $sum('present'),
                'away' => $sum('away'),
                'no_face' => $sum('no_face'),
                'covered' => $sum('covered'),
                'mic_open' => $sum('mic_open'),
                'talking' => $sum('talking'),
                'dead_mic' => $sum('dead_mic'),
                'talk_all' => $sum('talk_all'),
                'pip' => $sum('pip'),
                'present_delivered' => $sum('present_delivered'),
                'present_blocked' => $sum('present_blocked'),
                'talking_heard' => $sum('talking_heard'),
                'talking_unheard' => $sum('talking_unheard'),
                'present_unconfirmed' => $sum('present_unconfirmed'),
                'talking_unconfirmed' => $sum('talking_unconfirmed'),
                'present_controls_off' => $sum('present_controls_off'),
                'sharing' => $sum('sharing'),
                'unverified' => $sum('unverified'),
                'present_tab_hidden' => $sum('present_tab_hidden'),
                'virtual_cam' => $sum('virtual_cam'),
                'static_face' => $sum('static_face'),
                'visits' => $sum('visits'),
                'kicks' => $sum('kicks'),
                'screens' => count($screens),
                'screens_watched' => count(array_filter($screens, fn ($s) => $s['main'] > 0)),
            ],
            'users' => $userRows,
            'stores' => array_values(array_map(fn (array $r) => array_replace($r, ['managers' => count($r['managers']), 'talking' => (int) round($r['talking'])]), $storeRows)),
            'screens' => $screens,
            'days' => array_map(fn ($day, $d) => [
                'date' => $day,
                'on_screen' => $d['on_screen'] ?? 0,
                'present' => $d['present'] ?? 0,
                'talking' => (int) round($d['talking'] ?? 0),
                'managers' => count($d['managers'] ?? []),
            ], array_keys($days), $days),
            'hours' => $hours,
            'camera' => $camera,
            'mic' => $mic,
            'managers' => $managers,
        ];
    }

    /**
     * The same numbers as build()'s managers, split by local day and store: one row per
     * day × store × manager, every duration in seconds. A manager's overlapping segments
     * are merged within each store; `visits` counts the on-screen stretches that start on
     * the day, `kicks` the duplicate-login cuts that happen on it.
     *
     * With $byStation each of those rows is cut further by the station in the manager's
     * main tile at each moment: the station's row holds the time it was in the main tile
     * (connected, present, talking... during it), and time with no station in the main tile
     * goes to a row with no station. So, column by column, a manager's station rows add up
     * to their row without $byStation. When two tiles claim the main tile at once, the one
     * that took it last wins.
     *
     * With $workDay (see workDayRows()) only each manager's time inside their shifts is
     * counted, and all of it goes to the work day's date instead of the local day.
     *
     * @param  array<int, string>  $stores  store id => store number
     * @param  array<int>|null  $userIds  only these managers (null = all)
     * @param  array{date: string, shifts: array<int, list<array{0:int,1:int}>>}|null  $workDay
     * @return list<array<string, int|float|string|null>>
     */
    public function dailyRows(array $stores, Carbon $from, Carbon $to, string $tz, bool $byStation = false, ?array $userIds = null, ?array $workDay = null): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to->getTimestamp();
        $zone = new DateTimeZone($tz);
        $day = fn (int $ts) => $workDay['date'] ?? (new DateTimeImmutable('@'.$ts))->setTimezone($zone)->format('Y-m-d');

        $groups = [];
        $reporting = $this->reportingDays(array_keys($stores), $fromTs, $toTs);
        $hearing = $this->hearDays(array_keys($stores), $fromTs, $toTs);
        $query = ScreenUsageSegment::query()->toBase()
            ->whereIn('store_id', array_keys($stores))
            ->where('started_at', '<', $to)
            ->where('ended_at', '>', $from)->where('started_at', '>=', ScreenUsageSegment::overlapFloor($from))
            ->when($userIds, fn ($q) => $q->whereIn('user_id', $userIds))
            ->orderBy('started_at')
            ->select(['user_id', 'user_name', 'store_id', 'station_id', 'kind', 'state', 'surface', 'started_at', 'ended_at', 'talking_seconds', 'end_reason']);

        foreach ($query->cursor() as $s) {
            $start = Carbon::parse($s->started_at, 'UTC')->getTimestamp();
            $end = Carbon::parse($s->ended_at, 'UTC')->getTimestamp();
            $a = max($start, $fromTs);
            $b = min($end, $toTs);
            // On a work day, only the parts inside the manager's shifts that started on it.
            $pieces = $workDay === null || $b <= $a
                ? [[$a, $b]]
                : $this->subtract([[$a, $b]], $this->subtract([[$a, $b]], $workDay['shifts'][(int) $s->user_id] ?? []));
            $pieces = array_filter($pieces, fn (array $p) => $p[1] > $p[0]);
            if ($pieces === []) {
                continue;
            }
            $g = &$groups[$s->user_id.'|'.$s->store_id];
            $g ??= ['user_id' => (int) $s->user_id, 'store_id' => (int) $s->store_id, 'name' => null,
                'lists' => array_fill_keys(self::LISTS, []), 'tiles' => [], 'mic_spans' => [], 'kicks' => [], 'st_audio' => [], 'st_online' => [],
                'shown_by' => [], 'off_by' => [], 'mains' => [], 'hidden_by' => [], 'st_talk' => [], 'st_video' => [], 'mic_facts' => [],
                'speak' => [], 'st_hear' => []];
            $g['name'] = $s->user_name ?: $g['name'];

            foreach ($pieces as [$a, $b]) {
                $iv = [$a, $b];
                switch ($s->kind) {
                    case 'session':
                        $g['lists']['session'][] = $iv;
                        if ($s->surface === 'pip') {
                            $g['lists']['pip'][] = $iv;
                        }
                        // A kick counts where the segment ends, if that is inside what is counted.
                        if ($s->end_reason === 'duplicate_identity' && $end <= $b) {
                            $g['kicks'][] = $end;
                        }
                        break;
                    case 'main':
                        if ($byStation && $s->station_id !== null) {
                            $g['tiles'][] = [$a, $b, (int) $s->station_id];
                        }
                        if ($s->station_id !== null) {
                            $g['mains'][] = [$a, $b, (int) $s->station_id];
                        }
                        break;
                    case 'camera':
                        $g['lists']['camera'][] = $iv;
                        if (in_array($s->state, ['visible', 'no_face', 'covered', 'unverified'], true)) {
                            $g['lists'][$s->state][] = $iv;
                        }
                        break;
                    case 'mic':
                        $g['lists']['mic'][] = $iv;
                        if ($s->state === 'dead') {
                            $g['lists']['dead'][] = $iv;
                        }
                        // Talking seconds, pro-rated when only part of the segment is inside the range;
                        // from factsFrom() on it is counted by factTalk() instead.
                        $said = $end > $start ? $s->talking_seconds * (($b - $a) / ($end - $start)) : 0;
                        foreach ($this->splitAtFacts($a, $b, $said) as [$x, $y, $part, $facts]) {
                            $g[$facts ? 'mic_facts' : 'mic_spans'][] = [$x, $y, $part, $s->station_id !== null ? (int) $s->station_id : null];
                        }
                        break;
                    // What the station saw while this manager was connected to it.
                    case 'st_display':
                        $g['lists'][$s->state === 'hidden' ? 'hidden' : 'shown'][] = $iv;
                        if ($s->state !== 'hidden' && $s->station_id !== null) {
                            $g['shown_by'][(int) $s->station_id][] = $iv;
                        }
                        if ($s->state === 'hidden' && $s->station_id !== null) {
                            $g['hidden_by'][(int) $s->station_id][] = $iv;
                        }
                        break;
                    case 'st_talk':
                        if ($s->station_id !== null) {
                            $g['st_talk'][(int) $s->station_id][] = $iv;
                        }
                        break;
                    case 'st_video':
                        if ($s->station_id !== null) {
                            $g['st_video'][(int) $s->station_id][] = $iv;
                        }
                        break;
                    case 'st_hear':
                        if ($s->station_id !== null) {
                            $g['st_hear'][(int) $s->station_id][] = $iv;
                        }
                        break;
                    case 'speak':
                        if ($s->station_id !== null) {
                            $g['speak'][(int) $s->station_id][] = $iv;
                        }
                        break;
                    case 'liveness':
                        $g['lists']['static'][] = $iv;
                        break;
                    case 'st_camera':
                    case 'st_mic':
                        if ($s->state === 'off' && $s->station_id !== null) {
                            $g['off_by'][(int) $s->station_id][] = $iv;
                        }
                        break;
                    case 'share':
                        $g['lists']['share'][] = $iv;
                        break;
                    case 'st_audio':
                        if ($s->station_id !== null) {
                            $g['st_audio'][(int) $s->station_id][$s->state][] = $iv;
                        }
                        break;
                    case 'st_online':
                        if ($s->station_id !== null) {
                            $g['st_online'][(int) $s->station_id][] = $iv;
                        }
                        break;
                    case 'talk_all':
                        $g['lists']['talk_all'][] = $iv;
                        break;
                }
            }
            unset($g);
        }

        $speaking = $this->speakDays(array_values(array_unique(array_column($groups, 'user_id'))), $fromTs, $toTs);

        $stationNames = $byStation
            ? Station::whereIn('id', array_unique(array_merge([], ...array_map(fn ($g) => array_column($g['tiles'], 2), array_values($groups)))))->pluck('name', 'id')->all()
            : [];

        $rows = [];
        foreach ($groups as $g) {
            $reported = $this->reportedOnline($g['st_online'], $reporting);
            $sets = $this->derive($this->withControls($g['lists'], $g['shown_by'], $g['off_by']),
                ['main' => $this->mainTiles($g['mains']), 'hidden' => $g['hidden_by'], 'online' => $reported, 'video' => $g['st_video'],
                    'display' => $this->displayBy($g['shown_by'], $g['hidden_by']), 'reporting' => $reporting]);
            $strict = $this->strictInputs($g['speak'], $g['st_hear'], $g['st_online'], $speaking[$g['user_id']] ?? [], $hearing);
            // The daily rows keep build()'s original columns, plus the blocked, unheard and unconfirmed time.
            unset($sets['mic_off'], $sets['unverified'], $sets['present_tab_hidden'], $sets['virtual_cam'], $sets['static_face'],
                $sets['present_delivered'], $sets['present_static']);

            // Each mic span's talking, split into what counts, what the station's speaker did not
            // let through (unheard) and what no station confirmed (unconfirmed).
            $spans = array_map(function (array $span) use ($g) {
                [$a, $b, $talk, $station] = $span;
                [, $un, $uc] = $this->talkSplit($a, $b, $station === null ? [] : ($g['st_audio'][$station] ?? []),
                    $station === null ? [] : ($g['st_online'][$station] ?? []));

                return [$a, $b, $talk * max(0.0, 1 - $un - $uc), $talk * $un, $talk * $uc];
            }, $g['mic_spans']);
            // From factsFrom() on: what the stations heard arriving, and what only a silent speaker got.
            $facts = $this->factTalk($g['st_talk'], $g['st_audio'], $reported, $g['mic_facts'], $strict);
            foreach ($facts['unheard'] as [$a, $b]) {
                $spans[] = [$a, $b, 0, $b - $a, 0];
            }

            // The parts this manager's time is cut into: one per main-tile station, plus the
            // rest (key ''). Without $byStation the rest is everything.
            $tiles = $this->mainTiles($g['tiles']);
            $tiled = $this->merge(array_merge([], ...array_values($tiles)));
            $cut = fn (string $part, array $ivs) => $part === ''
                ? $this->subtract($ivs, $tiled)
                : $this->subtract($ivs, $this->subtract($ivs, $tiles[$part]));
            $partAt = function (int $ts) use ($tiles): string {
                foreach ($tiles as $station => $ivs) {
                    foreach ($ivs as [$a, $b]) {
                        if ($ts >= $a && $ts < $b) {
                            return (string) $station;
                        }
                    }
                }

                return '';
            };

            $days = [];
            $rawTalk = [];
            $rawUnheard = [];
            $rawUnconfirmed = [];
            $factTalk = [];
            foreach (array_merge([''], array_map('strval', array_keys($tiles))) as $part) {
                foreach ($sets as $metric => $ivs) {
                    $this->bucket($cut($part, $ivs), $zone, function (string $d, int $wd, int $h, int $sec) use (&$days, $part, $metric) {
                        $days[$d][$part][$metric] = ($days[$d][$part][$metric] ?? 0) + $sec;
                    }, $workDay['date'] ?? null);
                }
                foreach ($spans as [$a, $b, $talk, $unheard, $unconfirmed]) {
                    $len = $b - $a;
                    $this->bucket($cut($part, [[$a, $b]]), $zone, function (string $d, int $wd, int $h, int $sec) use (&$rawTalk, &$rawUnheard, &$rawUnconfirmed, $part, $talk, $unheard, $unconfirmed, $len) {
                        $rawTalk[$d][$part] = ($rawTalk[$d][$part] ?? 0) + $talk * ($sec / $len);
                        $rawUnheard[$d][$part] = ($rawUnheard[$d][$part] ?? 0) + $unheard * ($sec / $len);
                        $rawUnconfirmed[$d][$part] = ($rawUnconfirmed[$d][$part] ?? 0) + $unconfirmed * ($sec / $len);
                    }, $workDay['date'] ?? null);
                }
                foreach ($facts['talk'] as [$a, $b, $share]) {
                    $this->bucket($cut($part, [[$a, $b]]), $zone, function (string $d, int $wd, int $h, int $sec) use (&$factTalk, $part, $share) {
                        $factTalk[$d][$part] = ($factTalk[$d][$part] ?? 0) + $sec * $share;
                    }, $workDay['date'] ?? null);
                }
            }
            foreach ($sets['on_screen'] as [$a]) {
                $days[$day($a)][$partAt($a)]['visits'] = ($days[$day($a)][$partAt($a)]['visits'] ?? 0) + 1;
            }
            foreach ($g['kicks'] as $ts) {
                $days[$day($ts)][$partAt($ts - 1)]['kicks'] = ($days[$day($ts)][$partAt($ts - 1)]['kicks'] ?? 0) + 1;
            }

            foreach ($days as $d => $parts) {
                // The day's talking, capped at its mic time as in build(), then shared out
                // by where it was said, so the parts add up to the manager's day. What the
                // stations heard (from factsFrom() on) is added as it is, not capped.
                $micOpenDay = array_sum(array_map(fn ($m) => $m['mic_open'] ?? 0, $parts));
                $rawDay = array_sum($rawTalk[$d] ?? []);
                $talkDay = (int) round(min($micOpenDay, $rawDay));

                foreach ($parts as $part => $m) {
                    $micOpen = $m['mic_open'] ?? 0;
                    $dead = $m['dead_mic'] ?? 0;
                    $talking = ($rawDay > 0 ? $talkDay * (($rawTalk[$d][$part] ?? 0) / $rawDay) : 0) + ($factTalk[$d][$part] ?? 0);
                    $station = $part === '' ? null : (int) $part;
                    $row = [
                        'date' => $d,
                        'store' => $stores[$g['store_id']] ?? (string) $g['store_id'],
                        'station_id' => $station,
                        'station' => $station === null ? ($byStation ? 'No main tile' : null) : ($stationNames[$station] ?? "#{$station}"),
                        'user_id' => $g['user_id'],
                        'name' => $g['name'] ?: "#{$g['user_id']}",
                        'on_screen' => $m['on_screen'] ?? 0,
                        'present' => $m['present'] ?? 0,
                        'away' => $m['away'] ?? 0,
                        'no_face' => $m['no_face'] ?? 0,
                        'covered' => $m['covered'] ?? 0,
                        'camera_off' => $m['camera_off'] ?? 0,
                        'mic_open' => $micOpen,
                        'talking' => $talking,
                        'silent' => max(0, $micOpen - $talking - $dead),
                        'dead_mic' => $dead,
                        'talk_all' => $m['talk_all'] ?? 0,
                        'pip' => $m['pip'] ?? 0,
                        'visits' => $m['visits'] ?? 0,
                        'kicks' => $m['kicks'] ?? 0,
                        'present_blocked' => $m['present_blocked'] ?? 0,
                        'talking_unheard' => $rawUnheard[$d][$part] ?? 0,
                        'present_unconfirmed' => $m['present_unconfirmed'] ?? 0,
                        'talking_unconfirmed' => $rawUnconfirmed[$d][$part] ?? 0,
                        'present_controls_off' => $m['present_controls_off'] ?? 0,
                        'sharing' => $m['sharing'] ?? 0,
                    ];
                    if (array_filter(array_slice($row, 6)) !== []) {
                        $rows[] = $row;
                    }
                }
            }
        }

        usort($rows, fn ($x, $y) => [$x['date'], $x['store'], $x['station'], $x['name']] <=> [$y['date'], $y['store'], $y['station'], $y['name']]);

        return $rows;
    }

    /**
     * dailyRows(..., byStation: true) for one work day: every manager's shifts that started on
     * $date in the $tz clock, counted whole, the hours after midnight included. A shift is a
     * manager's connected time (at any store) chained across breaks shorter than SHIFT_GAP,
     * and no longer than SHIFT_MAX: the rest starts the next shift. Every row's date is $date.
     *
     * @param  array<int, string>  $stores  store id => store number
     * @return list<array<string, int|float|string|null>>
     */
    public function workDayRows(array $stores, string $date, string $tz): array
    {
        return $this->cachedDay('rows:'.implode(',', array_keys($stores)).':'.$tz, $date, fn () => $this->workDayRowsUncached($stores, $date, $tz));
    }

    private function workDayRowsUncached(array $stores, string $date, string $tz): array
    {
        $shifts = $this->shiftsStartingOn($date, $tz);
        if ($shifts === []) {
            return [];
        }

        $all = array_merge([], ...array_values($shifts));
        $from = Carbon::createFromTimestamp(min(array_column($all, 0)), 'UTC');
        $to = Carbon::createFromTimestamp(max(array_column($all, 1)), 'UTC');

        return $this->dailyRows($stores, $from, $to, $tz, true, array_keys($shifts), ['date' => $date, 'shifts' => $shifts]);
    }

    /**
     * Work-day rows, as dailyRows() gives them (date = work day), for $start..$end in the stores'
     * clock: a day usage:aggregate-daily has stored is read from screen_usage_daily, any other is
     * worked out from the segments (workDayRows()). Without $byStation each manager's station
     * rows are added into one row per day and store, as dailyRows() without it.
     *
     * @param  array<int, string>  $stores  store id => store number
     * @return list<array<string, int|float|string|null>>
     */
    public function workDays(array $stores, string $start, string $end, bool $byStation = true): array
    {
        $stored = $this->storedDays($start, $end);

        $rows = [];
        if ($stored !== []) {
            $query = DB::table('screen_usage_daily as d')
                ->leftJoin('stations as s', 's.id', '=', 'd.station_id')
                ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
                ->whereBetween('d.work_date', [$start, $end])
                ->whereIn('d.store_id', array_keys($stores))
                ->select(['d.*', 's.name as station_name', 'u.name as user_name']);
            foreach ($query->cursor() as $r) {
                $station = $r->station_id === null ? null : (int) $r->station_id;
                $rows[] = [
                    'date' => substr((string) $r->work_date, 0, 10),
                    'store' => $stores[$r->store_id],
                    'station_id' => $station,
                    'station' => $station === null ? 'No main tile' : ($r->station_name ?? "#{$station}"),
                    'user_id' => (int) $r->user_id,
                    'name' => $r->user_name ?: "#{$r->user_id}",
                    ...array_map(fn (string $m) => (int) $r->{$m}, array_combine(self::METRICS, self::METRICS)),
                ];
            }
        }

        foreach ($this->unstoredDays($start, $end, $stored) as $date) {
            array_push($rows, ...$this->workDayRows($stores, $date, self::WORK_DAY_TIMEZONE));
        }

        if (!$byStation) {
            $merged = [];
            foreach ($rows as $row) {
                $m = &$merged[$row['date'].'|'.$row['store'].'|'.$row['user_id']];
                if ($m === null) {
                    $m = array_replace($row, ['station_id' => null, 'station' => null]);
                } else {
                    foreach (self::METRICS as $metric) {
                        $m[$metric] += $row[$metric];
                    }
                }
                unset($m);
            }
            $rows = array_values($merged);
        }

        usort($rows, fn ($x, $y) => [$x['date'], $x['store'], $x['station'], $x['name']] <=> [$y['date'], $y['store'], $y['station'], $y['name']]);

        return $rows;
    }

    /**
     * Present and talking seconds per store and work day for $start..$end, in the stores' clock:
     * stored days summed by the database from screen_usage_daily, any other day worked out from
     * the segments. For long ranges (a year and more), where reading every row would be too slow.
     *
     * @param  array<int, string>  $stores  store id => store number
     * @return array<string, array<string, array{present:int|float, talking:int|float, present_controls_off:int|float, sharing:int|float}>>  store number => date => sums
     */
    public function workDayTotals(array $stores, string $start, string $end): array
    {
        $stored = $this->storedDays($start, $end);

        $out = [];
        if ($stored !== []) {
            $query = DB::table('screen_usage_daily')
                ->whereBetween('work_date', [$start, $end])
                ->whereIn('store_id', array_keys($stores))
                ->groupBy('store_id', 'work_date')
                ->selectRaw('store_id, work_date, SUM(present) as present, SUM(talking) as talking, '
                    .'SUM(present_controls_off) as present_controls_off, SUM(sharing) as sharing');
            foreach ($query->get() as $r) {
                $out[$stores[$r->store_id]][substr((string) $r->work_date, 0, 10)] = ['present' => (int) $r->present, 'talking' => (int) $r->talking,
                    'present_controls_off' => (int) $r->present_controls_off, 'sharing' => (int) $r->sharing];
            }
        }

        foreach ($this->unstoredDays($start, $end, $stored) as $date) {
            foreach ($this->workDayRows($stores, $date, self::WORK_DAY_TIMEZONE) as $row) {
                $m = &$out[$row['store']][$date];
                $m['present'] = ($m['present'] ?? 0) + $row['present'];
                $m['talking'] = ($m['talking'] ?? 0) + $row['talking'];
                $m['present_controls_off'] = ($m['present_controls_off'] ?? 0) + ($row['present_controls_off'] ?? 0);
                $m['sharing'] = ($m['sharing'] ?? 0) + ($row['sharing'] ?? 0);
                unset($m);
            }
        }

        return $out;
    }

    /**
     * The work days in $start..$end that are not stored and can hold a shift: none before the
     * day of the first recorded segment, so a long range costs nothing for the time before it.
     *
     * @param  array<string, int>  $stored  storedDays()
     * @return list<string>
     */
    private function unstoredDays(string $start, string $end, array $stored): array
    {
        $first = ScreenUsageSegment::query()->min('started_at');
        if ($first === null) {
            return [];
        }
        // A day earlier: a shift that started before midnight UTC may belong to the day before.
        $firstDay = Carbon::parse($first, 'UTC')->setTimezone(self::WORK_DAY_TIMEZONE)->subDay()->toDateString();

        $days = [];
        for ($day = CarbonImmutable::parse(max($start, $firstDay)); $day->toDateString() <= $end; $day = $day->addDay()) {
            if (!isset($stored[$day->toDateString()])) {
                $days[] = $day->toDateString();
            }
        }

        return $days;
    }

    /**
     * The latest work day nobody can still be working: its last possible shift (starting just
     * before midnight) is SHIFT_MAX long, so a day is final SHIFT_MAX after it ends.
     */
    public static function latestFinalWorkDay(string $tz): string
    {
        return Carbon::now($tz)->subSeconds(self::SHIFT_MAX)->subDay()->toDateString();
    }

    /**
     * The shift $userId is on at $now, by the report's own shift rules (shiftsStartingOn() for
     * the work days it can have started on), or null: the latest shift counts as current while
     * a session starting now would still join it (less than SHIFT_GAP since it was last
     * connected, less than SHIFT_MAX since it started).
     *
     * @return array{date: string, start: int, end: int}|null  end = the latest connected moment so far
     */
    public function currentShift(int $userId, int $now): ?array
    {
        $today = Carbon::createFromTimestamp($now, self::WORK_DAY_TIMEZONE)->startOfDay();
        $current = null;
        // A running shift started less than SHIFT_MAX (16 h) ago: today or yesterday.
        foreach ([$today->copy()->subDay(), $today] as $day) {
            foreach ($this->shiftsStartingOn($day->toDateString(), self::WORK_DAY_TIMEZONE, $userId)[$userId] ?? [] as [$a, $b]) {
                if ($a <= $now && ($current === null || $a >= $current['start'])) {
                    $current = ['date' => $day->toDateString(), 'start' => $a, 'end' => $b];
                }
            }
        }

        return $current !== null && $now - $current['end'] < self::SHIFT_GAP && $now < $current['start'] + self::SHIFT_MAX
            ? $current
            : null;
    }

    /**
     * One manager's numbers for their current shift (currentShift()) over [shift start, $until),
     * by the report's own code: collect() for the shift's work day with the shift cut at $until,
     * then finalize(), as build() gives a manager's row. With $until at or after the shift's
     * end these are the report's numbers for the shift.
     *
     * @param  array{date: string, start: int, end: int}  $shift
     * @return array{connected:int, present:int, talking:int, present_blocked:int, talking_unheard:int, present_controls_off:int}
     */
    public function settledTotals(int $userId, array $shift, int $until): array
    {
        $out = ['connected' => 0, 'present' => 0, 'talking' => 0, 'present_blocked' => 0, 'talking_unheard' => 0, 'present_controls_off' => 0];
        $from = $shift['start'];
        // The report counts only time inside the shift: up to its latest connected moment, which
        // later pushes can only move on.
        $end = min($shift['end'], $until);
        if ($end <= $from) {
            return $out;
        }

        // Every store the manager has rows at in the range: the report merges their time across stores.
        $stores = DB::table('stores')
            ->whereIn('id', ScreenUsageSegment::query()->where('user_id', $userId)
                ->where('started_at', '<', Carbon::createFromTimestamp($until, 'UTC'))
                ->where('ended_at', '>', Carbon::createFromTimestamp($from, 'UTC'))->where('started_at', '>=', ScreenUsageSegment::overlapFloor(Carbon::createFromTimestamp($from, 'UTC')))
                ->distinct()->select('store_id'))
            ->pluck('store_number', 'id')->all();
        if ($stores === []) {
            return $out;
        }

        $partials = [];
        foreach ($this->collect($stores, Carbon::createFromTimestamp($from, 'UTC'), Carbon::createFromTimestamp($until, 'UTC'),
            ['date' => $shift['date'], 'shifts' => [$userId => [[$from, $end]]]]) as $uid => $p) {
            $partials[] = [$shift['date'], $uid, $p];
        }
        $row = $this->finalize($stores, $partials, [$userId], self::WORK_DAY_TIMEZONE)['users'][0] ?? null;
        if ($row === null) {
            return $out;
        }

        return [
            'connected' => (int) $row['on_screen'],
            'present' => (int) $row['present'],
            'talking' => (int) $row['talking'],
            'present_blocked' => (int) $row['present_blocked'],
            'talking_unheard' => (int) $row['talking_unheard'],
            'present_controls_off' => (int) $row['present_controls_off'],
        ];
    }

    /**
     * Each manager's shifts ([start, end] timestamps) that start on $date in the $tz clock.
     * Two days of history before it are read, so a shift running into the day is seen from
     * its start and never taken for a new one.
     *
     * @param  int|null  $userId  only this manager (null = all)
     * @return array<int, list<array{0:int,1:int}>>  user id => shifts, in order
     */
    private function shiftsStartingOn(string $date, string $tz, ?int $userId = null): array
    {
        $dayStart = Carbon::parse($date, $tz)->startOfDay()->getTimestamp();
        $dayEnd = Carbon::parse($date, $tz)->addDay()->startOfDay()->getTimestamp();
        $lo = $dayStart - 3 * self::SHIFT_MAX;
        $hi = $dayEnd + self::SHIFT_MAX;

        $sessions = [];
        $query = ScreenUsageSegment::query()->toBase()
            ->where('kind', 'session')
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->where('started_at', '<', Carbon::createFromTimestamp($hi, 'UTC'))
            ->where('ended_at', '>', Carbon::createFromTimestamp($lo, 'UTC'))->where('started_at', '>=', ScreenUsageSegment::overlapFloor(Carbon::createFromTimestamp($lo, 'UTC')))
            ->select(['user_id', 'started_at', 'ended_at']);
        foreach ($query->cursor() as $s) {
            $a = max(Carbon::parse($s->started_at, 'UTC')->getTimestamp(), $lo);
            $b = min(Carbon::parse($s->ended_at, 'UTC')->getTimestamp(), $hi);
            if ($b > $a) {
                $sessions[(int) $s->user_id][] = [$a, $b];
            }
        }

        $out = [];
        foreach ($sessions as $uid => $ivs) {
            $shifts = [];
            $shift = null;
            foreach ($this->merge($ivs) as [$a, $b]) {
                while ($a < $b) {
                    if ($shift === null || $a - $shift[1] >= self::SHIFT_GAP || $a >= $shift[0] + self::SHIFT_MAX) {
                        if ($shift !== null) {
                            $shifts[] = $shift;
                        }
                        $shift = [$a, $a];
                    }
                    $cut = min($b, $shift[0] + self::SHIFT_MAX);
                    $shift[1] = max($shift[1], $cut);
                    $a = $cut;
                }
            }
            $shifts[] = $shift;

            $onDay = array_values(array_filter($shifts, fn (array $sh) => $sh[0] >= $dayStart && $sh[0] < $dayEnd));
            if ($onDay !== []) {
                $out[$uid] = $onDay;
            }
        }

        return $out;
    }

    /**
     * One manager's main-tile segments ([from, to, station]) as non-overlapping time per
     * station: where two overlap, the one that started later holds the main tile.
     *
     * @param  list<array{0:int,1:int,2:int}>  $tiles
     * @return array<int, list<array{0:int,1:int}>>  station id => merged intervals
     */
    private function mainTiles(array $tiles): array
    {
        usort($tiles, fn ($x, $y) => $x[0] <=> $y[0]);
        $points = array_values(array_unique(array_merge(array_column($tiles, 0), array_column($tiles, 1))));
        sort($points);

        $out = [];
        $active = [];
        $next = 0;
        for ($k = 0; $k < count($points) - 1; $k++) {
            [$p, $q] = [$points[$k], $points[$k + 1]];
            while ($next < count($tiles) && $tiles[$next][0] <= $p) {
                $active[] = $tiles[$next++];
            }
            $active = array_values(array_filter($active, fn ($t) => $t[1] > $p));
            if ($active !== []) {
                $out[$active[count($active) - 1][2]][] = [$p, $q];
            }
        }

        return array_map([$this, 'merge'], $out);
    }

    /**
     * The merged interval sets every number is read from, out of one manager's raw lists.
     *
     * @param  array<string, list<array{0:int,1:int}>>  $lists
     * @param  array<string, array<int, list<array{0:int,1:int}>>>  $facts  per station, for proven()
     * @return array<string, list<array{0:int,1:int}>>
     */
    private function derive(array $lists, array $facts = []): array
    {
        $l = array_map([$this, 'merge'], $lists);
        $face = $l['visible'];
        // A face on camera counts as present unless the station being watched reported its page
        // was not on screen (covered by another window, minimised, monitor gone): blocked.
        // Watching two stations at once, one of them showing the manager is enough (delivered).
        $delivered = $this->intersect($face, $l['shown']);
        $blocked = $this->subtract($this->intersect($face, $l['hidden']), $delivered);
        // Two-way verification: from verifyFrom() on, a face counts only while a station reported
        // this manager connected with its page on screen. A face no station reported on is
        // unconfirmed and not present. Before that moment such time stayed present.
        $unconfirmed = $this->intersect($this->subtract($this->subtract($face, $l['shown']), $l['hidden']), $this->verifiedPart());
        // From factsFrom() on only a proven fault of the station in the main tile blocks (proven()),
        // and nothing is unconfirmed: a station that sent nothing takes nothing away.
        if (($after = $this->factsPart()) !== []) {
            $before = [[0, $after[0][0]]];
            $blocked = $this->merge(array_merge($this->intersect($blocked, $before), $this->proven($face, $facts)));
            $unconfirmed = $this->intersect($unconfirmed, $before);
        }
        // Station controls: while every station showing the manager had its camera or mic
        // switched off from the dashboard, the manager could not see or hear the store, so the
        // time is not counted as present (controls_off). Any one station with both on is enough.
        $controlsOff = $this->subtract($this->intersect($delivered, $l['station_off']), $l['shown_ok']);
        // Strict rules (strictFrom() on): a face counts only while a station connected to the
        // manager confirmed it: their video arriving (st_video) on the days the station reports
        // facts, else its page showing them (st_display). A face that has not moved at all
        // (liveness static: a photo, a frozen camera) is not present.
        $static = [];
        if (($strictPart = $this->strictPart()) !== []) {
            $confirmed = [];
            foreach (array_unique(array_merge(array_keys($facts['display'] ?? []), array_keys($facts['video'] ?? []))) as $station) {
                $rep = $facts['reporting'][$station] ?? [];
                $confirmed = array_merge($confirmed,
                    $this->intersect($this->merge($facts['video'][$station] ?? []), $rep),
                    $this->subtract($this->merge($facts['display'][$station] ?? []), $rep));
            }
            $unconfirmed = $this->merge(array_merge($unconfirmed,
                $this->intersect($this->subtract($face, $this->merge($confirmed)), $strictPart)));
            $static = $this->intersect($this->intersect($face, $l['static']), $strictPart);
        }
        $present = $this->subtract($this->subtract($this->subtract($this->subtract($face, $blocked), $unconfirmed), $controlsOff), $static);
        $covered = $this->subtract($l['covered'], $face);
        // Where tiles disagree about one moment: a face, then covered, then unverified, then
        // no face (the same order as the dashboard's live totals, lib/screen-usage/live-totals.ts).
        $unverified = $this->subtract($this->subtract($l['unverified'], $face), $covered);
        $noFace = $this->subtract($this->subtract($this->subtract($l['no_face'], $face), $covered), $unverified);

        return [
            'on_screen' => $l['session'],
            'present' => $present,
            'away' => $this->subtract($l['session'], $present),
            'covered' => $covered,
            'no_face' => $noFace,
            // Camera on and uncovered, but the face detector could not run: never present.
            'unverified' => $unverified,
            'present_delivered' => $delivered,
            'present_blocked' => $blocked,
            'present_unconfirmed' => $unconfirmed,
            'present_controls_off' => $controlsOff,
            'present_static' => $static,
            'sharing' => $l['share'],
            'present_tab_hidden' => $this->intersect($present, $l['tab_hidden']),
            'virtual_cam' => $l['virtual'],
            'static_face' => $this->merge(array_merge($this->intersect($present, $l['static']), $static)),
            'camera_off' => $this->subtract($l['session'], $l['camera']),
            'mic_open' => $l['mic'],
            'mic_off' => $this->subtract($l['session'], $l['mic']),
            'dead_mic' => $l['dead'],
            'talk_all' => $l['talk_all'],
            'pip' => $l['pip'],
        ];
    }

    /**
     * Each station's st_display rows (shown or hidden) for this manager: the time it reported
     * on them at all, which derive() takes as confirmation on a station still on the old page.
     *
     * @return array<int, list<array{0:int,1:int}>>
     */
    private function displayBy(array $shownBy, array $hiddenBy): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($shownBy), array_keys($hiddenBy))) as $station) {
            $out[$station] = array_merge($shownBy[$station] ?? [], $hiddenBy[$station] ?? []);
        }

        return $out;
    }

    /**
     * Adds the station-control lists derive() reads: station_off, when some station showing the
     * manager had its camera or mic switched off by a manager, and shown_ok, when some station
     * showed the manager with both on.
     *
     * @param  array<string, list<array{0:int,1:int}>>  $lists
     * @param  array<int, list<array{0:int,1:int}>>  $shownBy  station id => st_display shown
     * @param  array<int, list<array{0:int,1:int}>>  $offBy  station id => st_camera / st_mic off
     * @return array<string, list<array{0:int,1:int}>>
     */
    private function withControls(array $lists, array $shownBy, array $offBy): array
    {
        $ok = [];
        foreach ($shownBy as $station => $shown) {
            $ok = array_merge($ok, $this->subtract($this->merge($shown), $this->merge($offBy[$station] ?? [])));
        }
        $lists['station_off'] = array_merge([], ...array_values($offBy));
        $lists['shown_ok'] = $ok;

        return $lists;
    }

    /** @param array<int, array{0:int,1:int}> $ivs */
    private function merge(array $ivs): array
    {
        usort($ivs, fn ($x, $y) => $x[0] <=> $y[0]);
        $out = [];
        foreach ($ivs as [$a, $b]) {
            $last = count($out) - 1;
            if ($last >= 0 && $a <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $b);
            } else {
                $out[] = [$a, $b];
            }
        }

        return $out;
    }

    private function total(array $merged): int
    {
        $sum = 0;
        foreach ($merged as [$a, $b]) {
            $sum += $b - $a;
        }

        return $sum;
    }

    /** a − b, both merged. */
    private function subtract(array $a, array $b): array
    {
        $out = [];
        foreach ($a as [$start, $end]) {
            $cursor = $start;
            foreach ($b as [$bs, $be]) {
                if ($be <= $cursor || $bs >= $end) {
                    continue;
                }
                if ($bs > $cursor) {
                    $out[] = [$cursor, $bs];
                }
                $cursor = max($cursor, $be);
                if ($cursor >= $end) {
                    break;
                }
            }
            if ($cursor < $end) {
                $out[] = [$cursor, $end];
            }
        }

        return $out;
    }

    /**
     * Splits intervals at the viewer's local hour boundaries and calls
     * $add(day 'Y-m-d', weekday 0=Mon..6=Sun, hour 0..23, seconds) per piece.
     * A given $day replaces the local one (a work day's overnight hours).
     */
    private function bucket(array $ivs, DateTimeZone $zone, callable $add, ?string $day = null): void
    {
        foreach ($ivs as [$a, $b]) {
            $cursor = $a;
            while ($cursor < $b) {
                $local = (new DateTimeImmutable('@'.$cursor))->setTimezone($zone);
                $hour = (int) $local->format('G');
                $next = $local->setTime($hour, 0)->modify('+1 hour')->getTimestamp();
                if ($next <= $cursor) {
                    $next = $cursor + 3600; // DST edge: never stall
                }
                $end = min($b, $next);
                $add($day ?? $local->format('Y-m-d'), (int) $local->format('N') - 1, $hour, $end - $cursor);
                $cursor = $end;
            }
        }
    }
}
