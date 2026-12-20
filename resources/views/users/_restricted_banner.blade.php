{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
@if (auth()->check() && (App\Http\Controllers\Panel\Controller::canUseAdmin(auth()->user()) || App\Http\Controllers\Panel\Controller::canUseGmt(auth()->user())) && $user->isRestricted())
    @php
        $staffLinks = [];
        if (App\Http\Controllers\Panel\Controller::canUseAdmin(auth()->user())) {
            $staffLinks[] = link_to(route('panel.admin.users.show', ['user' => $user->getKey()]), 'Open in Admin panel');
        }
        if (App\Http\Controllers\Panel\Controller::canUseGmt(auth()->user())) {
            $staffLinks[] = link_to(route('panel.gmt.users.show', ['user' => $user->getKey()]), 'Open in GMT panel');
        }
    @endphp
    @include('objects._notification_banner', [
        'type' => 'warning',
        'title' => osu_trans('admin.users.restricted_banner.title'),
        'message' => e(osu_trans('admin.users.restricted_banner.message')).' · '.implode(' · ', $staffLinks),
    ])
@endif
{{-- TomYum: on their own profile, a restricted player sees when they can appeal (TomYumAppeals). --}}
@if (auth()->check() && auth()->id() === $user->getKey() && $user->isRestricted())
    @php
        $tomyumAppealAfter = App\Libraries\TomYumAppeals::appealAfter($user);
        $tomyumOpenAppeal = App\Libraries\TomYumAppeals::openAppeal($user);
    @endphp
    @if ($tomyumAppealAfter !== null)
        @include('objects._notification_banner', [
            'type' => 'info',
            'label' => 'appeal',
            'title' => $tomyumOpenAppeal !== null
                ? 'Your appeal is waiting for an answer'
                : ($tomyumAppealAfter->isFuture() ? 'You can appeal from '.$tomyumAppealAfter->format('j F Y') : 'You can appeal now'),
            'message' => $tomyumOpenAppeal !== null
                ? e("We'll reply by email (ticket #{$tomyumOpenAppeal->id}).")
                : ($tomyumAppealAfter->isFuture()
                    ? e('Your appeal cooldown ends then. ').link_to(route('legal', ['locale' => app()->getLocale(), 'path' => 'Restrictions']), 'How appeals work')
                    : link_to(route('tomyum-appeal.show'), 'Send your appeal')),
        ])
    @endif
@endif
