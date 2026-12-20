<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers;

use App\Exceptions\ModelNotSavedException;
use App\Exceptions\ValidationException;
use App\Http\Middleware\RequestCost;
use App\Libraries\ClientCheck;
use App\Libraries\RateLimiter;
use App\Libraries\Search\ForumSearch;
use App\Libraries\Search\ForumSearchRequestParams;
use App\Libraries\Search\ScoreSearchParams;
use App\Libraries\TomYumRegistrationGuard;
use App\Libraries\User\FindForProfilePage;
use App\Libraries\UserRegistration;
use App\Models\Beatmap;
use App\Models\BeatmapDiscussion;
use App\Models\Log;
use App\Models\Solo\Score;
use App\Models\User;
use App\Models\UserAccountHistory;
use App\Models\UserAchievement;
use App\Transformers\BeatmapPlaycountTransformer;
use App\Transformers\BeatmapsetTransformer;
use App\Transformers\CurrentUserTransformer;
use App\Transformers\EventTransformer;
use App\Transformers\KudosuHistoryTransformer;
use App\Transformers\ScoreReplayStatsTransformer;
use App\Transformers\ScoreTransformer;
use App\Transformers\UserCompactTransformer;
use App\Transformers\UserMonthlyPlaycountTransformer;
use App\Transformers\UserReplaysWatchedCountTransformer;
use App\Transformers\UserTransformer;
use Auth;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Request;
use romanzipp\Turnstile\Validator as TurnstileValidator;
use Sentry\State\Scope;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @group Users
 */
class UsersController extends Controller
{
    // more limited list of UserProfileCustomization::SECTIONS for now.
    const LAZY_EXTRA_PAGES = ['beatmaps', 'kudosu', 'recent_activity', 'top_ranks', 'historical'];

    const MAX_RESULTS = 100;

    const PER_PAGE = [
        'scoreReplayStats' => 5,

        'scoresBest' => 5,
        'scoresFirsts' => 5,
        'scoresPinned' => 5,
        'scoresRecent' => 5,

        'beatmapPlaycounts' => 5,
        'favouriteBeatmapsets' => 6,
        'graveyardBeatmapsets' => 2,
        'guestBeatmapsets' => 6,
        'lovedBeatmapsets' => 6,
        'nominatedBeatmapsets' => 6,
        'pendingBeatmapsets' => 6,
        'rankedBeatmapsets' => 6,

        'recentActivity' => 5,
        'recentlyReceivedKudosu' => 5,
    ];

    private ?string $mode = null;
    private ?int $offset = null;
    private ?int $perPage = null;
    private ?User $user = null;
    // TomYum: [ruleset, TomYum mode] when lazer asks for a Relax/Autopilot list (mode=osurx, ...).
    private ?array $tomyumVariant = null;

    // TomYum: the custom lazer ruleset a profile list is for (parsePaginationParams).
    private ?\App\Models\TomYumCustomRuleset $customRuleset = null;

    public function __construct()
    {
        $this->middleware('guest', ['only' => ['create', 'store', 'storeWeb']]);
        $this->middleware('auth', ['only' => [
            'checkUsernameAvailability',
            'report',
            'me',
            'posts',
            'updatePage',
            'unlockClientSideAchievement',
        ]]);

        $this->middleware('throttle:60,10', ['only' => ['store']]);

        $this->middleware('require-scopes:identify', ['only' => ['me']]);
        $this->middleware('require-scopes:public', ['only' => [
            'beatmapsets',
            'index',
            'kudosu',
            'recentActivity',
            'scoreReplayStats',
            'scores',
            'show',
        ]]);

        $this->middleware(function ($request, $next) {
            $this->parsePaginationParams();

            return $next($request);
        }, [
            'only' => ['extraPages', 'scores', 'beatmapsets', 'kudosu', 'recentActivity', 'scoreReplayStats'],
        ]);

        parent::__construct();
    }

    private static function storeClientDisabledError()
    {
        return response([
            'error' => osu_trans('users.store.from_web'),
            'url' => route('users.create'),
        ], 403);
    }

    public function create()
    {
        if (!$GLOBALS['cfg']['osu']['user']['registration_mode']['web']) {
            // TomYum: accounts are made in the game; this page (and legacy clients' p/register) says how.
            return ext_view('users.register_in_game');
        }

        return ext_view('users.create');
    }

    public function disabled()
    {
        return ext_view('users.disabled');
    }

    public function checkUsernameAvailability()
    {
        $username = Request::input('username') ?? '';

        $errors = Auth::user()->validateChangeUsername($username);

        $available = $errors->isEmpty();
        $message = $available ? "Username '".e($username)."' is available!" : $errors->toSentence();
        $cost = $available ? Auth::user()->usernameChangeCost() : 0;

        return [
            'username' => Request::input('username'),
            'available' => $available,
            'message' => $message,
            'cost' => $cost,
            'costString' => $available ? static::usernameChangeCostString(Auth::user()) : currency($cost),
        ];
    }

    /** TomYum: renames are free; a non-supporter sees how many they have left this month. */
    private static function usernameChangeCostString(\App\Models\User $user): string
    {
        $remaining = \App\Libraries\ChangeUsername::remainingThisMonth($user);

        return $remaining === null
            ? 'Free (no limit for supporters)'
            : "Free ({$remaining} of ".\App\Libraries\ChangeUsername::MONTHLY_LIMIT.' changes left in the next '
                .\App\Libraries\ChangeUsername::MONTHLY_WINDOW_DAYS.' days)';
    }

