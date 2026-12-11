<?php

namespace App\Service\Pending\Scenarios\Business;

use App\Service\Pending\Scenario;
use App\Service\Program\RoundParticipation;
use Illuminate\Support\Facades\DB;

class TermsToAnswer extends Scenario
{
    public function key(): string
    {
        return 'business.terms';
    }

    public function userTypes(): ?array
    {
        return [1];
    }

    public function collect(): array
    {
        $q = DB::table('capital_terms_agreements as t')->where('t.business_owner_id', $this->user->id)->where('t.status', 'submitted')
            ->select('t.id', 't.amount', 't.updated_at', 't.created_at');
        $this->withPerson($q, 'cp', 't.capital_owner_id');

        return [$this->group('investments', $q, fn ($r) => $this->item('business.terms', 'Funding terms to accept or reject', null, 'dashboard.entrepreneur.capitalDealroom', $r->id, null, null, $r->updated_at ?? $r->created_at, $this->personName($r, 'cp', true)))];
    }
}
