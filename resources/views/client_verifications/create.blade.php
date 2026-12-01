{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
@php
    $user = auth()->user();
    // TomYum: opened without the game's client hash and no device is waiting for this account.
    $nothingPending ??= false;
@endphp

@extends('master', [
    'blank' => true,
])

@section('content')
    <div class="dialog-form">
        <div class="dialog-form__dialog">
            <div
                class="dialog-form__row dialog-form__row--header"
                style="background-image: url('{{ $user->cover()->url() }}')"
            >
                <div class="dialog-form__header-overlay"></div>
                <a
                    class="dialog-form__user-header"
                    href="{{ route('users.show', ['user' => $user->getKey()]) }}"
                >
                    <div class="dialog-form__user-avatar">
                        <div
                            class="avatar avatar--full-circle"
                            style="background-image: url('{{ $user->user_avatar }}')"
                        ></div>
                    </div>

                    {{ $user->username }}
                </a>
            </div>

            <div class="dialog-form__row dialog-form__row--title">
                <div class="dialog-form__logo"></div>
                <h1 class="dialog-form__title">{{ osu_trans('client_verifications.create.title') }}</h1>
            </div>

            <div class="dialog-form__row dialog-form__row--label">
                @if ($nothingPending)
                    {{-- TomYum: /p/verify opened by hand (or by a build that doesn't send its device), with nothing to confirm. --}}
                    <p class="dialog-form__client-request">
                        There's no device waiting to be confirmed for <strong>{{ $user->username }}</strong>.
                        Log in from the game on the new device first, then come back to this page.
                    </p>
                @elseif ($wrongAccount !== null)
                    {{-- TomYum: the game is logging in another account than the one signed in here. --}}
                    <p class="dialog-form__client-request">
                        osu! is waiting to confirm this device for <strong>{{ $wrongAccount }}</strong>'s account, but you're
                        signed in here as <strong>{{ $user->username }}</strong>. Sign out, then sign in as
                        <strong>{{ $wrongAccount }}</strong> to confirm it.
                    </p>
                @else
                    <p class="dialog-form__client-request">
                        {{ osu_trans('client_verifications.create.confirm') }}
                    </p>
                @endif
            </div>

            <div class="dialog-form__row dialog-form__row--wrong-user">
                {!! osu_trans('common.wrong_user._', [
                    'user' => e($user->username),
                    'logout_link' => link_to(
                        route('logout'),
                        osu_trans('common.wrong_user.logout_link'),
                        [
                            'class' => 'dialog-form__extra-link',
                            'data-confirm' => osu_trans('users.logout_confirm'),
                            'data-method' => 'DELETE',
                            'data-reload-on-success' => '1',
                            'data-remote' => '1',
                        ]
                    ),
                ]) !!}
            </div>

            <div class="dialog-form__row dialog-form__row--buttons">
                @if ($wrongAccount === null && !$nothingPending)
                    <form
                        action="{{ route('client-verifications.store') }}"
                        data-remote
                        method="POST"
                    >
                        @csrf
                        <input type="hidden" name="ch" value="{{ $hash }}" />
                        <input type="hidden" name="u" value="{{ $expected }}" />

                        {{-- TomYum: worded as on the game server ("confirm this device for your account"), not "verify". --}}
                        <button class="dialog-form__button" data-disable-with="{{ osu_trans('client_verifications.create.button_busy') }}">
                            {{ osu_trans('client_verifications.create.button') }}
                        </button>
                    </form>
                @endif

                <a
                    href="{{ route('home') }}"
                    class="dialog-form__button dialog-form__button--cancel"
                >
                    {{ osu_trans('common.buttons.cancel') }}
                </a>
            </div>
        </div>
    </div>
@endsection