    public function extraPages($_id, $page)
    {
        // TomYum: a custom lazer ruleset's profile lists its plays (best, firsts, recent; none pinned).
        if ($this->customRuleset !== null && in_array($page, ['top_ranks', 'historical'], true)) {
            $customVariant = \App\Libraries\TomYumCustomRulesets::variant(get_string(request('variant')));
            $section = function (string $type, int $perPage) use ($customVariant) {
                $page = \App\Libraries\TomYumCustomRulesetScores::profileScores($this->user, $this->customRuleset, $type, 0, $perPage + 1, false, $customVariant);
                $items = $page['items'];
                $hasMore = count($items) > $perPage;
                if ($hasMore) {
                    array_pop($items);
                }

                return ['items' => $items, 'pagination' => ['hasMore' => $hasMore], 'count' => $page['total']];
            };

            if ($page === 'top_ranks') {
                return [
                    'best' => $section('best', static::PER_PAGE['scoresBest']),
                    'firsts' => $section('firsts', static::PER_PAGE['scoresFirsts']),
                    'pinned' => ['items' => [], 'pagination' => ['hasMore' => false], 'count' => 0],
                ];
            }

            return [
                'beatmap_playcounts' => $this->getExtraSection('beatmapPlaycounts'),
                'monthly_playcounts' => json_collection($this->user->monthlyPlaycounts, new UserMonthlyPlaycountTransformer()),
                'recent' => $section('recent', static::PER_PAGE['scoresRecent']),
                'replays_watched_counts' => json_collection($this->user->replaysWatchedCounts, new UserReplaysWatchedCountTransformer()),
                'score_replay_stats' => $this->getExtraSection('scoreReplayStats'),
            ];
        }

        // TomYum: a Relax/Autopilot profile lists TomYum's plays in that mode.
        $variant = \App\Libraries\TomYumModeScores::variant(request('variant'));
        if ($variant !== null && $page === 'top_ranks') {
            return [
                'best' => \App\Libraries\TomYumModeScores::section($this->user, $variant, 'best', static::PER_PAGE['scoresBest']),
                'firsts' => \App\Libraries\TomYumModeScores::section($this->user, $variant, 'firsts', static::PER_PAGE['scoresFirsts']),
                'pinned' => ['items' => [], 'pagination' => ['hasMore' => false], 'count' => 0],
            ];
        }

        switch ($page) {
            case 'beatmaps':
                return [
                    'favourite' => $this->getExtraSection('favouriteBeatmapsets'),
                    'graveyard' => $this->getExtraSection('graveyardBeatmapsets'),
                    'guest' => $this->getExtraSection('guestBeatmapsets'),
                    'loved' => $this->getExtraSection('lovedBeatmapsets'),
                    'nominated' => $this->getExtraSection('nominatedBeatmapsets'),
                    'ranked' => $this->getExtraSection('rankedBeatmapsets'),
                    'pending' => $this->getExtraSection('pendingBeatmapsets'),
                ];

            case 'historical':
                return [
                    'beatmap_playcounts' => $this->getExtraSection('beatmapPlaycounts'),
                    'monthly_playcounts' => json_collection($this->user->monthlyPlaycounts, new UserMonthlyPlaycountTransformer()),
                    'recent' => $variant !== null
                        ? \App\Libraries\TomYumModeScores::section($this->user, $variant, 'recent', static::PER_PAGE['scoresRecent'])
                        : $this->getExtraSection('scoresRecent'),
                    'replays_watched_counts' => json_collection($this->user->replaysWatchedCounts, new UserReplaysWatchedCountTransformer()),
                    'score_replay_stats' => $this->getExtraSection('scoreReplayStats'),
                ];

            case 'kudosu':
                return $this->getExtraSection('recentlyReceivedKudosu');

            case 'recent_activity':
                return $this->getExtraSection('recentActivity');

            case 'top_ranks':
                return [
                    'best' => $this->getExtraSection('scoresBest'),
                    'firsts' => $this->getExtraSection('scoresFirsts'),
                    'pinned' => $this->getExtraSection('scoresPinned'),
                ];

            default:
                abort(404);
        }
    }

    public function store()
    {
        if (!$GLOBALS['cfg']['osu']['user']['registration_mode']['client']) {
            return static::storeClientDisabledError();
        }

        $request = \Request::instance();

        if (!starts_with($request->header('User-Agent') ?? '', $GLOBALS['cfg']['osu']['client']['user_agent'])) {
            return error_popup(osu_trans('users.store.from_client'), 403);
        }

        try {
            $clientTokenData = ClientCheck::parseToken($request);
        } catch (HttpException $e) {
            // this is mainly to handle requests coming from stable client
            return static::storeClientDisabledError();
        }

        return $this->storeUser($request->all(), $clientTokenData, 'lazer');
    }

    public function storeWeb()
    {
        if (!$GLOBALS['cfg']['osu']['user']['registration_mode']['web']) {
            return error_popup(osu_trans('users.store.from_client'), 403);
        }

        $rawParams = request()->all();

        if (captcha_enabled()) {
            $token = get_string($rawParams['cf-turnstile-response'] ?? null) ?? '';

            $validCaptcha = (new TurnstileValidator())->validate($token)->isValid();

            if (!$validCaptcha) {
                return abort(422, 'invalid captcha');
            }
        }

        $params = get_params($rawParams, 'user', [
            'password',
            'password_confirmation',
            'user_email',
            'user_email_confirmation',
        ], ['null_missing' => true]);

        foreach (['user_email', 'password'] as $confirmableField) {
            $confirmationField = "{$confirmableField}_confirmation";
            if ($params[$confirmableField] !== $params[$confirmationField]) {
                return response([
                    'form_error' => ['user' => [$confirmationField => osu_trans('model_validation.wrong_confirmation')]],
                ], 422);
            }
        }

        return $this->storeUser($rawParams, null, 'web');
    }

