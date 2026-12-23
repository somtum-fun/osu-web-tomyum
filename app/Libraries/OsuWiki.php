<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Libraries;

use App\Exceptions\GitHubInvalidDataException;
use App\Exceptions\GitHubNotFoundException;
use App\Exceptions\GitHubTooLargeException;
use App\Exceptions\SilencedException;
use App\Jobs\UpdateWiki;
use GitHub;
use Github\Exception\ApiLimitExceedException;
use Github\Exception\RuntimeException as GithubException;
use Illuminate\Support\Collection;

class OsuWiki
{
    const CACHE_DURATION = 60;

    public array $data;

    public function __construct(public string $path)
    {
        $this->data = $this->fetch();
    }

    public static function cleanPath($path)
    {
        return preg_replace('|//+|', '/', trim($path, '/'));
    }

    public static function getPageList(): Collection
    {
        return collect(static::getTree()['tree'])
            ->filter(function ($item) {
                return $item['type'] === 'blob'
                    && starts_with($item['path'], 'wiki/')
                    && ends_with($item['path'], '.md');
            })
            ->pluck('path');
    }

    /**
     * TomYum: whether the wiki has this file (wiki/<Path>/<locale>.md), from its file list (one GitHub request,
     * kept 10 minutes; $refresh reads it again if it's over a minute old). Pages it doesn't have then cost no
     * request: bots asking for osu!'s wiki pages here used up GitHub's 60 requests an hour. Null when the list
     * can't be read (the last one read is used, and it's tried again in 5 minutes).
     */
    public static function hasPage(string $path, bool $refresh = false): ?bool
    {
        $key = 'tomyum_wiki_page_list';
        $list = \Cache::get($key);
        $maxAge = $refresh ? 60 : 600;

        if ($list === null || $list['at'] < time() - $maxAge) {
            try {
                $list = ['at' => time(), 'pages' => array_fill_keys(static::getPageList()->all(), true)];
            } catch (\Exception $e) {
                log_error($e);
                $list = ['at' => time() - 300, 'pages' => $list['pages'] ?? null];
            }
            \Cache::put($key, $list, 86400);
        }

        return $list['pages'] === null ? null : isset($list['pages'][$path]);
    }

    public static function getTree(?string $sha = null, bool $recursive = true): array
    {
        return GitHub::gitData()->trees()->show(static::user(), static::repository(), $sha ?? static::branch(), $recursive);
    }

    public static function fetchContent($path)
    {
        return (new static($path))->content();
    }

    /**
     * Parses a github repository path of a wiki file,
     * and returns informations such as type, wiki path and locale.
     */
    public static function parseGithubPath(string $path): ?array
    {
        $matches = [];

        if (starts_with($path, 'wiki/')) {
            if ($path === 'wiki/redirect.yaml') {
                return ['type' => 'redirect'];
            }

            $found = preg_match('/^(?:wiki\/)(.*)\/(.*)\.(.{2,})$/', $path, $matches);

            if ($found > 0) {
                if (static::isImage($path)) {
                    return [
                        'type' => 'image',
                        'path' => $matches[1].'/'.$matches[2].'.'.$matches[3],
                    ];
                } else {
                    return [
                        'type' => 'page',
                        'locale' => $matches[2],
                        'path' => $matches[1],
                    ];
                }
            }
        } elseif (starts_with($path, 'news/')) {
            $found = preg_match('/^(?:news\/)(?:\d{4}\/)?(.*)\.md$/', $path, $matches);

            if ($found > 0) {
                return [
                    'type' => 'news_post',
                    'slug' => $matches[1],
                ];
            }
        }

        return null;
    }

    public static function updateFromGithub($data)
    {
        dispatch(new UpdateWiki($data['before'], $data['after']));
    }

    public static function getUpdatedFiles($old, $new)
    {
        $diff = GitHub::repo()
            ->commits()
            ->compare(static::user(), static::repository(), $old, $new);

        return $diff['files'];
    }

    public static function isImage($path)
    {
        return is_string($path) && preg_match('/\.(?:jpe?g|gif|png)$/i', $path) === 1;
    }

    public static function branch()
    {
        return $GLOBALS['cfg']['osu']['wiki']['branch'];
    }

    public static function repository()
    {
        return $GLOBALS['cfg']['osu']['wiki']['repository'];
    }

    public static function user()
    {
        return $GLOBALS['cfg']['osu']['wiki']['user'];
    }

    public function content()
    {
        return base64_decode($this->data['content'], true);
    }

    private function fetch(): array
    {
        try {
            $ret = GitHub::repo()
                ->contents()
                ->show(static::user(), static::repository(), $this->path, static::branch());

            if (!is_array($ret) || !isset($ret['content'])) {
                $json = json_encode($ret);
                throw new GitHubInvalidDataException("Received object for '{$this->path}' is missing content field: {$json}");
            }

            return $ret;
        } catch (GithubException $e) {
            $message = $e->getMessage();

            if ($e instanceof ApiLimitExceedException) {
                if (rand(0, 100) !== 0) {
                    throw new SilencedException(previous: $e);
                }
            } elseif ($e->getCode() === 404) {
                throw new GitHubNotFoundException($message);
            } elseif (starts_with($message, 'This API returns blobs up to 1 MB in size.')) {
                throw new GitHubTooLargeException($message);
            }

            throw $e;
        }
    }
}
