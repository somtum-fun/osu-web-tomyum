<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers\Panel;

use App\Exceptions\ChangeUsernameException;
use App\Libraries\TomYumAccount;
use App\Libraries\TomYumCountryStats;
use App\Libraries\User\AvatarHelper;
use App\Libraries\User\PasswordHelper;
use App\Models\Beatmap;
use App\Models\Country;
use App\Models\Group;
use App\Models\Rank;
use App\Models\User;
use App\Models\UserAccountHistory;
use App\Models\UsernameChangeHistory;
use App\Models\UserStatistics;
use App\Transformers\UserCompactTransformer;
use Auth;
use Carbon\Carbon;
use DB;
use Illuminate\Support\Str;
use Request;

/**
 * Admin panel: server dashboard, and editing any account (name, email, country, password,
 * groups, supporter, deletion). Changes reach the game right away through TomYum and are logged.
 */
class AdminController extends Controller
{
    /** Groups that aren't assigned by hand. */
    private const UNASSIGNABLE_GROUPS = ['default', 'bot'];

    // TomYum: groups that come with a title (see groupTitle): identifier => the title.
    public const GROUP_TITLES = ['tc' => 'Tournament Committee', 'medal' => 'Medal Team', 'featured_artist' => 'Featured Artist'];

    private const PLAYMODES = ['osu' => 'osu!', 'taiko' => 'osu!taiko', 'fruits' => 'osu!catch', 'mania' => 'osu!mania'];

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
        $stats = $this->tomyum()->get('/stats');
        $online = $this->tomyum()->get('/online');
        $log = $this->tomyum()->get('/log', ['limit' => 30]);
        $entries = $log->successful() ? $log->json() : [];