    /**
     * Get User Beatmaps
     *
     * Returns the beatmaps of specified user.
     *
     * | Type        | Notes
     * |------------ | -----
     * | favourite   | |
     * | graveyard   | |
     * | guest       | |
     * | loved       | |
     * | most_played | |
     * | nominated   | |
     * | pending     | Previously `unranked`
     * | ranked      | Previously `ranked_and_approved`
     *
     * ---
     *
     * ### Response format
     *
     * Array of [BeatmapPlaycount](#beatmapplaycount) when `type` is `most_played`;
     * array of [BeatmapsetExtended](#beatmapsetextended), otherwise.
     *
     * @urlParam user integer required Id of the user. Example: 1
     * @urlParam type string required Beatmap type. Example: favourite
     *
     * @queryParam limit Maximum number of results.
     * @queryParam offset Result offset for pagination. Example: 1
     *
     * @response [
     *   {
     *     "id": 1,
     *     "other": "attributes..."
     *   },
     *   {
     *     "id": 2,
     *     "other": "attributes..."
     *   }
     * ]
     */
    public function beatmapsets($_userId, $type)
    {
        static $mapping = [
            'favourite' => 'favouriteBeatmapsets',
            'graveyard' => 'graveyardBeatmapsets',
            'guest' => 'guestBeatmapsets',
            'loved' => 'lovedBeatmapsets',
            'most_played' => 'beatmapPlaycounts',
            'nominated' => 'nominatedBeatmapsets',
            'ranked' => 'rankedBeatmapsets',
            'pending' => 'pendingBeatmapsets',

            // TODO: deprecated
            'ranked_and_approved' => 'rankedBeatmapsets',
            'unranked' => 'pendingBeatmapsets',
        ];

        $page = $mapping[$type] ?? abort(404);

        // Override per page restriction in parsePaginationParams to allow infinite paging
        $perPage = $this->sanitizedLimitParam();

        return $this->getExtra($page, [], $perPage, $this->offset);
    }

    /**
     * Get Users
     *
     * Returns list of users.
     *
     * ---
     *
     * ### Response format
     *
     * Field | Type            | Description
     * ----- | --------------- | -----------
     * users | [User](#user)[] | Includes `country`, `cover`, `groups`, and `statistics_rulesets`.
     *
     * @queryParam ids[] User id to be returned. Specify once for each user id requested. Up to 50 users can be requested at once. Example: 1
     * @queryParam include_variant_statistics boolean Whether to additionally include `statistics_rulesets.variants` (default: `false`). No-example
     *
     * @response {
     *   "users": [
     *     {
     *       "id": 1,
     *       "other": "attributes..."
     *     },
     *     {
     *       "id": 2,
     *       "other": "attributes..."
     *     }
     *   ]
     * }
     */
    public function index()
    {
        $params = get_params(request()->all(), null, [
            'ids:int[]',
            'include_variant_statistics:bool',
        ]);

        $includes = UserCompactTransformer::CARD_INCLUDES;

        if (isset($params['ids'])) {
            $includeVariantStatistics = $params['include_variant_statistics'] ?? false;
            $preload = UserCompactTransformer::CARD_INCLUDES_PRELOAD;

            RequestCost::setCost(count($params['ids']) * ($includeVariantStatistics ? 3 : 1));

            foreach (Beatmap::MODES as $ruleset => $_rulesetId) {
                $includes[] = "statistics_rulesets.{$ruleset}";
                $preload[] = User::statisticsRelationName($ruleset);

                if ($includeVariantStatistics) {
                    $includes[] = "statistics_rulesets.{$ruleset}.variants";

                    foreach (Beatmap::VARIANTS[$ruleset] ?? [] as $variant) {
                        $preload[] = User::statisticsRelationName($ruleset, $variant);
                    }
                }
            }

            $users = User
                ::whereIn('user_id', array_slice($params['ids'], 0, 50))
                ->default()
                ->with($preload)
                ->get();

            if ($includeVariantStatistics) {
                // Preload user on statistics relations that have variants.
                // See `UserStatisticsTransformer::includeVariants()`
                foreach ($users as $user) {
                    foreach (Beatmap::VARIANTS as $ruleset => $_variants) {
                        $user->statistics($ruleset)?->setRelation('user', $user);
                    }
                }
            }
        }

        return [
            'users' => json_collection($users ?? [], new UserCompactTransformer(), $includes),
        ];
    }

    public function posts($id)
    {
        $user = User::lookup($id, 'id', true);
        if ($user === null || !priv_check('UserShow', $user)->can()) {
            abort(404);
        }

        $params = request()->all();
        $params['username'] = $id;
        $search = (new ForumSearch(new ForumSearchRequestParams($params, Auth::user())))->size(50);

        $fields = ['user' => null];
        if (!(Auth::user()?->isModerator() ?? false)) {
            $fields['includeDeleted'] = null;
        }

        return ext_view('users.posts', compact('fields', 'search', 'user'));
    }

    /**
     * Get User Kudosu
     *
     * Returns kudosu history.
     *
     * ---
     *
     * ### Response format
     *
     * Array of [KudosuHistory](#kudosuhistory).
     *
     * @urlParam user integer required Id of the user. Example: 1
     *
     * @queryParam limit Maximum number of results.
     * @queryParam offset Result offset for pagination. Example: 1
     *
     * @response [
     *   {
     *     "id": 1,
     *     "other": "attributes..."
     *   },
     *   {
     *     "id": 2,
     *     "other": "attributes..."
     *   }
     * ]
     */
    public function kudosu($_userId)
    {
        return $this->getExtra('recentlyReceivedKudosu', [], $this->perPage, $this->offset);
    }

    /**
     * Get User Recent Activity
     *
     * Returns recent activity.
     *
     * ---
     *
     * ### Response format
     *
     * Array of [Event](#event).
     *
     * @urlParam user integer required Id of the user. Example: 1
     *
     * @queryParam limit Maximum number of results.
     * @queryParam offset Result offset for pagination. Example: 1
     *
     * @response [
     *   {
     *     "id": 1,
     *     "other": "attributes..."
     *   },
     *   {
     *     "id": 2,
     *     "other": "attributes..."
     *   }
     * ]
     */
    public function recentActivity($_userId)
    {
        return $this->getExtra('recentActivity', [], $this->perPage, $this->offset);
    }

    public function scoreReplayStats()
    {
        return $this->getExtra('scoreReplayStats', [], $this->perPage, $this->offset);
    }

