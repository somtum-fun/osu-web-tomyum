<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\TomYumCustomRuleset;
use App\Models\User;
use Cache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;

/**
 * TomYum: custom osu!lazer rulesets from rulesets.info. Staff enable one in the admin panel, which pins its current
 * release (the DLL's URL, SHA-256 and size); a play submits only when the ruleset it ran on has that hash. Their
 * scores are the website's own (ruleset_id 10 and up), ranked by Pla-ra pp or by ranked score.
 */
class TomYumCustomRulesets
{
    /** The rulesets.info API's listing. */
    const LISTING_URL = 'https://rulesets.info/api/rulesets';

    /** Ids GooGuTeam's custom-rulesets builds use, kept so their players' ids match; others get 15 and up. */
    const FIXED_IDS = ['sentakki' => 10, 'tau' => 11, 'rush' => 12, 'hishigata' => 13, 'soyokaze' => 14];

    const FIRST_FREE_ID = 15;

    /** A pinned DLL bigger than this is refused (rulesets are a few MB). */
    const MAX_BYTES = 50 * 1024 * 1024;

    const CACHE_KEY = 'tomyum:custom-rulesets';

    /** Whether the id is a custom ruleset's (ruleset ids 0-3 are osu!'s own; RX/AP aren't rulesets on the website). */
    public static function isCustomId(mixed $rulesetId): bool
    {
        $id = get_int($rulesetId);

        return $id !== null && $id >= 10;
    }

    /**
     * The enabled rulesets by id (cached for the request).
     *
     * @return array<int, TomYumCustomRuleset>
     */
    public static function enabled(): array
    {
        // Shared and short-lived: the site's workers live across requests, and pin()/disable() clear it.
        return Cache::remember(static::CACHE_KEY, 60, function () {
            try {
                return TomYumCustomRuleset::where('enabled', true)->orderBy('id')->get()->keyBy('id')->all();
            } catch (QueryException) {
                return [];
            }
        });
    }

    public static function find(mixed $rulesetId): ?TomYumCustomRuleset
    {
        $id = get_int($rulesetId);

        return $id === null ? null : (static::enabled()[$id] ?? null);
    }

    /**
     * A score's or user's custom ruleset as the API shows it ({id, slug, name}); null for osu!'s own rulesets. A
     * ruleset staff have since turned off keeps its id, without a slug or name.
     */
    public static function apiRef(mixed $rulesetId): ?array
    {
        if (!static::isCustomId($rulesetId)) {
            return null;
        }
        $ruleset = static::find($rulesetId);

        return [
            'id' => get_int($rulesetId),
            'slug' => $ruleset?->slug,
            'name' => $ruleset?->name,
        ];
    }

    public static function findBySlug(mixed $slug): ?TomYumCustomRuleset
    {
        if (!is_string($slug)) {
            return null;
        }
        foreach (static::enabled() as $ruleset) {
            if (strcasecmp($ruleset->slug, $slug) === 0) {
                return $ruleset;
            }
        }

        return null;
    }

    /**
     * Extracts a custom ruleset's SHA-256 from a `custom_rulesets` parameter ("AssemblyName:sha256,..."),
     * or null when the assembly isn't listed there.
     */
    public static function hashFromCustomRulesets(?string $assembly, mixed $customRulesets): ?string
    {
        if (!is_string($assembly) || trim($assembly) === '' || !is_string($customRulesets) || trim($customRulesets) === '') {
            return null;
        }
        $wanted = preg_replace('/\.dll$/i', '', trim($assembly));
        foreach (explode(',', $customRulesets) as $entry) {
            $parts = explode(':', trim($entry), 2);
            if (count($parts) !== 2) {
                continue;
            }
            $name = preg_replace('/\.dll$/i', '', trim($parts[0]));
            if (strcasecmp($name, $wanted) === 0) {
                return trim($parts[1]);
            }
        }

        return null;
    }

