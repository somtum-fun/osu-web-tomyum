{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: summary card in Account Settings linking to /home/account/client-unlock. --}}
@php
    $unlockRow = App\Libraries\TomYumClientUnlock::forUser(Auth::user());
    $unlockWhitelisted = App\Libraries\TomYumAccount::isWhitelisted(Auth::user());
    $unlockEffectiveStatus = $unlockRow?->status ?? ($unlockWhitelisted ? 'approved' : null);
    $unlockStatusLabel = $unlockRow !== null
        ? (App\Libraries\TomYumClientUnlock::STATUSES[$unlockRow->status] ?? $unlockRow->status)
        : ($unlockWhitelisted ? 'Unlocked (server whitelist)' : 'Locked (official client only)');
    $unlockColour = match ($unlockEffectiveStatus) {
        'approved' => '--hsl-lime-1',
        'pending' => '--hsl-orange-1',
        'liveplay_required', 'revoked' => '--hsl-red-1',
        default => '--hsl-b2',
    };
@endphp
<div class="account-edit" id="client-unlock">
    <div class="account-edit__section">
        <h2 class="account-edit__section-title">Custom Client Unlock</h2>
    </div>

    <div class="account-edit__input-groups">
        <div class="account-edit__input-group">
            <p>
                Connecting from other osu!lazer clients is always open for unranked play. When client unlock gating is enabled on this server, submitting ranked scores from an approved third-party osu!lazer client requires unlocking your account first (linked osu.ppy.sh + Discord, mandatory replay, and immediate liveplay verification on any anti-cheat flag).
            </p>

            <div class="account-edit-entry">
                <div class="account-edit-entry__label account-edit-entry__label--top-pinned">
                    <i class="fas fa-unlock-alt"></i> Status
                </div>
                <div class="account-edit-entry__group">
                    <p style="font-weight: bold; color: hsl(var({{ $unlockColour }}))">
                        {{ $unlockStatusLabel }}
                        @if ($unlockRow !== null)
                            &middot; {{ $unlockRow->client_name }}
                        @endif
                    </p>
                    @if (!empty($unlockRow?->staff_note))
                        <p class="tomyum-panel__hint">Staff note: {{ $unlockRow->staff_note }}</p>
                    @endif
                    <a class="btn-osu-big btn-osu-big--account-edit" href="{{ route('account.client-unlock.show') }}">
                        <span class="btn-osu-big__content">
                            <span class="btn-osu-big__left">
                                {{ $unlockRow === null ? 'Request client unlock' : 'Manage client unlock' }}
                            </span>
                            <span class="btn-osu-big__icon"><i class="fas fa-key"></i></span>
                        </span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