    /**
     * Get User Scores
     *
     * This endpoint returns the scores of specified user.
     *
     * ---
     *
     * ### Response format
     *
     * Array of [Score](#score).
     * Following attributes are included in the response object when applicable.
     *
     * Attribute  | Notes
     * -----------|----------------------
     * beatmap    | |
     * beatmapset | |
     * weight     | Only for type `best`.
     *
     * @urlParam user integer required Id of the user. Example: 1
     * @urlParam type string required Score type. Must be one of these: `best`, `firsts`, `recent`. Example: best
     *
     * @queryParam legacy_only integer Whether or not to exclude lazer scores. Defaults to 0. Example: 0
     * @queryParam include_fails Only for recent scores, include scores of failed plays. Set to 1 to include them. Defaults to 0. Example: 0
     * @queryParam mode [Ruleset](#ruleset) of the scores to be returned, or a [Relax/Autopilot](#ruleset-relax-and-autopilot) name (`osurx`, ...). Defaults to the specified `user`'s mode. Example: osu
     * @queryParam variant For an osu! ruleset: a [Relax/Autopilot](#ruleset-relax-and-autopilot) name (`osurx`, ...). No-example
     * @queryParam limit Maximum number of results.
     * @queryParam offset Result offset for pagination. Example: 1
     *
     * @response [
     *   {
     *     "id": 1,
     *     "other": "attributes..."
     *   },
     *   {
     *     "id": 2,
     *     "other": "attributes..."
     *   }
     * ]
     */
    public function scores($_userId, $type)
    {
        static $mapping = [
            'best' => 'scoresBest',
            'firsts' => 'scoresFirsts',
            'pinned' => 'scoresPinned',
            'recent' => 'scoresRecent',
        ];

        $page = $mapping[$type] ?? abort(404);

        $perPage = $this->perPage;

        if (in_array($type, ['best', 'firsts', 'pinned'], true)) {
            // Override per page restriction in parsePaginationParams to allow infinite paging
            $perPage = $this->sanitizedLimitParam();
        }

        $options = [
            'includeFails' => get_bool(request('include_fails')) ?? false,
        ];

        // TomYum: a custom lazer ruleset's list (best, firsts, recent; none pinned).
        if ($this->customRuleset !== null) {
            if ($type === 'pinned') {
                return response([]);
            }

            return response(\App\Libraries\TomYumCustomRulesetScores::profileScores(
                $this->user,
                $this->customRuleset,
                $type,
                $this->offset,
                $perPage,
                $options['includeFails'],
                \App\Libraries\TomYumCustomRulesets::variant(get_string(request('variant'))),
            )['items']);
        }

        // TomYum: more of a Relax/Autopilot profile's list.
        if (($variant = \App\Libraries\TomYumModeScores::variant(request('variant')) ?? $this->tomyumVariant) !== null) {
            if ($type === 'pinned') {
                return response([]);
            }

            return response(\App\Libraries\TomYumModeScores::page($this->user, $variant, $type, $this->offset, $perPage, $options['includeFails'])['items']);
        }

        $json = $this->getExtra($page, $options, $perPage, $this->offset);

        return response($json, is_null($json['error'] ?? null) ? 200 : 504);
    }

    /**
     * Get Own Data
     *
     * Similar to [Get User](#get-user) but with authenticated user (token owner) as user id.
     *
     * ---
     *
     * ### Response format
     *
     * See [Get User](#get-user).
     *
     * `session_verified` attribute is included.
     * Additionally, `statistics_rulesets` is included, containing statistics for all rulesets.
     *
     * @urlParam mode string [Ruleset](#ruleset). User default mode will be used if not specified. Example: osu
     *
     * @response "See User object section"
     */
    public function me($mode = null)
    {
        $user = \Auth::user();
        // TomYum: a custom lazer ruleset's slug as the mode: osu!'s user, with that ruleset's statistics.
        $customRuleset = \App\Libraries\TomYumCustomRulesets::findBySlug($mode);
        $currentMode = $customRuleset !== null ? 'osu' : ($mode ?? $user->playmode);

        if (!Beatmap::isModeValid($currentMode)) {
            abort(404);
        }

        $user->statistics($currentMode)?->setRelation('user', $user);

        $userArray = $this->fillDeprecatedDuplicateFields(json_item(
            $user,
            (new UserTransformer())->setMode($currentMode),
            [
                'score_processing_notice_url',
                'session_verification_method',
                'session_verified',
                'user_preferences',
                ...$this->showUserIncludes(),
                ...array_map(
                    fn (string $ruleset) => "statistics_rulesets.{$ruleset}",
                    array_keys(Beatmap::MODES),
                ),
            ],
        ));

        $userArray['tomyum_default_variant'] = \App\Libraries\TomYumModeScores::defaultVariant($user);

        return $customRuleset === null ? $userArray : static::withCustomRuleset($userArray, $user, $customRuleset);
    }

    /**
     * TomYum: a user as a custom lazer ruleset shows them (the API's users/{user}/{slug} and me/{slug}, and the
     * profile page): that ruleset's statistics, rank graph and list counts, on the board the variant query asks for
     * (vanilla, relax, autopilot), and which ruleset it is (custom_ruleset).
     */
    private static function withCustomRuleset(array $userArray, User $user, \App\Models\TomYumCustomRuleset $customRuleset, ?string $variantOverride = null): array
    {
        $customVariant = \App\Libraries\TomYumCustomRulesets::variant($variantOverride ?? get_string(request('variant')));
        $userArray['statistics'] = \App\Libraries\TomYumCustomRulesetScores::profileStatistics($user, $customRuleset, $userArray['statistics'] ?? [], $customVariant);
        $history = \App\Libraries\TomYumCustomRulesetScores::rankHistory($user, $customRuleset, $customVariant);
        $userArray['rank_history'] = $userArray['rankHistory'] = array_sum($history) === 0 ? null : ['mode' => 'osu', 'data' => \App\Libraries\TomYumRankHistory::drawable($history)];
        $userArray['rank_highest'] = null;
        foreach (['best' => 'scores_best_count', 'firsts' => 'scores_first_count', 'recent' => 'scores_recent_count'] as $type => $key) {
            $userArray[$key] = \App\Libraries\TomYumCustomRulesetScores::profileScores($user, $customRuleset, $type, 0, 0, false, $customVariant)['total'];
        }
        $userArray['scores_pinned_count'] = 0;
        $userArray['custom_ruleset'] = [...\App\Libraries\TomYumCustomRulesets::apiRef($customRuleset->id), 'variant' => $customVariant];

        return $userArray;
    }

