<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Jobs\TomYumImportBeatmapJob;
use App\Libraries\TomYumAdmin;
use App\Libraries\TomYumBeatmapSync;
use App\Models\Beatmap;
use App\Models\Beatmapset;
use Cache;
use Closure;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Http\Request;

/**
 * TomYum: the site only has the beatmaps TomYum imported, but osu!(lazer) asks about any map the
 * player has. Before a request about a beatmap or set the site doesn't have, ask TomYum to import
 * it from bancho (its /_admin/beatmaps/import and /_admin/beatmapsets/{id}/import), so lazer's
 * leaderboards, score submission and multiplayer find it. Maps osu! doesn't know are remembered for
 * a while so they aren't looked up on every request. A set it has with the details missing is
 * imported again too (TomYumBeatmapSync). See TomYum's docs/lazer.md.
 */
class TomYumImportMissingBeatmaps
{
    /** Seconds before an unknown map is looked up again. */
    private const UNKNOWN_TTL = 3600;

    /** At most this many imports per request (a batch lookup can list many maps). */
    private const MAX_IMPORTS = 25;

    /**
     * At most this many imports per client IP per hour: lazer asks about every set a player looks at in
     * song select. TomYum looks maps up on a mirror first and keeps its osu! API use under osu!'s limit
     * for the whole server; this just stops one player from taking all of it.
     */
    private const IMPORTS_PER_HOUR = 600;

    /** Seconds a request that needs the map (a score token, a room's playlist) waits for an import before going on without it. */
    private const IMPORT_WAIT = 6;

    /**
     * Seconds an import may take when nothing waits for it: a lookup (song select, a leaderboard, a set's info) answers
     * at once and the import runs after the response, so browsing never stalls on it; the next lookup finds the map.
     */
    private const BACKGROUND_IMPORT_TIMEOUT = 30;

    /** Seconds a map being imported isn't asked for again (lazer repeats its lookup before the first is done). */
    private const IN_FLIGHT_TTL = 60;

    /** Visitors who aren't signed in: only by opening a beatmap's or a set's page, and fewer an hour. */
    private const ANONYMOUS_IMPORTS_PER_HOUR = 30;

    public function handle(Request $request, Closure $next)
    {
        // Signed-in clients (lazer always sends a token; site visitors have a session) for anything that
        // names a map. Anyone else only by opening a beatmap's or a set's page (a link from osu.ppy.sh,
        // /b/123 and /s/123), with a lower hourly limit, so anonymous traffic can't make the server
        // fetch maps in bulk.
        $signedIn = auth()->check();
        $allowed = $signedIn || ($request->isMethod('GET') && static::isPagePath($request));
        if ($allowed && present($GLOBALS['cfg']['osu']['legacy']['shared_interop_secret'])) {
            try {
                $this->importMissing($request);
            } catch (\Throwable $e) {
                // Never break the request over it: it just 404s like before.
                log_error($e);
            }
        }

        return $next($request);
    }

    /**
     * A request about one map a player opened (a set's info, a beatmap, its scores, its page): it waits for the import
     * (IMPORT_WAIT), so the first open shows the map instead of "couldn't be found". Bulk lookups don't wait.
     */
    private static function isSingleMapRequest(Request $request): bool
    {
        $path = preg_replace('#^api/v2/#', '', trim($request->path(), '/'));

        return preg_match('#^(beatmapsets|beatmaps|b|s)/[0-9]+(/scores)?$#', $path) === 1;
    }

    /** A beatmap's or a set's page on the website (not the API). */
    private static function isPagePath(Request $request): bool
    {
        return preg_match('#^(beatmapsets|beatmaps|b|s)/[0-9]+$#', trim($request->path(), '/')) === 1;
    }

    private function importMissing(Request $request): void
    {
        $path = preg_replace('#^api/v2/#', '', trim($request->path(), '/'));
        $beatmapIds = [];
        $setIds = [];
        $checksums = [];

        if ($path === 'beatmapsets/lookup') {
            $beatmapIds[] = $request->query('beatmap_id');
        } elseif (preg_match('#^(beatmapsets|s)/([0-9]+)(/|$)#', $path, $match) === 1) {
            $setIds[] = $match[2];
        } elseif ($path === 'beatmaps/lookup') {
            $beatmapIds[] = $request->query('id');
            $checksums[] = $request->query('checksum');
        } elseif ($path === 'beatmaps') {
            $beatmapIds = array_slice((array) $request->query('ids', []), 0, 50);
        } elseif (preg_match('#^(beatmaps|b)/([0-9]+)(/|$)#', $path, $match) === 1) {
            $beatmapIds[] = $match[2];
        } elseif ($request->isMethod('POST') && preg_match('#^(_lio/multiplayer/rooms|rooms)$#', $path) === 1) {
            foreach ((array) $request->input('playlist', []) as $item) {
                $beatmapIds[] = is_array($item) ? ($item['beatmap_id'] ?? null) : null;
            }
        } elseif ($request->isMethod('POST') && preg_match('#^rooms/[0-9]+/playlist$#', $path) === 1) {
            $beatmapIds[] = $request->input('beatmap_id');
        }

        $imports = 0;
        // Sets with missing details: one per request, and not from batch lookups (lazer's song select
        // asks about many maps at once; the scheduled re-sync gets to those).
        $resync = $path !== 'beatmaps';
        foreach (array_unique(array_filter(array_map('get_int', $setIds))) as $setId) {
            if ($imports < static::MAX_IMPORTS && !Beatmapset::whereKey($setId)->exists()) {
                $imports++;
                $this->import('set', (string) $setId, fn (TomYumAdmin $admin, array $via) => $admin->post("/beatmapsets/{$setId}/import", null, $via));
            } elseif ($resync && $this->resyncIncomplete($setId)) {
                $resync = false;
            }
        }
        foreach (array_unique(array_filter(array_map('get_int', $beatmapIds))) as $beatmapId) {
            if ($imports < static::MAX_IMPORTS && !Beatmap::whereKey($beatmapId)->exists()) {
                $imports++;
                $this->import('beatmap', (string) $beatmapId, fn (TomYumAdmin $admin, array $via) => $admin->post('/beatmaps/import', ['beatmapId' => $beatmapId], $via));
            } elseif ($resync && ($setId = Beatmap::whereKey($beatmapId)->value('beatmapset_id')) !== null && $this->resyncIncomplete((int) $setId)) {
                $resync = false;
            }
        }
        foreach (array_unique(array_filter($checksums, fn ($c) => is_string($c) && preg_match('/^[0-9a-f]{32}$/i', $c) === 1)) as $checksum) {
            if ($imports < static::MAX_IMPORTS && !Beatmap::where('checksum', $checksum)->exists()) {
                $imports++;
                $this->import('checksum', strtolower($checksum), fn (TomYumAdmin $admin, array $via) => $admin->post('/beatmaps/import', ['checksum' => $checksum], $via));
            }
        }
    }

