<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

/**
 * TomYum: "a newer TomYum is out", for the admin panel. TomYum's update check (Updates:Check) keeps the notice in
 * Redis while the server runs an older release, and removes it once it's up to date.
 */
class TomYumUpdateNotice
{
    public const REDIS_KEY = 'tomyum:updates:available';

    /**
     * The notice, or null: up to date, the check is off, or Redis can't be read.
     *
     * @return array{current: string, latest: string, url: string, security: bool}|null
     */
    public static function current(): ?array
    {
        try {
            $raw = \LaravelRedis::connection('default')->get(static::REDIS_KEY);
        } catch (\Throwable) {
            return null;
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $notice = json_decode($raw, true);

        if (!is_array($notice)) {
            return null;
        }

        $current = $notice['current'] ?? null;
        $latest = $notice['latest'] ?? null;
        $url = $notice['url'] ?? null;

        if (!is_string($current) || !is_string($latest) || !is_string($url) || !str_starts_with($url, 'https://')) {
            return null;
        }

        return [
            'current' => $current,
            'latest' => $latest,
            'url' => $url,
            'security' => ($notice['security'] ?? false) === true,
        ];
    }
}
