{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{--
    TomYum: a custom lazer ruleset's rankings (TomYumRulesetsController@rankings), laid out as osu!'s own: Global,
    Country and Top Plays tabs; country, friends and variant filters; sort by pp (Pla-ra's) or ranked score.
--}}
@php
    $byPp = $ruleset->ranksByPp();
    $tab = match ($sort) {
        'country' => 'country',
        'top_plays' => 'top_plays',
        default => 'global',
    };
    // This page's link with other filters: the tab, board, country, friends and sort stay as they are unless given.
    $rankingsUrl = fn (array $with = []) => route('rankings.custom-rulesets', array_filter([
        'slug' => $ruleset->slug,
        'type' => $tab === 'global' ? null : $tab,
        'country' => $country,
        'filter' => ($filter ?? 'all') === 'friends' ? 'friends' : null,
        'sort' => $tab === 'global' && $sort === 'score' && $byPp ? 'score' : null,
        'variant' => $variant === 'vanilla' ? null : $variant,
        'page' => null,
        ...$with,
    ]));
    $countryUrlFn = fn (string $acronym): string => route('rankings.custom-rulesets', array_filter([
        'slug' => $ruleset->slug,
        'country' => $acronym,
        'variant' => $variant === 'vanilla' ? null : $variant,
    ]));
    $tabs = [
        ['active' => $tab === 'global', 'title' => osu_trans('rankings.type.global'), 'url' => $rankingsUrl(['type' => null])],
        ['active' => $tab === 'country', 'title' => osu_trans('rankings.type.country'), 'url' => $rankingsUrl(['type' => 'country', 'country' => null, 'filter' => null, 'sort' => null])],
    ];
    if ($byPp) {
        $tabs[] = ['active' => $tab === 'top_plays', 'title' => osu_trans('rankings.type.top_plays'), 'url' => $rankingsUrl(['type' => 'top_plays', 'country' => null, 'filter' => null, 'sort' => null])];
    }
    $variants = array_intersect_key(
        ['vanilla' => 'Vanilla', 'relax' => 'Relax', 'autopilot' => 'Autopilot'],
        array_flip(App\Libraries\TomYumCustomRulesets::variants($ruleset)),
    );
@endphp
@extends('rankings.index', [
    // The mode bar shows this ruleset as selected (the others are in "…").
    'customRulesetCurrent' => [
        $ruleset->name,
        route('rankings.custom-rulesets', ['slug' => $ruleset->slug]),
        $ruleset->icon_url === null ? null : route('tomyum.rulesets.icon', ['slug' => $ruleset->slug]),
    ],
    'linksOverride' => $tabs,
    'pageDescription' => match ($tab) {
        'top_plays' => "{$ruleset->name} top plays: best pp plays.",
        'country' => "{$ruleset->name} country rankings.",
        default => "{$ruleset->name} rankings: players by ".($sort === 'score' ? 'ranked score' : 'pp').'.',
    },
    'params' => ['mode' => $ruleset->slug, 'type' => null],
    'rulesetSelectorUrlFn' => fn (string $r): string => match ($tab) {
        'top_plays' => route('rankings.top-plays', ['mode' => $r]),
        'country' => route('rankings', ['mode' => $r, 'type' => 'country']),
        default => route('rankings', ['mode' => $r, 'type' => 'performance']),
    },
    'titlePrepend' => match ($tab) {
        'top_plays' => "{$ruleset->name} top plays",
        'country' => "{$ruleset->name} country rankings",
        default => "{$ruleset->name} rankings",
    },
])

@section('ranking-header')
    <div class="osu-page osu-page--ranking-info">
        <div class="grid-items grid-items--ranking-filter">
            {{-- Country and friends: the rankings' own filters (they set ?country= and ?filter= on this page). --}}
            @if ($tab === 'global')
                @include('rankings._country_filter', [
                    'countryOptions' => $countryOptions ?? collect(),
                    'countryStats' => null,
                    'selectedCountry' => $selectedCountry ?? null,
                ])
                @include('rankings._user_filter', ['params' => ['filter' => $filter ?? 'all']])
            @endif

            {{-- Relax and Autopilot plays have their own boards (only the ones this ruleset has). --}}
            @if (count($variants) > 1)
                <div class="ranking-filter">
                    <div class="ranking-filter__title">{{ osu_trans('rankings.filter.variant.title') }}</div>
                    <div class="sort sort--ranking-header">
                        <div class="sort__items">
                            @foreach ($variants as $key => $label)
                                <a
                                    class="{{ class_with_modifiers('sort__item', 'button', ['active' => $variant === $key]) }}"
                                    href="{{ $rankingsUrl(['variant' => $key === 'vanilla' ? null : $key]) }}"
                                >{{ $label }}</a>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </div>
@endsection

@section('scores-header')
    @if ($tab === 'global' && $byPp)
        <div class="sort">
            <div class="sort__items">
                <div class="sort__item sort__item--title">{{ osu_trans('sort._') }}</div>
                @foreach ([['performance', 'performance'], ['score', 'ranked_score']] as $newSort)
                    <a
                        class="{{ class_with_modifiers('sort__item', 'button', ['active' => $newSort[0] === $sort]) }}"
                        href="{{ $rankingsUrl(['sort' => $newSort[0] === 'score' ? 'score' : null]) }}"
                    >{{ osu_trans("rankings.stat.{$newSort[1]}") }}</a>
                @endforeach
            </div>
        </div>
    @endif
@endsection

@section('scores')
    @if ($scores->total() === 0)
        <p style="padding: 20px; text-align: center; opacity: 0.7">Nobody has a ranked {{ $ruleset->name }} play{{ $country !== null ? ' in this country' : '' }} yet.</p>
    @elseif ($tab === 'top_plays')
        {{-- The rankings' own Top Plays list (ranking-top-plays). --}}
        <div
            class="u-contents js-react"
            data-props="{{ json_encode([
                'first_score_rank' => $scores->firstItem(),
                'ruleset' => $ruleset->slug,
                'scores' => $scores->items(),
                'variant' => $variant === 'vanilla' ? null : $variant,
            ]) }}"
            data-react="ranking-top-plays"
        ></div>
        @include('layout._react_js', ['src' => 'js/ranking-top-plays.js'])
    @elseif ($tab === 'country')
        <table class="ranking-page-table">
            <thead>
                <tr>
                    <th></th>
                    <th class="ranking-page-table__heading ranking-page-table__heading--main"></th>
                    <th class="ranking-page-table__heading">{{ osu_trans('rankings.stat.active_users') }}</th>
                    <th class="ranking-page-table__heading">{{ osu_trans('rankings.stat.play_count') }}</th>
                    <th class="{{ class_with_modifiers('ranking-page-table__heading', ['focused' => !$byPp]) }}">{{ osu_trans('rankings.stat.ranked_score') }}</th>
                    <th class="ranking-page-table__heading">{{ osu_trans('rankings.stat.average_score') }}</th>
                    @if ($byPp)
                        <th class="ranking-page-table__heading ranking-page-table__heading--focused">{{ osu_trans('rankings.stat.performance') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @php
                    $firstItem = $scores->firstItem();
                @endphp
                @foreach ($scores as $index => $row)
                    <tr class="ranking-page-table__row">
                        <td class="ranking-page-table__column">#{{ i18n_number_format($firstItem + $index) }}</td>
                        <td class="ranking-page-table__column ranking-page-table__column--main">
                            @include('rankings._main_column', ['object' => $row['country'], 'countryUrlFn' => $countryUrlFn])
                        </td>
                        <td class="ranking-page-table__column ranking-page-table__column--dimmed">{{ i18n_number_format($row['user_count']) }}</td>
                        <td class="ranking-page-table__column ranking-page-table__column--dimmed">{!! suffixed_number_format_tag($row['play_count']) !!}</td>
                        <td class="{{ class_with_modifiers('ranking-page-table__column', ['dimmed' => $byPp]) }}">{!! suffixed_number_format_tag($row['ranked_score']) !!}</td>
                        <td class="ranking-page-table__column ranking-page-table__column--dimmed">{!! suffixed_number_format_tag(round($row['ranked_score'] / max($row['user_count'], 1))) !!}</td>
                        @if ($byPp)
                            <td class="ranking-page-table__column">{!! suffixed_number_format_tag(round($row['performance'])) !!}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <table class="ranking-page-table">
            <thead>
                <tr>
                    <th></th>
                    @if (($rankChanges ?? null) !== null)
                        <th></th>
                    @endif
                    <th class="ranking-page-table__heading ranking-page-table__heading--main"></th>
                    <th class="ranking-page-table__heading">{{ osu_trans('rankings.stat.accuracy') }}</th>
                    <th class="ranking-page-table__heading">{{ osu_trans('rankings.stat.play_count') }}</th>
                    <th class="{{ class_with_modifiers('ranking-page-table__heading', ['focused' => $sort === 'score']) }}">{{ osu_trans('rankings.stat.ranked_score') }}</th>
                    @if ($byPp)
                        <th class="{{ class_with_modifiers('ranking-page-table__heading', ['focused' => $sort === 'performance']) }}">{{ osu_trans('rankings.stat.performance') }}</th>
                    @endif
                    <th class="ranking-page-table__heading ranking-page-table__heading--grade">{{ osu_trans('rankings.stat.ss') }}</th>
                    <th class="ranking-page-table__heading ranking-page-table__heading--grade">{{ osu_trans('rankings.stat.s') }}</th>
                    <th class="ranking-page-table__heading ranking-page-table__heading--grade">{{ osu_trans('rankings.stat.a') }}</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $firstItem = $scores->firstItem();
                @endphp
                @foreach ($scores as $index => $row)
                    @php
                        $user = $users[$row['user']['id']] ?? null;
                        $grades = $row['grade_counts'];
                    @endphp
                    @if ($user !== null)
                        <tr class="{{ class_with_modifiers('ranking-page-table__row', ['inactive' => !$user->isActive()]) }}">
                            <td class="ranking-page-table__column">#{{ i18n_number_format($firstItem + $index) }}</td>
                            @if (($rankChanges ?? null) !== null)
                                @include('rankings._rank_change', ['rankChange' => $rankChanges[$user->getKey()] ?? null])
                            @endif
                            <td class="ranking-page-table__column ranking-page-table__column--main">
                                @include('rankings._main_column', [
                                    'countryUrlFn' => $countryUrlFn,
                                    'object' => $user,
                                    // Their profile on this ruleset (and board).
                                    'userUrl' => route('users.show', ['user' => $user->getKey(), 'mode' => $ruleset->slug]).($variant === 'vanilla' ? '' : "?variant={$variant}"),
                                ])
                            </td>
                            <td class="ranking-page-table__column ranking-page-table__column--dimmed">{{ format_percentage($row['accuracy']) }}</td>
                            <td class="ranking-page-table__column ranking-page-table__column--dimmed">{{ i18n_number_format($row['play_count']) }}</td>
                            <td class="{{ class_with_modifiers('ranking-page-table__column', ['dimmed' => $sort !== 'score']) }}">{{ i18n_number_format($row['ranked_score']) }}</td>
                            @if ($byPp)
                                <td class="{{ class_with_modifiers('ranking-page-table__column', ['dimmed' => $sort !== 'performance']) }}">{{ i18n_number_format(round($row['pp'])) }}</td>
                            @endif
                            <td class="ranking-page-table__column ranking-page-table__column--dimmed">{{ i18n_number_format($grades['ss'] + $grades['ssh']) }}</td>
                            <td class="ranking-page-table__column ranking-page-table__column--dimmed">{{ i18n_number_format($grades['s'] + $grades['sh']) }}</td>
                            <td class="ranking-page-table__column ranking-page-table__column--dimmed">{{ i18n_number_format($grades['a']) }}</td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    @endif
@endsection

@section('ranking-footer')
    {{-- How it's ranked lives in the wiki, not on the page. --}}
    <p style="margin-top: 10px; text-align: center; opacity: 0.6; font-size: 12px">
        <a href="{{ wiki_url('Custom_rulesets') }}#scores">How custom rulesets are ranked</a>
        @if ($ruleset->source_url !== null)
            · <a href="{{ $ruleset->source_url }}" rel="nofollow noopener" target="_blank">About {{ $ruleset->name }}</a>
        @endif
    </p>
@endsection