        return ext_view('panel.admin.index', [
            'server' => $stats->successful() ? $stats->json() : null,
            'online' => $online->successful() ? $online->json() : [],
            'counts' => [
                'Players' => User::where('user_type', '<>', 1)->count(),
                'Restricted' => User::where('user_warnings', '>', 0)->count(),
                'Scores (24h)' => DB::table('scores')->where('ended_at', '>=', Carbon::now()->subDay())->count(),
                'Beatmap sets' => DB::table('osu_beatmapsets')->whereNull('deleted_at')->count(),
            ],
            'entries' => $entries,
            'actors' => BnController::actorNames($entries),
            'charts' => [
                'online' => \App\Libraries\TomYumCharts::onlineToday(),
                'scores' => \App\Libraries\TomYumCharts::scoresPerDay(),
                'signups' => \App\Libraries\TomYumCharts::signupsPerDay(),
            ],
            'maintenance' => \App\Libraries\TomYumMaintenance::status(),
            'ppCap' => static::ppCapSettings(),
            'tumthai' => static::tumthaiSettings(),
            'developmentBanner' => [
                'enabled' => \App\Libraries\TomYumSiteSettings::developmentBannerEnabled(),
                'message' => \App\Libraries\TomYumSiteSettings::developmentBannerMessage(),
            ],
            'banchoWelcome' => [
                'enabled' => \App\Libraries\TomYumSiteSettings::banchoWelcomeEnabled(),
                'message' => \App\Libraries\TomYumSiteSettings::banchoWelcomeMessage(),
            ],
        ]);
    }

    /** TumThai (lazer) version gating: the current settings. */
    public static function tumthaiSettings(): array
    {
        return [
            'min' => \App\Libraries\TomYumLazerVersions::minVersion(),
            'whitelist' => \App\Libraries\TomYumLazerVersions::whitelist(),
            'allowLocal' => \App\Libraries\TomYumLazerVersions::allowLocalBuild(),
            'unrestricted' => \App\Libraries\TomYumLazerVersions::unrestricted(),
        ];
    }

    /**
     * TomYum: whichever TumThai (lazer) builds are allowed to connect, by API version (YYYYMMDD). A
     * minimum, or an exact whitelist, or both left blank for no limit. 0 means a local build.
     */
    public function tumthai()
    {
        $min = Request::input('min');
        $min = $min === null || trim($min) === '' ? '0' : (ctype_digit(trim($min)) ? trim($min) : null);
        if ($min === null) {
            return $this->backToIndex('error', 'Minimum must be a YYYYMMDD number, or blank.');
        }

        $whitelistRaw = trim((string) Request::input('whitelist', ''));
        $whitelist = [];
        foreach (preg_split('/[\s,]+/', $whitelistRaw) ?: [] as $part) {
            if ($part === '') continue;
            if (!ctype_digit($part)) {
                return $this->backToIndex('error', 'Whitelist takes YYYYMMDD numbers, one or more (comma or space separated).');
            }
            $whitelist[] = $part;
        }

        \App\Libraries\TomYumSiteSettings::set('tumthai_min_api_version', $min);
        \App\Libraries\TomYumSiteSettings::set('tumthai_whitelist', $whitelist === [] ? null : implode(',', $whitelist));
        \App\Libraries\TomYumSiteSettings::set('tumthai_allow_zero', Request::boolean('allow_local') ? '1' : '0');

        $parts = [];
        $parts[] = $min === '0' ? 'no minimum' : "min {$min}";
        $parts[] = $whitelist === [] ? 'no whitelist' : 'whitelist '.implode(',', $whitelist);
        $parts[] = Request::boolean('allow_local') ? 'local allowed' : 'local blocked';
        $this->staffLog('site.tumthai_versions', null, 'TumThai versions: '.implode(', ', $parts).'.');

        $unrestricted = $min === '0' && $whitelist === [];

        return $this->backToIndex('success', $unrestricted ? 'TumThai versions: no limit.' : 'TumThai versions updated.');
    }

    /** The development banner at the bottom of every page: on or off, and its message (markdown). */
    public function developmentBanner()
    {
        $enabled = Request::boolean('enabled');
        $message = trim(Request::input('message') ?? '');
        \App\Libraries\TomYumSiteSettings::set('development_banner_enabled', $enabled ? '1' : '0');
        \App\Libraries\TomYumSiteSettings::set('development_banner_message', $message === '' ? null : mb_substr($message, 0, 500));
        $this->staffLog('site.development_banner', null, ($enabled ? 'Development banner on' : 'Development banner off').($message === '' ? '.' : ": {$message}"));

        return $this->backToIndex('success', $enabled ? 'The development banner is on.' : 'The development banner is off.');
    }

    /**
     * TomYum: the pp cap's modes (setting name after ppcap_ => label) and defaults, the same as the game
     * server's (PpCapSettings): a passed play over its mode's cap restricts the player unless whitelisted.
     */
    public const PP_CAP_MODES = [
        'osu' => ['Standard', 1500],
        'taiko' => ['Taiko', 1500],
        'catch' => ['Catch', 1500],
        'mania' => ['Mania', 1500],
        'relax' => ['Relax (every mode)', 2500],
        'autopilot' => ['Autopilot', 2500],
    ];

    /** The pp cap as set (or its defaults): ['enabled' => bool, 'caps' => [mode => pp]]. */
    public static function ppCapSettings(): array
    {
        $caps = [];
        foreach (static::PP_CAP_MODES as $mode => [, $default]) {
            $value = \App\Libraries\TomYumSiteSettings::get("ppcap_{$mode}");
            $caps[$mode] = is_numeric($value) ? (float) $value : $default;
        }

        return ['enabled' => \App\Libraries\TomYumSiteSettings::get('ppcap_enabled') !== '0', 'caps' => $caps];
    }

    /** TomYum: the pp cap on or off, and each mode's cap (0: no cap); the game server reads them within a minute. */
    public function ppCap()
    {
        $enabled = Request::boolean('enabled');
        \App\Libraries\TomYumSiteSettings::set('ppcap_enabled', $enabled ? '1' : '0');
        $parts = [];
        foreach (static::PP_CAP_MODES as $mode => [$label]) {
            $value = Request::input("cap_{$mode}");
            if (is_numeric($value) && (float) $value >= 0) {
                \App\Libraries\TomYumSiteSettings::set("ppcap_{$mode}", (string) (float) $value);
                $parts[] = "{$label} ".((float) $value > 0 ? ((float) $value).'pp' : 'no cap');
            }
        }
        $this->staffLog('site.pp_cap', null, ($enabled ? 'pp cap on' : 'pp cap off').($parts === [] ? '.' : ': '.implode(', ', $parts).'.'));

        return $this->backToIndex('success', $enabled ? 'The pp cap is on.' : 'The pp cap is off.');
    }

    /** The notice osu! (stable) shows at login: on or off, and its text ({username} is the player's name). */
    public function banchoWelcome()
    {
        $enabled = Request::boolean('enabled');
        $message = trim(Request::input('message') ?? '');
        \App\Libraries\TomYumSiteSettings::set('bancho_welcome_enabled', $enabled ? '1' : '0');
        \App\Libraries\TomYumSiteSettings::set('bancho_welcome_message', $message === '' ? null : mb_substr($message, 0, 500));
        $this->staffLog('site.bancho_welcome', null, ($enabled ? 'In-game welcome on' : 'In-game welcome off').($message === '' ? '.' : ": {$message}"));

        return $this->backToIndex('success', ($enabled ? 'The in-game welcome is on.' : 'The in-game welcome is off.').' Logins use it within a minute.');
    }

    /** Maintenance mode on (a message, a countdown) or off: only staff can log in while it's on. */
    public function maintenance()
    {
        $enable = Request::input('action') === 'start';
        $message = trim(Request::input('message') ?? '');
        $delay = (int) Request::input('delay', 0);
        $response = $this->tomyum()->post('/maintenance', [
            'enabled' => $enable,
            'message' => $message === '' ? null : mb_substr($message, 0, 500),
            'delaySeconds' => max(0, min($delay, 86400)),
        ]);
        \App\Libraries\TomYumMaintenance::forget();
        if (!$response->successful()) {
            return $this->backToIndex('error', "The game server couldn't be reached (HTTP {$response->status()}).");
        }

        $summary = $enable
            ? 'Started maintenance'.($delay > 0 ? ' in '.intdiv($delay, 60).' min' : '').($message === '' ? '.' : ": {$message}")
            : 'Ended maintenance.';
        $this->staffLog($enable ? 'server.maintenance_on' : 'server.maintenance_off', null, $summary);

        return $this->backToIndex('success', $enable
            ? 'Maintenance is on: players were told, and only staff can log in'.($delay > 0 ? ' once the countdown ends' : '').'.'
            : 'Maintenance is over: players are let back in as their game reconnects.');
    }

    /** An in-game alert to everyone online (and a BanchoBot message to lazer players). */
    public function alert()
    {
        $message = trim(Request::input('message') ?? '');
        if ($message === '') {
            return $this->backToIndex('error', 'Write a message.');
        }
        $response = $this->tomyum()->post('/alert', ['message' => mb_substr($message, 0, 500), 'lazer' => Request::boolean('lazer')]);
        if (!$response->successful()) {
            return $this->backToIndex('error', "The game server couldn't be reached (HTTP {$response->status()}).");
        }
        $this->staffLog('server.alert', null, "Alert: {$message}");

        return $this->backToIndex('success', 'Alert sent to '.($response->json('reached') ?? 0).' player(s).');
    }

    private function backToIndex(string $type, string $message)
    {
        return redirect(route('panel.admin.index'))->with('panel_status', ['type' => $type, 'message' => $message, 'link' => null]);
    }

    /** The kinds of staff action the log can show alone (TomYum's log takes a prefix ending in "."). */
    public const LOG_KINDS = [
        '' => 'Everything',
        'user.' => 'Players (moderation)',
        'score.' => 'Scores',
        'admin.' => 'Accounts',
        'report.' => 'Reports',
        'beatmapset.' => 'Beatmaps',
        'title.' => 'Titles',
        'tournament.' => 'Tournaments',
        'asset.' => 'Assets',
        'news.' => 'News',
        'site.' => 'Site settings',
        'menu_banner.' => 'Menu banners',
        'medal.' => 'Custom medals',
    ];

    /** The whole staff log: by kind, about a player, by a staff member, 50 at a time (older with "before"). */
    public function staffLogPage()
    {
        $kind = (string) Request::input('kind');
        $kind = isset(static::LOG_KINDS[$kind]) ? $kind : '';
        $find = fn (string $field) => presence(trim((string) Request::input($field)));
        $lookup = fn (?string $name) => $name === null ? null : (ctype_digit($name) ? User::find((int) $name) : User::lookupWithHistory($name, 'username'));

        $playerName = $find('player');
        $staffName = $find('staff');
        $player = $lookup($playerName);
        $staff = $lookup($staffName);
        $problem = match (true) {
            $playerName !== null && $player === null => "There's no player called \"{$playerName}\".",
            $staffName !== null && $staff === null => "There's no staff member called \"{$staffName}\".",
            default => null,
        };

        $entries = [];
        if ($problem === null) {
            $response = $this->tomyum()->get('/log', array_filter([
                'action' => $kind,
                'targetId' => $player?->getKey(),
                'actorId' => $staff?->getKey(),
                'before' => get_int(Request::input('before')),
                'limit' => 50,
            ], fn ($value) => $value !== null && $value !== ''));
            $entries = $response->successful() ? $response->json() : [];
            $problem = $response->successful() ? null : 'The game server didn\'t answer.';
        }

        return ext_view('panel.admin.log', [
            'kind' => $kind,
            'playerName' => $playerName,
            'staffName' => $staffName,
            'entries' => $entries,
            'problem' => $problem,
            'actors' => BnController::actorNames($entries),
            'targets' => GmtController::userNames(array_column($entries, 'targetId')),
            // the next page: entries older than the last one shown (only when this one was full)
            'olderThan' => count($entries) === 50 ? end($entries)['id'] ?? null : null,
        ]);
    }

    public function users()
    {
        $query = trim(Request::input('q') ?? '');
        $users = collect();
        if ($query !== '') {
            $exact = ctype_digit($query) ? User::find((int) $query) : User::lookup($query, 'username');
            if ($exact !== null) {
                return redirect(route('panel.admin.users.show', ['user' => $exact->getKey()]));
            }
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%';
            $users = User::where('username', 'like', $like)->orWhere('user_email', 'like', $like)->orderBy('username')->limit(50)->get();
        }

        return ext_view('panel.admin.users', ['query' => $query, 'users' => $users]);
    }

    public function show(string $user)
    {
        $target = User::findOrFail((int) $user);
        $log = $this->tomyum()->get('/log', ['targetId' => $target->getKey(), 'limit' => 50]);
        $entries = array_values(array_filter(
            $log->successful() ? $log->json() : [],
            fn ($entry) => !str_starts_with($entry['action'], 'beatmapset.'),
        ));

        $devices = $this->tomyum()->get("/users/{$target->getKey()}/devices");
        $links = $this->tomyum()->get("/users/{$target->getKey()}/links");
        $anticheat = $this->tomyum()->get('/log', ['targetId' => $target->getKey(), 'limit' => 200]);

        return ext_view('panel.admin.user', [
            'target' => $target,
            'isSelf' => $target->getKey() === Auth::user()->getKey(),
            // The header: osu-web's user card, and their main mode's numbers.
            'userCard' => json_item($target, new UserCompactTransformer(), UserCompactTransformer::CARD_INCLUDES),
            'stats' => $target->statistics($target->playmode ?? 'osu'),
            // Moderation (TomYum): flags, standing, devices, logins, links, anti-cheat, names.
            'flags' => TomYumAccount::flags($target->getKey()),
            'silencedUntil' => GmtController::silencedUntil($target),
            'silenceLengths' => GmtController::SILENCE_LENGTHS,
            'modes' => GmtController::MODES,
            'history' => $target->accountHistories()->with('actor')->orderByDesc('timestamp')->orderByDesc('ban_id')->limit(50)->get(),
            'devices' => $devices->successful() ? $devices->json() : null,
            'verifiedDevices' => DB::table('osu_user_security')->where('user_id', $target->getKey())->get()
                ->mapWithKeys(fn ($row) => [bin2hex($row->unique_md5) => (bool) $row->verified])->all(),
            'links' => $links->successful() ? $links->json() : null,
            'logins' => TomYumAccount::loginHistory($target->getKey(), 50),
            'lastDetection' => collect($anticheat->successful() ? $anticheat->json() : [])->first(fn ($entry) =>
                str_starts_with($entry['action'], 'anticheat.')
                || $entry['action'] === 'user.client_flags'
                || ($entry['action'] === 'user.restrict' && in_array($entry['result'] ?? null, ['circleguard', 'client flags'], true))),
            'usernames' => UsernameChangeHistory::where('user_id', $target->getKey())->orderByDesc('change_id')->limit(30)->get(),
            'groups' => Group::whereNotIn('identifier', static::UNASSIGNABLE_GROUPS)->orderByRaw('display_order IS NULL, display_order')->get(),
            'memberships' => $target->userGroups()->get()->keyBy('group_id'),
            'countries' => Country::orderBy('name')->pluck('name', 'acronym'),
            'playmodes' => static::PLAYMODES,
            'entries' => $entries,
            'actors' => BnController::actorNames($entries),
        ]);
    }

    public function profile(string $user)
    {
        $target = User::findOrFail((int) $user);
        $changes = [];

        $username = trim(Request::input('username') ?? '');
        if ($username !== '' && $username !== $target->username) {
            $old = $target->username;
            try {
                $target->changeUsername($username, 'admin');
            } catch (ChangeUsernameException $e) {
                return $this->back($target, 'error', 'Username not changed: '.implode(' ', $e->getErrors()->allMessages()));
            }
            $changes[] = "renamed {$old} → {$username}";
        }

        $email = trim(Request::input('email') ?? '');
        if ($email !== '' && $email !== $target->user_email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $this->back($target, 'error', 'That email address isn\'t valid.');
            }
            if (User::where('user_email', $email)->where('user_id', '<>', $target->getKey())->exists()) {
                return $this->back($target, 'error', 'Another account already uses that email.');
            }
            $target->update(['user_email' => $email]);
            $changes[] = 'email changed';
        }

        $country = strtoupper(trim(Request::input('country') ?? ''));
        if ($country !== '' && $country !== $target->country_acronym) {
            if (!Country::where('acronym', $country)->exists()) {
                return $this->back($target, 'error', 'Unknown country.');
            }
            $oldCountry = $target->country_acronym;
            $target->update(['country_acronym' => $country]);
            // Rankings filter on the copy of the country in each ruleset's stats row.
            foreach (array_keys(Beatmap::MODES) as $modeStr) {
                UserStatistics\Model::getClass($modeStr)::where('user_id', $target->getKey())->update(['country_acronym' => $country]);
            }
            TomYumCountryStats::recalculate($oldCountry);
            TomYumCountryStats::recalculate($country);
            $changes[] = "country → {$country}";
        }

        if (count($changes) === 0) {
            return $this->back($target, 'error', 'Nothing changed.');
        }

        return $this->done($target->fresh(), 'admin.profile', ucfirst(implode(', ', $changes)).'.');
    }

    public function password(string $user)
    {
        $target = User::findOrFail((int) $user);
        $password = Request::input('password') ?? '';
        if (strlen($password) < 8) {
            return $this->back($target, 'error', 'Passwords need at least 8 characters.');
        }

        // Same hash the website and the game check: bcrypt(md5(password)).
        $target->update(['user_password' => PasswordHelper::make($password)]);

        return $this->done($target, 'admin.password', "Set a new password for {$target->username}.", 'Password changed. Tell them the new one privately.');
    }

    /** Groups whose members nominate (and so need modes). */
    private const NOMINATOR_GROUPS = ['bng', 'bng_limited', 'nat'];

    public function groups(string $user)
    {
        $target = User::findOrFail((int) $user);
        $wanted = Request::input('groups') ?? [];
        $modes = Request::input('playmodes') ?? [];
        $added = [];
        $removed = [];
        $titleChanges = [];

        // Nominators nominate only in their modes (osu-web's nomination rules): without one they can't.
        foreach (static::NOMINATOR_GROUPS as $identifier) {
            $group = app('groups')->byIdentifier($identifier);
            if ($group?->has_playmodes && in_array($identifier, $wanted, true) && count(array_intersect(array_keys(static::PLAYMODES), $modes[$identifier] ?? [])) === 0) {
                return $this->back($target, 'error', "Pick at least one mode for {$group->group_name}: they can only nominate in their modes.");
            }
        }

        foreach (Group::whereNotIn('identifier', static::UNASSIGNABLE_GROUPS)->get() as $group) {
            $want = in_array($group->identifier, $wanted, true);
            $has = $target->findUserGroup($group) !== null;

            // An admin can't remove their own admin group (so there's always a way back in).
            if (!$want && $has && $group->identifier === 'admin' && $target->getKey() === Auth::user()->getKey()) {
                continue;
            }

            if ($want) {
                $playmodes = $group->has_playmodes ? array_values(array_intersect(array_keys(static::PLAYMODES), $modes[$group->identifier] ?? [])) : null;
                if (!$has || $group->has_playmodes) {
                    $target->addToGroup($group, $playmodes, Auth::user());
                    if (!$has) {
                        $added[] = $group->short_name;
                        $titleChanges[] = [$group, true];
                    }
                }
            } elseif ($has) {
                $target->removeFromGroup($group, Auth::user());
                $removed[] = $group->short_name;
                $titleChanges[] = [$group, false];
            }
        }

        // TomYum: their colour is their main group's: a staff group, not "default", once they have one.
        $this->mainGroup($target);
        foreach ($titleChanges as [$group, $isAdded]) {
            static::groupTitle($target, $group, $isAdded);
        }

        if (count($added) + count($removed) === 0) {
            return $this->done($target, 'admin.groups', "Updated {$target->username}'s group modes.", 'Groups saved.');
        }

        $summary = trim((count($added) > 0 ? 'added '.implode(', ', $added).' ' : '').(count($removed) > 0 ? 'removed '.implode(', ', $removed) : ''));

        return $this->done($target, 'admin.groups', "{$target->username}: {$summary}", 'Groups saved: '.$summary.'.');
    }

    /**
     * TomYum: a player's colour (profile title and name) is their main group's. Someone whose main
     * group is "default" (never set, or theirs was just taken away) gets their highest listed group
     * as it (the staff page's order); their title stays (osu-web's setDefaultGroup sets the group's).
     */
    public static function mainGroup(User $target): void
    {
        $target->refresh();
        $groups = app('groups');
        if ($target->group_id !== $groups->byIdentifier('default')?->getKey()) {
            return;
        }

        $main = Group::whereNotNull('display_order')
            ->whereNotIn('identifier', static::UNASSIGNABLE_GROUPS)
            ->orderBy('display_order')
            ->get()
            ->first(fn (Group $group) => $target->findUserGroup($group) !== null);
        if ($main === null) {
            return;
        }

        // The stored title (0 for none: the model reads 0 as no rank, which can't be written back).
        $title = (int) User::whereKey($target->getKey())->value('user_rank');
        $target->setDefaultGroup($main, Auth::user());
        User::whereKey($target->getKey())->update(['user_rank' => $title]);
        $target->refresh();
    }

    /**
     * TomYum: a group that comes with a title (the Tournament Committee's "Tournament Committee"):
     * given with the group when they have no title, taken with it when it's still theirs.
     */
    public static function groupTitle(User $target, Group $group, bool $added): void
    {
        $title = static::GROUP_TITLES[$group->identifier] ?? null;
        if ($title === null) {
            return;
        }

        $rank = Rank::where('rank_special', 1)->where('rank_title', $title)->first();
        if ($rank === null) {
            return;
        }

        $current = (int) User::whereKey($target->getKey())->value('user_rank');
        if ($added && $current === 0) {
            User::whereKey($target->getKey())->update(['user_rank' => $rank->getKey()]);
        } elseif (!$added && $current === $rank->getKey()) {
            User::whereKey($target->getKey())->update(['user_rank' => 0]);
        }
    }

    public function supporter(string $user)
    {
        $target = User::findOrFail((int) $user);

        if (Request::input('action') === 'remove') {
            $target->update(['osu_subscriber' => false, 'osu_subscriptionexpiry' => null]);

            return $this->done($target, 'admin.supporter', "Removed {$target->username}'s supporter.", 'Supporter removed (their supporter history is kept).');
        }

        $months = (int) Request::input('months');
        if ($months < 1 || $months > 120) {
            return $this->back($target, 'error', 'Give between 1 and 120 months.');
        }

        DB::transaction(function () use ($target, $months) {
            DB::table('osu_user_donations')->insert([
                'user_id' => $target->getKey(),
                'transaction_id' => 'panel-'.Str::uuid(),
                'target_user_id' => $target->getKey(),
                'length' => $months,
                'amount' => 0,
                'cancel' => 0,
            ]);
            $expiry = $target->osu_subscriptionexpiry !== null && $target->osu_subscriptionexpiry->isFuture()
                ? $target->osu_subscriptionexpiry
                : Carbon::now();
            $target->update(['osu_subscriber' => true, 'osu_subscriptionexpiry' => $expiry->copy()->addMonthsNoOverflow($months)]);
            $target->refreshSupportLength();
        });
        $target = $target->fresh();

        return $this->done($target, 'admin.supporter', "Gave {$target->username} {$months} month(s) of supporter.",
            "Added {$months} month(s): supporter until {$target->osu_subscriptionexpiry->toFormattedDateString()}, level {$target->supportLevel()}.");
    }

    public function delete(string $user)
    {
        $target = User::findOrFail((int) $user);
        if ($target->getKey() === Auth::user()->getKey() || $target->isAdmin()) {
            return $this->back($target, 'error', 'You can\'t delete your own account or another admin\'s.');
        }
        if (Request::input('confirm') !== $target->username) {
            return $this->back($target, 'error', 'Type the exact username to confirm.');
        }

        $old = $target->username;
        DB::transaction(function () use ($target) {
            foreach ($target->userGroups()->with('group')->get() as $membership) {
                if (!in_array($membership->group?->identifier, static::UNASSIGNABLE_GROUPS, true)) {
                    $target->removeFromGroup($membership->group, Auth::user());
                }
            }
            // osu-web treats DeletedUser_* as deleted; the banned account type keeps them out of the game
            // and the rankings. Deleted isn't restricted: their scores stay on beatmap leaderboards.
            $name = "DeletedUser_{$target->getKey()}";
            $target->update([
                'username' => $name,
                'username_clean' => strtolower($name),
                'user_email' => null,
                'user_type' => 1,
                'osu_subscriber' => false,
            ]);
        });

        TomYumCountryStats::recalculate($target->country_acronym);

        return $this->done($target->fresh(), 'admin.delete', "Deleted {$old}'s account.", "Deleted {$old}: renamed, banned from the game, removed from all groups. Their scores stay on beatmap leaderboards; they leave the rankings.");
    }

    /** Lock: no logins anywhere (website, lazer, stable) and signed out everywhere; unlock undoes it. */
    public function lock(string $user)
    {
        $target = User::findOrFail((int) $user);
        $reason = $this->reason();
        if (Request::input('action') === 'unlock') {
            TomYumAccount::setLocked($target, Auth::user(), null);
            $this->history($target, 'note', 'Account unlocked'.($reason === null ? '' : ": {$reason}"));

            return $this->done($target, 'user.unlock', "Unlocked {$target->username}".($reason === null ? '.' : ": {$reason}"), 'Unlocked: they can log in again.');
        }
        if ($target->getKey() === Auth::user()->getKey()) {
            return $this->back($target, 'error', 'You can\'t lock your own account.');
        }
        if ($reason === null) {
            return $this->back($target, 'error', 'Give a reason for the lock.');
        }

        TomYumAccount::setLocked($target, Auth::user(), $reason);
        $target->resetSessions();
        $this->disconnect($target, 'Your account was locked by staff.');
        $this->history($target, 'note', "Account locked: {$reason}");

        return $this->done($target, 'user.lock', "Locked {$target->username}: {$reason}", 'Locked: signed out everywhere, and no logins until unlocked.');
    }

    /** The anti-cheat whitelist: circleguard and the suspicious-play checks leave the player alone. */
    public function whitelist(string $user)
    {
        $target = User::findOrFail((int) $user);
        $reason = $this->reason();
        if (Request::input('action') === 'remove') {
            TomYumAccount::setWhitelisted($target, Auth::user(), null);

            return $this->done($target, 'user.whitelist_remove', "Took {$target->username} off the anti-cheat whitelist.", 'Off the whitelist: anti-cheat checks them again.');
        }
        if ($reason === null) {
            return $this->back($target, 'error', 'Give a reason for whitelisting.');
        }
        TomYumAccount::setWhitelisted($target, Auth::user(), $reason);

        return $this->done($target, 'user.whitelist', "Whitelisted {$target->username} (anti-cheat): {$reason}", 'Whitelisted: anti-cheat leaves their plays alone.');
    }

    /** Wipes the player's device verifications: every stable device has to be confirmed on the website again. */
    public function wipeDevices(string $user)
    {
        $target = User::findOrFail((int) $user);
        $reason = $this->reason() ?? 'Devices reset by staff';
        $count = DB::table('osu_user_security')->where('user_id', $target->getKey())->update(['verified' => 0]);
        $this->disconnect($target, 'Your devices were reset by staff: verify this one on the website to play.');

        return $this->done($target, 'user.hwid_wipe', "Reset {$target->username}'s {$count} device verification(s): {$reason}",
            "Reset {$count} device(s): their next stable login asks them to verify the device.");
    }

    /** A note in the account's standing history. */
    public function note(string $user)
    {
        $target = User::findOrFail((int) $user);
        $reason = $this->reason();
        if ($reason === null) {
            return $this->back($target, 'error', 'Write the note.');
        }
        $this->history($target, 'note', $reason);

        return $this->done($target, 'user.note', "Note on {$target->username}: {$reason}", 'Note added.');
    }

    /** Resets the avatar, profile banner or me! page, with a note and/or a silence if chosen. */
    public function reset(string $user)
    {
        $target = User::findOrFail((int) $user);
        $what = Request::input('what');
        $labels = ['avatar' => 'avatar', 'cover' => 'profile banner', 'page' => 'me! page'];
        if (!isset($labels[$what])) {
            return $this->back($target, 'error', 'Pick what to reset.');
        }
        $reason = $this->reason() ?? 'inappropriate content';

        match ($what) {
            'avatar' => AvatarHelper::set($target, null),
            'cover' => (function () use ($target) {
                $target->cover()->set(null, null);
                $target->customCover()->delete();
                $target->saveOrExplode();
            })(),
            'page' => $target->userPage === null ? null : $target->updatePage(''),
        };

        $tail = $this->warnAndSilence($target, "{$labels[$what]} reset", $reason);

        return $this->done($target, 'user.reset_'.$what, "Reset {$target->username}'s {$labels[$what]}: {$reason}{$tail}", ucfirst($labels[$what])." reset{$tail}.");
    }

    /**
     * The form's Warn (a note in their history) and Silence, for a reset or a rename by staff: what
     * was done, as " (warned, silenced for 1 day)" for the messages, or "".
     */
    private function warnAndSilence(User $target, string $what, string $reason): string
    {
        $extra = [];
        if (Request::boolean('warn')) {
            $this->history($target, 'note', "Warned: {$what} ({$reason})");
            $extra[] = 'warned';
        }
        $seconds = (int) Request::input('silence');
        if ($seconds > 0 && isset(GmtController::SILENCE_LENGTHS[$seconds])) {
            $this->history($target, 'silence', "{$what}: {$reason}", $seconds);
            $extra[] = 'silenced for '.GmtController::SILENCE_LENGTHS[$seconds];
        }

        return count($extra) > 0 ? ' ('.implode(', ', $extra).')' : '';
    }

    /**
     * Renames the player to a name staff pick (by default Player<id>), e.g. for an inappropriate one;
     * optionally warns and/or silences them. Doesn't count towards their own monthly renames.
     */
    public function usernameReset(string $user)
    {
        $target = User::findOrFail((int) $user);
        $name = trim(Request::input('username') ?? '');
        $name = $name === '' ? 'Player'.$target->getKey() : $name;
        if ($name === $target->username) {
            return $this->back($target, 'error', 'That is already their name.');
        }

        $old = $target->username;
        try {
            $target->changeUsername($name, 'admin');
        } catch (ChangeUsernameException $e) {
            return $this->back($target, 'error', 'Username not changed: '.implode(' ', $e->getErrors()->allMessages()));
        }
        $reason = $this->reason() ?? 'inappropriate username';
        $tail = $this->warnAndSilence($target, "username reset from {$old} to {$name}", $reason);

        return $this->done($target->fresh(), 'user.username_reset', "Reset {$old}'s name to {$name}: {$reason}{$tail}", "Renamed to {$name}{$tail}.");
    }

    /** Unlinks a connected profile (Discord, Last.fm). */
    public function unlink(string $user)
    {
        $target = User::findOrFail((int) $user);
        $service = Request::input('service');
        // Their osu! (osu.ppy.sh) account, linked in their settings: only kept on the website.
        if ($service === 'osu') {
            if (!\App\Libraries\TomYumConnections::status($target, false)['osu_bancho']['linked']) {
                return $this->back($target, 'error', 'They have no osu! account linked.');
            }
            \App\Libraries\TomYumConnections::unlink($target, 'osu_bancho');

            return $this->done($target, 'user.unlink_osu', "Unlinked {$target->username}'s osu! account.", 'osu! account unlinked.');
        }
        // A Discord link made in their settings is also kept on the website: forget it there too.
        if ($service === 'discord') {
            \Illuminate\Support\Facades\DB::table('tomyum_user_connections')->where('user_id', $target->getKey())->where('kind', 'discord')->delete();
        }
        $response = match ($service) {
            'discord' => $this->tomyum()->post("/users/{$target->getKey()}/links/discord/unlink"),
            'lastfm' => $this->tomyum()->post("/lastfm/{$target->getKey()}/unlink"),
            default => null,
        };
        if ($response === null) {
            return $this->back($target, 'error', 'Unknown service.');
        }
        $name = $service === 'discord' ? 'Discord' : 'Last.fm';
        if ($response->notFound()) {
            return $this->back($target, 'error', "They have no {$name} linked.");
        }
        if (!$response->successful()) {
            return $this->back($target, 'error', "Unlinking failed (HTTP {$response->status()}).");
        }

        return $this->done($target, 'user.unlink_'.$service, "Unlinked {$target->username}'s {$name}.", "{$name} unlinked.");
    }

    /** Removes every score set after a moment (in one mode or all), recalculating their bests and stats. */
    public function rollback(string $user)
    {
        $target = User::findOrFail((int) $user);
        $reason = $this->reason();
        $mode = Request::input('mode');
        $mode = $mode === 'all' ? null : (int) $mode;
        try {
            $after = Carbon::parse((string) Request::input('after'), 'UTC');
        } catch (\Throwable) {
            $after = null;
        }
        if ($reason === null || $after === null || $after->isFuture() || ($mode !== null && !isset(GmtController::MODES[$mode]))) {
            return $this->back($target, 'error', 'Pick a date in the past and a mode, and give a reason.');
        }

        $response = $this->tomyum()->post("/users/{$target->getKey()}/wipe-scores", [
            'mode' => $mode,
            'reason' => $reason,
            'after' => $after->toIso8601String(),
        ]);
        if (!$response->successful()) {
            return $this->back($target, 'error', "The rollback failed (HTTP {$response->status()}).");
        }
        $which = $mode === null ? 'all modes' : GmtController::MODES[$mode];

        return $this->back($target, 'success', "Rolled back to {$after->toDayDateTimeString()} UTC: removed {$response->json('removed')} score(s) ({$which}); their earlier bests count again.");
    }

    /** Changes the name back to one from their username history, with a warning if chosen. */
    public function usernameRollback(string $user)
    {
        $target = User::findOrFail((int) $user);
        $name = trim(Request::input('username') ?? '');
        $known = UsernameChangeHistory::where('user_id', $target->getKey())
            ->where(fn ($q) => $q->where('username_last', $name)->orWhere('username', $name))->exists();
        if ($name === '' || !$known || $name === $target->username) {
            return $this->back($target, 'error', 'Pick one of their earlier names.');
        }

        $old = $target->username;
        try {
            $target->changeUsername($name, 'revert');
        } catch (ChangeUsernameException $e) {
            return $this->back($target, 'error', 'Username not changed: '.implode(' ', $e->getErrors()->allMessages()));
        }
        $reason = $this->reason();
        $tail = $this->warnAndSilence($target, "username reverted from {$old} to {$name}", $reason ?? 'inappropriate username');

        return $this->done($target->fresh(), 'user.username_rollback', "Reverted {$old}'s name to {$name}".($reason === null ? '' : ": {$reason}").$tail,
            "Renamed back to {$name}{$tail}.");
    }

    /** Recalculates every score's pp on the game server (after a pp update), which also updates this site. */
    /** TomYum: asks the host's pp updater to check for newer pp libraries, or to update one (a pp rework follows). */
    public function ppLibrary()
    {
        if (Request::input('action') === 'check') {
            $response = $this->tomyum()->post('/pp-libraries/check');

            return $response->successful()
                ? $this->backToIndex('success', 'Checking for newer pp libraries: reload in a few seconds.')
                : $this->backToIndex('error', $response->json('error') ?? "Couldn't ask (HTTP {$response->status()}).");
        }

        $library = Request::input('library');
        $response = $this->tomyum()->post('/pp-libraries/update', ['library' => $library]);
        if (!$response->successful()) {
            return $this->backToIndex('error', $response->json('error') ?? "Couldn't ask (HTTP {$response->status()}).");
        }
        $this->staffLog('pp.library_update', null, "Asked to update the {$library} pp library");

        return $this->backToIndex('success', 'Updating the pp library: the steps show below as it goes. Once it is live, a pp rework starts by itself.');
    }

    /** TomYum: starts a pp rework in the chosen modes, or cancels one (the game server runs it). */
    public function ppRework()
    {
        if (Request::input('action') === 'cancel') {
            $id = get_int(Request::input('id'));
            $response = $this->tomyum()->post("/pp-reworks/{$id}/cancel");
            \App\Libraries\TomYumPpRework::forget();

            return $response->successful()
                ? $this->backToIndex('success', "pp rework #{$id} is cancelled: the pp stays as it was.")
                : $this->backToIndex('error', "Couldn't cancel it (HTTP {$response->status()}).");
        }

        $modes = array_values(array_filter(array_map('get_int', (array) Request::input('modes', [])), fn ($mode) => $mode !== null));
        if (count($modes) === 0) {
            return $this->backToIndex('error', 'Pick the modes to rework.');
        }
        $reason = trim(Request::input('reason') ?? '');
        $response = $this->tomyum()->post('/pp-reworks', [
            'modes' => $modes,
            'library' => 'manual',
            'reason' => $reason === '' ? null : mb_substr($reason, 0, 200),
        ]);
        \App\Libraries\TomYumPpRework::forget();
        if (!$response->successful()) {
            return $this->backToIndex('error', $response->json('error') ?? "Couldn't start it (HTTP {$response->status()}).");
        }

        return $this->backToIndex('success', 'pp rework #'.$response->json('id').' started for '.\App\Libraries\TomYumPpRework::modeNames($modes).'.');
    }

    private function done(User $target, string $action, string $summary, ?string $message = null)
    {
        $this->staffLog($action, $target->getKey(), $summary);
        $message ??= $summary;
        if (!$this->refreshInGame($target->getKey())) {
            $message .= ' The game server couldn\'t be reached, so it applies when they next log in.';
        }

        return $this->back($target, 'success', $message);
    }

    private function back(User $target, string $type, string $message)
    {
        return redirect(route('panel.admin.users.show', ['user' => $target->getKey()]))
            ->with('panel_status', ['type' => $type, 'message' => $message, 'link' => null]);
    }

    private function reason(): ?string
    {
        $reason = trim(Request::input('reason') ?? '');

        return $reason === '' ? null : mb_substr($reason, 0, 500);
    }

    /** An entry in the account's standing history (osu_user_banhistory), by the current admin. */
    private function history(User $target, string $type, string $reason, int $period = 0): void
    {
        UserAccountHistory::create([
            'user_id' => $target->getKey(),
            'banner_id' => Auth::user()->getKey(),
            'ban_status' => UserAccountHistory::TYPES[$type],
            'reason' => mb_substr($reason, 0, 2000),
            'period' => $period,
            'permanent' => false,
            'timestamp' => Carbon::now(),
        ]);
    }

    /** Kicks their stable session (best effort), so a lock or a device reset applies now. */
    private function disconnect(User $target, string $message): void
    {
        try {
            $this->tomyum()->post("/users/{$target->getKey()}/disconnect", ['message' => $message]);
        } catch (\Throwable $e) {
            log_error($e);
        }
    }
}
