<?php

namespace App\Service\Pending\Scenarios\Investment;

use App\Service\Pending\Scenario;
use App\Service\Program\RoundParticipation;
use Illuminate\Support\Facades\DB;

class BidsAwaitingPayment extends Scenario
{
    public function key(): string
    {
        return 'investor.payments';
    }

    public function userTypes(): ?array
    {
        return [2];
    }

    public function collect(): array
    {
        $q = DB::table('accepted_bids as ab')->join('listings as l', 'l.id', '=', 'ab.business_id')->where('ab.investor_id', $this->user->id)->where('ab.status', 'awaiting_payment')->select('ab.id', 'l.name', 'ab.amount', 'ab.updated_at', 'ab.created_at');
        $this->withPerson($q, 'bo', 'ab.owner_id');

        return [$this->group('investments', $q, fn ($r) => $this->item('investor.payment', 'Your bid was accepted: complete payment', $r->name, 'dashboard.investor.dealroom', $r->id, null, null, $r->updated_at ?? $r->created_at, $r->name ?: $this->personName($r, 'bo')))];
    }
}
