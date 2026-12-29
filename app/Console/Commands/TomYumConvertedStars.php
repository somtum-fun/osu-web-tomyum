<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Libraries\TomYumCustomRulesets;
use App\Libraries\TomYumPlara;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TomYumConvertedStars extends Command
{
    protected $signature = 'tomyum:converted-stars {--limit=24} {--mode=} {--ids= : Comma-separated cached beatmap IDs}';
    protected $description = 'Index no-mod converted difficulty for played or explicitly selected maps';

    public function handle(): int
    {
        $limit = min(2000, max(1, (int) $this->option('limit')));
        $ids = array_filter(array_map('intval', explode(',', (string) $this->option('ids'))));
        $attempted = $rated = 0;
        $modes = TomYumCustomRulesets::enabled();
        if ($this->option('mode')) {
            $mode = TomYumCustomRulesets::findBySlug($this->option('mode'));
            if (!$mode) {
                return self::FAILURE;
            }
            $modes = [$mode];
        }

        foreach ($modes as $mode) {
            $maps = DB::table('osu_beatmaps as b')
                ->leftJoin('tomyum_converted_stars as r', fn ($join) => $join
                    ->on('r.beatmap_id', 'b.beatmap_id')->on('r.checksum', 'b.checksum')
                    ->where('r.ruleset_id', $mode->id)->where('r.pin', $mode->sha256)
                    ->where('r.version', TomYumPlara::STARS_VERSION))
                ->whereNull('b.deleted_at')->where('b.playmode', 0)->whereNotNull('b.checksum')
                ->where(fn ($q) => $q->whereNull('r.beatmap_id')->orWhere(fn ($failed) => $failed
                    ->whereNull('r.stars')->where('r.updated_at', '<', now()->subDay())))
                ->whereIn('b.beatmap_id', $ids ?: DB::table('scores')->select('beatmap_id')->where('ruleset_id', $mode->id))
                ->orderByDesc('b.playcount')->limit($limit - $attempted)->get(['b.beatmap_id', 'b.checksum']);
            foreach ($maps as $map) {
                $response = TomYumPlara::convertedStars($mode, $map->beatmap_id, $map->checksum);
                if (($response['version'] ?? null) !== TomYumPlara::STARS_VERSION) {
                    $this->error('Pla-ra unavailable or version mismatch.');
                    return self::FAILURE;
                }
                $stars = $response['stars'] ?? null;
                DB::table('tomyum_converted_stars')->updateOrInsert([
                    'ruleset_id' => $mode->id, 'beatmap_id' => $map->beatmap_id,
                ], [
                    'checksum' => $map->checksum, 'pin' => $mode->sha256, 'version' => $response['version'],
                    'stars' => $stars, 'updated_at' => now(),
                ]);
                $attempted++;
                $rated += (int) ($stars !== null);
            }
            if ($attempted >= $limit) {
                break;
            }
        }
        $this->info("Rated {$rated} of {$attempted} maps.");

        return self::SUCCESS;
    }
}
