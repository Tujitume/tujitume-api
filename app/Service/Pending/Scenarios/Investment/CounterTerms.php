<?php

namespace App\Service\Pending\Scenarios\Investment;

use App\Service\Pending\Scenario;
use App\Service\Program\RoundParticipation;
use Illuminate\Support\Facades\DB;

class CounterTerms extends Scenario
{
    public function key(): string
    {
        return 'capital.terms';
    }

    public function userTypes(): ?array
    {
        return [5];
    }

    public function collect(): array
    {
        $q = DB::table('capital_terms_agreements as t')->where('t.capital_owner_id', $this->user->id)->where('t.status', 'counter_submitted')->select('t.id', 't.updated_at', 't.created_at');
        $this->withPerson($q, 'bo', 't.business_owner_id');

        return [$this->group('investments', $q, fn ($r) => $this->item('capital.counter', 'Counter terms to answer', null, 'dashboard.capitalOrg.investments', $r->id, null, null, $r->updated_at ?? $r->created_at, $this->personName($r, 'bo')))];
    }
}
