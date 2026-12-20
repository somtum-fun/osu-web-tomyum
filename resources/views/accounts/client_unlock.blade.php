{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
@php
    $flash = session('client_unlock_status');
    $serverName = App\Libraries\TomYumBranding::name();
    $connections = $eligibility['connections'];
    $whitelisted = !empty($eligibility['whitelisted']);
    $osu = $connections['osu_bancho'] ?? ['linked' => false];
    $discord = $connections['discord'] ?? ['linked' => false];
    $status = $requestRow?->status ?? ($whitelisted ? 'approved' : null);
    $statusLabel = $requestRow !== null
        ? (App\Libraries\TomYumClientUnlock::STATUSES[$requestRow->status] ?? $requestRow->status)
        : ($whitelisted ? 'Unlocked (server whitelist)' : 'Locked');
    [$statusTone, $statusIcon] = match ($status) {
        'approved' => ['lime', 'fa-lock-open'],
        'pending' => ['orange', 'fa-hourglass-half'],
        'liveplay_required' => ['red', 'fa-video'],
        'revoked' => ['red', 'fa-ban'],
        default => ['neutral', 'fa-lock'],
    };
    $minMonths = App\Libraries\TomYumClientUnlock::MIN_OSU_ACCOUNT_MONTHS;
    $osuTooYoung = isset($osu['age_months']) && is_int($osu['age_months']) && $osu['age_months'] < $minMonths;
    $osuOk = !empty($osu['linked']) && empty($osu['restricted']) && empty($osu['restricted_recently']) && !$osuTooYoung;
    $discordOk = !empty($discord['linked']);
    $enabledPartners = array_values(array_filter($approvedClients, fn ($c) => !empty($c['enabled'])));
    $connectionsUrl = route('account.edit').'#connections';
@endphp
@extends('master', ['titlePrepend' => 'Custom Client Unlock'])

@section('content')
    @include('home._user_header_default', ['themeOverride' => 'settings', 'activeOverride' => 'account.edit'])

    <style>
        .cu { display: grid; gap: 16px; padding: 24px 50px 40px; }
        .cu a:not(.cu-btn) { color: hsl(var(--hsl-l1)); }
        .cu-back { font-size: 13px; color: hsl(var(--hsl-c2)) !important; justify-self: start; }
        .cu-back:hover { color: hsl(var(--hsl-c1)) !important; text-decoration: none; }

        .cu-card { background: hsl(var(--hsl-b4)); border-radius: 10px; padding: 20px 24px; }
        .cu-card--hero { display: flex; gap: 20px; align-items: flex-start; }
        .cu-card__head { display: flex; align-items: center; gap: 12px; margin-bottom: 14px; }
        .cu-card__title { margin: 0; font-size: 17px; font-weight: 600; }
        .cu-card__hint { margin: 0; color: hsl(var(--hsl-c2)); font-size: 13px; line-height: 1.55; }

        .cu-hero__icon { flex: none; width: 56px; height: 56px; border-radius: 50%; display: grid; place-items: center; font-size: 22px; }
        .cu-hero__body { flex: 1; min-width: 0; }
        .cu-hero__title { margin: 0 0 6px; font-size: 22px; font-weight: 600; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
        .cu-hero__meta { margin: 10px 0 0; font-size: 13px; color: hsl(var(--hsl-c1)); }

        .cu-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
        .cu-tone--neutral { background: hsla(var(--hsl-c2), 0.15); color: hsl(var(--hsl-c1)); }
        .cu-tone--lime { background: hsla(var(--hsl-lime-1), 0.15); color: hsl(var(--hsl-lime-1)); }
        .cu-tone--orange { background: hsla(var(--hsl-orange-1), 0.15); color: hsl(var(--hsl-orange-1)); }
        .cu-tone--red { background: hsla(var(--hsl-red-1), 0.15); color: hsl(var(--hsl-red-1)); }

        .cu-step { flex: none; width: 28px; height: 28px; border-radius: 50%; display: grid; place-items: center; font-size: 13px; font-weight: 700; background: hsl(var(--hsl-b5)); color: hsl(var(--hsl-c1)); }
        .cu-step--done { background: hsl(var(--hsl-lime-1)); color: hsl(var(--hsl-b6)); }

        .cu-reqs { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 10px; }
        .cu-req { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: 8px; background: hsl(var(--hsl-b3)); min-width: 0; }
        .cu-req__icon { flex: none; width: 36px; height: 36px; border-radius: 8px; display: grid; place-items: center; font-size: 16px; font-weight: 700; background: hsl(var(--hsl-b5)); }
        .cu-req__body { flex: 1; min-width: 0; }
        .cu-req__name { font-weight: 600; font-size: 14px; }
        .cu-req__state { font-size: 12px; color: hsl(var(--hsl-c2)); overflow-wrap: anywhere; }

        .cu-btn { display: inline-flex; align-items: center; gap: 8px; padding: 7px 14px; border-radius: 6px; border: 0; font-size: 13px; font-weight: 600; cursor: pointer; white-space: nowrap; background: hsl(var(--hsl-b5)); color: hsl(var(--hsl-c1)); }
        .cu-btn:hover { text-decoration: none; color: #fff; filter: brightness(1.15); }
        .cu-btn--primary { background: hsl(var(--hsl-h1)); color: hsl(var(--hsl-b6)); padding: 10px 20px; font-size: 14px; }
        .cu-btn--primary:hover { color: hsl(var(--hsl-b6)); }
        .cu-btn--danger { background: transparent; color: hsl(var(--hsl-red-1)); box-shadow: inset 0 0 0 1px hsla(var(--hsl-red-1), 0.6); }
        .cu-btn--danger:hover { background: hsla(var(--hsl-red-1), 0.12); color: hsl(var(--hsl-red-1)); }

        .cu-chips { display: flex; flex-wrap: wrap; gap: 8px; }
        .cu-chip { padding: 8px 12px; border-radius: 8px; background: hsl(var(--hsl-b3)); font-size: 13px; }
        .cu-chip code { margin-left: 6px; font-size: 11px; color: hsl(var(--hsl-c2)); }
        .cu-chip__note { display: block; margin-top: 2px; font-size: 12px; color: hsl(var(--hsl-c2)); }
        .cu-empty { display: flex; gap: 12px; align-items: center; padding: 14px; border-radius: 8px; border: 1px dashed hsl(var(--hsl-b5)); }
        .cu-empty > i { font-size: 18px; color: hsl(var(--hsl-c2)); }

        .cu-callout { display: flex; gap: 12px; padding: 12px 14px; border-radius: 8px; font-size: 13px; line-height: 1.55; border-left: 3px solid currentColor; }
        .cu-callout > div, .cu-callout > p, .cu-callout > ul { color: hsl(var(--hsl-c1)); }
        .cu-callout > i { margin-top: 3px; }
        .cu-callout ul { margin: 0; padding-left: 18px; }
        .cu-callout p { margin: 0; }

        .cu-form { display: grid; gap: 18px; max-width: 560px; }
        .cu-field { display: grid; gap: 6px; }
        .cu-field__label { font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: hsl(var(--hsl-c2)); }
        .cu-input { width: 100%; padding: 9px 12px; border-radius: 6px; border: 1px solid hsl(var(--hsl-b5)); background: hsl(var(--hsl-b2)); color: hsl(var(--hsl-c1)); font: inherit; font-size: 14px; font-weight: 400; }
        .cu-input:focus { outline: none; border-color: hsl(var(--hsl-h1)); }
        textarea.cu-input { resize: vertical; min-height: 84px; }
        .cu-other { display: none; }
        .cu-form:has(option[value="Other"]:checked) .cu-other { display: block; }
        .cu-accept { display: flex; gap: 10px; align-items: flex-start; font-size: 13px; font-weight: 400; cursor: pointer; }
        .cu-accept input { margin-top: 3px; accent-color: hsl(var(--hsl-h1)); }

        .cu-card--danger { display: flex; gap: 16px; align-items: center; justify-content: space-between; flex-wrap: wrap; box-shadow: inset 0 0 0 1px hsla(var(--hsl-red-1), 0.25); }

        @media (max-width: 899px) {
            .cu { padding: 16px 10px 30px; }
            .cu-card { padding: 16px; }
            .cu-card--hero { flex-direction: column; gap: 12px; }
            .cu-hero__icon { width: 44px; height: 44px; font-size: 18px; }
            .cu-hero__title { font-size: 19px; }
        }
    </style>

    <div class="osu-page osu-page--account-edit">
        <div class="cu">
            <a class="cu-back" href="{{ $connectionsUrl }}"><i class="fas fa-arrow-left"></i> Back to Account Settings</a>

            @if ($flash !== null)
                <div class="cu-callout cu-tone--{{ $flash['type'] === 'success' ? 'lime' : 'red' }}">
                    <i class="fas {{ $flash['type'] === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' }}"></i>
                    <p>{{ $flash['message'] }}</p>
                </div>
            @endif

            {{-- Status --}}
            <div class="cu-card cu-card--hero">
                <div class="cu-hero__icon cu-tone--{{ $statusTone }}"><i class="fas {{ $statusIcon }}"></i></div>
                <div class="cu-hero__body">
                    <h1 class="cu-hero__title">
                        Custom Client Unlock
                        <span class="cu-pill cu-tone--{{ $statusTone }}">{{ $statusLabel }}</span>
                    </h1>
                    <p class="cu-card__hint">
                        When custom-client gating is enabled on <b>{{ $serverName }}</b>, ranked score submission requires the server's official client unless your account is unlocked.
                        Like unlocking a phone's bootloader, you can request permission to submit scores from an <b>approved third-party osu!lazer client</b> under strict identity and anti-cheat rules.
                    </p>
                    @if ($requestRow !== null)
                        <p class="cu-hero__meta">Requested client: <b>{{ $requestRow->client_name }}</b></p>
                    @endif
                    @if (!empty($requestRow?->staff_note))
                        <div class="cu-callout cu-tone--neutral" style="margin-top: 12px">
                            <i class="fas fa-comment-dots"></i>
                            <p><b>Staff note:</b> {{ $requestRow->staff_note }}</p>
                        </div>
                    @endif
                </div>
            </div>

            {{-- 1. Identity --}}
            <div class="cu-card">
                <div class="cu-card__head">
                    @if ($whitelisted || ($osuOk && $discordOk))
                        <span class="cu-step cu-step--done"><i class="fas fa-check"></i></span>
                    @else
                        <span class="cu-step">1</span>
                    @endif
                    <h2 class="cu-card__title">Identity &amp; eligibility</h2>
                </div>

                @if ($whitelisted)
                    <div class="cu-callout cu-tone--lime" style="margin-bottom: 12px">
                        <i class="fas fa-shield-alt"></i>
                        <p>Your account is <b>whitelisted on this server</b>, so you automatically qualify without needing osu! or Discord linked.</p>
                    </div>
                @endif

                <div class="cu-reqs">
                    <div class="cu-req">
                        <div class="cu-req__icon" style="color: hsl(var(--hsl-pink-1)); font-size: 12px">osu!</div>
                        <div class="cu-req__body">
                            <div class="cu-req__name">osu! (osu.ppy.sh)</div>
                            <div class="cu-req__state">
                                @if ($osuOk)
                                    <a href="https://osu.ppy.sh/users/{{ $osu['id'] }}" rel="nofollow noopener" target="_blank">{{ $osu['name'] ?? $osu['id'] }}</a>
                                    &middot; unrestricted{{ isset($osu['age_months']) && is_int($osu['age_months']) ? ' ('.$osu['age_months'].'m old)' : '' }}
                                @elseif (!empty($osu['linked']) && $osuTooYoung)
                                    {{ $osu['name'] ?? $osu['id'] }} &middot; {{ $osu['age_months'] }}m old (needs {{ $minMonths }}+ months)
                                @elseif (!empty($osu['linked']))
                                    {{ $osu['name'] ?? $osu['id'] }} &middot; restricted in the last 12 months
                                @else
                                    {{ $minMonths }}+ months old &amp; unrestricted for 12 months
                                @endif
                            </div>
                        </div>
                        @if ($osuOk)
                            <span class="cu-pill cu-tone--lime"><i class="fas fa-check"></i> Linked</span>
                        @elseif (!empty($osu['linked']))
                            <span class="cu-pill cu-tone--red"><i class="fas fa-times"></i> Not eligible</span>
                        @else
                            <a class="cu-btn" href="{{ $connectionsUrl }}">Link</a>
                        @endif
                    </div>

                    <div class="cu-req">
                        <div class="cu-req__icon" style="color: #5865f2"><i class="fab fa-discord"></i></div>
                        <div class="cu-req__body">
                            <div class="cu-req__name">Discord</div>
                            <div class="cu-req__state">
                                @if ($discordOk)
                                    {{ $discord['name'] ?? 'Discord '.$discord['id'] }}
                                @else
                                    So staff can reach you for a liveplay
                                @endif
                            </div>
                        </div>
                        @if ($discordOk)
                            <span class="cu-pill cu-tone--lime"><i class="fas fa-check"></i> Linked</span>
                        @else
                            <a class="cu-btn" href="{{ $connectionsUrl }}">Link</a>
                        @endif
                    </div>
                </div>
            </div>

            {{-- 2. Partner clients --}}
            <div class="cu-card">
                <div class="cu-card__head">
                    <span class="cu-step">2</span>
                    <h2 class="cu-card__title">Approved partner clients</h2>
                </div>
                @if (count($enabledPartners) === 0)
                    <div class="cu-empty">
                        <i class="fas fa-hourglass-start"></i>
                        <p class="cu-card__hint">
                            No third-party osu!lazer client is enabled for ranked submission yet. You can still request now, so your account is ready once staff approve a partner client.
                        </p>
                    </div>
                @else
                    <div class="cu-chips">
                        @foreach ($enabledPartners as $partner)
                            <div class="cu-chip">
                                <b>{{ $partner['name'] }}</b><code>{{ $partner['slug'] }}</code>
                                @if (!empty($partner['note']))
                                    <span class="cu-chip__note">{{ $partner['note'] }}</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- 3. Request --}}
            <div class="cu-card">
                <div class="cu-card__head">
                    <span class="cu-step">3</span>
                    <h2 class="cu-card__title">{{ $requestRow === null ? 'Submit your request' : 'Update your request' }}</h2>
                </div>

                @if ($status === 'liveplay_required')
                    <div class="cu-callout cu-tone--red">
                        <i class="fas fa-video"></i>
                        <p>Liveplay verification is required on your account before custom-client scores can be ranked. Please open a support ticket with your liveplay recording.</p>
                    </div>
                @elseif (!$eligibility['eligible'])
                    <div class="cu-callout cu-tone--orange">
                        <i class="fas fa-exclamation-triangle"></i>
                        <div>
                            <p style="margin-bottom: 4px"><b>Finish these first:</b></p>
                            <ul>
                                @foreach ($eligibility['blockers'] as $blocker)
                                    <li>{{ $blocker }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </div>
                @else
                    <form class="cu-form" method="POST" action="{{ route('account.client-unlock.store') }}">
                        @csrf
                        <label class="cu-field">
                            <span class="cu-field__label">Client</span>
                            <select class="cu-input" name="client_choice">
                                @foreach ($choices as $val => $label)
                                    <option value="{{ $val }}" @selected(($requestRow->client_name ?? '') === $val)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <input class="cu-input cu-other" type="text" name="custom_client_name" maxlength="64" placeholder="Client name">
                        </label>

                        <label class="cu-field">
                            <span class="cu-field__label">Note <span style="text-transform: none; font-weight: 400">(optional)</span></span>
                            <textarea class="cu-input" name="reason" rows="3" maxlength="1500" placeholder="Why you want to use this client / your setup details…">{{ $requestRow->reason ?? '' }}</textarea>
                        </label>

                        <div class="cu-callout cu-tone--orange">
                            <i class="fas fa-shield-alt"></i>
                            <ul>
                                <li>Only staff-approved partner osu!lazer client releases can submit scores. Spoofing the official client or osu!stable Bancho is strictly prohibited.</li>
                                <li>Every ranked score must include a full replay; plays without one are unranked.</li>
                                <li>Custom rulesets use <b>Pla-ra</b> server-side PP; unpinned custom rulesets are never accepted.</li>
                                <li><b>Zero-tolerance liveplay rule:</b> without the official client's built-in checks, <b>any</b> server-side flag immediately requires a full camera + handcam liveplay.</li>
                            </ul>
                        </div>

                        <label class="cu-accept">
                            <input type="checkbox" name="accept_rules" value="1" required>
                            <span>I understand and accept all custom-client limitations and the mandatory liveplay rule.</span>
                        </label>

                        <div>
                            <button class="cu-btn cu-btn--primary" type="submit">
                                <i class="fas fa-paper-plane"></i>
                                {{ $requestRow === null ? 'Submit unlock request' : 'Update unlock request' }}
                            </button>
                        </div>
                    </form>
                @endif
            </div>

            @if ($requestRow !== null && $status !== 'liveplay_required')
                <div class="cu-card cu-card--danger">
                    <div>
                        <h2 class="cu-card__title" style="margin-bottom: 4px">Re-lock account</h2>
                        <p class="cu-card__hint">Cancel your request and return to the server's official client only.</p>
                    </div>
                    <form method="POST" action="{{ route('account.client-unlock.destroy') }}" onsubmit="return confirm('Re-lock your account back to the official client only?')">
                        @csrf
                        @method('DELETE')
                        <button class="cu-btn cu-btn--danger" type="submit"><i class="fas fa-lock"></i> Re-lock</button>
                    </form>
                </div>
            @endif
        </div>
    </div>
@endsection
