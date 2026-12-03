<?php

namespace App\Modules\Commercial\Pricing;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\ProgramRegistrationInvite;
use App\Modules\Commercial\Intake\RequestAccounts;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Support\Audit;
use App\Service\DemoRequests\DemoRequestService;

/**
 * The Tujitume organization behind a lead: the account opened by the website request (RequestAccounts), or one the customer
 * registered. Contracts are linked to it. Trial organizations are never linked (they are deleted when the trial ends): a
 * demo customer who accepts a proposal gets the one-time link to register their real organization.
 */
class CustomerAccount
{
    public function __construct(private DemoRequestService $requests, private RequestAccounts $accounts) {}

    /** Linked to the lead, else registered through a sign-up link sent to its contact, else that contact's own organization. */
    public function organizationFor(?Lead $lead): ?Organization
    {
        if (! $lead) return null;
        if ($lead->organization_id) return Organization::find($lead->organization_id);

        $email = strtolower(trim((string) $lead->contact_email));
        if ($email === '') return null;
        $registered = ProgramRegistrationInvite::whereRaw('LOWER(email) = ?', [$email])->whereNotNull('registered_user_id')->latest('id')->value('registered_user_id');
        $users = $registered ? User::whereKey($registered)->get() : User::whereRaw('LOWER(email) = ?', [$email])->get();
        foreach ($users as $user) {
            if ((int) $user->user_type_id !== 4 || ! $user->organization_id) continue;
            $org = Organization::whereKey($user->organization_id)->where('owner_user_id', $user->id)->first();
            if ($org && ! $org->is_trial) return $org;
        }

        return null;
    }

    /** @return array{organization:?array, contact_email:?string, invite:?array} */
    public function summary(?Lead $lead): array
    {
        $org = $this->organizationFor($lead);
        $invite = $lead ? ProgramRegistrationInvite::whereRaw('LOWER(email) = ?', [strtolower((string) $lead->contact_email)])->latest('id')->first() : null;

        return ['organization' => $org ? $org->only(['id', 'name']) : null, 'contact_email' => $lead?->contact_email, 'lead_id' => $lead?->id,
            'account' => $lead ? $this->accounts->summary($lead) : null,
            'invite' => $invite ? ['state' => $invite->state(), 'sent_at' => $invite->created_at?->toIso8601String(), 'expires_at' => $invite->expires_at?->toIso8601String()] : null];
    }

    /**
     * Emails the customer the link to their account (opened now when they have none): to fill in their request, or, once a
     * proposal is accepted, to open their workspace. Sending again replaces an unused earlier link.
     */
    public function invite(Lead $lead, ?int $adminId = null): void
    {
        $accepted = $lead->proposals()->where('status', 'accepted')->exists();
        $email = strtolower(trim((string) $lead->contact_email));
        $user = ($lead->account_user_id ? User::find($lead->account_user_id) : null) ?? User::whereRaw('LOWER(email) = ?', [$email])->first();
        $trial = $accepted && $user ? $this->requests->forTrialUser($user) : null;
        try {
            if ($trial) {
                $this->requests->grantFullAccess($trial, $adminId, true);
            } elseif (! $this->accounts->open($lead, $accepted ? 'commercial.account_ready' : 'commercial.request_link')['emailed']) {
                throw new \DomainException('invite_failed:The email could not be sent. Please try again.');
            }
        } catch (\RuntimeException $e) {
            throw new \DomainException('invite_failed:'.$e->getMessage());
        }
        Audit::record('lead.customer_invited', $lead, null, ['email' => $user?->email ?? $email], $adminId ? ['admin', $adminId] : ['system', null]);
    }

    /**
     * When a proposal is accepted: a customer whose account was never opened (or who has none) is emailed the link to it.
     * Never breaks the acceptance.
     * @return string what happened, for the staff notice
     */
    public function inviteOnAcceptance(Lead $lead): string
    {
        try {
            if ($this->organizationFor($lead) && ! $this->accounts->unclaimed($lead)) return 'They already use their Tujitume account.';
            $this->invite($lead);

            return 'The link to their account was emailed to '.$lead->contact_email.'.';
        } catch (\DomainException $e) {
            return 'No account link was sent. '.(explode(':', $e->getMessage(), 2)[1] ?? '');
        } catch (\Throwable $e) {
            \App\Service\Misc\ErrorLogService::report($e, ['area' => 'commercial.invite', 'lead_id' => $lead->id]);

            return 'The account link could not be sent; send it from the request or contract page.';
        }
    }
}
