<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Singletons;

use App\Models\Beatmap;
use App\Models\Count;
use App\Models\CountryStatistics;
use App\Models\UserStatistics;
use App\Traits\Memoizes;

class UserCountByRuleset
{
    use Memoizes;

    private const KEY = 'user_count_by_ruleset';

    public static function update(): void
    {
        \Cache::put(static::KEY, static::getFromDb());
    }

    private static function getFromDb(): array
    {
        $counts = ['active' => [], 'all' => []];
        foreach (Beatmap::MODES as $rulesetName => $rulesetId) {
            $active = (int) CountryStatistics::where('mode', $rulesetId)->sum('user_count');
            $statsClass = UserStatistics\Model::getClass($rulesetName);
            $counts['active'][$rulesetName] = $active > 0
                ? $active
                : $statsClass::where('rank_score', '>', 0)->count();
            $counts['all'][$rulesetName] = $statsClass
                ::select('user_id')
                ->count();
        }
        $counts['all']['_all'] = max([...$counts['all'], Count::totalUsers()->count]);

        return $counts;
    }

    public function get(bool $activeOnly, ?string $rulesetName): ?int
    {
        $data = $this->memoize(__FUNCTION__, fn (): array => \Cache::remember(static::KEY, 86400, fn (): array => static::getFromDb()));

        return $data[$activeOnly ? 'active' : 'all'][$rulesetName ?? '_all'] ?? null;
    }
}
