<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers;

use App\Exceptions\InvariantException;
use App\Http\Controllers\Controller as BaseController;
use App\Libraries\ClientCheck;
use App\Models\Beatmap;
use App\Models\ScoreToken;
use App\Transformers\ScoreTokenTransformer;
use PDOException;

class ScoreTokensController extends BaseController
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function store($beatmapId)
    {
        if (!$GLOBALS['cfg']['osu']['scores']['submission_enabled']) {
            abort(422, 'score submission is disabled');
        }

        $beatmap = Beatmap::increasesStatistics()->findOrFail($beatmapId);
        $user = auth()->user();
        // TomYum: bot accounts don't play.
        if ($user->isBot()) {
            abort(403, 'bot accounts can\'t submit scores');
        }
        $request = \Request::instance();
        \App\Libraries\TomYumClientUnlock::assertMayPlay($request, $user, $request->input('ruleset_id'));
        \App\Libraries\TomYumCustomRulesets::refuseAnyUnpinnedLoaded($request->input('custom_rulesets'));
        // TomYum: a custom ruleset's play submits only on the file staff pinned (the client sends its hash).
        \App\Libraries\TomYumCustomRulesets::refuseUnpinned($request->input('ruleset_id'), $request->input('ruleset_hash'));

        $scoreToken = new ScoreToken([
            'beatmap_id' => $beatmap->getKey(),
            'build_id' => ClientCheck::parseToken($request)['buildId'],
            'user_id' => $user->getKey(),
            ...get_params($request->all(), null, [
                'beatmap_hash',
                'ruleset_id:int',
            ]),
        ]);
        $scoreToken->setRelation('beatmap', $beatmap);

        try {
            $scoreToken->saveOrExplode();
        } catch (PDOException $e) {
            // TODO: move this to be a validation inside Score model
            throw new InvariantException('failed creating score token');
        }

        return json_item($scoreToken, new ScoreTokenTransformer());
    }
}
