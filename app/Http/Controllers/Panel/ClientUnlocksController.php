<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers\Panel;

use App\Libraries\TomYumClientUnlock;
use App\Models\User;
use Auth;
use Request;

/**
 * Admin panel: review player "Bootloader Unlock" third-party client requests and manage approved partner clients.
 */
class ClientUnlocksController extends Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->middleware(function ($request, $next) {
            $this->ensure(static::canUseAdmin(Auth::user()));

            return $next($request);
        });
    }

    public function index()
    {
        $filter = (string) Request::input('status', TomYumClientUnlock::STATUS_PENDING);
        if ($filter !== 'all' && !array_key_exists($filter, TomYumClientUnlock::STATUSES)) {
            $filter = TomYumClientUnlock::STATUS_PENDING;
        }

        $listing = TomYumClientUnlock::listForAdmin($filter);

        return ext_view('panel.admin.client_unlocks', [
            'filter' => $filter,
            'counts' => $listing['counts'],
            'rows' => $listing['rows'],
            'approvedClients' => TomYumClientUnlock::approvedClients(),
        ]);
    }

    public function grant()
    {
        $rawTarget = trim((string) Request::input('target'));
        if ($rawTarget === '') {
            return $this->back('error', 'Enter a username or numeric user ID.');
        }

        $target = ctype_digit($rawTarget)
            ? User::find((int) $rawTarget)
            : User::whereRaw('LOWER(username) = ?', [mb_strtolower($rawTarget)])->first();
        if ($target === null) {
            return $this->back('error', "No player found matching '{$rawTarget}'.");
        }

        return $this->update((int) $target->getKey());
    }

    public function update($userId)
    {
        $target = User::find((int) $userId);
        if ($target === null) {
            return $this->back('error', 'That player could not be found.');
        }

        $status = (string) Request::input('status');
        if (!array_key_exists($status, TomYumClientUnlock::STATUSES)) {
            return $this->back('error', 'Invalid unlock status.');
        }

        $note = trim((string) Request::input('staff_note'));
        $clientName = trim((string) Request::input('client_name'));

        TomYumClientUnlock::setStatus(
            (int) $target->getKey(),
            $status,
            (int) Auth::id(),
            $note === '' ? null : $note,
            $clientName === '' ? null : $clientName,
        );

        $label = TomYumClientUnlock::STATUSES[$status];
        $this->staffLog('user.client_unlock', (int) $target->getKey(), "Set custom-client unlock to {$status} ({$label})".($note !== '' ? ": {$note}" : '.'));

        $redirectTo = Request::input('from') === 'user'
            ? route('panel.admin.users.show', ['user' => $target->getKey()])
            : route('panel.admin.client-unlocks.index', ['status' => Request::input('return_filter', $status)]);

        return redirect($redirectTo)->with('panel_status', [
            'type' => 'success',
            'message' => "Updated {$target->username}'s client unlock status to {$label}.",
            'link' => null,
        ]);
    }

    public function saveClients()
    {
        $action = (string) Request::input('action', 'add');
        $clients = TomYumClientUnlock::approvedClients();

        if ($action === 'remove') {
            $slug = trim((string) Request::input('slug'));
            $clients = array_values(array_filter($clients, fn ($c) => ($c['slug'] ?? '') !== $slug));
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Removed partner client {$slug}.");

            return $this->back('success', "Removed {$slug} from partner clients.");
        }

        if ($action === 'toggle') {
            $slug = trim((string) Request::input('slug'));
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    $client['enabled'] = empty($client['enabled']);
                    break;
                }
            }
            unset($client);
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Toggled partner client {$slug}.");

            return $this->back('success', "Updated {$slug}.");
        }

        if ($action === 'update_hashes') {
            $slug = trim((string) Request::input('slug'));
            $hashes = TomYumClientUnlock::normalizeVersionHashes(Request::input('version_hashes'));
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    $client['version_hashes'] = $hashes;
                    if (Request::has('note')) {
                        $client['note'] = mb_substr(trim((string) Request::input('note')), 0, 200);
                    }
                    break;
                }
            }
            unset($client);
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Updated version_hashes for partner client {$slug} (".count($hashes).' hashes).');

            return $this->back('success', 'Saved '.count($hashes)." version hash(es) for {$slug}.");
        }

        $name = trim((string) Request::input('name'));
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string) Request::input('slug'))) ?? '');
        $note = trim((string) Request::input('note'));
        $hashes = TomYumClientUnlock::normalizeVersionHashes(Request::input('version_hashes'));
        if ($name === '' || $slug === '') {
            return $this->back('error', 'Enter both a client name and a short slug (a-z, 0-9, -, _).');
        }

        foreach ($clients as $existing) {
            if (($existing['slug'] ?? '') === $slug) {
                return $this->back('error', "Partner client slug '{$slug}' already exists.");
            }
        }

        $clients[] = [
            'name' => mb_substr($name, 0, 64),
            'slug' => mb_substr($slug, 0, 32),
            'enabled' => Request::boolean('enabled', true),
            'note' => mb_substr($note, 0, 200),
            'version_hashes' => $hashes,
        ];
        TomYumClientUnlock::saveApprovedClients($clients);
        $this->staffLog('site.client_unlocks', null, "Added partner client {$name} ({$slug}).");

        return $this->back('success', "Added partner client {$name} ({$slug}).");
    }

    private function back(string $type, string $message)
    {
        return redirect(route('panel.admin.client-unlocks.index'))->with('panel_status', ['type' => $type, 'message' => $message, 'link' => null]);
    }
}
