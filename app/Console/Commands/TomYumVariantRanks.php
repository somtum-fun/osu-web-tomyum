<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Console\Commands;

use App\Libraries\TomYumRankChanges;
use App\Models\Beatmap;
use Carbon\CarbonImmutable;
use DB;
use Illuminate\Console\Command;

/**
 * TomYum: each player's rank on the variant boards (mania 4K/7K) today, as the rankings page orders them, for the
 * rank change column (rank_history only keeps the whole ruleset's).
 */
class TomYumVariantRanks extends Command
{
    protected $signature = 'tomyum:variant-ranks';

    protected $description = "Keeps players' daily rank on the variant boards (mania 4K/7K).";

    public function handle()
    {
        $today = CarbonImmutable::now()->startOfDay();
        $stored = 0;

        foreach (Beatmap::VARIANTS as $mode => $variants) {
            $rulesetId = Beatmap::MODES[$mode];
            foreach ($variants as $variant) {
                $rows = [];
                foreach (TomYumRankChanges::variantBoard($mode, $variant) as $index => $userId) {
                    $rows[] = ['user_id' => $userId, 'ruleset_id' => $rulesetId, 'variant' => $variant, 'date' => $today->toDateString(), 'rank' => $index + 1];
                }
                // Today's ranks again (the latest run wins): a player who left the board today is dropped.
                DB::transaction(function () use ($rows, $rulesetId, $today, $variant) {
                    DB::table('tomyum_variant_rank_history')->where(['ruleset_id' => $rulesetId, 'variant' => $variant, 'date' => $today->toDateString()])->delete();
                    foreach (array_chunk($rows, 1000) as $chunk) {
                        DB::table('tomyum_variant_rank_history')->insert($chunk);
                    }
                });
                $stored += count($rows);
            }
        }

        // Ninety days, like rank_history.
        DB::table('tomyum_variant_rank_history')->where('date', '<', $today->subDays(90)->toDateString())->delete();
        $this->info("Stored {$stored} ranks.");
    }
}
