<?php

namespace App\Libraries\Wiki;

use App\Libraries\Elasticsearch\SearchResponse;
use App\Libraries\Search\WikiSearchParams;
use App\Models\Wiki\Page;

/**
 * Read-only wiki snapshot. Removing the published directory restores normal wiki reads.
 */
final class LocalPreview
{
    public static function directory(): string
    {
        return storage_path(app()->environment('production') ? 'app/wiki-published' : 'app/wiki-preview');
    }

    public static function index(): ?array
    {
        // Use snapshots only for routed requests on this installation's configured website.
        $host = parse_url(config('app.url'), PHP_URL_HOST);
        if (!app()->environment(['local', 'production']) || !$host || config('app.url') !== "https://{$host}"
            || request()->getHost() !== $host || request()->route() === null) {
            return null;
        }

        $file = self::directory().'/index.json';
        if (!is_file($file)) {
            return null;
        }

        return request()->attributes->get('_wikiPreview')
            ?? self::load($file);
    }

    private static function load(string $file): array
    {
        $index = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        request()->attributes->set('_wikiPreview', $index);

        return $index;
    }

    public static function search(WikiSearchParams $params, bool $suggest): ?SearchResponse
    {
        $index = self::index();
        if ($index === null) {
            return null;
        }
        if ($params->shouldReturnEmptyResponse()) {
            return SearchResponse::empty();
        }

        $locale = $params->locale ?? app()->getLocale();
        $query = mb_strtolower(trim($params->queryString ?? ''));
        $hits = [];
        foreach ($index['locales'] as $path => $locales) {
            $lang = in_array($locale, $locales, true) ? $locale : config('app.fallback_locale');
            $id = "{$path}/{$lang}.md";
            $row = $index['pages'][$id] ?? null;
            if ($row === null) {
                continue;
            }

            $title = mb_strtolower($row['title']);
            $names = $title.' '.Page::cleanupPath($path);
            if (str_contains($names, $query)) {
                $score = str_starts_with($title, $query) ? 3 : 2;
            } elseif (!$suggest && str_contains(mb_strtolower($row['page_text']), $query)) {
                $score = 1;
            } else {
                continue;
            }

            $hits[] = [
                '_id' => $id,
                '_source' => $row,
                '_score' => $score,
                'highlight' => ['title.autocomplete' => [e($row['title'])]],
            ];
        }
        usort($hits, fn ($a, $b) => $b['_score'] <=> $a['_score']);

        return new SearchResponse(['hits' => [
            'total' => count($hits),
            'hits' => array_slice($hits, $params->from, $params->size),
        ]]);
    }
}
