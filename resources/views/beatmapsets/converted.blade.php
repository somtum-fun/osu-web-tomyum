@extends('master', ['titlePrepend' => 'Converted difficulty'])

@section('content')
<div class="osu-page osu-page--generic">
    <a href="{{ route('beatmapsets.index') }}">← All beatmaps</a>
    <h1>Converted difficulty</h1>
    <form method="get" action="{{ route('beatmapsets.index') }}" style="display:flex; flex-wrap:wrap; gap:10px; align-items:end; margin:20px 0 10px">
        <label>Ruleset
            <select name="converted" class="form-control">
                @foreach ($modes as $option)
                    <option value="{{ $option->slug }}" @selected($mode->id === $option->id)>{{ $option->name }}</option>
                @endforeach
            </select>
        </label>
        <label style="flex:1; min-width:240px">Song, mapper, ID or stars
            <input type="search" name="q" class="form-control" maxlength="160" placeholder="convertedStar>=10.5 convertedStar<=11" value="{{ $query }}">
        </label>
        <label>Converted stars
            <select name="order" class="form-control">
                <option value="desc" @selected($order === 'desc')>Highest first</option>
                <option value="asc" @selected($order === 'asc')>Lowest first</option>
            </select>
        </label>
        <button class="btn-osu-big btn-osu-big--rounded" type="submit">Search</button>
    </form>
    <p>Combine <code>convertedStar&gt;=10.5 convertedStar&lt;=11</code> with <code>star&lt;5</code> to filter by both ratings.</p>
    <p>{{ number_format($maps->total()) }} results from {{ number_format($coverage) }} indexed {{ $mode->name }} conversions. Ratings use no mods. Coverage is partial.</p>
    <div style="overflow-x:auto">
        <table class="table" style="width:100%">
            <thead><tr><th>Beatmap</th><th>osu!</th><th>{{ $mode->name }}</th></tr></thead>
            <tbody>
            @forelse ($maps as $map)
                <tr>
                    <td><a href="{{ url('/beatmaps/'.$map->beatmap_id).'?ruleset='.urlencode($mode->slug) }}">{{ $map->artist }} – {{ $map->title }} [{{ $map->version }}]</a>
                        <br><small>mapped by {{ $map->creator }}</small></td>
                    <td>{{ number_format(floor($map->difficultyrating * 100) / 100, 2) }}★</td>
                    <td><strong>{{ number_format(floor($map->stars * 100) / 100, 2) }}★</strong></td>
                </tr>
            @empty
                <tr><td colspan="3">No indexed maps match. Try a wider star range.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($maps->previousPageUrl())<a href="{{ $maps->previousPageUrl() }}">← Previous</a>@endif
    &nbsp; Page {{ $maps->currentPage() }} of {{ $maps->lastPage() }} &nbsp;
    @if ($maps->nextPageUrl())<a href="{{ $maps->nextPageUrl() }}">Next →</a>@endif
</div>
@endsection
