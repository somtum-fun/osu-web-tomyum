<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\User;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: third-party osu!lazer client access requests ("Bootloader Unlock") and staff review state.
 *
 * Players must link an unrestricted osu! (osu.ppy.sh) account (6+ months old, no restriction seen in the last
 * 12 months) and a Discord account, and accept strict custom-client rules (mandatory replay, unpinned custom
 * rulesets disabled, and immediate liveplay requirement on any anti-cheat flag).
 */
class TomYumClientUnlock
{
    public const TABLE = 'tomyum_client_unlock_requests';
    public const SETTINGS_KEY = 'client_unlock_approved_clients_json';

    /** Minimum age (in months) of a linked osu.ppy.sh account for self-service unlock requests. */
    public const MIN_OSU_ACCOUNT_MONTHS = 6;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_LIVEPLAY = 'liveplay_required';
    public const STATUS_REVOKED = 'revoked';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending staff review',
        self::STATUS_APPROVED => 'Unlocked (strict rules)',
        self::STATUS_LIVEPLAY => 'Liveplay required',
        self::STATUS_REVOKED => 'Locked / Revoked',
    ];

    public const CLIENT_CHOICES = [
        'Morasooma' => 'Morasooma (osu!lazer fork)',
        'osu!lazer (official)' => 'osu!lazer (official ppy build)',
        'Torii' => 'Torii (osu!lazer fork)',
        'g0v0' => 'g0v0 (osu!lazer fork)',
        'Other' => 'Other osu!lazer client',
    ];

    public static function tableReady(): bool
    {
        try {
            return Schema::hasTable(static::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Enforces liveplay holds and (when TOMYUM_LAZER_REQUIRE_CLIENT_UNLOCK=true) unlocked account + partner
     * client `version_hash` gating on score-token creation.
     */
    public static function assertMayPlay(Request $request, User $user, mixed $rulesetId = null): void
    {
        $row = static::forUser($user);
        if ($row !== null && $row->status === static::STATUS_LIVEPLAY) {
            abort(403, 'Liveplay verification is required on your account before osu!lazer scores can be submitted.');
        }

        if (!($GLOBALS['cfg']['osu']['scores']['tomyum_require_client_unlock'] ?? false)) {
            return;
        }

        if (!static::isUnlocked($user)) {
            abort(403, 'Ranked score submission requires unlocking your account for an approved osu!lazer client at /home/account/client-unlock.');
        }

        if (TomYumCustomRulesets::isCustomId($rulesetId)) {
            abort(403, 'Custom rulesets are only ranked on the server\'s official client.');
        }

        if (static::matchPartnerClient(get_string($request->input('version_hash'))) === null) {
            abort(403, 'This osu!lazer client build is not in the server\'s approved partner client list.');
        }
    }

    /**
     * Checks whether $user meets the identity prerequisites to submit a custom-client unlock request.
     * Players whitelisted on this server (tomyum_account_flags.whitelisted_at) qualify automatically.
     *
     * @return array{eligible: bool, whitelisted: bool, connections: array, blockers: string[]}
     */
    public static function eligibility(User $user): array
    {
        $connections = TomYumConnections::status($user);
        $whitelisted = TomYumAccount::isWhitelisted($user);
        $blockers = [];

        if ($user->isRestricted()) {
            $blockers[] = 'Restricted accounts cannot request custom-client score submission.';
        }

        if (!$whitelisted) {
            $osu = $connections['osu_bancho'] ?? ['linked' => false];
            if (empty($osu['linked'])) {
                $blockers[] = 'Link your official osu! (osu.ppy.sh) account in Connections first.';
            } elseif (!empty($osu['restricted']) || !empty($osu['restricted_recently'])) {
                $blockers[] = 'Your linked osu! (osu.ppy.sh) account is restricted (or was restricted within the last 12 months).';
            } elseif (isset($osu['age_months']) && is_int($osu['age_months']) && $osu['age_months'] < static::MIN_OSU_ACCOUNT_MONTHS) {
                $blockers[] = 'Your linked osu! (osu.ppy.sh) account must be at least '.static::MIN_OSU_ACCOUNT_MONTHS.' months old.';
            }

            $discord = $connections['discord'] ?? ['linked' => false];
            if (empty($discord['linked'])) {
                $blockers[] = 'Link your Discord account in Connections so staff can reach you if a liveplay is needed.';
            }
        }

        return [
            'eligible' => $blockers === [],
            'whitelisted' => $whitelisted,
            'connections' => $connections,
            'blockers' => $blockers,
        ];
    }

    public static function forUser(User|int $user): ?object
    {
        if (!static::tableReady()) {
            return null;
        }

        $userId = $user instanceof User ? (int) $user->getKey() : $user;

        return DB::table(static::TABLE)->where('user_id', $userId)->first();
    }

    /**
     * Whether $user is unlocked for approved third-party partner clients:
     * explicitly approved by Admin, or whitelisted on this server (unless explicitly revoked or pending liveplay).
     */
    public static function isUnlocked(User|int $user): bool
    {
        $row = static::forUser($user);
        if ($row !== null) {
            return $row->status === static::STATUS_APPROVED;
        }

        return TomYumAccount::isWhitelisted($user);
    }

    public static function submitRequest(User $user, string $clientName, string $reason): string|null
    {
        if (!static::tableReady()) {
            return 'Client unlock requests are not available right now.';
        }

        $check = static::eligibility($user);
        if (!$check['eligible']) {
            return $check['blockers'][0];
        }

        $existing = static::forUser($user);
        if ($existing !== null && $existing->status === static::STATUS_LIVEPLAY) {
            return 'Your account currently requires a liveplay review before custom-client access can be restored. Contact staff via ticket.';
        }

        $now = Carbon::now();
        $payload = [
            'client_name' => mb_substr(trim($clientName), 0, 64),
            'status' => static::STATUS_PENDING,
            'reason' => trim($reason) === '' ? null : mb_substr(trim($reason), 0, 1500),
            'accepted_terms_at' => $now,
            'updated_at' => $now,
        ];

        if ($existing === null) {
            DB::table(static::TABLE)->insert($payload + [
                'user_id' => $user->getKey(),
                'created_at' => $now,
            ]);
        } else {
            DB::table(static::TABLE)->where('user_id', $user->getKey())->update($payload);
        }

        return null;
    }

    public static function cancelOrRelock(User $user): void
    {
        if (!static::tableReady()) {
            return;
        }

        $existing = static::forUser($user);
        if ($existing === null) {
            return;
        }

        // Never let a player self-clear a staff-flagged liveplay_required state by deleting their row.
        if ($existing->status === static::STATUS_LIVEPLAY) {
            return;
        }

        DB::table(static::TABLE)->where('user_id', $user->getKey())->delete();
    }

    public static function setStatus(int $userId, string $status, int $actorId, ?string $staffNote = null, ?string $clientName = null): void
    {
        if (!static::tableReady() || !array_key_exists($status, static::STATUSES)) {
            return;
        }

        $now = Carbon::now();
        $existing = DB::table(static::TABLE)->where('user_id', $userId)->first();
        $note = $staffNote !== null && trim($staffNote) !== '' ? mb_substr(trim($staffNote), 0, 1500) : null;

        if ($existing === null) {
            DB::table(static::TABLE)->insert([
                'user_id' => $userId,
                'client_name' => $clientName !== null && trim($clientName) !== '' ? mb_substr(trim($clientName), 0, 64) : 'Custom client',
                'status' => $status,
                'staff_note' => $note,
                'reviewed_by' => $actorId,
                'reviewed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $update = [
                'status' => $status,
                'staff_note' => $note,
                'reviewed_by' => $actorId,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ];
            if ($clientName !== null && trim($clientName) !== '') {
                $update['client_name'] = mb_substr(trim($clientName), 0, 64);
            }
            DB::table(static::TABLE)->where('user_id', $userId)->update($update);
        }
    }

    /**
     * @return array{counts: array<string, int>, rows: array<int, object>}
     */
    public static function listForAdmin(string $filter = 'pending'): array
    {
        $counts = [
            self::STATUS_PENDING => 0,
            self::STATUS_APPROVED => 0,
            self::STATUS_LIVEPLAY => 0,
            self::STATUS_REVOKED => 0,
            'all' => 0,
        ];

        if (!static::tableReady()) {
            return ['counts' => $counts, 'rows' => []];
        }

        foreach (DB::table(static::TABLE)->select('status', DB::raw('COUNT(*) AS c'))->groupBy('status')->get() as $row) {
            if (isset($counts[$row->status])) {
                $counts[$row->status] = (int) $row->c;
            }
            $counts['all'] += (int) $row->c;
        }

        $query = DB::table(static::TABLE.' AS r')
            ->leftJoin('phpbb_users AS u', 'u.user_id', '=', 'r.user_id')
            ->leftJoin('phpbb_users AS rev', 'rev.user_id', '=', 'r.reviewed_by')
            ->select([
                'r.*',
                'u.username',
                'u.user_warnings',
                'rev.username AS reviewer_username',
            ])
            ->orderByDesc('r.updated_at');

        if ($filter !== 'all' && isset($counts[$filter])) {
            $query->where('r.status', $filter);
        }

        $rows = $query->limit(200)->get()->all();

        foreach ($rows as $row) {
            $userModel = User::find((int) $row->user_id);
            $row->whitelisted = TomYumAccount::isWhitelisted((int) $row->user_id);
            $row->connections = $userModel !== null
                ? TomYumConnections::status($userModel, false)
                : ['discord' => ['linked' => false], 'osu_bancho' => ['linked' => false]];
        }

        return ['counts' => $counts, 'rows' => $rows];
    }

    /**
     * Parses comma/space/newline-separated 32-hex MD5 version_hashes into a deduplicated lowercase list.
     *
     * @return string[]
     */
    public static function normalizeVersionHashes(mixed $raw): array
    {
        if (is_array($raw)) {
            $raw = implode(',', $raw);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower(trim($raw))) ?: [] as $part) {
            if (preg_match('/\A[0-9a-f]{32}\z/', $part) === 1 && !in_array($part, $out, true)) {
                $out[] = $part;
            }
        }

        return $out;
    }

    /**
     * Finds the enabled Partner Client matching a score-token request's `version_hash` (osu.Game.dll MD5), or null.
     *
     * @return array{name: string, slug: string, enabled: bool, note: string, version_hashes?: string[]}|null
     */
    public static function matchPartnerClient(?string $versionHash): ?array
    {
        $clean = strtolower(trim((string) $versionHash));
        if (preg_match('/\A[0-9a-f]{32}\z/', $clean) !== 1) {
            return null;
        }

        foreach (static::approvedClients() as $client) {
            if (empty($client['enabled'])) {
                continue;
            }
            $hashes = static::normalizeVersionHashes($client['version_hashes'] ?? []);
            if (in_array($clean, $hashes, true)) {
                return $client;
            }
        }

        return null;
    }

    /**
     * Partner clients approved by staff in tomyum_site_settings.
     *
     * @return array<int, array{name: string, slug: string, enabled: bool, note: string}>
     */
    public static function approvedClients(): array
    {
        try {
            $raw = DB::table('tomyum_site_settings')->where('name', static::SETTINGS_KEY)->value('value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (\Throwable) {
        }

        return [];
    }

    /**
     * @param array<int, array{name: string, slug: string, enabled: bool, note: string}> $clients
     */
    public static function saveApprovedClients(array $clients): void
    {
        $json = json_encode(array_values($clients), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $now = Carbon::now();

        if (DB::table('tomyum_site_settings')->where('name', static::SETTINGS_KEY)->exists()) {
            DB::table('tomyum_site_settings')->where('name', static::SETTINGS_KEY)->update([
                'value' => $json,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('tomyum_site_settings')->insert([
                'name' => static::SETTINGS_KEY,
                'value' => $json,
                'updated_at' => $now,
            ]);
        }
    }
}
