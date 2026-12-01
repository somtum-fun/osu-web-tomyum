{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: the rank change column, one look on every board: how many places up (green) or down (red) in 30 days;
     empty when unchanged or unknown (a new player, or not enough history yet). Param: $rankChange (?int, positive = down). --}}
@php
    $modifier = 'rank-change-'.match (true) {
        $rankChange === null || $rankChange === 0 => 'none',
        $rankChange > 0 => 'down',
        default => 'up',
    };
@endphp
<td
    class="{{ class_with_modifiers('ranking-page-table__column', ['rank-change', $modifier]) }}"
    @if ($rankChange !== null && $rankChange !== 0)
        title="{{ $rankChange > 0 ? 'Down' : 'Up' }} {{ i18n_number_format(abs($rankChange)) }} in the last 30 days"
    @endif
>
    @if ($rankChange !== null && $rankChange !== 0)
        {{ i18n_number_format(abs($rankChange)) }}
    @endif
</td>