    /**
     * Get User
     *
     * This endpoint returns the detail of specified user.
     *
     * <aside class="notice">
     * It's highly recommended to pass <code>key</code> parameter to avoid getting unexpected result (mainly when looking up user with numeric username or nonexistent user id).
     * </aside>
     *
     * ---
     *
     * ### Response format
     *
     * Returns [UserExtended](#userextended) object.
     * The following [optional attributes on User](#user-optionalattributes) are included:
     *
     * - account_history
     * - active_tournament_banner
     * - badges
     * - beatmap_playcounts_count
     * - current_season_stats
     * - favourite_beatmapset_count
     * - follower_count
     * - graveyard_beatmapset_count
     * - groups
     * - loved_beatmapset_count
     * - mapping_follower_count
     * - monthly_playcounts
     * - page
     * - pending_beatmapset_count
     * - previous_usernames
     * - rank_highest
     * - rank_history
     * - ranked_beatmapset_count
     * - replays_watched_counts
     * - scores_best_count
     * - scores_first_count
     * - scores_recent_count
     * - statistics
     * - statistics.country_rank
     * - statistics.rank
     * - statistics.variants
     * - support_level
     * - user_achievements
     *
     * @urlParam user integer required Id or `@`-prefixed username of the user. Previous usernames are also checked in some cases. Example: 1
     * @urlParam mode string [Ruleset](#ruleset). User default mode will be used if not specified. Example: osu
     *
     * @queryParam key Type of `user` passed in url parameter. Can be either `id` or `username` to limit lookup by their respective type. Passing empty or invalid value will result in id lookup followed by username lookup if not found. This parameter has been deprecated. Prefix `user` parameter with `@` instead to lookup by username.
     *
     * @response "See User object section"
     */
    public function show($id, $mode = null)
    {
        $user = FindForProfilePage::find($id, get_string(request('key')));

        // TomYum: a player whose default is Relax/Autopilot or a custom ruleset opens on it (on the website; the API
        // keeps answering with the ruleset).
        $defaultCustomVariantOverride = null;
        if ($mode === null && !is_api_request()) {
            if (($defaultCustom = \App\Libraries\TomYumModeScores::defaultCustomRuleset($user)) !== null) {
                $mode = $defaultCustom[0]->slug;
                $defaultCustomVariantOverride = $defaultCustom[1];
            } else {
                $mode = \App\Libraries\TomYumModeScores::defaultVariant($user);
            }
        }

        // TomYum: a custom lazer ruleset (its slug as the mode, from the client and the profile's "…" menu): the profile,
        // with that ruleset's statistics and scores (they play osu! maps, so osu!'s is the base).
        $customRuleset = \App\Libraries\TomYumCustomRulesets::findBySlug($mode);
        if ($customRuleset !== null) {
            $mode = 'osu';
        }
        $effectiveCustomVariant = get_string(request('variant')) ?? $defaultCustomVariantOverride;

        // TomYum: lazer's Relax/Autopilot modes (LazerAuthlibInjection asks for them like rulesets):
        // the normal profile, with TomYum's stats for that mode (the website has none).
        $tomyumMode = \App\Libraries\TomYumModeScores::variant($mode);
        $shownMode = $mode;
        if ($tomyumMode !== null) {
            $mode = $tomyumMode[0];
        }

        $currentMode = $mode ?? $user->playmode;

        if (!Beatmap::isModeValid($currentMode)) {
            abort(404);
        }

        // preload and set relation for opengraph header and transformer sharing data
        $user->statistics($currentMode)?->setRelation('user', $user);

        $userArray = $this->fillDeprecatedDuplicateFields(json_item(
            $user,
            (new UserTransformer())->setMode($currentMode),
            $this->showUserIncludes(),
        ));

        if ($tomyumMode !== null) {
            $response = (new \App\Libraries\TomYumAdmin(auth()->user()))->get("/users/{$user->getKey()}/stats/{$tomyumMode[1]}");
            abort_unless($response->successful(), 404);
            $statistics = $response->json();
            // The rank graph and highest rank in that mode (TomYum keeps them daily).
            $history = $statistics['rank_history'] ?? null;
            $highest = $statistics['rank_highest'] ?? null;
            unset($statistics['rank_history'], $statistics['rank_highest']);
            $userArray['statistics'] = $statistics;
            $userArray['rank_history'] = $userArray['rankHistory'] = $history === null ? null : ['mode' => $currentMode, 'data' => \App\Libraries\TomYumRankHistory::drawable($history)];
            $userArray['rank_highest'] = $highest;
            // The profile's list headings count TomYum's plays in that mode.
            foreach (['best' => 'scores_best_count', 'firsts' => 'scores_first_count', 'recent' => 'scores_recent_count'] as $type => $key) {
                $userArray[$key] = \App\Libraries\TomYumModeScores::page($user, $tomyumMode, $type, 0, 1)['total'];
            }
            $userArray['scores_pinned_count'] = 0;
        }

        if ($customRuleset !== null) {
            $userArray = static::withCustomRuleset($userArray, $user, $customRuleset, $effectiveCustomVariant);
        }
        $userArray['tomyum_default_variant'] = \App\Libraries\TomYumModeScores::defaultVariant($user);
        $webViewer = \Auth::guard('web')->user();
        if ($webViewer !== null) {
            $staffUrls = [];
            if (\App\Http\Controllers\Panel\Controller::canUseAdmin($webViewer)) {
                $staffUrls['admin'] = route('panel.admin.users.show', ['user' => $user->getKey()]);
            }
            if (\App\Http\Controllers\Panel\Controller::canUseGmt($webViewer)) {
                $staffUrls['gmt'] = route('panel.gmt.users.show', ['user' => $user->getKey()]);
            }
            if ($staffUrls !== []) {
                $userArray['tomyum_staff_urls'] = $staffUrls;
            }
        }

        if (is_api_request()) {
            return $userArray;
        } else {
            $achievements = app('medals')->json();
            // TomYum: what they're listening to on Last.fm (connected in account settings).
            $lastFm = static::tomyumListening($user);
            $userArray['tomyum_lastfm'] = $lastFm !== null;
            $userArray['tomyum_listening'] = $lastFm['listening'] ?? null;
            // TomYum: the linked accounts (osu!, Discord, Last.fm) they chose to show.
            $userArray['tomyum_connections'] = \App\Libraries\TomYumConnections::profileLinks($user, $lastFm['username'] ?? null);
            // TomYum: their default Relax/Autopilot mode, if any (the profile's "set as default").
            $userArray['tomyum_default_variant'] = \App\Libraries\TomYumModeScores::defaultVariant($user);
            // TomYum: starred modes (vanilla/relax/autopilot) the player wants pinned.
            $userArray['tomyum_favorite_modes'] = \App\Libraries\TomYumModeScores::favoriteModes($user);
            $currentUser = \Auth::user();
            if ($currentUser !== null && $currentUser->getKey() === $user->getKey()) {
                $userCoverPresets = app('user-cover-presets')->json();
            }

            $initialData = [
                'achievements' => $achievements,
                'current_mode' => $currentMode,
                'tomyum_variant' => $tomyumMode !== null ? $shownMode : null,
                // TomYum: the custom ruleset this profile is for ({slug, name, icon}), and every enabled one (the "…" menu).
                'tomyum_custom_ruleset' => $customRuleset === null ? null : \App\Libraries\TomYumCustomRulesets::toApi($customRuleset),
                'tomyum_custom_variant' => $customRuleset === null ? null : \App\Libraries\TomYumCustomRulesets::variant($effectiveCustomVariant),
                'tomyum_custom_rulesets' => array_values(array_map(
                    fn ($r) => array_intersect_key(\App\Libraries\TomYumCustomRulesets::toApi($r), array_flip(['id', 'slug', 'name', 'icon', 'mods', 'ranking', 'variants'])),
                    \App\Libraries\TomYumCustomRulesets::enabled(),
                )),
                'score_processing_notice_url' => $GLOBALS['cfg']['osu']['score']['processing_notice_url'],
                'user' => $userArray,
                'user_cover_presets' => $userCoverPresets ?? [],
            ];

            set_opengraph($user, 'show', $currentMode);

            return ext_view('users.show', compact('initialData', 'mode', 'user'));
        }
    }

