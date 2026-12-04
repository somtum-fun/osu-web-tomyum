<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use App\Libraries\Elasticsearch\Es;
use App\Models\Beatmapset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('osu_beatmapsets', 'ai_generated')) {
            Schema::table('osu_beatmapsets', function (Blueprint $table) {
                $table->boolean('ai_generated')->default(false)->nullable(false)->after('nsfw');
            });
        }

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE beatmapset_events CHANGE type type ENUM(
                'nominate',
                'qualify',
                'disqualify',
                'approve',
                'rank',
                'kudosu_allow',
                'kudosu_deny',
                'kudosu_gain',
                'kudosu_lost',
                'issue_resolve',
                'issue_reopen',
                'discussion_delete',
                'discussion_restore',
                'discussion_post_delete',
                'discussion_post_restore',
                'kudosu_recalculate',
                'nomination_reset',
                'love',
                'discussion_lock',
                'discussion_unlock',
                'genre_edit',
                'language_edit',
                'remove_from_loved',
                'nsfw_toggle',
                'beatmap_owner_change',
                'nomination_reset_received',
                'offset_edit',
                'tags_edit',
                'ai_toggle'
            )");
        }

        // Best-effort live ES mapping update for existing indexes (beatmapsets schema uses dynamic: false).
        try {
            $indexName = Beatmapset::esIndexName();
            if (Es::getClient()->indices()->exists(['index' => $indexName])) {
                Es::getClient()->indices()->putMapping([
                    'index' => $indexName,
                    'body' => [
                        'properties' => [
                            'ai_generated' => ['type' => 'boolean'],
                        ],
                    ],
                ]);
            }
        } catch (\Throwable) {
            // Ignore when Elasticsearch is unreachable during offline or test runs; tomyum:es-ensure also applies it.
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::table('beatmapset_events')->where('type', 'ai_toggle')->delete();
            DB::statement("ALTER TABLE beatmapset_events CHANGE type type ENUM(
                'nominate',
                'qualify',
                'disqualify',
                'approve',
                'rank',
                'kudosu_allow',
                'kudosu_deny',
                'kudosu_gain',
                'kudosu_lost',
                'issue_resolve',
                'issue_reopen',
                'discussion_delete',
                'discussion_restore',
                'discussion_post_delete',
                'discussion_post_restore',
                'kudosu_recalculate',
                'nomination_reset',
                'love',
                'discussion_lock',
                'discussion_unlock',
                'genre_edit',
                'language_edit',
                'remove_from_loved',
                'nsfw_toggle',
                'beatmap_owner_change',
                'nomination_reset_received',
                'offset_edit',
                'tags_edit'
            )");
        }

        if (Schema::hasColumn('osu_beatmapsets', 'ai_generated')) {
            Schema::table('osu_beatmapsets', function (Blueprint $table) {
                $table->dropColumn('ai_generated');
            });
        }
    }
};
