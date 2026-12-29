<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Models\Solo;

use App\Enums\Ruleset;
use App\Enums\ScoreRank;
use App\Exceptions\InvariantException;
use App\Interfaces\ScoreReplayFileInterface;
use App\Libraries\Score\LegacyReplayFile;
use App\Libraries\Score\ReplayFile;
use App\Libraries\Score\ScoringMode;
use App\Libraries\Score\UserRank;
use App\Libraries\Search\ScoreSearchParams;
use App\Models\Beatmap;
use App\Models\Build;
use App\Models\Count;
use App\Models\Model;
use App\Models\Multiplayer\ScoreLink as MultiplayerScoreLink;
use App\Models\Score as LegacyScore;
use App\Models\ScoreReplayStats;
use App\Models\ScoreToken;
use App\Models\Traits;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LaravelRedis;

/**
 * @property float $accuracy
 * @property int $beatmap_id
 * @property int $build_id
 * @property ScoreData $data
 * @property \Carbon\Carbon|null $ended_at
 * @property string|null $ended_at_json
 * @property bool $has_replay
 * @property int $id
 * @property int $legacy_score_id
 * @property int $legacy_total_score
 * @property int $max_combo
 * @property bool $passed
 * @property float $pp
 * @property bool $preserve
 * @property string $rank
 * @property bool $ranked
 * @property int $ruleset_id
 * @property \Carbon\Carbon|null $started_at
 * @property string|null $started_at_json
 * @property int $total_score
 * @property int $unix_updated_at
 * @property User $user
 * @property int $user_id
 */
class Score extends Model implements Traits\ReportableInterface
{
    use Traits\Reportable;
    use Traits\WithDbCursorHelper;
    use Traits\WithWeightedPp;

    const DEFAULT_SORT = 'old';

    const SORTS = [
        'old' => [['column' => 'id', 'order' => 'ASC']],
    ];

    public $timestamps = false;

    protected $casts = [
        'data' => ScoreData::class,
        'ended_at' => 'datetime',
        'has_replay' => 'boolean',
        'passed' => 'boolean',
        'preserve' => 'boolean',
        'ranked' => 'boolean',
        'started_at' => 'datetime',
    ];

    public static function createFromJsonOrExplode(array $params): static
    {
        $params['data'] = [
            'maximum_statistics' => $params['maximum_statistics'] ?? [],
            'mods' => $params['mods'] ?? [],
            'statistics' => $params['statistics'] ?? [],
            'total_score_without_mods' => $params['total_score_without_mods'] ?? null,
        ];
        unset(
            $params['maximum_statistics'],
            $params['mods'],
            $params['statistics'],
            $params['total_score_without_mods'],
        );

        $score = new static($params);

        $score->assertCompleted();

        // this should potentially just be validation rather than applying this logic here, but
        // older lazer builds potentially submit incorrect details here (and we still want to
        // accept their scores.
        if (!$score->passed) {
            $score->rank = 'F';
        }

        $score->saveOrExplode();

        return $score;
    }

    /** TomYum: whether a play uses Relax or Autopilot (lazer's mods, as parsed). */
    public static function hasRelaxMod(array $mods): bool
    {
        return count(array_intersect(array_column($mods, 'acronym'), ['RX', 'AP'])) > 0;
    }

