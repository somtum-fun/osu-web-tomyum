<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Validates and fetches operator-supplied external URLs while preventing SSRF into loopback,
 * RFC1918/private/link-local/metadata ranges, internal Docker hostnames, or redirect chains
 * leading to private addresses.
 */
class TomYumPublicUrl
{
    /**
     * Returns an error message when $url cannot safely be fetched as a public address, or null when safe.
     */
    public static function problemWith(string $url, bool $allowHttp = false, bool $resolveDns = true): ?string
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowedSchemes = $allowHttp ? ['http', 'https'] : ['https'];
        if ($parts === false || !in_array($scheme, $allowedSchemes, true) || !isset($parts['host'])) {
            return $allowHttp ? 'Use an http:// or https:// address.' : 'Use an https:// address.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'No user name or password in the address.';
        }
        $host = strtolower(rtrim(trim($parts['host'], '[]'), '.'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.internal') || str_ends_with($host, '.local')
            || (!str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false)) {
            return 'That address is inside this server\'s network.';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return static::isPublicIp($host) ? null : 'That address is a private or reserved one.';
        }

        if ($resolveDns) {
            $ips = static::resolveHostIps($host);
            if ($ips === []) {
                return 'That host could not be resolved.';
            }
            foreach ($ips as $ip) {
                if (!static::isPublicIp($ip)) {
                    return 'That host resolves to a private or reserved address.';
                }
            }
        }

        return null;
    }

    /**
     * Performs a GET request while re-checking every redirect hop against {@see problemWith()}.
     *
     * @throws \RuntimeException when the URL or any redirect target is blocked or redirects exceed $maxRedirects.
     */
    public static function get(string $url, int $timeout = 20, bool $allowHttp = false, int $maxRedirects = 5): Response
    {
        $current = trim($url);
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            if (($problem = static::problemWith($current, $allowHttp, resolveDns: true)) !== null) {
                throw new \RuntimeException($problem);
            }
            $response = Http::timeout($timeout)->withoutRedirecting()->get($current);
            if ($response->status() >= 300 && $response->status() < 400 && ($location = $response->header('Location')) !== '') {
                $current = static::resolveRedirect($current, $location);
                continue;
            }

            return $response;
        }

        throw new \RuntimeException('Too many redirects.');
    }

    private static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @return string[] */
    private static function resolveHostIps(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip'])) {
                    $ips[] = $record['ip'];
                } elseif (isset($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }

        return array_values(array_unique($ips));
    }

    private static function resolveRedirect(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return "{$scheme}://{$host}{$port}{$location}";
        }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($parts['path'] ?? '/'));

        return "{$scheme}://{$host}{$port}{$dir}{$location}";
    }
}
