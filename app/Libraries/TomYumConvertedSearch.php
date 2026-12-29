<?php

declare(strict_types=1);

namespace App\Libraries;

use Illuminate\Support\Facades\DB;

class TomYumConvertedSearch
{
    public static function results(string $slug, string $query, string $order): array
    {
        $mode = TomYumCustomRulesets::findBySlug($slug);
        abort_if($mode === null, 404);
        $query = mb_substr(trim($query), 0, 160);
        $order = $order === 'asc' ? 'asc' : 'desc';
        $rows = DB::table('tomyum_converted_stars as r')
            ->join('osu_beatmaps as b', fn ($join) => $join->on('b.beatmap_id', 'r.beatmap_id')->on('b.checksum', 'r.checksum'))
            ->join('osu_beatmapsets as s', 's.beatmapset_id', 'b.beatmapset_id')
            ->whereNull('b.deleted_at')->whereNull('s.deleted_at')->where('b.playmode', 0)
            ->where('r.ruleset_id', $mode->id)->where('r.pin', $mode->sha256)
            ->where('r.version', TomYumPlara::STARS_VERSION)->whereNotNull('r.stars');
        $coverage = (clone $rows)->count();
        foreach (preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) as $term) {
            if (preg_match('/^(convertedstars?|stars?|sr)(>=|<=|>|<|=|:)(\d+(?:\.\d+)?)$/iD', $term, $match)) {
                $column = str_starts_with(strtolower($match[1]), 'converted') ? 'r.stars' : 'b.difficultyrating';
                $rows->where(DB::raw("TRUNCATE({$column}, 2)"), $match[2] === ':' ? '=' : $match[2], (float) $match[3]);
            } else {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $rows->where(fn ($q) => $q->where('s.artist', 'like', $like)->orWhere('s.title', 'like', $like)
                    ->orWhere('s.creator', 'like', $like)->orWhere('b.version', 'like', $like)
                    ->orWhere('b.beatmap_id', get_int($term) ?? -1)->orWhere('b.beatmapset_id', get_int($term) ?? -1));
            }
        }
        $maps = $rows->orderBy('r.stars', $order)->orderBy('r.beatmap_id')
            ->paginate(30, ['s.artist', 's.title', 's.creator', 'b.version', 'b.beatmap_id', 'b.difficultyrating', 'r.stars'])
            ->withQueryString();
        $modes = TomYumCustomRulesets::enabled();

        return compact('maps', 'modes', 'mode', 'query', 'order', 'coverage');
    }
}
