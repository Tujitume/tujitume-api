<?php

namespace App\Modules\Commercial\Pricing;

use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
use Illuminate\Support\Collection;

/** What staff do next with a request: one thing at a time (console, request list, Demo Requests, menu badge). */
final class NextStep
{
    /** Requests looked at for the lists and the menu badge (the newest ones) */
    public const RECENT = 2000;

    /** The console's lists: who has to act */
    public const VIEWS = [
        'todo' => ['price', 'approve', 'send', 'launch', 'contract'],
        'waiting' => ['wait_form', 'wait_acceptance'],
        'running' => ['running'],
        'closed' => ['closed', 'ended'],
    ];

    /** @return array{key:string,label:string,proposal_id?:int,contract_id?:int} */
    public static function of(Lead $l): array
    {
        return self::ofMany(collect([$l]))[$l->id];
    }

    /**
     * @param  Collection<int,Lead>  $leads
     * @return array<int,array{key:string,label:string,proposal_id?:int,contract_id?:int}> by lead id
     */
    public static function ofMany(Collection $leads): array
    {
        $ids = $leads->pluck('id')->all();
        // keyBy keeps the last of each: the newest
        $proposals = Proposal::whereIn('lead_id', $ids)->where('status', '!=', 'superseded')->orderBy('id')->get(['id', 'lead_id', 'status'])->keyBy('lead_id');
        $contracts = Contract::whereIn('lead_id', $ids)->orderBy('id')->get(['id', 'lead_id', 'proposal_id', 'status']);
        $live = $contracts->whereIn('status', ['pending', 'active', 'suspended'])->keyBy('lead_id');
        $byProposal = $contracts->keyBy('proposal_id');

        return $leads->mapWithKeys(fn (Lead $l) => [$l->id => self::step($l, $proposals->get($l->id), $live->get($l->id), $byProposal)])->all();
    }

    public static function contract(Lead $l): ?Contract
    {
        return Contract::where('lead_id', $l->id)->whereIn('status', ['pending', 'active', 'suspended'])->latest('id')->first();
    }

    /** Requests waiting for staff (menu badge). */
    public static function todoCount(): int
    {
        $leads = Lead::orderByDesc('id')->limit(self::RECENT)->get(['id', 'status', 'form_submitted_at']);

        return count(array_filter(self::ofMany($leads), fn ($s) => in_array($s['key'], self::VIEWS['todo'], true)));
    }

    /**
     * Where website requests stand, for the Demo Requests pages.
     *
     * @param  int[]  $demoRequestIds
     * @return array<int,array{url:string,reference:string,step:string}> by demo request id
     */
    public static function ofRequests(array $demoRequestIds): array
    {
        $leads = Lead::whereIn('demo_request_id', $demoRequestIds)->get();
        $steps = self::ofMany($leads);

        return $leads->mapWithKeys(fn (Lead $l) => [(int) $l->demo_request_id => [
            'url' => \App\Support\AdminUrl::to('/admin/commercial').'#/leads/'.$l->id, 'reference' => $l->reference, 'step' => $steps[$l->id]['label'],
        ]])->all();
    }

    private static function step(Lead $l, ?Proposal $p, ?Contract $c, Collection $byProposal): array
    {
        $step = fn (string $key, string $label, array $extra = []) => ['key' => $key, 'label' => $label] + $extra;
        if ($l->status === 'lost') return $step('closed', 'Closed');
        if ($p && in_array($p->status, Proposal::EDITABLE, true)) return $step('price', 'Check the price and send the proposal', ['proposal_id' => $p->id]);
        if ($p?->status === 'pending_approval') return $step('approve', 'Approve the proposal', ['proposal_id' => $p->id]);
        if ($p?->status === 'approved') return $step('send', 'Send the proposal', ['proposal_id' => $p->id]);
        if ($p?->status === 'sent') return $step('wait_acceptance', 'Waiting for the customer to accept', ['proposal_id' => $p->id]);
        if ($c?->status === 'pending') return $step('launch', 'Launch the contract', ['contract_id' => $c->id]);
        if ($c) return $step('running', 'Running', ['contract_id' => $c->id]);
        if ($p?->status === 'accepted') {
            return ($ended = $byProposal->get($p->id)) ? $step('ended', 'Ended', ['contract_id' => $ended->id]) : $step('contract', 'Create the contract', ['proposal_id' => $p->id]);
        }
        if ($p?->status === 'expired') return $step('price', 'The proposal expired: price it again', ['proposal_id' => $p->id]);

        return $l->form_submitted_at ? $step('price', 'Check the price and send the proposal') : $step('wait_form', 'Waiting for the customer to fill in the form');
    }
}