    /**
     * Returns the assembly name of the first entry in `custom_rulesets` ("Assembly:sha256,...") whose SHA-256
     * is not among staff-enabled custom rulesets, or null when every loaded custom ruleset is pinned.
     */
    public static function firstUnpinnedCustomRuleset(mixed $customRulesets): ?string
    {
        if (!is_string($customRulesets) || trim($customRulesets) === '') {
            return null;
        }

        $pinned = [];
        foreach (static::enabled() as $ruleset) {
            if (is_string($ruleset->sha256) && $ruleset->sha256 !== '') {
                $pinned[strtolower($ruleset->sha256)] = true;
            }
        }

        foreach (explode(',', $customRulesets) as $entry) {
            $trimmed = trim($entry);
            if ($trimmed === '') {
                continue;
            }
            $parts = explode(':', $trimmed, 2);
            $name = substr(preg_replace('/[^A-Za-z0-9._-]/', '', $parts[0] ?? '') ?: 'unknown', 0, 80);
            $sha = strtolower(trim($parts[1] ?? ''));
            if (preg_match('/\A[0-9a-f]{64}\z/', $sha) !== 1 || !isset($pinned[$sha])) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Refuses score tokens on any mode (including official osu!/taiko/catch/mania) when the client reports an
     * unpinned custom ruleset DLL loaded in its `custom_rulesets` list.
     */
    public static function refuseAnyUnpinnedLoaded(mixed $customRulesets): void
    {
        if (($unpinned = static::firstUnpinnedCustomRuleset($customRulesets)) !== null) {
            abort(422, "An unverified custom ruleset ({$unpinned}) is loaded in your rulesets folder. Remove or update it to submit scores.");
        }
    }

    /**
     * Refuses a score token for a custom ruleset that isn't turned on, or whose DLL isn't the pinned one (by SHA-256):
     * the game shows why under "Score will not be submitted".
     */
    public static function refuseUnpinned(mixed $rulesetId, mixed $hash): void
    {
        if (!static::isCustomId($rulesetId)) {
            return;
        }
        $ruleset = static::find($rulesetId);
        if ($ruleset === null) {
            abort(422, 'This ruleset isn\'t ranked on this server.');
        }
        if (!is_string($hash) || !hash_equals($ruleset->sha256, strtolower($hash))) {
            abort(422, "Your {$ruleset->name} isn't the version this server ranks: update it to the pinned release.");
        }
    }

    /**
     * Mods that play by themselves: a custom ruleset's play with one isn't ranked. Relax (RX) and Autopilot (AP) plays
     * go on their own boards and rankings (VARIANTS).
     */
    const UNRANKED_MODS = ['AT', 'CN', 'AU'];

    /**
     * A ruleset's own mods that play or aim for you, by slug: sentakki's No Touch, tau's Dual, osu!fps's Magnetised.
     */
    const RULESET_UNRANKED_MODS = [
        'sentakki' => ['NT'],
        'tau' => ['DL'],
        'osufps' => ['MG'],
    ];

    /** A custom ruleset's boards: normal (no RX or AP), Relax, Autopilot; `variant` in requests. */
    const VARIANTS = ['vanilla', 'relax', 'autopilot'];

    /**
     * The board a request asks for (`variant`: relax or autopilot, or the beatmap page's rx / ap; anything else the
     * normal one).
     */
    public static function variant(mixed $value): string
    {
        $value = match ($value) {
            'rx' => 'relax',
            'ap' => 'autopilot',
            default => $value,
        };

        return in_array($value, static::VARIANTS, true) ? $value : 'vanilla';
    }

    /** SQL (on scores `$alias`) for the plays on a variant's board: normal has neither RX nor AP, Relax RX, Autopilot AP. */
    public static function variantSql(string $variant, string $alias = 's'): string
    {
        $has = fn (string $acronym) => "JSON_CONTAINS(COALESCE(JSON_EXTRACT({$alias}.data, '$.mods[*].acronym'), JSON_ARRAY()), '\"{$acronym}\"')";

        return match ($variant) {
            'relax' => $has('RX'),
            'autopilot' => $has('AP'),
            default => "NOT {$has('RX')} AND NOT {$has('AP')}",
        };
    }

    /**
     * A custom ruleset's mods as sent by the client, cleaned: [{acronym, settings?}], acronyms of 1-8 letters or digits,
     * settings only scalar values, at most 20 mods.
     */
    public static function cleanMods(mixed $mods, mixed $rulesetId = null): array
    {
        $out = [];
        if (static::hasDifficultyAdjust(is_array($mods) ? $mods : [])) {
            $names = [];
            foreach ($mods as $mod) {
                $name = ((array) $mod)['acronym'] ?? null;
                abort_unless(is_string($name), 422, 'Invalid mod.');
                $names[] = strtoupper($name);
            }
            $mods = array_values($mods);
            abort_if(count($mods) > 20 || count(array_keys($names, 'DA')) !== 1 || array_intersect(['EZ', 'HR'], $names), 422, 'Invalid Difficulty Adjust combination.');
            $da = (array) $mods[array_search('DA', $names, true)];
            $values = (array) ($da['settings'] ?? []);
            $slug = self::find($rulesetId)?->slug;
            $allowed = match ($slug) {
                'sentakki' => ['break_removal', 'ex_removal', 'all_ex'],
                'tau' => ['paddle_size', 'drain_rate', 'overall_difficulty', 'approach_rate'],
                'swing', 'keybosu' => ['drain_rate', 'overall_difficulty', 'approach_rate'],
                default => ['drain_rate', 'overall_difficulty', 'circle_size', 'approach_rate'],
            };
            $extended = array_key_exists('extended_limits', $values) ? $values['extended_limits'] : false;
            abort_unless(is_bool($extended), 422, 'Invalid DA limits.');
            unset($values['extended_limits']);
            foreach ($values as $key => $value) {
                abort_unless(in_array($key, $allowed, true), 422, 'Unknown DA setting.');
                if ($slug === 'sentakki') {
                    abort_unless(is_bool($value), 422, 'Invalid DA switch.');
                    continue;
                }
                $min = $extended && $key === 'approach_rate' ? -10 : 0;
                abort_unless((is_float($value) || is_int($value)) && is_finite($value)
                    && $value >= $min && $value <= ($extended ? 11 : 10), 422, 'Invalid DA setting.');
            }
        }
        foreach (is_array($mods) ? array_slice($mods, 0, 20) : [] as $mod) {
            $mod = is_object($mod) ? (array) $mod : $mod;
            $acronym = is_array($mod) ? ($mod['acronym'] ?? null) : null;
            if (!is_string($acronym) || preg_match('/^[A-Za-z0-9]{1,8}$/', $acronym) !== 1) {
                continue;
            }
            $entry = ['acronym' => strtoupper($acronym)];
            $settings = [];
            foreach ((array) ($mod['settings'] ?? []) as $key => $value) {
                if (is_string($key) && strlen($key) <= 64 && (is_scalar($value) || $value === null)) {
                    $settings[$key] = is_string($value) ? mb_substr($value, 0, 100) : $value;
                }
            }
            if ($settings !== []) {
                $entry['settings'] = $settings;
            }
            $out[] = $entry;
        }

        return $out;
    }

    // A release is eligible only after conversion, replay and Pla-ra balance review.
    // Keep empty during the trial. A DLL update always requires a fresh review.
    private const DA_REVIEWED_PINS = [];

    public static function daEligible(TomYumCustomRuleset $mode): bool
    {
        return $mode->enabled && !empty($mode->sha256) && (self::DA_REVIEWED_PINS[$mode->slug] ?? null) === $mode->sha256;
    }

    public static function daRanked(mixed $rulesetId): bool
    {
        $mode = self::find($rulesetId);

        return $mode !== null && self::daEligible($mode)
            && TomYumSiteSettings::get("custom_da_{$mode->id}") === $mode->sha256;
    }

    public static function trialDA(array $mods, mixed $rulesetId): bool
    {
        return self::hasDifficultyAdjust($mods) && !self::daRanked($rulesetId);
    }

    public static function hasDifficultyAdjust(array $mods): bool
    {
        foreach ($mods as $mod) {
            $name = is_string($mod) ? $mod : (((array) $mod)['acronym'] ?? null);
            if (is_string($name) && strcasecmp($name, 'DA') === 0) {
                return true;
            }
        }

        return false;
    }

    /** Whether a custom ruleset's play with these mods counts on the leaderboards (no automation mods or unranked RX settings). */
    public static function modsRanked(array $mods, mixed $rulesetId = null): bool
    {
        if (static::trialDA($mods, $rulesetId) || TomYumRankedModSettings::hasUnrankedRelaxSettings($mods)) {
            return false;
        }
        $slug = static::find($rulesetId)?->slug;
        $unranked = [...static::UNRANKED_MODS, ...($slug === null ? [] : (static::RULESET_UNRANKED_MODS[strtolower($slug)] ?? []))];
        foreach ($mods as $mod) {
            $acronym = is_array($mod) ? ($mod['acronym'] ?? null) : (is_object($mod) ? ($mod->acronym ?? null) : $mod);
            if (is_string($acronym) && in_array(strtoupper($acronym), $unranked, true)) {
                return false;
            }
        }

        return true;
    }

    /** What clients and the website read: GET /api/v2/tomyum/rulesets. */
    public static function toApi(TomYumCustomRuleset $ruleset): array
    {
        return [
            'id' => $ruleset->id,
            'slug' => $ruleset->slug,
            'name' => $ruleset->name,
            'assembly' => $ruleset->assembly,
            'description' => $ruleset->description,
            'icon_url' => $ruleset->icon_url,
            'icon' => $ruleset->icon_url === null ? null : route('tomyum.rulesets.icon', ['slug' => $ruleset->slug]),
            'source_url' => $ruleset->source_url,
            'version' => $ruleset->version,
            'download_url' => $ruleset->download_url,
            'sha256' => $ruleset->sha256,
            'size' => $ruleset->size,
            'mods' => static::mods($ruleset),
            'da_ranked' => static::daRanked($ruleset->id),
            'variants' => static::variants($ruleset),
            'ranking' => $ruleset->ranksByPp() ? 'pp' : 'score',
        ];
    }

    /**
     * A ruleset's mods ([{acronym, name, type}], the ones a player can pick), read by TomYum from its pinned DLL; kept
     * for good by the DLL's hash (a pinned release never changes). Null when TomYum can't say.
     */
    public static function mods(TomYumCustomRuleset $ruleset): ?array
    {
        if ($ruleset->sha256 === null || $ruleset->download_url === null) {
            return null;
        }
        $key = "tomyum:ruleset-mods:{$ruleset->sha256}";
        $mods = Cache::get($key);
        if (is_array($mods)) {
            return $mods;
        }

        try {
            $response = (new TomYumAdmin())->withTimeout(30)->get('/custom-rulesets/mods', ['url' => $ruleset->download_url, 'sha256' => $ruleset->sha256]);
        } catch (\Throwable) {
            return null;
        }
        if (!$response->successful() || !is_array($response->json())) {
            return null;
        }
        $mods = array_values(array_filter(array_map(
            fn ($mod) => is_array($mod) && is_string($mod['acronym'] ?? null)
                ? ['acronym' => $mod['acronym'], 'name' => (string) ($mod['name'] ?? $mod['acronym']), 'type' => (string) ($mod['type'] ?? '')]
                : null,
            $response->json(),
        )));
        Cache::forever($key, $mods);

        return $mods;
    }

    /** The boards a ruleset has: Normal, and Relax/Autopilot when it has those mods (all three when its mods are unknown). */
    public static function variants(TomYumCustomRuleset $ruleset): array
    {
        $mods = static::mods($ruleset);
        if ($mods === null) {
            return ['vanilla', 'relax', 'autopilot'];
        }
        $acronyms = array_column($mods, 'acronym');

        return array_values(array_filter([
            'vanilla',
            in_array('RX', $acronyms, true) ? 'relax' : null,
            in_array('AP', $acronyms, true) ? 'autopilot' : null,
        ]));
    }

    /**
     * rulesets.info's listing (cached an hour): each with slug, name, description, icon, direct_download_link,
     * can_download, archive, verified and status (latest_version, ...). Empty when it can't be read.
     */
    public static function listing(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('tomyum:rulesets-info');
        }

        return Cache::remember('tomyum:rulesets-info', 3600, function () {
            try {
                $response = Http::timeout(15)->acceptJson()->get(static::LISTING_URL);
            } catch (\Throwable) {
                return [];
            }

            return $response->successful() && is_array($response->json()) ? $response->json() : [];
        });
    }

    /**
     * Enables a rulesets.info ruleset, pinning its current release: a "latest" GitHub link is resolved to the release it
     * points at today, then the DLL is downloaded for its hash. Returns the ruleset, or throws with a message for staff.
     */
    public static function pin(string $slug, ?User $by): TomYumCustomRuleset
    {
        $entry = collect(static::listing(true))->first(fn ($r) => is_array($r) && strcasecmp((string) ($r['slug'] ?? ''), $slug) === 0);
        if ($entry === null) {
            throw new \RuntimeException("rulesets.info has no ruleset called {$slug}.");
        }
        $link = (string) ($entry['direct_download_link'] ?? '');
        if (!($entry['can_download'] ?? false) || !str_ends_with(strtolower(parse_url($link, PHP_URL_PATH) ?? ''), '.dll')) {
            throw new \RuntimeException("{$entry['name']} has no DLL to download on rulesets.info.");
        }

        [$url, $version, $source] = static::resolveRelease($link);
        try {
            $response = Http::timeout(60)->withOptions(['stream' => false])->get($url);
        } catch (\Throwable $e) {
            throw new \RuntimeException("Couldn't download {$url}: {$e->getMessage()}");
        }
        $body = $response->body();
        if (!$response->successful() || strlen($body) === 0 || strlen($body) > static::MAX_BYTES || !str_starts_with($body, 'MZ')) {
            throw new \RuntimeException("{$url} didn't give a DLL (HTTP {$response->status()}).");
        }

        $assembly = preg_replace('/\.dll$/i', '', basename(parse_url($url, PHP_URL_PATH)));
        $existing = TomYumCustomRuleset::where('slug', $entry['slug'])->first();
        $ruleset = $existing ?? new TomYumCustomRuleset();
        if ($existing === null) {
            $ruleset->id = static::nextId((string) $entry['slug']);
        }
        $ruleset->slug = (string) $entry['slug'];
        $ruleset->name = mb_substr((string) ($entry['name'] ?? $entry['slug']), 0, 100);
        $ruleset->assembly = mb_substr($assembly, 0, 128);
        $ruleset->description = isset($entry['description']) ? mb_substr((string) $entry['description'], 0, 500) : null;
        $ruleset->icon_url = static::absolute($entry['icon'] ?? null);
        $ruleset->source_url = $source;
        $ruleset->version = $version ?? (isset($entry['status']['latest_version']) ? mb_substr((string) $entry['status']['latest_version'], 0, 64) : null);
        $ruleset->download_url = $url;
        $ruleset->sha256 = hash('sha256', $body);
        $ruleset->size = strlen($body);
        $ruleset->enabled = true;
        $ruleset->pinned_by = $by?->getKey();
        $ruleset->pinned_at = now();
        $ruleset->save();
        Cache::forget(static::CACHE_KEY);

        return $ruleset;
    }

    /** Ranks the ruleset's players by "pp" (Pla-ra's) or "score"; null when it isn't one of ours. */
    public static function setRanking(string $slug, string $ranking): ?TomYumCustomRuleset
    {
        $ruleset = TomYumCustomRuleset::where('slug', $slug)->first();
        if ($ruleset !== null) {
            $ruleset->ranking = $ranking === 'score' ? 'score' : 'pp';
            $ruleset->save();
            Cache::forget(static::CACHE_KEY);
            TomYumCustomRulesetScores::rankingsChanged($ruleset->id);
        }

        return $ruleset;
    }

    /** True for a play in a custom ruleset ranked by score (its pp is kept, but not shown). */
    public static function hidesPp(mixed $rulesetId): bool
    {
        return static::isCustomId($rulesetId) && !(static::find($rulesetId)?->ranksByPp() ?? true);
    }

    public static function disable(string $slug): ?TomYumCustomRuleset
    {
        $ruleset = TomYumCustomRuleset::where('slug', $slug)->first();
        if ($ruleset !== null) {
            $ruleset->enabled = false;
            $ruleset->save();
            Cache::forget(static::CACHE_KEY);
        }

        return $ruleset;
    }

    /**
     * A GitHub "releases/latest/download/<file>" link as the release it is now: [asset URL, tag, repository URL].
     * Any other link is pinned as it is (its version unknown).
     *
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private static function resolveRelease(string $link): array
    {
        if (preg_match('#^https://github\.com/([^/]+)/([^/]+)/releases/latest/download/([^/?]+)$#', $link, $m) !== 1) {
            return [$link, null, null];
        }
        [, $owner, $repo, $file] = $m;
        $source = "https://github.com/{$owner}/{$repo}";
        try {
            $release = Http::timeout(15)->acceptJson()->withHeaders(['User-Agent' => 'osu-web (TomYum)'])
                ->get("https://api.github.com/repos/{$owner}/{$repo}/releases/latest");
        } catch (\Throwable) {
            return [$link, null, $source];
        }
        foreach ($release->json('assets') ?? [] as $asset) {
            if (($asset['name'] ?? null) === $file && is_string($asset['browser_download_url'] ?? null)) {
                return [$asset['browser_download_url'], is_string($release->json('tag_name')) ? mb_substr($release->json('tag_name'), 0, 64) : null, $source];
            }
        }

        return [$link, null, $source];
    }

    private static function nextId(string $slug): int
    {
        if (isset(static::FIXED_IDS[strtolower($slug)])) {
            return static::FIXED_IDS[strtolower($slug)];
        }
        $taken = TomYumCustomRuleset::pluck('id')->all();
        for ($id = static::FIRST_FREE_ID; in_array($id, $taken, true) || in_array($id, static::FIXED_IDS, true); $id++) {
        }

        return $id;
    }

    private static function absolute(mixed $url): ?string
    {
        if (!is_string($url) || $url === '') {
            return null;
        }

        return mb_substr(str_starts_with($url, 'http') ? $url : 'https://rulesets.info/'.ltrim($url, '/'), 0, 500);
    }
}
