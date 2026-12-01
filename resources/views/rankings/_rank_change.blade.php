{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: the rank change column, one look on every board (as osu!'s): how many places up (green) or down (red) in
     30 days, nothing when unchanged, ••• when unknown (a new player, or the board has no history that far back yet).
     Param: $rankChange (?int, positive = down). --}}
@php
    $modifier = 'rank-change-'.match (true) {
        $rankChange === null => 'pending',
        $rankChange > 0 => 'down',
        $rankChange < 0 => 'up',
        default => 'none',
    };
@endphp
<td
    class="{{ class_with_modifiers('ranking-page-table__column', ['rank-change', $modifier]) }}"
    @if ($rankChange === null)
        title="{{ osu_trans('rankings.performance.insufficient_history') }}"
    @endif
>
    @if ($rankChange !== null && $rankChange !== 0)
        {{ i18n_number_format(abs($rankChange)) }}
    @endif
</td>
