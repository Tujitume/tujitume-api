<?php

namespace App\Service\Pending\Scenarios\Review;

use App\Service\Pending\Scenario;
use App\Service\Program\RoundParticipation;
use Illuminate\Support\Facades\DB;

class AssignedCheckpoints extends Scenario
{
    public function key(): string
    {
        return 'review.checkpoint';
    }

    public function userTypes(): ?array
    {
        return [3, 4, 6, 7];
    }

    public function collect(): array
    {
        $q = DB::table('m_e_checkpoints as c')->leftJoin('programs as p', 'p.id', '=', 'c.program_id')->where('c.respondent', 'organization')->where('c.assigned_to', $this->user->id)->whereNotNull('c.sent_at')->whereIn('c.status', ['pending', 'changes_requested'])
            ->select('c.id', 'c.checkpoint_name', 'c.status', 'c.due_date', 'c.sent_at', 'c.updated_at');
        $this->withPerson($q, 'po', 'p.user_id');

        return [$this->group('review', $q, fn ($r) => $this->item($r->status === 'changes_requested' ? 'review.checkpoint_changes' : 'review.checkpoint', $r->status === 'changes_requested' ? 'Changes requested on assigned work' : 'Assigned work to complete', $r->checkpoint_name, $this->drawer('checkpoint'), $r->id, $this->date($r->due_date), null, $r->status === 'changes_requested' ? ($r->updated_at ?? $r->sent_at) : $r->sent_at, $this->personName($r, 'po', true)))];
    }
}
