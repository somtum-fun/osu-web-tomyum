<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Libraries\TomYumClientUnlock;
use Auth;
use Request;

/**
 * TomYum: player-facing "Bootloader Unlock" page (/home/account/client-unlock) for requesting ranked
 * custom osu!lazer client access under strict identity and liveplay rules.
 */
class ClientUnlockController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('verify-user');
    }

    public function show()
    {
        $user = Auth::user();
        $eligibility = TomYumClientUnlock::eligibility($user);

        return ext_view('accounts.client_unlock', [
            'user' => $user,
            'requestRow' => TomYumClientUnlock::forUser($user),
            'eligibility' => $eligibility,
            'approvedClients' => TomYumClientUnlock::approvedClients(),
            'choices' => TomYumClientUnlock::CLIENT_CHOICES,
        ]);
    }

    public function store()
    {
        $user = Auth::user();
        if (!Request::boolean('accept_rules')) {
            return $this->back('error', 'Please read and accept all custom-client risk and liveplay terms first.');
        }

        $choice = trim((string) Request::input('client_choice'));
        $customName = trim((string) Request::input('custom_client_name'));
        $clientName = ($choice === 'Other' && $customName !== '') ? $customName : ($choice !== '' ? $choice : $customName);
        if ($clientName === '' || mb_strlen($clientName) > 64) {
            return $this->back('error', 'Choose or enter the osu!lazer client you want to request (up to 64 characters).');
        }

        $reason = trim((string) Request::input('reason'));
        $error = TomYumClientUnlock::submitRequest($user, $clientName, $reason);

        return $error === null
            ? $this->back('success', 'Your custom-client unlock request has been submitted for staff review.')
            : $this->back('error', $error);
    }

    public function destroy()
    {
        $user = Auth::user();
        $row = TomYumClientUnlock::forUser($user);
        if ($row !== null && $row->status === TomYumClientUnlock::STATUS_LIVEPLAY) {
            return $this->back('error', 'A pending liveplay requirement can only be cleared by staff.');
        }

        TomYumClientUnlock::cancelOrRelock($user);

        return $this->back('success', 'Custom-client access has been locked back to the server\'s official client only.');
    }

    private function back(string $type, string $message)
    {
        return redirect(route('account.client-unlock.show'))->with('client_unlock_status', ['type' => $type, 'message' => $message]);
    }
}
