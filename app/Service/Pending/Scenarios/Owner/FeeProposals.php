<?php

namespace App\Service\Pending\Scenarios\Owner;

use App\Service\Pending\Scenario;
use App\Service\Program\RoundParticipation;
use Illuminate\Support\Facades\DB;

class FeeProposals extends Scenario
{
    public function key(): string
    {
        return 'owner.fee_proposals';
    }

    public function userTypes(): ?array
    {
        return [4];
    }

    public function collect(): array
    {
        $q = DB::table('reviewer_orders as o')->join('programs as p', 'p.id', '=', 'o.program_id')->where('p.user_id', $this->ownerId)->where('o.fee_status', 'pending_owner')
            ->select('o.id', 'o.program_id', 'p.program_title', 'o.proposed_fee', 'o.fee_proposed_at', 'o.updated_at');
        $this->withPerson($q, 'rv', 'o.reviewer_id');

        return [$this->group('manage', $q, fn ($r) => $this->about('program', $r->program_id, $this->item('owner.fee_proposal', 'Fee proposal to answer', $r->program_title, 'dashboard.grantOrg.orders#order-'.$r->id, $r->id, null, null, $r->fee_proposed_at ?? $r->updated_at, $this->personName($r, 'rv'))))];
    }
}
