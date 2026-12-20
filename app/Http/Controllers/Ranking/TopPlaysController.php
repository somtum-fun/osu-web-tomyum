<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Http\Controllers\Ranking;

use App\Http\Controllers\Controller;
use App\Http\Controllers\RankingController;
use App\Libraries\Score\TopPlays;
use App\Libraries\TomYumModeScores;
use App\Models\Beatmap;
use App\Models\Solo\Score;
use App\Transformers\ScoreTransformer;
use Symfony\Component\HttpFoundation\Response;

class TopPlaysController extends Controller
{
    const int PAGE_SIZE = 100;
    const int PAGES = 10; // top 1000

    public function show(?string $rulesetName = null): Response
    {
        if ($rulesetName === null) {
            if (($defaultCustom = \App\Libraries\TomYumModeScores::defaultCustomRuleset(\Auth::user())) !== null) {
                return ujs_redirect(route('rankings.custom-rulesets', array_filter([
                    'slug' => $defaultCustom[0]->slug,
                    'type' => 'top_plays',
                    'variant' => $defaultCustom[1] === 'vanilla' ? null : $defaultCustom[1],
                ])));
            }

            return ujs_redirect(route('rankings.top-plays', ['mode' => default_mode()]));
        }

        // TomYum: a custom lazer ruleset's top plays are on its own rankings page.
        if (!isset(Beatmap::MODES[$rulesetName]) && ($custom = \App\Libraries\TomYumCustomRulesets::findBySlug($rulesetName)) !== null) {
            return ujs_redirect(route('rankings.custom-rulesets', array_filter([
                'slug' => $custom->slug,
                'type' => 'top_plays',
                'variant' => presence(get_string(\Request::input('variant'))),
            ])));
        }

        $rulesetId = Beatmap::MODES[$rulesetName] ?? abort(422, 'invalid ruleset parameter');
        $page = \Number::clamp(get_int(\Request::input('page')) ?? 1, 1, static::PAGES);

        // TomYum: the Relax/Autopilot variant's top plays are the game server's.
        $variant = presence(get_string(\Request::input('variant')));
        if ($variant !== null && isset(RankingController::TOMYUM_VARIANTS[$rulesetName][$variant])) {
            return $this->tomyum($rulesetName, $variant, $page);
        }
        $variant = null;

        $data = new TopPlays($rulesetId)->get();

        if (isset($data)) {
            $lastUpdate = parse_time_to_carbon($data['time']);

            $scores = Score
                    ::whereIntegerInRaw('id', array_slice($data['ids'], 0, (int) ($page * static::PAGE_SIZE * 1.5)))
                    ->with('user.team')
                    ->with('beatmap.beatmapset')
                    ->whereHas('user', fn ($q) => $q->default())
                    ->whereHas('beatmap')
                    ->orderByDesc('pp')
                    ->paginate(static::PAGE_SIZE, ['*'], 'page', $page, static::PAGE_SIZE * static::PAGES);

            $scoresJson = json_collection(
                $scores,
                new ScoreTransformer(),
                ['beatmap', 'beatmapset', 'user.country', 'user.team'],
            );
        } else {
            $lastUpdate = null;
            $scores = null;
            $scoresJson = null;
        }

        return ext_view('rankings.top_plays', compact(
            'lastUpdate',
            'rulesetName',
            'scores',
            'scoresJson',
            'variant',
        ));
    }

    /** TomYum: a Relax/Autopilot variant's top plays, from the game server (as they are now). */
    private function tomyum(string $rulesetName, string $variant, int $page): Response
    {
        $items = TomYumModeScores::topPlays($rulesetName, $variant);
        if ($items === null) {
            abort(503, 'The game server is unavailable.');
        }
        $scores = new \Illuminate\Pagination\LengthAwarePaginator(
            array_slice($items, ($page - 1) * static::PAGE_SIZE, static::PAGE_SIZE),
            min(count($items), static::PAGE_SIZE * static::PAGES),
            static::PAGE_SIZE,
            $page,
            ['path' => route('rankings.top-plays', ['mode' => $rulesetName]), 'query' => ['variant' => $variant]],
        );
        $scoresJson = $scores->items();
        $lastUpdate = now();

        return ext_view('rankings.top_plays', compact(
            'lastUpdate',
            'rulesetName',
            'scores',
            'scoresJson',
            'variant',
        ));
    }
}
