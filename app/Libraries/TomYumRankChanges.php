<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\UserStatistics;
use Carbon\CarbonImmutable;
use DB;

/**
 * TomYum: the rankings' rank change column on the boards rank_history doesn't cover, worked out like osu!'s
 * (RankHistory::rankChangeSince30Days): the latest daily rank minus the one 30 days before it. Positive: down.
 * null when either is missing (a new player, or not enough history yet).
 */
class TomYumRankChanges
{
    public const DAYS = 30;

    /** @return array<int, ?int> user id => change, for a mania 4K/7K or EZ/FL/TD/DR board (tomyum:variant-ranks). */
    public static function forVariant(int $rulesetId, string $variant, array $userIds): array
    {
        return static::fromHistory('tomyum_variant_rank_history', ['ruleset_id' => $rulesetId, 'variant' => $variant], $userIds);
    }

    /** @return array<int, ?int> user id => change, for a custom ruleset's pp board (tomyum:custom-ruleset-ranks). */
    public static function forCustomRuleset(int $rulesetId, string $variant, array $userIds): array
    {
        return static::fromHistory('tomyum_custom_ruleset_rank_history', ['ruleset_id' => $rulesetId, 'variant' => $variant], $userIds);
    }

    /** User ids in a variant board's order, as the rankings page has it (RankingController, pp). */
    public static function variantBoard(string $mode, string $variant): array
    {
        $class = UserStatistics\Model::getClass($mode, $variant);
        $query = $class::query()->where('rank_score', '>', 0)->whereHas('user', fn ($user) => $user->default());
        if (($inactiveDays = TomYumRankingInactivity::removeDays()) > 0) {
            $query->where('last_played', '>=', now()->subDays($inactiveDays));
        }

        return $query->orderByDesc('rank_score')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /** User ids in an EZ/FL/TD/DR board's order (pp), as the rankings page has it (TomYumModRankings). */
    public static function modBoard(string $mode, string $acronym): array
    {
        return array_column(TomYumModRankings::ranking($mode, $acronym, 'performance', null, null, 0, PHP_INT_MAX)['rows'], 'userId');
    }

    private static function fromHistory(string $table, array $board, array $userIds): array
    {
        $changes = array_fill_keys(array_map('intval', $userIds), null);
        $latest = DB::table($table)->where($board)->max('date');
        if ($latest === null || $changes === []) {
            return $changes;
        }
        $before = CarbonImmutable::parse($latest)->subDays(static::DAYS)->toDateString();

        $ranks = [];
        DB::table($table)->where($board)->whereIn('date', [$latest, $before])->whereIn('user_id', array_keys($changes))
            ->get(['user_id', 'date', 'rank'])
            ->each(function ($row) use (&$ranks) {
                $ranks[(int) $row->user_id][(string) $row->date] = (int) $row->rank;
            });
        foreach ($changes as $userId => $_) {
            $now = $ranks[$userId][$latest] ?? 0;
            $then = $ranks[$userId][$before] ?? 0;
            $changes[$userId] = $now > 0 && $then > 0 ? $now - $then : null;
        }

        return $changes;
    }
}