    /**
     * TomYum: whether every mod of a play is ranked here: by osu!, or by staff (Admin panel > Ranked
     * mods), as tomyum_ranked_mods has them (the score processor's list, which gives pp by it too).
     * A mod osu! ranks only with its default settings (DT at 1.2x, HD with a setting) isn't, as in osu!
     * and the processor (TomYumRankedModSettings); one staff made ranked is, whatever its settings.
     * Relax and Autopilot never are (they have TomYum's relax leaderboards). Without the list (the
     * processor hasn't made it yet), only those two and changed settings are left out.
     */
    public static function allModsRanked(int $rulesetId, array $mods): bool
    {
        // TomYum: a custom ruleset has no ranked mods list; its automation mods are never ranked. Its Relax and
        // Autopilot plays are: they go on its own Relax / Autopilot boards (TomYumCustomRulesets::VARIANTS).
        if (\App\Libraries\TomYumCustomRulesets::isCustomId($rulesetId)) {
            return \App\Libraries\TomYumCustomRulesets::modsRanked($mods, $rulesetId);
        }
        if (static::hasRelaxMod($mods) || \App\Libraries\TomYumRankedModSettings::hasUnrankedRelaxSettings($mods)) {
            return false;
        }

        // Kept a minute (the site's workers live long; staff changes apply within it). false: no list.
        $ranked = \Cache::remember("tomyum_ranked_mods:v2:{$rulesetId}", 60, function () use ($rulesetId) {
            try {
                $rows = \DB::table('tomyum_ranked_mods')->where('ruleset_id', $rulesetId)->get(['acronym', 'osu_ranked', 'ranked']);
            } catch (\Throwable) {
                return false;
            }

            return $rows->isEmpty() ? false : [
                'osu' => $rows->filter(fn ($row) => $row->osu_ranked)->pluck('acronym')->all(),
                'staff' => $rows->filter(fn ($row) => $row->ranked)->pluck('acronym')->all(),
            ];
        });

        foreach ($mods as $mod) {
            $acronym = ((array) $mod)['acronym'] ?? null;
            if ($ranked !== false && in_array($acronym, $ranked['staff'], true)) {
                continue;
            }
            if ($ranked !== false && !in_array($acronym, $ranked['osu'], true)) {
                return false;
            }
            if (!\App\Libraries\TomYumRankedModSettings::keepsRanked($rulesetId, $mod)) {
                return false;
            }
        }

        return true;
    }

    public static function extractParams(array $rawParams, ScoreToken|MultiplayerScoreLink $scoreToken): array
    {
        $params = get_params($rawParams, null, [
            'accuracy:float',
            'max_combo:int',
            'maximum_statistics:array',
            'mods:array',
            'passed:bool',
            'rank:string',
            'statistics:array',
            'total_score:int',
            'total_score_without_mods:int',
        ]);

        $params['maximum_statistics'] ??= [];
        $params['statistics'] ??= [];

        // TomYum: a custom ruleset's mods are its own (osu-web's mod list doesn't know them): kept as sent, cleaned.
        $params['mods'] = \App\Libraries\TomYumCustomRulesets::isCustomId($scoreToken->ruleset_id)
            ? \App\Libraries\TomYumCustomRulesets::cleanMods($params['mods'] ?? [], $scoreToken->ruleset_id)
            : app('mods')->parseInputArray($scoreToken->ruleset_id, $params['mods'] ?? []);

        $params['beatmap_id'] = $scoreToken->beatmap_id;
        $params['build_id'] = $scoreToken->build_id;
        $params['ended_at'] = new \DateTime();
        $params['ruleset_id'] = $scoreToken->ruleset_id;
        $params['started_at'] = $scoreToken->created_at;
        $params['user_id'] = $scoreToken->user_id;

        $params['passed'] ??= false;
        $params['preserve'] = $params['passed'];

        $beatmap = $scoreToken->beatmap;
        // anything that have leaderboard
        // TomYum: a play with a mod that isn't ranked here (Relax and Autopilot among them: they have
        // TomYum's own leaderboards) gets no pp, so it stays out of the leaderboards, grade counts and
        // ranked score too (ppy's processor counts every ranked play there).
        $params['ranked'] = $params['passed'] && $beatmap !== null && $beatmap->approved > 0
            && static::allModsRanked($scoreToken->ruleset_id, $params['mods']);

        return $params;
    }

    public static function preloadDifficultyRatings(Collection $scores, string $rulesetName): Collection
    {
        // Technically the ruleset can be derived from the scores but the
        // parameter should imply that the scores must have uniform ruleset.
        $rulesetId = Beatmap::MODES[$rulesetName];

        if ($rulesetId !== 0) {
            $preload = false;
            foreach ($scores as $score) {
                if ($score->beatmap->playmode !== $rulesetId) {
                    $preload = true;
                    break;
                }
            }
            if ($preload) {
                $scores->loadMissing([
                    'beatmap.baseDifficultyRatings' => fn ($q) => $q->where('mode', $rulesetId),
                ]);
            }
        }

        return $scores;
    }

