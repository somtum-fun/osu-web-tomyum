<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: players' daily rank on the variant boards (mania 4K/7K), which rank_history doesn't keep, for the
 * rankings' rank change column (tomyum:variant-ranks keeps it).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tomyum_variant_rank_history')) {
            return;
        }

        Schema::create('tomyum_variant_rank_history', function (Blueprint $table) {
            $table->unsignedInteger('user_id');
            $table->unsignedTinyInteger('ruleset_id');
            $table->string('variant', 16);
            $table->date('date');
            $table->unsignedInteger('rank');
            $table->primary(['user_id', 'ruleset_id', 'variant', 'date']);
            $table->index(['ruleset_id', 'variant', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_variant_rank_history');
    }
};
