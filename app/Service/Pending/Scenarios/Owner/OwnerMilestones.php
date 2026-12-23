<?php

namespace App\Service\Pending\Scenarios\Owner;

use App\Service\Pending\Scenario;
use App\Service\Program\RoundParticipation;
use Illuminate\Support\Facades\DB;

class OwnerMilestones extends Scenario
{
    public function key(): string
    {
        return 'owner.mprv';
    }

    public function userTypes(): ?array
    {
        return [4];
    }

    public function collect(): array
    {
        $q = DB::table('program_milestones as m')->join('program_applications as a', 'a.id', '=', 'm.app_id')->where('a.program_owner_id', $this->ownerId)
            ->whereNull('m.not_chosen_at') // set aside: the awardee chose the other kind
            ->whereIn('m.status', ['submitted', 'under_review', 'completed'])
            // "completed" is also what a paid milestone without a final approval step is: only a completion report
            // still waiting for the owner is something to sign off
            ->where(fn ($w) => $w->where('m.status', '!=', 'completed')->orWhereExists(fn ($s) => $s->from('milestone_completion_submissions as c')
                ->whereColumn('c.milestone_id', 'm.id')->where('c.decision', 'pending')))
            ->select('m.id', 'm.title', 'm.status', 'm.milestone_type', 'a.id as app_id', 'a.startup_name', 'm.updated_at');

        // A mentorship milestone's answers are approved in Funding and Mentorship Setup (it has no MPRV step)
        return [$this->group('manage', $q, fn ($r) => $this->about('application', $r->app_id, $this->item($r->status === 'completed' ? 'owner.completion' : 'owner.mprv',
            $r->status === 'completed' ? (($r->milestone_type ?? null) === 'mentorship' ? 'Mentorship answers to approve' : 'Proof of completion to sign off') : 'Milestone to review', ($r->startup_name ?: 'Applicant').' · '.$r->title,
            'dashboard.programOrg.programDealroomDetail::'.$r->app_id.'::'.(($r->milestone_type ?? null) === 'mentorship' ? 'funding-setup' : 'mprv').'#milestone-'.$r->id, $r->id, null, null, $r->updated_at, $r->startup_name)))];
    }
}
