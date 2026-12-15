{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
@php
    $appUrl = $GLOBALS['cfg']['app']['url'];
    $currentLocale = App::getLocale();
    $fallbackLocale = $GLOBALS['cfg']['app']['fallback_locale'];
    $opengraph = Request::instance()->attributes->get('opengraph');

    $opengraph['description'] ??= $pageDescription ?? null;

    // TomYum: every indexable GET page gets a canonical URL (preventing "Duplicate without user-selected canonical"
    // in Google Search Console on rankings, beatmaps, scores, etc.). Preserve ?variant=rx|ap on rankings.
    $effectiveCanonicalUrl = $canonicalUrl ?? null;
    $isErrorPage = isset($exception) || http_response_code() >= 400;
    if ($effectiveCanonicalUrl === null && !$isErrorPage && Request::isMethod('GET')) {
        $effectiveCanonicalUrl = Request::url();
        $variant = Request::query('variant');
        if (is_string($variant) && in_array($variant, ['rx', 'ap'], true) && Request::is('rankings/*')) {
            $effectiveCanonicalUrl .= '?variant='.$variant;
        }
    }
    $isThinQueryPage = Request::isMethod('GET') && (
        (is_numeric(Request::query('page')) && (int) Request::query('page') > 1)
        || Request::has('cursor_string')
    );
@endphp
{{-- TomYum: this server's favicons and logo (Admin panel > Branding). --}}
<link rel="apple-touch-icon" sizes="180x180" href="{{ $appUrl }}{{ App\Libraries\TomYumBranding::favicon('apple-touch-icon.png') }}">
<link rel="icon" sizes="32x32" href="{{ $appUrl }}{{ App\Libraries\TomYumBranding::favicon('favicon-32x32.png') }}">
<link rel="icon" sizes="16x16" href="{{ $appUrl }}{{ App\Libraries\TomYumBranding::favicon('favicon-16x16.png') }}">
<link rel="shortcut icon" href="{{ $appUrl }}{{ App\Libraries\TomYumBranding::favicon() }}">
<link rel="manifest" href="{{ route('brand.webmanifest') }}">
<style>:root{ {!! App\Libraries\TomYumBranding::cssVariables() !!} }</style>
<meta name="msapplication-TileColor" content="#603cba">
<meta name="theme-color" content="{{ hsl_to_hex($currentHue, 0.1, 0.4) }}"> {{-- @osu-colour-b1 --}}

<meta charset="utf-8">
<meta name="description" content="{{ $opengraph['description'] ?? App\Libraries\TomYumBranding::text('description') }}">
{{-- TomYum: this server's keywords and name. --}}
<meta name="keywords" content="{{ App\Libraries\TomYumBranding::text('keywords') }}">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<meta name="turbo-cache-control" content="no-preview">
<meta name="turbo-prefetch" content="false">

<link rel="search" type="application/opensearchdescription+xml" title="{{ App\Libraries\TomYumBranding::name() }} search" href="{{ $appUrl }}/opensearch.xml">

<meta property="og:site_name" content="{{ App\Libraries\TomYumBranding::name() }}">
<meta property="og:type" content="website">

@if ($effectiveCanonicalUrl !== null)
    <meta property="og:url" content="{{ $effectiveCanonicalUrl }}">
@endif

@foreach ($opengraph as $key => $value)
    @if (present($value))
        @if ($key === 'card')
            <meta name="twitter:card" content="{{ $value }}">
        @elseif ($key === 'title')
            <meta property="og:{{ $key }}" content="{{ $value }} · {{ page_title() }}">
        @else
            <meta property="og:{{ $key }}" content="{{ $value }}">
        @endif
    @endif
@endforeach

{{-- TomYum: osu.ppy.sh's own beatmaps and development servers are kept out of search results. --}}
@if (($noindex ?? false) || App\Libraries\TomYumSeo::mirrorsOsu() || App\Libraries\TomYumSiteSettings::developmentBannerEnabled())
    <meta name="robots" content="noindex">
@elseif ($isThinQueryPage)
    <meta name="robots" content="noindex, follow">
@endif

<meta name="csrf-param" content="_token">
<meta name="csrf-token" content="{{ $currentUser === null ? '' : csrf_token() }}">

@switch($currentLocale)
    @case('vi')
        <link href="https://fonts.googleapis.com/css?family=Quicksand:300,400,500,600,700&display=swap&subset=vietnamese" rel="stylesheet">
        <style>
            :root {
                --font-default-override: var(--font-default-vi);
            }
        </style>
        @break
    @case('zh')
        <style>
            :root {
                --font-default-override: var(--font-default-zh);
            }
        </style>
        @break
    @case('zh-tw')
        <style>
            :root {
                --font-default-override: var(--font-default-zh-tw);
            }
        </style>
        @break
    @case('th')
        <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600&display=swap&subset=thai" rel="stylesheet">
        <style>
            :root {
                --font-default-override: var(--font-default-th);
            }
        </style>
        @break
@endswitch

<link rel="stylesheet" media="all" href="{{ unmix('css/app.css') }}" data-turbo-track="reload">

<script>
    var currentLocale = {!! json_encode($currentLocale) !!};
    var fallbackLocale = {!! json_encode($fallbackLocale) !!};
    var jsPluralLocaleMap = {!! $currentLocaleMeta::jsPluralMap() !!};
</script>

<script src="{{ unmix('js/runtime.js') }}" data-turbo-eval="false"></script>
<script src="{{ unmix('js/vendor.js') }}" data-turbo-eval="false"></script>

<script src="{{ unmix("js/locales/{$currentLocale}.js") }}" data-turbo-track="reload"></script>
@if ($fallbackLocale !== $currentLocale)
    <script src="{{ unmix("js/locales/{$fallbackLocale}.js") }}" data-turbo-track="reload"></script>
@endif

<script src="{{ unmix('js/commons.js') }}" data-turbo-eval="false"></script>
<script src="{{ unmix('js/app.js') }}" data-turbo-eval="false"></script>

<script
    src="{{ unmix("js/moment-locales/{$currentLocaleMeta->moment()}.js") }}"
    data-turbo-eval="false"
></script>

@if (isset($atom))
    <link rel="alternate" type="application/atom+xml" title="{{ $atom['title'] }}" href="{{ $atom['url'] }}">
@endif

@if ($effectiveCanonicalUrl !== null)
    <link rel="canonical" href="{{ $effectiveCanonicalUrl }}">
@endif

@if (Request::is('/') && !$isErrorPage)
    @php
        $seoLogo = App\Libraries\TomYumBranding::logo()['image_2x'];
        $seoLogoUrl = str_starts_with($seoLogo, '/') ? $appUrl.$seoLogo : $seoLogo;
        $seoJsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => App\Libraries\TomYumBranding::name(),
            'url' => rtrim($appUrl, '/').'/',
            'description' => $opengraph['description'] ?? App\Libraries\TomYumBranding::text('description'),
            'publisher' => [
                '@type' => 'Organization',
                'name' => App\Libraries\TomYumBranding::name(),
                'url' => rtrim($appUrl, '/').'/',
                'logo' => $seoLogoUrl,
            ],
        ];
    @endphp
    <script type="application/ld+json">{!! json_encode($seoJsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
@endif

@if (isset($translatedPages))
    @foreach ($translatedPages as $l => $url)
        <link rel="alternate" hreflang="{{ $l }}" href="{{ $url }}" />
    @endforeach
@endif