    /** TomYum: the profile asks again every so often ({listening: {artist, title, url} or null}). */
    public function tomyumListeningJson($userId)
    {
        $user = User::find(get_int($userId));
        abort_if($user === null || ($user->isRestricted() && \Auth::id() !== $user->getKey()), 404);

        return ['listening' => static::tomyumListening($user)['listening'] ?? null];
    }

    /**
     * TomYum: the player's Last.fm "now playing" and name, as {listening: {artist, title, url} or null, username}; null
     * when they haven't connected Last.fm (or the game server can't be reached).
     */
    private static function tomyumListening(User $user): ?array
    {
        try {
            $response = (new \App\Libraries\TomYumAdmin())->get("/lastfm/{$user->getKey()}/listening");
        } catch (\App\Exceptions\InvariantException $e) {
            return null;
        }

        return $response->status() === 200 ? $response->json() : null;
    }

    public function unlockClientSideAchievement($achievementId)
    {
        priv_check('AchievementUnlock')->ensureCan();

        $user = \Auth::user();
        $request = \Request::instance();
        $achievement = app('medals')->byIdOrFail($achievementId);

        abort_unless($achievement->client_side, 422, 'achievement cannot be unlocked');

        ClientCheck::parseToken($request);

        $unlocked = UserAchievement::unlock($user, $achievement);
        abort_unless($unlocked, 422, 'user already unlocked the specified achievement');

        datadog_increment('user_achievement_unlock', ['id' => $achievementId, 'source' => 'client']);
        return response()->noContent();
    }

    public function updatePage($id)
    {
        $user = User::findOrFail($id);

        priv_check('UserPageEdit', $user)->ensureCan();

        try {
            $user = $user->updatePage(request('body'));

            if (!$user->is(auth()->user())) {
                UserAccountHistory::logUserPageModerated($user, auth()->user());

                $this->log([
                    'log_type' => Log::LOG_USER_MOD,
                    'log_operation' => 'LOG_USER_PAGE_EDIT',
                    'log_data' => ['id' => $user->getKey()],
                ]);
            }

            return ['html' => $user->userPage->bodyHTML(['modifiers' => ['profile-page']])];
        } catch (ModelNotSavedException $e) {
            return error_popup($e->getMessage());
        }
    }

    private function parsePaginationParams()
    {
        $this->user = FindForProfilePage::find(request()->route('user'), 'id');

        $this->mode = request()->route('mode') ?? request()->input('mode') ?? $this->user->playmode;
        // TomYum: a custom lazer ruleset's lists (its slug as the mode, from the client; the website sends custom_ruleset).
        $this->customRuleset = \App\Libraries\TomYumCustomRulesets::findBySlug($this->mode)
            ?? \App\Libraries\TomYumCustomRulesets::findBySlug(get_string(request('custom_ruleset')));
        if ($this->customRuleset !== null) {
            $this->mode = 'osu';
        }
        // TomYum: lazer asks for Relax/Autopilot lists with its mode (osurx, ...), the website with variant.
        if (($this->tomyumVariant = \App\Libraries\TomYumModeScores::variant($this->mode)) !== null) {
            $this->mode = $this->tomyumVariant[0];
        }
        if (!Beatmap::isModeValid($this->mode)) {
            abort(404);
        }

        $this->offset = max(0, get_int(Request::input('offset')) ?? 0);

        if ($this->offset >= static::MAX_RESULTS) {
            $this->perPage = 0;
        } else {
            $perPage = $this->sanitizedLimitParam();
            $this->perPage = min($perPage, static::MAX_RESULTS - $this->offset);
        }
    }

