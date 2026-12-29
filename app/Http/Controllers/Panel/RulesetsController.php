<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers\Panel;

use App\Libraries\TomYumCustomRulesets;
use App\Models\TomYumCustomRuleset;
use Auth;
use Illuminate\Database\QueryException;
use Request;

/**
 * TomYum: admin panel, custom osu!lazer rulesets (TomYumCustomRulesets). Lists rulesets.info's rulesets; enabling one
 * pins its current release (URL, SHA-256, size), and "Pin again" moves it to a newer release. Disabled ones keep their
 * id and their scores, but no new play submits.
 */
class RulesetsController extends Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->middleware(function ($request, $next) {
            $this->ensure(static::canUseAdmin(Auth::user()));

            return $next($request);
        });
    }

    public function index()
    {
        try {
            $ours = TomYumCustomRuleset::orderBy('id')->get()->keyBy('slug');
            $ready = true;
        } catch (QueryException) {
            $ours = collect();
            $ready = false;
        }

        return ext_view('panel.admin.rulesets', [
            'listing' => TomYumCustomRulesets::listing(Request::boolean('refresh')),
            'ours' => $ours,
            'ready' => $ready,
        ]);
    }

    public function pin(string $slug)
    {
        try {
            $ruleset = TomYumCustomRulesets::pin($slug, Auth::user());
        } catch (\RuntimeException $e) {
            return $this->back('error', $e->getMessage());
        }
        $this->staffLog('ruleset.pin', $ruleset->id, "Custom ruleset {$ruleset->name} ({$ruleset->slug}, id {$ruleset->id}) pinned to ".($ruleset->version ?? 'its current file')." (sha256 ".substr($ruleset->sha256, 0, 12).'…).', $ruleset->version);

        return $this->back('success', "{$ruleset->name} is on, pinned to ".($ruleset->version ?? 'its current file').'.');
    }

    public function disable(string $slug)
    {
        $ruleset = TomYumCustomRulesets::disable($slug);
        if ($ruleset === null) {
            return $this->back('error', 'That ruleset isn\'t on.');
        }
        $this->staffLog('ruleset.disable', $ruleset->id, "Custom ruleset {$ruleset->name} ({$ruleset->slug}) turned off.");

        return $this->back('success', "{$ruleset->name} is off: no new plays submit. Its scores stay.");
    }

    /** How the ruleset's players are ranked: by Pla-ra's pp, or by ranked score (its pp is kept, not shown). */
    public function ranking(string $slug)
    {
        $ranking = Request::input('ranking') === 'score' ? 'score' : 'pp';
        $ruleset = TomYumCustomRulesets::setRanking($slug, $ranking);
        if ($ruleset === null) {
            return $this->back('error', 'That ruleset isn\'t one of ours.');
        }
        $this->staffLog('ruleset.ranking', $ruleset->id, "Custom ruleset {$ruleset->name} ({$ruleset->slug}) ranked by ".($ranking === 'pp' ? 'pp (Pla-ra)' : 'ranked score').'.');

        return $this->back('success', $ranking === 'pp'
            ? "{$ruleset->name} is ranked by pp (Pla-ra's) now."
            : "{$ruleset->name} is ranked by ranked score now. Pla-ra keeps working out pp, so switching back is instant.");
    }

    public function difficultyAdjust(string $slug)
    {
        $mode = TomYumCustomRulesets::findBySlug($slug);
        abort_if($mode === null, 404);
        $enable = Request::input('enabled') === '1';
        if ($enable && (!TomYumCustomRulesets::daEligible($mode) || Request::input('pin') !== $mode->sha256)) {
            return $this->back('error', 'This version still needs replay and balance checks.');
        }

        \App\Libraries\TomYumSiteSettings::set("custom_da_{$mode->id}", $enable ? $mode->sha256 : null);
        $status = $enable ? 'ranked' : 'unranked';
        $this->staffLog('ruleset.da', $mode->id, "Difficulty Adjust for {$slug} is {$status}.");

        return $this->back('success', "New Difficulty Adjust plays for {$mode->name} are {$status}.");
    }

    private function back(string $type, string $message)
    {
        return redirect(route('panel.admin.rulesets.index'))
            ->with('panel_status', ['type' => $type, 'message' => $message, 'link' => null]);
    }
}
