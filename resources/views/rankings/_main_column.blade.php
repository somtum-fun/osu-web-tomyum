{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
@php
    $params['filter'] ??= null;
    $params['mode'] ??= default_mode();
    $params['sort'] ??= null;
    $params['type'] ??= 'global';
    $params['variant'] ??= null;
@endphp
@if ($object instanceof App\Models\Country)
    <a
        class="ranking-page-table-main"
        {{-- TomYum: a custom ruleset's rankings link to its own country board ($countryUrlFn). --}}
        href="{{ isset($countryUrlFn) ? $countryUrlFn($object->acronym) : route('rankings', [
            'mode' => $params['mode'],
            'type' => 'global',
            'country' => $object->acronym,
        ]) }}"
    >
        <span class="ranking-page-table-main__flag">
            @include('objects._flag_country', [
                'country' => $object->acronym,
            ])
        </span>
        <span class="u-ellipsis-overflow">
            {{ $object->name }}
        </span>
    </a>
@elseif ($object instanceof App\Models\Team)
    <a
        class="ranking-page-table-main"
        href="{{ route('teams.show', [
            'ruleset' => $params['mode'],
            'team' => $object,
        ]) }}"
    >
        <span class="ranking-page-table-main__flag">
            @include('objects._flag_team', ['team' => $object])
        </span>
        <span class="u-ellipsis-overflow">
            {{ $object->name }}
        </span>
    </a>
@elseif ($object instanceof App\Models\User)
    @php
        $country = app('countries')->byCode($object->country_acronym);
    @endphp
    <div class="ranking-page-table-main">
        <span class="ranking-page-table-main__flag">
            <a
                class="u-contents"
                href="{{ isset($countryUrlFn) ? $countryUrlFn($country->acronym) : route('rankings', [
                    'mode' => $params['mode'],
                    'sort' => $params['sort'],
                    'type' => $params['type'],

                    'country' => $country->acronym,
                    'filter' => $params['filter'],
                    'variant' => $params['variant'],
                ]) }}"
            >
                @include('objects._flag_country', [
                    'country' => $country,
                ])
            </a>
        </span>

        @if (($showTeam ?? true) && ($team = $object->team) !== null)
            <span class="ranking-page-table-main__flag">
                <a class="u-contents" href="{{ route('teams.show', $team) }}">
                    @include('objects._flag_team', compact('team'))
                </a>
            </span>
        @endif

        <a
            class="ranking-page-table-main__link js-usercard"
            data-tooltip-position="right center"
            data-user-id="{{ $object->getKey() }}"
            {{-- TomYum: from a Relax/Autopilot ranking, the profile opens on that mode (osurx, osuap, ...). --}}
            {{-- TomYum: a custom ruleset's rankings pass the profile on that ruleset ($userUrl). --}}
            href="{{ $userUrl ?? route('users.show', ['user' => $object->getKey(), 'mode' => isset(App\Http\Controllers\RankingController::TOMYUM_VARIANTS[$params['mode']][$params['variant'] ?? '']) ? $params['mode'].$params['variant'] : $params['mode']]) }}"
        >
            @if ($showAvatar ?? false)
                <span class="ranking-page-table-main__flag">
                    <span
                        class="avatar avatar--dynamic-size"
                        {!! background_image($object->user_avatar) !!}
                    ></span>
                </span>
            @endif
            <span class="u-ellipsis-overflow" data-ellipsis-tooltip="0">
                {{ $object->username }}
            </span>
        </a>
    </div>
@endif
