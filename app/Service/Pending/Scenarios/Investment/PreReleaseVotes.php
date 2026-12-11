<?php

namespace App\Service\Pending\Scenarios\Investment;

use App\Service\Pending\Scenario;
use App\Service\Program\RoundParticipation;
use Illuminate\Support\Facades\DB;

class PreReleaseVotes extends Scenario
{
    public function key(): string
    {
        return 'investor.votes';
    }

    public function userTypes(): ?array
    {
        return [2];
    }

    public function collect(): array
    {
        $q = DB::table('milestone_pre_release_requests as r')->leftJoin('milestones as m', 'm.id', '=', 'r.milestone_id')->leftJoin('listings as l', 'l.id', '=', 'm.listing_id')
            ->where('r.investor_id', $this->user->id)->where('r.status', 'pending')->whereNull('r.vote')->select('r.id', 'r.created_at', 'r.updated_at', 'l.name');

        return [$this->group('investments', $q, fn ($r) => $this->item('investor.vote', 'Milestone release waiting for your vote', null, 'dashboard.investor.dealroom', $r->id, null, null, $r->created_at ?? $r->updated_at, $r->name))];
    }
}