    /**
     * A set the site has with its details missing (from bancho.py, or before they were kept: 0K mania
     * maps, no genre): imported again from bancho, at most once a day per set (TomYumBeatmapSync).
     * Whether it was.
     */
    private function resyncIncomplete(int $setId): bool
    {
        if (!TomYumBeatmapSync::isIncomplete($setId) || TomYumBeatmapSync::syncedWithin($setId, TomYumBeatmapSync::INCOMPLETE_RETRY)) {
            return false;
        }

        $limiter = static::limiterKey();
        $limit = auth()->check() ? static::IMPORTS_PER_HOUR : static::ANONYMOUS_IMPORTS_PER_HOUR;
        if (RateLimiter::tooManyAttempts($limiter, $limit)) {
            return false;
        }
        RateLimiter::hit($limiter, 3600);
        TomYumBeatmapSync::sync($setId, auth()->user(), request()->bearerToken() !== null ? 'lazer' : 'website');

        return true;
    }

    /**
     * The hourly import budget this request counts against. Lazer's background library check (beatmaps/lookup and the
     * batch beatmaps?ids[] call, thousands after an update) has its own budget, so it can't use up the one for a map a
     * player is actually looking at (its scores, its page), which would then show "Couldn't fetch scores!".
     */
    private static function limiterKey(): string
    {
        $ip = request()->ip() ?? 'unknown';
        $path = preg_replace('#^api/v2/#', '', trim(request()->path(), '/'));
        $bulk = $path === 'beatmaps/lookup' || $path === 'beatmaps' || $path === 'beatmapsets/lookup';

        return ($bulk ? 'tomyum-import-bulk:' : 'tomyum-import:').$ip;
    }

    private function import(string $type, string $value, callable $send): void
    {
        $key = "tomyum:unknown-beatmap:{$type}:{$value}";
        if (Cache::has($key)) {
            return;
        }

        $limiter = static::limiterKey();
        $limit = auth()->check() ? static::IMPORTS_PER_HOUR : static::ANONYMOUS_IMPORTS_PER_HOUR;
        if (RateLimiter::tooManyAttempts($limiter, $limit)) {
            return;
        }

        // One import of a map at a time: a lookup of a map still being imported doesn't start another.
        $inFlight = "tomyum:importing-beatmap:{$type}:{$value}";
        if (!Cache::add($inFlight, true, static::IN_FLIGHT_TTL)) {
            return;
        }

        RateLimiter::hit($limiter, 3600);

        // The import log shows who asked, and from which client.
        $via = ['via' => request()->bearerToken() !== null ? 'lazer' : 'website'];
        $user = auth()->user();
        $run = function (int $timeout) use ($send, $via, $user, $key, $inFlight): void {
            try {
                $response = $send((new TomYumAdmin($user))->withTimeout($timeout), $via);
            } catch (\App\Exceptions\InvariantException) {
                return;
            } catch (\Throwable $e) {
                log_error($e);

                return;
            }
            Cache::forget($inFlight);
            if ($response->status() === 404) {
                Cache::put($key, true, static::UNKNOWN_TTL);
            }
        };

        if (request()->isMethod('GET') && !static::isSingleMapRequest(request())) {
            // A bulk lookup (song select, the library check): answer now and queue the import on the job worker
            // so slow/rate-limited beatmap mirrors never tie up FrankenPHP HTTP workers in terminating().
            dispatch(new TomYumImportBeatmapJob(
                $type,
                $value,
                $user?->getKey(),
                $via['via'],
                static::BACKGROUND_IMPORT_TIMEOUT,
                static::UNKNOWN_TTL,
            ));

            return;
        }

        // Something that needs the map now (one map a player opened, a score token, a room's playlist): a few seconds, then the request goes on
        // without it (lazer gives up after ten); the game server finishes the import anyway. Meanwhile it isn't asked for again.
        $run(static::IMPORT_WAIT);
    }
}