    private function sanitizedLimitParam()
    {
        return \Number::clamp(get_int(request('limit')) ?? 5, 1, 100);
    }

    private function getExtra($page, array $options, int $perPage = 10, int $offset = 0)
    {
        // Grouped by $transformer and sorted alphabetically ($transformer and then $page).
        switch ($page) {
            // BeatmapPlaycount
            case 'beatmapPlaycounts':
                $transformer = new BeatmapPlaycountTransformer();
                $query = $this->user->beatmapPlaycounts()
                    ->with('beatmap', 'beatmap.beatmapset')
                    ->whereHas('beatmap')
                    ->orderBy('playcount', 'desc')
                    ->orderBy('beatmap_id', 'desc'); // for consistent sorting
                break;

            // Beatmapset
            case 'favouriteBeatmapsets':
                $transformer = new BeatmapsetTransformer();
                $includes = ['beatmaps'];
                $query = $this->user->profileBeatmapsetsFavourite();
                break;
            case 'graveyardBeatmapsets':
                $transformer = new BeatmapsetTransformer();
                $includes = ['beatmaps'];
                $query = $this->user->profileBeatmapsetsGraveyard()
                    ->orderBy('last_update', 'desc');
                break;
            case 'guestBeatmapsets':
                $transformer = new BeatmapsetTransformer();
                $includes = ['beatmaps'];
                $query = $this->user->profileBeatmapsetsGuest()
                    ->orderBy('approved_date', 'desc');
                break;
            case 'lovedBeatmapsets':
                $transformer = new BeatmapsetTransformer();
                $includes = ['beatmaps'];
                $query = $this->user->profileBeatmapsetsLoved()
                    ->orderBy('approved_date', 'desc');
                break;
            case 'nominatedBeatmapsets':
                $transformer = new BeatmapsetTransformer();
                $includes = ['beatmaps'];
                $query = $this->user->profileBeatmapsetsNominated()
                    ->orderBy('approved_date', 'desc');
                break;
            case 'rankedBeatmapsets':
                $transformer = new BeatmapsetTransformer();
                $includes = ['beatmaps'];
                $query = $this->user->profileBeatmapsetsRanked()
                    ->orderBy('approved_date', 'desc');
                break;
            case 'pendingBeatmapsets':
                $transformer = new BeatmapsetTransformer();
                $includes = ['beatmaps'];
                $query = $this->user->profileBeatmapsetsPending()
                    ->orderBy('last_update', 'desc');
                break;

            // Event
            case 'recentActivity':
                $transformer = new EventTransformer();
                $query = $this->user->events()->recent(ScoreSearchParams::showLegacyForUser(\Auth::user()));
                break;

            // KudosuHistory
            case 'recentlyReceivedKudosu':
                $transformer = new KudosuHistoryTransformer();
                $query = $this->user->receivedKudosu()
                    ->with('post', 'post.topic', 'giver')
                    ->with(['kudosuable' => function (MorphTo $morphTo) {
                        $morphTo->morphWith([BeatmapDiscussion::class => ['beatmap', 'beatmapset']]);
                    }])
                    ->orderBy('exchange_id', 'desc');
                break;

            case 'scoreReplayStats':
                $transformer = new ScoreReplayStatsTransformer();
                $includes = ScoreReplayStatsTransformer::USER_PROFILE_INCLUDES;
                $query = $this->user->scoreReplayStats()
                    ->whereHas('score.beatmap')
                    ->orderByDesc('watch_count')
                    ->with(ScoreReplayStatsTransformer::USER_PROFILE_INCLUDES_PRELOAD);
                break;

            // Score
            case 'scoresBest':
                $transformer = new ScoreTransformer();
                $includes = [...ScoreTransformer::USER_PROFILE_INCLUDES, 'weight'];
                $collection = $this->user->beatmapBestScores(
                    $this->mode,
                    $perPage,
                    $offset,
                    ScoreTransformer::USER_PROFILE_INCLUDES_PRELOAD
                );
                Score::preloadDifficultyRatings($collection, $this->mode);
                $userRelationColumn = 'user';
                break;
            case 'scoresFirsts':
                $transformer = new ScoreTransformer();
                $includes = ScoreTransformer::USER_PROFILE_INCLUDES;
                $query = $this
                    ->user
                    ->scoresFirst($this->mode, ScoreSearchParams::showLegacyForUser(\Auth::user()))
                    ->default()
                    ->with(prefix_strings('score.', ScoreTransformer::USER_PROFILE_INCLUDES_PRELOAD))
                    ->orderByDesc('score_id');
                $userRelationColumn = 'user';
                $collectionFn = fn ($scoreFirst) => Score::preloadDifficultyRatings($scoreFirst->map->score, $this->mode);
                break;
            case 'scoresPinned':
                $transformer = new ScoreTransformer();
                $includes = ScoreTransformer::USER_PROFILE_INCLUDES;
                $query = $this->user
                    ->scorePins()
                    ->forRuleset($this->mode)
                    ->withVisibleScore()
                    ->with(array_map(fn ($include) => "score.{$include}", ScoreTransformer::USER_PROFILE_INCLUDES_PRELOAD))
                    ->reorderBy('display_order', 'asc');
                $collectionFn = fn ($pins) => Score::preloadDifficultyRatings($pins->map->score, $this->mode);
                $userRelationColumn = 'user';
                break;
            case 'scoresRecent':
                $transformer = new ScoreTransformer();
                $includes = ScoreTransformer::USER_PROFILE_INCLUDES;
                $query = $this->user->soloScores()
                    ->recent($this->mode, $options['includeFails'] ?? false)
                    ->reorderBy('ended_at', 'desc')
                    ->with(ScoreTransformer::USER_PROFILE_INCLUDES_PRELOAD);
                $userRelationColumn = 'user';
                $collectionFn = fn ($scores) => Score::preloadDifficultyRatings($scores, $this->mode);
                break;
        }

        if (!isset($collection)) {
            $collection = $query->limit($perPage)->offset($offset)->get();

            if (isset($collectionFn)) {
                $collection = $collectionFn($collection);
            }
        }

        if (isset($userRelationColumn)) {
            foreach ($collection as $item) {
                $item->setRelation($userRelationColumn, $this->user);
            }
        }

        return json_collection($collection, $transformer, $includes ?? []);
    }

