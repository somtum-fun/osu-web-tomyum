<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// TomYum: indexes for the server's frequent "what's new since" polls, which scanned the whole table each time:
// the pp sync (solo_scores_process_history by processed_at, every ~2 s), and the server numbers
// (osu_banchostats by date, scores by ended_at). Named tomyum_* so they never clash with upstream's.
return new class extends Migration
{
    private const INDEXES = [
        ['solo_scores_process_history', 'processed_at', 'tomyum_processed_at'],
        ['osu_banchostats', 'date', 'tomyum_date'],
        ['scores', 'ended_at', 'tomyum_ended_at'],
    ];

    public function up(): void
    {
        foreach (static::INDEXES as [$table, $column, $name]) {
            if (!Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->index($column, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (static::INDEXES as [$table, , $name]) {
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
    }
};
