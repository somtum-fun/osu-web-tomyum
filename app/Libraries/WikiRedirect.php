<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Libraries;

use App\Exceptions\GitHubNotFoundException;
use App\Libraries\Wiki\LocalPreview;
use App\Models\Wiki\WikiObject;
use Exception;
use Symfony\Component\Yaml\Yaml;

class WikiRedirect implements WikiObject
{
    const CACHE_DURATION = 1 * 60 * 60;
    const CACHE_KEY = 'wiki:redirect:v2';

    // Hardcoded wiki slugs opened by 2008-2015 osu!stable builds (Editor, BSS, chat bot profile, GL fallback).
    private const LEGACY_CLIENT_REDIRECTS = [
        'ranking_criteria' => 'Beatmap_ranking_procedure',
        'bss' => 'Beatmap_ranking_procedure',
        'banchobot' => 'Bot_account',
        'gl_support_issues' => 'Help_centre/Common_problems',
        'old_client' => 'Old_clients',
    ];

    private $cache;

    public function __construct()
    {
        $this->fetchCache();
    }

    public function fetchCache()
    {
        $this->cache = cache()->get(static::CACHE_KEY);
    }

    public function getCache()
    {
        return $this->cache;
    }

    public function needsSync()
    {
        return $this->cache === null
            || ($this->cache['cached_at'] + static::CACHE_DURATION) < time();
    }

    public function normalizePath($path)
    {
        return str_replace(' ', '_', strtolower($path));
    }

    public function resolve($path)
    {
        $normalized = $this->normalizePath($path);
        if (isset($this->cache['redirect'][$normalized])) {
            return $this->cache['redirect'][$normalized];
        }
        $slash = strpos($normalized, '/');
        $withoutLocale = $slash !== false && $slash <= 5 ? substr($normalized, $slash + 1) : $normalized;

        return static::LEGACY_CLIENT_REDIRECTS[$normalized]
            ?? static::LEGACY_CLIENT_REDIRECTS[$withoutLocale]
            ?? null;
    }

    public function sync($force = false)
    {
        $preview = LocalPreview::index();
        if ($preview !== null) {
            $this->cache = ['redirect' => $preview['redirects'], 'cached_at' => time()];

            return $this;
        }

        if (!$force && !$this->needsSync()) {
            return $this;
        }

        $lock = cache()->lock(static::CACHE_KEY.':lock', 300);

        // only one process may sync at once
        if (!$lock->get()) {
            return $this;
        }

        // TomYum: a wiki without the file has no redirects, and a failed read keeps the old ones and tries
        // again in 5 minutes. Before, both asked GitHub again on every unknown page, using up its hourly limit.
        $cachedAt = time();
        try {
            $redirect = Yaml::parse(strip_utf8_bom(OsuWiki::fetchContent('wiki/redirect.yaml')));
        } catch (GitHubNotFoundException $e) {
            $redirect = [];
        } catch (Exception $e) {
            log_error($e);
            $redirect = $this->cache['redirect'] ?? [];
            $cachedAt = time() - static::CACHE_DURATION + 300;
        } finally {
            $lock->release();
        }

        $this->cache = [
            'redirect' => $redirect ?? [],
            'cached_at' => $cachedAt,
        ];
        cache()->put(static::CACHE_KEY, $this->cache);

        return $this;
    }
}