    private function getExtraSection(string $section)
    {
        // TODO: replace with cursor.
        $items = $this->getExtra($section, [], static::PER_PAGE[$section] + 1);
        $hasMore = count($items) > static::PER_PAGE[$section];
        if ($hasMore) {
            array_pop($items);
        }

        $response = [
            'items' => $items,
            'pagination' => [
                'hasMore' => $hasMore,
            ],
        ];

        $count = $this->user->profileCount()->get($section, $this->mode);
        if ($count !== null) {
            $response['count'] = $count;
        }

        return $response;
    }

    private function showUserIncludes()
    {
        static $apiIncludes = [
            // historical
            'beatmap_playcounts_count',
            'monthly_playcounts',
            'replays_watched_counts',
            'scores_recent_count',

            // beatmapsets
            'favourite_beatmapset_count',
            'graveyard_beatmapset_count',
            'guest_beatmapset_count',
            'loved_beatmapset_count',
            'nominated_beatmapset_count',
            'pending_beatmapset_count',
            'ranked_beatmapset_count',

            // top scores
            'scores_best_count',
            'scores_first_count',
            'scores_pinned_count',
        ];

        $userIncludes = [
            ...UserTransformer::PROFILE_HEADER_INCLUDES,
            'account_history',
            'current_season_stats',
            'current_user_attributes',
            'daily_challenge_user_stats',
            'matchmaking_stats.pool',
            'matchmaking_stats.recent_history',
            'page',
            'pending_beatmapset_count',
            'rank_highest',
            'rank_history',
            'statistics',
            'statistics.country_rank',
            'statistics.rank',
            'statistics.variants',
            'team',
            'user_achievements',
        ];

        if (is_api_request()) {
            // TODO: deprecate
            $userIncludes = array_merge($userIncludes, $apiIncludes);
        }

        if (priv_check('UserSilenceShowExtendedInfo')->can() && !is_api_request()) {
            $userIncludes[] = 'account_history.actor';
            $userIncludes[] = 'account_history.supporting_url';
        }

        return $userIncludes;
    }

    private function fillDeprecatedDuplicateFields(array $userJson): array
    {
        static $map = [
            'rankHistory' => 'rank_history',
            'ranked_and_approved_beatmapset_count' => 'ranked_beatmapset_count',
            'unranked_beatmapset_count' => 'pending_beatmapset_count',
        ];

        foreach ($map as $legacyKey => $key) {
            if (array_key_exists($key, $userJson)) {
                $userJson[$legacyKey] = $userJson[$key];
            }
        }

        return $userJson;
    }

    private function storeUser(array $rawParams, ?array $clientTokenData, string $source)
    {
        if (!$GLOBALS['cfg']['osu']['user']['allow_registration']) {
            return abort(403, 'User registration is currently disabled');
        }

        $ip = Request::ip();

        // TomYum: banned addresses are refused by TomYumRegistrationGuard below, with a message that says why.

        $params = get_params($rawParams, 'user', [
            'password',
            'user_email',
            'username',
        ], ['null_missing' => true]);
        $countryCode = request_country();
        $params['user_ip'] = $ip;
        $params['country_acronym'] = $countryCode;
        $params['user_lang'] = \App::getLocale();

        $registration = new UserRegistration($params);

        try {
            $registration->assertValid();

            // TomYum: the sign-up rules (IP bans, 1 account per network a day, no VPN, proxy or
            // hosting network), the same ones stable's sign-up goes through (TomYumRegistrationGuard).
            $isCheck = get_bool($rawParams['check'] ?? null) ?? false;
            $blocked = TomYumRegistrationGuard::check($ip, $source, $isCheck, $params['username'], $countryCode);
            if ($blocked !== null) {
                return error_popup($blocked['message'], 403);
            }

            if ($isCheck) {
                return response()->noContent();
            }

            $throttleKey = 'registration:asn:'.app('ip2asn')->lookup($ip);

            if (app(RateLimiter::class)->tooManyAttempts($throttleKey, 10)) {
                abort(429);
            }

            if ($clientTokenData !== null) {
                $validationResult = ClientCheck::validateToken($clientTokenData);

                if ($validationResult !== null && $validationResult !== ClientCheck::SUCCESS) {
                    abort(422, $validationResult);
                }
            }

            $registration->save();
            app(RateLimiter::class)->hit($throttleKey, 600);

            $user = $registration->user();
            // TomYum: counts for the 1 account per network a day rule.
            TomYumRegistrationGuard::created($ip, $source, $user->getKey(), $user->username, $countryCode);

            // report unknown country code but ignore non-country from cloudflare
            if (
                $countryCode !== null
                && $countryCode !== 'T1'
                && app('countries')->byCode($countryCode) === null
            ) {
                app('sentry')->getClient()->captureMessage(
                    'User registered from unknown country',
                    null,
                    (new Scope())
                        ->setTag('country', $countryCode)
                        ->setExtra('ip', $ip)
                        ->setExtra('user_id', $user->getKey())
                );
            }

            if (is_json_request()) {
                return json_item($user->fresh(), new CurrentUserTransformer());
            } else {
                $this->login($user);
                session()->flash('popup', osu_trans('users.store.saved'));

                return ujs_redirect(route('home'));
            }
        } catch (ValidationException $e) {
            return ModelNotSavedException::makeResponse($e, [
                'user' => $registration->user(),
            ]);
        }
    }
}
