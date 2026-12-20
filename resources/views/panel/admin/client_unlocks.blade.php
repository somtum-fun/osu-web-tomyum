{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
@php
    $tabs = [
        'pending' => 'Pending ('.$counts['pending'].')',
        'approved' => 'Unlocked ('.$counts['approved'].')',
        'liveplay_required' => 'Liveplay required ('.$counts['liveplay_required'].')',
        'revoked' => 'Revoked ('.$counts['revoked'].')',
        'all' => 'All ('.$counts['all'].')',
    ];
@endphp
@extends('master', ['titlePrepend' => 'Client unlocks'])

@section('content')
    @include('panel._header', ['crumbs' => [
        ['url' => route('panel.admin.index'), 'title' => 'Admin panel'],
        ['title' => 'Client unlocks'],
    ]])
    <div class="osu-page osu-page--admin tomyum-panel">
        <div class="tomyum-panel__card">
            <h2><i class="fas fa-unlock-alt"></i>Custom Client Unlock Requests ("Bootloader Unlock")</h2>
            <p class="tomyum-panel__hint">
                Self-service requests require an unrestricted <b>osu.ppy.sh</b> account (6+ months old, no restriction in 12 months) + <b>Discord</b>, <b>or</b> being on the server anti-cheat whitelist
                (<a href="{{ route('account.client-unlock.show') }}">/home/account/client-unlock</a>). Admins can also unlock any player directly below or from their <a href="{{ route('panel.admin.index') }}">Admin user page</a>.
            </p>
            <div class="tomyum-panel__row" style="gap: 8px; flex-wrap: wrap; margin-top: 10px">
                @foreach ($tabs as $key => $label)
                    <a
                        class="btn-osu-big btn-osu-big--rounded-small {{ $filter === $key ? '' : 'btn-osu-big--panel-secondary' }}"
                        href="{{ route('panel.admin.client-unlocks.index', ['status' => $key]) }}"
                    >{{ $label }}</a>
                @endforeach
            </div>
        </div>

        <div class="tomyum-panel__card">
            <h2><i class="fas fa-user-check"></i>Direct Admin Unlock (Any Player)</h2>
            <p class="tomyum-panel__hint">
                Grant, require a liveplay, or revoke custom-client access directly by username or user ID—even if the player hasn't submitted a request or linked osu!/Discord yet.
            </p>
            <form method="POST" action="{{ route('panel.admin.client-unlocks.grant') }}" class="tomyum-panel__row" style="align-items: flex-end; flex-wrap: wrap; gap: 10px">
                @csrf
                <input type="hidden" name="return_filter" value="{{ $filter }}">
                <label class="input-container tomyum-panel__field" style="flex: 0 1 200px">
                    <span class="input-container__label">Username or User ID</span>
                    <input class="input-text" type="text" name="target" placeholder="e.g. PlayerName or 123" required>
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 0 1 180px">
                    <span class="input-container__label">Client name</span>
                    <input class="input-text" type="text" name="client_name" value="Morasooma" maxlength="64">
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 1 1 240px">
                    <span class="input-container__label">Staff note (optional)</span>
                    <input class="input-text" type="text" name="staff_note" placeholder="Unlocked by admin…" maxlength="1500">
                </label>
                <button class="btn-osu-big btn-osu-big--rounded-small" type="submit" name="status" value="approved">
                    <i class="fas fa-lock-open"></i>Unlock
                </button>
                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit" name="status" value="liveplay_required">
                    <i class="fas fa-video"></i>Require liveplay
                </button>
                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary tomyum-panel__danger-text" type="submit" name="status" value="revoked">
                    <i class="fas fa-lock"></i>Revoke
                </button>
            </form>
        </div>

        <div class="tomyum-panel__card">
            <h2><i class="fas fa-handshake"></i>Approved Partner Clients</h2>
            <p class="tomyum-panel__hint">
                Third-party osu!lazer forks approved by server staff. Add each official release's <code>osu.Game.dll</code> MD5 (32-hex <code>version_hash</code>) so unlocked accounts can submit scores on official modes (<code>0..3</code>) when <code>TOMYUM_LAZER_REQUIRE_CLIENT_UNLOCK=true</code>.
            </p>
            @if (count($approvedClients) === 0)
                <p class="tomyum-panel__empty">No third-party clients approved yet (official client only).</p>
            @else
                @foreach ($approvedClients as $client)
                    @php
                        $clientHashes = implode(', ', $client['version_hashes'] ?? []);
                    @endphp
                    <div style="padding: 10px 0; border-bottom: 1px solid rgba(255,255,255,0.06)">
                        <div class="tomyum-panel__row" style="justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap">
                            <div>
                                <b>{{ $client['name'] }}</b> <code>{{ $client['slug'] }}</code>
                                @if (!empty($client['enabled']))
                                    <span class="tomyum-panel__pill">enabled</span>
                                @else
                                    <span class="tomyum-panel__pill tomyum-panel__pill--bad">disabled</span>
                                @endif
                                <span class="tomyum-panel__hint">&middot; {{ count($client['version_hashes'] ?? []) }} build hash(es)</span>
                                @if (!empty($client['note']))
                                    <span class="tomyum-panel__hint">&middot; {{ $client['note'] }}</span>
                                @endif
                            </div>
                            <div class="tomyum-panel__row" style="gap: 6px">
                                <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                    @csrf
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                        {{ !empty($client['enabled']) ? 'Disable' : 'Enable' }}
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" onsubmit="return confirm('Remove partner client {{ $client['name'] }}?')">
                                    @csrf
                                    <input type="hidden" name="action" value="remove">
                                    <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary tomyum-panel__danger-text" type="submit">Remove</button>
                                </form>
                            </div>
                        </div>
                        <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" class="tomyum-panel__row" style="margin-top: 8px; align-items: flex-end">
                            @csrf
                            <input type="hidden" name="action" value="update_hashes">
                            <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                            <label class="input-container tomyum-panel__field" style="flex: 2 1 360px">
                                <span class="input-container__label">Allowed osu.Game.dll MD5 version_hashes (comma-separated 32-hex)</span>
                                <input class="input-text" type="text" name="version_hashes" value="{{ $clientHashes }}" placeholder="e.g. 0123456789abcdef0123456789abcdef">
                            </label>
                            <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                <i class="fas fa-save"></i>Save hashes
                            </button>
                        </form>
                    </div>
                @endforeach
            @endif

            <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" class="tomyum-panel__row" style="margin-top: 12px; align-items: flex-end; flex-wrap: wrap">
                @csrf
                <input type="hidden" name="action" value="add">
                <label class="input-container tomyum-panel__field">
                    <span class="input-container__label">Client name</span>
                    <input class="input-text" type="text" name="name" placeholder="Morasooma" maxlength="64" required>
                </label>
                <label class="input-container tomyum-panel__field">
                    <span class="input-container__label">Slug</span>
                    <input class="input-text" type="text" name="slug" placeholder="morasooma" maxlength="32" required>
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 2 1 260px">
                    <span class="input-container__label">osu.Game.dll MD5 version_hashes (optional)</span>
                    <input class="input-text" type="text" name="version_hashes" placeholder="32-hex MD5s, comma-separated">
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 1 1 200px">
                    <span class="input-container__label">Notes / limitations</span>
                    <input class="input-text" type="text" name="note" maxlength="200">
                </label>
                <label class="tomyum-panel__field"><input type="checkbox" name="enabled" value="1" checked> Enabled</label>
                <div><button class="btn-osu-big btn-osu-big--rounded-thin" type="submit"><i class="fas fa-plus"></i> Add partner client</button></div>
            </form>
        </div>

        @if (count($rows) === 0)
            <div class="tomyum-panel__card">
                <p class="tomyum-panel__empty">No client unlock requests in this tab.</p>
            </div>
        @endif

        @foreach ($rows as $row)
            @php
                $osu = $row->connections['osu_bancho'] ?? ['linked' => false];
                $discord = $row->connections['discord'] ?? ['linked' => false];
            @endphp
            <div class="tomyum-panel__card">
                <div class="tomyum-panel__card-head">
                    <h2>
                        <a href="{{ route('panel.admin.users.show', ['user' => $row->user_id]) }}">{{ $row->username ?? 'User #'.$row->user_id }}</a>
                        <span class="tomyum-panel__muted">#{{ $row->user_id }}</span>
                        &middot;
                        <span class="tomyum-panel__badge">{{ $row->client_name }}</span>
                        @if ($row->status === 'approved')
                            <span class="tomyum-panel__pill">unlocked</span>
                        @elseif ($row->status === 'pending')
                            <span class="tomyum-panel__badge">PENDING</span>
                        @else
                            <span class="tomyum-panel__pill tomyum-panel__pill--bad">{{ App\Libraries\TomYumClientUnlock::STATUSES[$row->status] ?? $row->status }}</span>
                        @endif
                    </h2>
                    <div class="tomyum-panel__row" style="gap: 8px">
                        <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('users.show', ['user' => $row->user_id]) }}">
                            <i class="fas fa-user"></i>Profile
                        </a>
                        <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('panel.admin.users.show', ['user' => $row->user_id]) }}">
                            <i class="fas fa-user-shield"></i>Admin account
                        </a>
                    </div>
                </div>

                <p class="tomyum-panel__hint">
                    @if (!empty($row->whitelisted))
                        <span class="tomyum-panel__pill">Server whitelisted</span> &middot;
                    @endif
                    <b>osu.ppy.sh:</b>
                    @if (!empty($osu['linked']))
                        <a href="https://osu.ppy.sh/users/{{ $osu['id'] }}" target="_blank" rel="nofollow noopener">{{ $osu['name'] ?? $osu['id'] }}</a>
                        @if (isset($osu['age_months']) && is_int($osu['age_months']))
                            <span>({{ $osu['age_months'] }}m old)</span>
                        @endif
                        @if (!empty($osu['restricted']) || !empty($osu['restricted_recently']))
                            <span style="color: hsl(var(--hsl-red-1))">(restricted!)</span>
                        @elseif (isset($osu['age_months']) && is_int($osu['age_months']) && $osu['age_months'] < App\Libraries\TomYumClientUnlock::MIN_OSU_ACCOUNT_MONTHS)
                            <span style="color: hsl(var(--hsl-orange-1))">(&lt; {{ App\Libraries\TomYumClientUnlock::MIN_OSU_ACCOUNT_MONTHS }}m old)</span>
                        @endif
                    @else
                        <span style="color: hsl(var(--hsl-red-1))">unlinked</span>
                    @endif
                    &middot;
                    <b>Discord:</b>
                    @if (!empty($discord['linked']))
                        {{ $discord['name'] ?? $discord['id'] }}
                    @else
                        <span style="color: hsl(var(--hsl-red-1))">unlinked</span>
                    @endif
                    &middot;
                    Updated {{ $row->updated_at }} UTC
                    @if (!empty($row->reviewer_username))
                        &middot; Last reviewed by {{ $row->reviewer_username }}
                    @endif
                </p>

                @if (!empty($row->reason))
                    <p><b>Player note:</b> {{ $row->reason }}</p>
                @endif

                <form method="POST" action="{{ route('panel.admin.client-unlocks.update', ['user' => $row->user_id]) }}" class="tomyum-panel__row" style="margin-top: 10px; align-items: flex-end">
                    @csrf
                    <input type="hidden" name="return_filter" value="{{ $filter }}">
                    <label class="input-container tomyum-panel__field" style="flex: 1 1 280px">
                        <span class="input-container__label">Staff note (shown to player)</span>
                        <input class="input-text" type="text" name="staff_note" value="{{ $row->staff_note ?? '' }}" placeholder="Optional note / liveplay reason…" maxlength="1500">
                    </label>
                    <button class="btn-osu-big btn-osu-big--rounded-small" type="submit" name="status" value="approved">
                        <i class="fas fa-check"></i>Approve unlock
                    </button>
                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit" name="status" value="liveplay_required">
                        <i class="fas fa-video"></i>Require liveplay
                    </button>
                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary tomyum-panel__danger-text" type="submit" name="status" value="revoked">
                        <i class="fas fa-lock"></i>Revoke / Reject
                    </button>
                </form>
            </div>
        @endforeach
    </div>
@endsection
