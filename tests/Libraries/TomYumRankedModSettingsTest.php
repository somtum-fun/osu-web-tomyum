<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\TomYumRankedModSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TomYumRankedModSettingsTest extends TestCase
{
    public static function dataProvider(): array
    {
        return [
            // No settings: osu! ranks it as is.
            'DT no settings' => [0, 'DT', [], true],
            'HD no settings' => [0, 'HD', [], true],
            // DT/HT/NC/DC: only the speed counts.
            'DT 1.2x' => [0, 'DT', ['speed_change' => 1.2], false],
            'DT 1.5x sent' => [0, 'DT', ['speed_change' => 1.5], true],
            'DT adjust pitch' => [0, 'DT', ['adjust_pitch' => true], true],
            'DT 1.504x rounds to 1.5x' => [0, 'DT', ['speed_change' => 1.504], true],
            'DT 1.51x' => [0, 'DT', ['speed_change' => 1.51], false],
            'DT 1.505x midpoint to even' => [0, 'DT', ['speed_change' => 1.505], true],
            'HT 0.6x' => [1, 'HT', ['speed_change' => 0.6], false],
            'NC 1.75x' => [2, 'NC', ['speed_change' => 1.75], false],
            'DC 0.75x sent' => [3, 'DC', ['speed_change' => 0.75], true],
            'DC 0.755x midpoint, odd step' => [3, 'DC', ['speed_change' => 0.755], false],
            // Settings osu! unranks for (UsesDefaultConfiguration).
            'HD fade approach circles only (osu)' => [0, 'HD', ['only_fade_approach_circles' => true], false],
            'EZ 0 retries' => [0, 'EZ', ['retries' => 0], false],
            'EZ 2 retries sent' => [2, 'EZ', ['retries' => 2], true],
            'FL bigger (osu)' => [0, 'FL', ['size_multiplier' => 1.5], false],
            'FL 0.95 as float rounds to 1' => [0, 'FL', ['size_multiplier' => 0.95], true],
            'FL no combo size (osu)' => [0, 'FL', ['combo_based_size' => false], false],
            'FL combo size (mania default off)' => [3, 'FL', ['combo_based_size' => true], false],
            'FL no combo size (mania default)' => [3, 'FL', ['combo_based_size' => false], true],
            'FL follow delay below range clamps to default' => [0, 'FL', ['follow_delay' => 50], true],
            'FL follow delay 240' => [0, 'FL', ['follow_delay' => 240], false],
            // A null setting stays at its default; an unknown one isn't osu!'s concern.
            'DT null speed' => [0, 'DT', ['speed_change' => null], true],
            'HD unknown setting' => [0, 'HD', ['something' => 1], true],
            // Mods with no ranked-relevant settings, or none for this ruleset.
            'HD on taiko' => [1, 'HD', ['anything' => true], true],
            'NF' => [0, 'NF', [], true],
            // Not a number where one belongs: unranked.
            'DT text speed' => [0, 'DT', ['speed_change' => 'fast'], false],
        ];
    }

    #[DataProvider('dataProvider')]
    public function testKeepsRanked(int $rulesetId, string $acronym, array $settings, bool $expected): void
    {
        $this->assertSame($expected, TomYumRankedModSettings::keepsRanked($rulesetId, ['acronym' => $acronym, 'settings' => $settings]));
    }

    public function testParsedModObject(): void
    {
        // As parseInputArray gives them (objects).
        $mod = (object) ['acronym' => 'DT', 'settings' => (object) ['speed_change' => 1.2]];

        $this->assertFalse(TomYumRankedModSettings::keepsRanked(0, $mod));
    }
}
