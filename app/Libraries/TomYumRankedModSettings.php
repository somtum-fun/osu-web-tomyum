<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

/**
 * TomYum: lazer mods that osu! ranks only with their default settings (Ranked => UsesDefaultConfiguration, or for
 * DT/HT/NC/DC SpeedChange.IsDefault), so DT at 1.2x or HD with a setting is unranked, as osu! and the score processor
 * have it. Only the settings that make a mod unranked are listed (DT's adjust_pitch doesn't); a mod not listed is
 * ranked whatever its settings. A setting's value is taken the way osu!framework takes it: cast to its type, clamped
 * to its range, rounded to its precision (to even), then compared with the default.
 *
 * Generated from the score processor's own osu.Game build (each ranked mod, each setting changed, Ranked read back):
 * regenerate when the processor's osu.Game moves (TomYum deploy/score-processor). Per ruleset, mod, setting:
 * ['bool', default] or [type, default, min, max, precision].
 */
class TomYumRankedModSettings
{
    public const SETTINGS = [
        0 => [
            'DC' => ['speed_change' => ['double', 0.75, 0.5, 0.99, 0.01]],
            'DT' => ['speed_change' => ['double', 1.5, 1.01, 2.0, 0.01]],
            'EZ' => ['retries' => ['int', 2, 0, 10, 1]],
            'FL' => ['combo_based_size' => ['bool', true], 'follow_delay' => ['double', 120.0, 120.0, 1200.0, 120.0], 'size_multiplier' => ['float', 1.0, 0.5, 2.0, 0.1]],
            'HD' => ['only_fade_approach_circles' => ['bool', false]],
            'HT' => ['speed_change' => ['double', 0.75, 0.5, 0.99, 0.01]],
            'NC' => ['speed_change' => ['double', 1.5, 1.01, 2.0, 0.01]],
            'RX' => ['perfect_timing' => ['bool', false]],
        ],
        1 => [
            'DC' => ['speed_change' => ['double', 0.75, 0.5, 0.99, 0.01]],
            'DT' => ['speed_change' => ['double', 1.5, 1.01, 2.0, 0.01]],
            'FL' => ['combo_based_size' => ['bool', true], 'size_multiplier' => ['float', 1.0, 0.5, 1.5, 0.1]],
            'HT' => ['speed_change' => ['double', 0.75, 0.5, 0.99, 0.01]],
            'NC' => ['speed_change' => ['double', 1.5, 1.01, 2.0, 0.01]],
            'RX' => ['perfect_timing' => ['bool', false]],
        ],
        2 => [
            'DC' => ['speed_change' => ['double', 0.75, 0.5, 0.99, 0.01]],
            'DT' => ['speed_change' => ['double', 1.5, 1.01, 2.0, 0.01]],
            'EZ' => ['retries' => ['int', 2, 0, 10, 1]],
            'FL' => ['combo_based_size' => ['bool', true], 'size_multiplier' => ['float', 1.0, 0.5, 1.5, 0.1]],
            'HT' => ['speed_change' => ['double', 0.75, 0.5, 0.99, 0.01]],
            'NC' => ['speed_change' => ['double', 1.5, 1.01, 2.0, 0.01]],
            'RX' => ['perfect_timing' => ['bool', false]],
        ],
        3 => [
            'DC' => ['speed_change' => ['double', 0.75, 0.5, 0.99, 0.01]],
            'DT' => ['speed_change' => ['double', 1.5, 1.01, 2.0, 0.01]],
            'EZ' => ['retries' => ['int', 2, 0, 10, 1]],
            'FL' => ['combo_based_size' => ['bool', false], 'size_multiplier' => ['float', 1.0, 0.5, 3.0, 0.1]],
            'HT' => ['speed_change' => ['double', 0.75, 0.5, 0.99, 0.01]],
            'NC' => ['speed_change' => ['double', 1.5, 1.01, 2.0, 0.01]],
        ],
    ];

    /** Whether any Relax mod in $mods enables a non-default unranked setting (e.g. perfect_timing). */
    public static function hasUnrankedRelaxSettings(array $mods): bool
    {
        foreach ($mods as $mod) {
            $acronym = is_array($mod) ? ($mod['acronym'] ?? null) : (is_object($mod) ? ($mod->acronym ?? null) : null);
            if (!is_string($acronym) || strtoupper($acronym) !== 'RX') {
                continue;
            }
            $settings = is_array($mod) ? ($mod['settings'] ?? null) : (is_object($mod) ? ($mod->settings ?? null) : null);
            if (!is_array($settings) && !is_object($settings)) {
                continue;
            }
            $perfectTiming = ((array) $settings)['perfect_timing'] ?? null;
            if ($perfectTiming === true || $perfectTiming === 1 || $perfectTiming === '1' || (is_string($perfectTiming) && strcasecmp($perfectTiming, 'true') === 0)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a mod osu! ranks (osu_ranked) stays ranked with the settings it was played with. */
    public static function keepsRanked(int $rulesetId, array|object $mod): bool
    {
        $mod = (array) $mod;
        $known = static::SETTINGS[$rulesetId][$mod['acronym'] ?? ''] ?? null;
        if ($known === null) {
            return true;
        }

        foreach ((array) ($mod['settings'] ?? []) as $name => $value) {
            // A null setting is left at its default (the processor skips it).
            if ($value !== null && isset($known[$name]) && !static::isDefault($known[$name], $value)) {
                return false;
            }
        }

        return true;
    }

    private static function isDefault(array $setting, mixed $value): bool
    {
        if ($setting[0] === 'bool') {
            if (is_string($value) && in_array(strtolower($value), ['true', 'false'], true)) {
                $value = strtolower($value) === 'true';
            }

            return is_bool($value) && $value === $setting[1];
        }

        if (is_bool($value) || !is_numeric($value)) {
            return false;
        }
        [$type, $default, $min, $max, $precision] = $setting;
        $value = (float) $value;
        if ($type === 'int') {
            $value = round($value, 0, PHP_ROUND_HALF_EVEN);
        } elseif ($type === 'float') {
            $value = unpack('g', pack('g', $value))[1];
        }
        // The framework rounds in decimal, which keeps 15 significant digits of a double and 7 of a float.
        $format = $type === 'float' ? '%.7G' : '%.15G';
        $value = (float) sprintf($format, min(max($value, $min), $max));

        // Then to a multiple of the precision, half to even; the default is a multiple of it. So it stays the
        // default strictly between the two midpoints around it, and on them only when the default's step is even.
        $low = (float) sprintf($format, $default - $precision / 2);
        $high = (float) sprintf($format, $default + $precision / 2);
        if ($value > $low && $value < $high) {
            return true;
        }
        if ($value === $low || $value === $high) {
            return ((int) round($default / $precision)) % 2 === 0;
        }

        return false;
    }
}
