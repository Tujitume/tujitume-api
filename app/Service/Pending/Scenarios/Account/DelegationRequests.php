<?php

namespace App\Service\Pending\Scenarios\Account;

use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Delegation\Support\DelegatedAccess;
use App\Service\Pending\Scenario;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9: a colleague asked the person to take over some of their responsibilities (a delegation or a handover) and
 * is waiting for the answer. Only while the delegation module is on for the person's organization.
 */
class DelegationRequests extends Scenario
{
    public function key(): string
    {
        return 'account.delegation_request';
    }

    public function userTypes(): ?array
    {
        return [4];
    }

    public function collect(): array
    {
        $organizationId = Features::organizationOf($this->user);
        if (! $organizationId || ! class_exists(DelegatedAccess::class) || ! DelegatedAccess::ready() || ! Modules::on('delegation', $organizationId)) {
            return [];
        }
        $q = DB::table('delegations as d')->where('d.organization_id', $organizationId)->where('d.to_user_id', $this->user->id)
            ->where('d.status', 'pending')->orderByDesc('d.id')
            ->select('d.id', 'd.kind', 'd.starts_at', 'd.ends_at', 'd.created_at');
        $this->withPerson($q, 'fr', 'd.from_user_id');

        return [$this->group('manage', $q, fn ($r) => $this->item(
            'delegation.request',
            $r->kind === 'permanent' ? 'A handover is waiting for your answer' : 'A delegation is waiting for your answer',
            $r->kind === 'permanent' ? 'Accept or reject it in Delegations.' : 'From '.$this->date($r->starts_at).' to '.$this->date($r->ends_at).'. Accept or reject it in Delegations.',
            'dashboard.programOrg.delegations?tab=incoming',
            $r->id,
            null,
            null,
            $r->created_at,
            $this->personName($r, 'fr'),
        ))];
    }
}