    public function beatmap()
    {
        return $this->belongsTo(Beatmap::class, 'beatmap_id');
    }

    public function build()
    {
        return $this->belongsTo(Build::class, 'build_id');
    }

    public function legacyReplayViewCount(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'legacy_replay_view_count_type', 'legacy_best_id');
    }

    public function legacyScore(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'legacy_score_type', 'legacy_best_id');
    }

    public function replayStats()
    {
        return $this->hasOne(ScoreReplayStats::class, 'score_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function processHistory()
    {
        return $this->hasOne(ScoreProcessHistory::class, 'score_id');
    }

    public function scopeDefault(Builder $query): Builder
    {
        return $query->whereHas('beatmap');
    }

    /**
     * This should only be sorted by primary key(s)
     */
    public function scopeForListing(Builder $query): Builder
    {
        return $query->where('ranked', true)
            ->whereHas('user', fn ($q) => $q->default())
            ->from(\DB::raw("{$this->getTable()} FORCE INDEX (PRIMARY)"))
            ->leftJoinRelation('processHistory')
            ->select([$query->qualifyColumn('*'), 'processed_version']);
    }

    public function scopeForRuleset(Builder $query, string $ruleset): Builder
    {
        return $query->where('ruleset_id', Beatmap::MODES[$ruleset]);
    }

    public function scopeIncludeFails(Builder $query, bool $includeFails): Builder
    {
        return $includeFails
            ? $query
            : $query->where('passed', true);
    }

    /**
     * This should match the one used in osu-elastic-indexer.
     */
    public function scopeIndexable(Builder $query): Builder
    {
        return $query
            ->where('preserve', true)
            ->where('ranked', true)
            ->whereHas('user', fn (Builder $q): Builder => $q->default());
    }

    /**
     * This should only be used for user recent scores, not anything else
     */
    public function scopeRecent(Builder $query, string $ruleset, bool $includeFails): Builder
    {
        $minTime = CarbonImmutable::now()->subDays(1);

        return $query
            // ensure correct index is used
            ->from(\DB::raw("{$this->getTable()} FORCE INDEX (user_ruleset_index)"))
            ->default()
            ->forRuleset($ruleset)
            ->includeFails($includeFails)
            // TomYum: Relax/Autopilot plays are their modes' (TomYum's lists), not the vanilla ruleset's.
            ->whereRaw("JSON_SEARCH(data, 'one', 'RX', NULL, '$.mods[*].acronym') IS NULL")
            ->whereRaw("JSON_SEARCH(data, 'one', 'AP', NULL, '$.mods[*].acronym') IS NULL")
            // unix_updated_at may be updated arbitrarily, so also filter by `ended_at` to ensure
            // only recent scores are returned.
            ->where('ended_at', '>', $minTime)
            // we still want to filter by `unix_updated_at` to make the query efficient (is in the PK).
            ->where('unix_updated_at', '>', $minTime->getTimestamp())
            // ensure correct partition in production
            ->where('preserve', '>=', 0);
    }

    public function scopeVisibleUsers(Builder $query): Builder
    {
        return $query->whereHas('user', fn ($userQuery) => $userQuery->default());
    }

    public function getAttribute($key)
    {
        return match ($key) {
            'accuracy',
            'beatmap_id',
            'build_id',
            'id',
            'legacy_score_id',
            'legacy_total_score',
            'max_combo',
            'pp',
            'ruleset_id',
            'total_score',
            'unix_updated_at',
            'user_id' => $this->getRawAttribute($key),

            'rank' => $this->getRawAttribute($key) ?? 'F',

            'data' => $this->getClassCastableAttributeValue($key, $this->getRawAttribute($key)),

            'has_replay',
            'passed',
            'preserve' => (bool) $this->getRawAttribute($key),

            'ranked' => (bool) ($this->getRawAttribute($key) ?? true),

            'ended_at',
            'started_at' => $this->getTimeFast($key),

            'best_id' => null,

            'is_perfect_combo' => $this->isPerfectCombo(),
            'legacy_perfect' => $this->isPerfectLegacyCombo(),

            'legacy_best_id' => $this->getLegacyBestId(),
            'legacy_replay_view_count_type' => $this->getLegacyReplayViewCountType(),
            'legacy_score_type' => $this->getLegacyScoreType(),

            'beatmap',
            'build',
            'legacyReplayViewCount',
            'legacyScore',
            'performance',
            'processHistory',
            'reportedIn',
            'replayStats',
            'user' => $this->getRelationValue($key),
        };
    }

    #[\Override]
    public function getAttributeFromArray($key)
    {
        return match ($key) {
            'legacy_best_id',
            'legacy_replay_view_count_type',
            'legacy_score_type' => $this->getAttribute($key),
            default => parent::getAttributeFromArray($key),
        };
    }

    public function assertCompleted(): void
    {
        if (ScoreRank::tryFrom($this->rank ?? '') === null) {
            throw new InvariantException("'{$this->rank}' is not a valid rank.");
        }

        if ($this->accuracy === null || $this->accuracy < 0 || $this->accuracy > 1) {
            throw new InvariantException('Invalid accuracy.');
        }

        // int (as per es schema)
        if ($this->total_score === null || $this->total_score <= 0 || $this->total_score > 2147483647) {
            throw new InvariantException('Invalid total_score.');
        }

        // int (no data type enforcement as this goes into the json, but just to match total_score)
        if (
            $this->data->totalScoreWithoutMods !== null
            && ($this->data->totalScoreWithoutMods < 0 || $this->data->totalScoreWithoutMods > 2147483647)
        ) {
            throw new InvariantException('Invalid total_score_without_mods.');
        }

        foreach (['max_combo', 'passed'] as $field) {
            if (!present($this->$field)) {
                throw new InvariantException("field missing: '{$field}'");
            }
        }

        // TomYum: the column is unsigned (a negative combo was a 500).
        if ($this->max_combo < 0 || $this->max_combo > 2147483647) {
            throw new InvariantException('Invalid max_combo.');
        }

        // TomYum: rate mods' own speed must be one the game offers (it's stored and shown as sent).
        foreach ($this->data->mods as $mod) {
            $mod = (array) $mod;
            $speed = ((array) ($mod['settings'] ?? []))['speed_change'] ?? null;
            [$min, $max] = match ($mod['acronym'] ?? null) {
                'DT', 'NC' => [1.01, 2.0],
                'HT', 'DC' => [0.5, 0.99],
                default => [null, null],
            };
            if ($min !== null && $speed !== null && (!is_numeric($speed) || $speed < $min - 1e-6 || $speed > $max + 1e-6)) {
                throw new InvariantException('Invalid speed_change.');
            }
        }

        if ($this->data->statistics->isEmpty()) {
            throw new InvariantException("field cannot be empty: 'statistics'");
        }

        // TomYum: osu-web doesn't know a custom ruleset's mods, so which go together is the ruleset's own business.
        if (!\App\Libraries\TomYumCustomRulesets::isCustomId($this->ruleset_id)) {
            app('mods')->assertValidExclusivity(
                $this->ruleset_id,
                array_column($this->data->mods, 'acronym')
            );
        }

        $this->assertPossibleOnBeatmap();
    }

    /**
     * TomYum: the client's numbers must fit the map, like stable's ScoreChecks.MapProblem: no more
     * judgements than the map has objects, no combo over the map's max combo, and no pass faster
     * than the map can be played. Without these a scripted PUT with made-up statistics earns full
     * pp (the score processor trusts them). Converts aren't checked (their object count and combo
     * aren't the map's), nor catch's judgements (every droplet is one) or mania's combo.
     */
    private function assertPossibleOnBeatmap(): void
    {
        foreach ([$this->data->statistics, $this->data->maximumStatistics] as $statistics) {
            foreach ($statistics->attributes as $value) {
                // TomYum: and bounded: a count near int max overflowed the score processor's sums.
                if ($value < 0 || $value > static::MAX_STATISTIC) {
                    throw new InvariantException('Invalid statistics.');
                }
            }
        }

        // TomYum: osu!'s own rulesets: no result more often than the play could give it, a score within what the play can
        // give, and an accuracy and rank that match the judgements. (A custom ruleset's are its own.)
        if (!\App\Libraries\TomYumCustomRulesets::isCustomId($this->ruleset_id)) {
            $this->assertStatisticsConsistent();
        }

        $beatmap = $this->beatmap;
        if ($beatmap === null) {
            return;
        }
        // A custom ruleset's judgements and combo aren't the map's own, but how long it takes to play is.
        if ((int) $beatmap->playmode !== (int) $this->ruleset_id) {
            if (\App\Libraries\TomYumCustomRulesets::isCustomId($this->ruleset_id)) {
                $this->assertPlayLength($beatmap);
            }

            return;
        }

        // One basic judgement per object (a slider or spinner is one); a mania hold note judges
        // its head and its tail. Mania has no sliders or spinners: its hold notes are in one of the
        // two counts (the game server's uploads put them under spinners).
        $objects = $this->ruleset_id === Beatmap::MODES['mania']
            ? $beatmap->countNormal + 2 * ($beatmap->countSlider + $beatmap->countSpinner)
            : $beatmap->countNormal + $beatmap->countSlider + $beatmap->countSpinner;
        if ($this->ruleset_id !== Beatmap::MODES['fruits'] && $objects > 0) {
            foreach ([$this->data->statistics, $this->data->maximumStatistics] as $statistics) {
                $judged = 0;
                foreach (['miss', 'meh', 'ok', 'good', 'great', 'perfect'] as $field) {
                    $judged += $statistics->$field;
                }
                if ($judged > $objects) {
                    throw new InvariantException("{$judged} judgements on a map of {$objects} objects.");
                }
            }
        }

        // Same margin as stable: today's max combo can be a little under what a client counts.
        $mapCombo = $beatmap->max_combo ?? 0;
        if ($this->ruleset_id !== Beatmap::MODES['mania'] && $mapCombo > 0 && $this->max_combo > $mapCombo + max(5, intdiv($mapCombo, 50))) {
            throw new InvariantException("A combo of {$this->max_combo} on a map with {$mapCombo}.");
        }

        $this->assertPlayLength($beatmap);
    }

    /** TomYum: the most any one judgement count may be (a long map has a few thousand). */
    private const MAX_STATISTIC = 10_000_000;

    /** TomYum: lazer's base value of each judgement that counts for accuracy (its ScoreProcessor). */
    private const ACCURACY_VALUES = [
        'perfect' => 315, 'great' => 300, 'good' => 200, 'ok' => 100, 'meh' => 50,
        'small_tick_hit' => 10, 'large_tick_hit' => 30, 'slider_tail_hit' => 150,
    ];

    /**
     * TomYum: the client's numbers must agree with each other. Without this a scripted PUT could claim 100% SS over 200
     * misses, or a 2-billion score with ordinary judgements (ranked #1 and +2 B ranked score).
     */
    private function assertStatisticsConsistent(): void
    {
        $statistics = $this->data->statistics->attributes;
        $maximum = $this->data->maximumStatistics->attributes;

        if ($maximum !== []) {
            foreach ($statistics as $key => $value) {
                if (isset($maximum[$key]) && $value > $maximum[$key]) {
                    throw new InvariantException("More {$key} than the play has.");
                }
            }
        }

        // Standardised score is at most 1,000,000 plus bonus (spinner spins = 50, catch bananas = 200, taiko strong
        // hits = 50 * 7 = 350); mods' multipliers can reach ~2.35x in osu! (HR + DT 2.0x + BL + FL). Bonus comes at a
        // handful per second of play at most.
        $bonusCount = ($statistics['small_bonus'] ?? 0) + ($statistics['large_bonus'] ?? 0);
        $drain = $this->beatmap?->hit_length ?? 0;
        if ($drain > 0 && $bonusCount > 50 * ($drain + 10)) {
            throw new InvariantException('Invalid bonus statistics.');
        }
        $largeBonusValue = match ((int) $this->ruleset_id) {
            Beatmap::MODES['taiko'] => 350,
            Beatmap::MODES['fruits'] => 200,
            default => 50,
        };
        $most = 1_000_000 + 10 * ($statistics['small_bonus'] ?? 0) + $largeBonusValue * ($statistics['large_bonus'] ?? 0);
        $maxWithMods = (int) ceil(2.5 * $most);
        if (($this->data->totalScoreWithoutMods ?? 0) > $most || $this->total_score > $maxWithMods) {
            throw new InvariantException('Invalid total_score.');
        }

        // Accuracy as lazer works it out from the judgements (osu!: checked against every pass on the server). The other
        // rulesets weigh some judgements their own way, so for them only an impossible perfect is refused.
        $perfectClaim = $this->accuracy >= 1 || in_array($this->rank, ['X', 'XH'], true);
        if ($this->passed && $maximum !== [] && $this->ruleset_id === Beatmap::MODES['osu']) {
            $hit = 0;
            $max = 0;
            foreach (static::ACCURACY_VALUES as $key => $value) {
                $hit += $value * ($statistics[$key] ?? 0);
                $max += $value * ($maximum[$key] ?? 0);
            }
            if ($max > 0) {
                $accuracy = $hit / $max;
                if (abs($accuracy - $this->accuracy) > 0.001 || ($perfectClaim && $accuracy < 1 - 1e-9)) {
                    throw new InvariantException('Accuracy does not match the judgements.');
                }
            }
        } elseif ($perfectClaim) {
            foreach (['miss', 'meh', 'ok', 'good', 'large_tick_miss', 'small_tick_miss'] as $key) {
                if (($statistics[$key] ?? 0) > 0) {
                    throw new InvariantException('Accuracy does not match the judgements.');
                }
            }
        }
    }

    /**
     * TomYum: the token is made when the play starts and the PUT stamped when it arrives, both by us. A pass needs at
     * least the map's drain time at the fastest rate its mods allow; 80% of it leaves room for clocks and rounding
     * (real DT plays here take 105% or more).
     */
    private function assertPlayLength(Beatmap $beatmap): void
    {
        if ($this->passed && $beatmap->hit_length >= 10 && $this->started_at !== null && $this->ended_at !== null) {
            $seconds = $this->ended_at->getTimestamp() - $this->started_at->getTimestamp();
            $needed = $beatmap->hit_length / static::fastestRate($this->data->mods) * 0.8;
            if ($seconds < $needed) {
                throw new InvariantException('This play ended faster than the beatmap can be played.');
            }
        }
    }

    /** TomYum: the highest playback rate a play's mods reach (rate mods' own settings included). */
    private static function fastestRate(array $mods): float
    {
        $rate = 1.0;
        foreach ($mods as $mod) {
            $mod = (array) $mod;
            $settings = (array) ($mod['settings'] ?? []);
            $modRate = match ($mod['acronym'] ?? null) {
                'DT', 'NC' => $settings['speed_change'] ?? 1.5,
                'HT', 'DC' => $settings['speed_change'] ?? 0.75,
                'WU', 'WD' => max($settings['initial_rate'] ?? 1.0, $settings['final_rate'] ?? ($mod['acronym'] === 'WU' ? 1.5 : 0.75)),
                // Adaptive Speed goes as fast as 2x.
                'AS' => 2.0,
                default => 1.0,
            };
            $rate = max($rate, (float) $modRate);
        }

        // No rate mod goes past 2x, so made-up settings can't shrink the check.
        return min($rate, 2.0);
    }

    public function getClassicTotalScore(): int
    {
        // TomYum: a custom ruleset's score has no classic form here: it's its own total.
        if (\App\Libraries\TomYumCustomRulesets::isCustomId($this->ruleset_id)) {
            return $this->total_score;
        }

        return ScoringMode::convertToClassic(
            Ruleset::from($this->ruleset_id),
            $this->total_score,
            $this->maxBasicJudgements(),
        );
    }

    public function getMode(): string
    {
        // TomYum: a custom ruleset plays converted osu! maps; anything that needs one of osu!'s modes gets that one.
        return Beatmap::modeStr($this->ruleset_id) ?? 'osu';
    }

    public function isLegacy(): bool
    {
        return $this->legacy_score_id !== null;
    }

    public function isPerfectCombo(): bool
    {
        return $this->passed && $this->max_combo === $this->maxAchievableCombo();
    }

    /**
     * Only returns anything if different from isPerfectCombo
     */
    public function isPerfectLegacyCombo(): ?bool
    {
        // This is best effort as there's no way to re-generate the correct
        // value short of checking the source legacy score.
        if ($this->ruleset_id === Ruleset::mania->value) {
            if (!$this->passed) {
                return false;
            }

            static $noPerfect = [
                'combo_break',
                'large_tick_miss',
                'meh',
                'miss',
                'ok',
            ];

            $statistics = $this->data->statistics;
            foreach ($noPerfect as $field) {
                if ($statistics->$field !== 0) {
                    return false;
                }
            }

            $hits = $statistics->good + $statistics->great + $statistics->perfect;
            $maxHits = $this->data->maximumStatistics->perfect;
            if ($hits !== $maxHits || $maxHits === 0) {
                return false;
            }

            if ($statistics->good / $maxHits >= 0.1) {
                return false;
            }

            return true;
        }

        return null;
    }

    /**
     * The value is only accurate if the instance was fetched with `forListing` scope
     */
    public function isProcessed(): ?bool
    {
        if ($this->legacy_score_id !== null) {
            return true;
        }

        if (array_key_exists('processed_version', $this->attributes)) {
            return $this->attributes['processed_version'] !== null;
        }

        $lastProcessedScoreId = request_attribute_remember(
            'last_processed_score_id',
            fn (): int => Count::lastProcessedScoreId()->count,
        );

        return $this->getKey() <= $lastProcessedScoreId;
    }

    public function makeLegacyEntry(): LegacyScore\Model
    {
        $data = $this->data;
        $statistics = $data->statistics;
        $legacyId = $this->legacy_score_id;
        $scoreClass = ($legacyId === null && $this->passed) || $legacyId > 0
            ? LegacyScore\Best\Model::getClass($this->getMode())
            : LegacyScore\Model::getClass($this->getMode());

        // Only attributes available to best model (and `pass`).
        $score = new $scoreClass([
            'beatmap_id' => $this->beatmap_id,
            'countmiss' => $statistics->miss,
            'date' => $this->getRawAttribute('ended_at'),
            'enabled_mods' => app('mods')->idsToBitset(array_column($data->mods, 'acronym')),
            'maxcombo' => $this->max_combo,
            'pass' => $this->passed,
            'perfect' => $this->legacy_perfect ?? $this->is_perfect_combo,
            'pp' => $this->pp,
            'replay' => $this->has_replay,
            'score' => $this->legacy_total_score,
            'user_id' => $this->user_id,
        ]);

        // TomYum: a custom ruleset's judgements are counted as osu!'s (great, ok, meh).
        switch (Ruleset::tryFrom($this->ruleset_id) ?? Ruleset::osu) {
            case Ruleset::osu:
                $score->count300 = $statistics->great;
                $score->count100 = $statistics->ok;
                $score->count50 = $statistics->meh;
                break;
            case Ruleset::taiko:
                $score->count300 = $statistics->great;
                $score->count100 = $statistics->ok;
                break;
            case Ruleset::catch:
                $score->count300 = $statistics->great;
                $score->count100 = $statistics->large_tick_hit;
                $score->countkatu = $statistics->small_tick_miss;
                $score->count50 = $statistics->small_tick_hit;
                break;
            case Ruleset::mania:
                $score->countgeki = $statistics->perfect;
                $score->count300 = $statistics->great;
                $score->countkatu = $statistics->good;
                $score->count100 = $statistics->ok;
                $score->count50 = $statistics->meh;
                break;
        }

        $score->recalculateRank();

        return $score;
    }

    public function maxAchievableCombo(): int
    {
        $ret = 0;

        /**
         * References:
         * - https://github.com/ppy/osu/wiki/Scoring
         * - https://github.com/ppy/osu/blob/012039ff90a2bf234418caef81792af0ffb4d123/osu.Game/Scoring/ScoreInfoExtensions.cs#L29-L34
         * - https://github.com/ppy/osu/blob/012039ff90a2bf234418caef81792af0ffb4d123/osu.Game/Rulesets/Scoring/HitResult.cs#L179-L202
         */
        static $affectsCombo = [
            // 'miss',
            'meh',
            'ok',
            'good',
            'great',
            'perfect',
            'large_tick_hit',
            // 'large_tick_miss',
            'legacy_combo_increase',
            // 'combo_break',
            'slider_tail_hit',
        ];

        $maximumStatistics = $this->data->maximumStatistics;
        foreach ($affectsCombo as $field) {
            $ret += $maximumStatistics->$field;
        }

        return $ret;
    }

    public function queueForProcessing(): void
    {
        LaravelRedis::lpush($GLOBALS['cfg']['osu']['scores']['processing_queue'], json_encode([
            'Score' => $this->getAttributes(),
        ]));
    }

    public function replayFile(): ?ScoreReplayFileInterface
    {
        return $this->has_replay
            ? (
                $this->isLegacy()
                    ? new LegacyReplayFile($this)
                    : new ReplayFile($this)
            ) : null;
    }

    public function trashed(): bool
    {
        return false;
    }

    public function url(): string
    {
        return route('scores.show', ['score' => $this->getKey()]);
    }

    public function userRank(?array $params = null): int
    {
        if (!$this->ranked || !$this->preserve) {
            return 0;
        }

        // Non-legacy score always has its rank checked against all score types.
        if (!$this->isLegacy()) {
            $params['is_legacy'] = null;
        }

        return UserRank::getRank(ScoreSearchParams::fromArray([
            ...($params ?? []),
            'beatmap_ids' => [$this->beatmap_id],
            'before_score' => $this,
            'ruleset_id' => $this->ruleset_id,
            'user' => $this->user,
        ]));
    }

    protected function newReportableExtraParams(): array
    {
        return [
            'reason' => 'Cheating',
            'user_id' => $this->user_id,
        ];
    }

    private function getLegacyBestId(): ?int
    {
        $bestId = $this->legacy_score_id;

        return $bestId === null || $bestId === 0 ? null : $bestId;
    }

    private function getLegacyReplayViewCountType(): ?string
    {
        return ($rulesetId = $this->ruleset_id) === null
            ? null
            : 'legacy_replay_view_count_'.Beatmap::modeStr($rulesetId);
    }

    private function getLegacyScoreType(): ?string
    {
        return ($rulesetId = $this->ruleset_id) === null
            ? null
            : 'score_best_'.Beatmap::modeStr($rulesetId);
    }

    /**
     * Shortcut for calculating the beatmap's object count using only the score.
     *
     * @see https://github.com/ppy/osu/blob/b535f7c51916ed09231b78aa422e6488cf9a2a12/osu.Game/Scoring/Legacy/ScoreInfoExtensions.cs#L28-L32 Client reference
     * @see https://github.com/ppy/osu/blob/b535f7c51916ed09231b78aa422e6488cf9a2a12/osu.Game/Rulesets/Scoring/HitResult.cs#L228-L243 Client reference (IsBasic)
     */
    private function maxBasicJudgements(): int
    {
        static $basicHitResults = [
            'none',
            'miss',
            'meh',
            'ok',
            'good',
            'great',
            'perfect',
        ];

        $count = 0;
        $maximumStatistics = $this->data->maximumStatistics;

        foreach ($basicHitResults as $field) {
            $count += $maximumStatistics->$field;
        }

        return $count;
    }
}
