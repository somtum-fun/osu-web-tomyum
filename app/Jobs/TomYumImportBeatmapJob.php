<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\InvariantException;
use App\Libraries\TomYumAdmin;
use App\Models\User;
use Cache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/**
 * TomYum: imports a missing beatmap/beatmapset in the background queue worker instead of inside
 * FrankenPHP's terminating() callback, so slow/rate-limited beatmap mirrors cannot starve HTTP workers.
 */
class TomYumImportBeatmapJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 35;

    public function __construct(
        public string $type,
        public string $value,
        public ?int $userId,
        public string $via,
        public int $httpTimeout = 30,
        public int $unknownTtl = 3600,
    ) {
    }

    public function handle(): void
    {
        $inFlight = "tomyum:importing-beatmap:{$this->type}:{$this->value}";
        $unknownKey = "tomyum:unknown-beatmap:{$this->type}:{$this->value}";

        try {
            $user = $this->userId !== null ? User::find($this->userId) : null;
            $admin = (new TomYumAdmin($user))->withTimeout($this->httpTimeout);
            $query = ['via' => $this->via];

            $response = match ($this->type) {
                'set' => $admin->post("/beatmapsets/{$this->value}/import", null, $query),
                'beatmap' => $admin->post('/beatmaps/import', ['beatmapId' => (int) $this->value], $query),
                'checksum' => $admin->post('/beatmaps/import', ['checksum' => $this->value], $query),
                default => null,
            };

            if ($response !== null && $response->status() === 404) {
                Cache::put($unknownKey, true, $this->unknownTtl);
            }
        } catch (InvariantException) {
            // Game server unreachable or timed out; allow retry after in-flight lock clears.
        } catch (\Throwable $e) {
            log_error($e);
        } finally {
            Cache::forget($inFlight);
        }
    }
}
