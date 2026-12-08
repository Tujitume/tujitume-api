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

        // Only a 7-day demo so far: the contract cannot use it (demo and real money never mix); they need the full account
        $demo = ! $org && $lead && $this->demoOnly($lead);

        return ['organization' => $org ? $org->only(['id', 'name']) : null, 'contact_email' => $lead?->contact_email, 'lead_id' => $lead?->id, 'demo' => $demo, 'first_invoice_paid' => $lead ? $this->firstInvoicePaid($lead) : false,
            'account' => $lead ? $this->accounts->summary($lead) : null,
            'invite' => $invite ? ['state' => $invite->state(), 'sent_at' => $invite->created_at?->toIso8601String(), 'expires_at' => $invite->expires_at?->toIso8601String()] : null];
    }

    /** Only a demo account so far (no full organization): they pay the first invoice before the full account opens */
    public function demoOnly(Lead $lead): bool
    {
        return ! $this->organizationFor($lead) && $this->demoOrganization($lead) !== null;
    }

    public function firstInvoicePaid(Lead $lead): bool
    {
        return \App\Modules\Commercial\Models\Invoice::where('kind', 'first')->where('status', 'paid')
            ->whereIn('contract_id', \App\Modules\Commercial\Models\Contract::where('lead_id', $lead->id)->select('id'))->exists();
    }

    /** The first invoice of a customer with no account yet was paid: email the link to open their full account (once) */
    public function openAfterFirstPayment(\App\Modules\Commercial\Models\Contract $contract): void
    {
        $lead = $contract->lead_id ? Lead::find($contract->lead_id) : null;
        if (! $lead || $this->organizationFor($lead)) return;
        try {
            // Not emailed: the payment email sends them to the invoice page, where they create the account
            $this->invite($lead, null, false);
        } catch (\Throwable $e) {
            \App\Service\Misc\ErrorLogService::report($e, ['area' => 'commercial.open_after_payment', 'contract_id' => $contract->id]);
        }
    }

    /** An account opened by a request paid its first invoice: its dashboard opens now; email the sign-in link (once) */
    public function accountReadyAfterPayment(\App\Modules\Commercial\Models\Contract $contract): void
    {
        $lead = $contract->lead_id ? Lead::find($contract->lead_id) : null;
        if (! $lead) return;
        try {
            // Paid: the account now owns its workspace address (the email below links there)
            $org = $contract->organization_id ? Organization::find($contract->organization_id) : null;
            if ($org) $this->accounts->claimWorkspace($org);
            $this->accounts->open($lead, 'commercial.account_ready');
        } catch (\Throwable $e) {
            \App\Service\Misc\ErrorLogService::report($e, ['area' => 'commercial.account_ready_after_payment', 'contract_id' => $contract->id]);
        }
    }

    /**
     * The sign-up link of a customer who paid but has no account yet, for the paid invoice page: the emailed link while it
     * is still usable, otherwise a new one (not emailed: they are on the page). Null once they have an account.
     */
    public function accountLink(Lead $lead): ?string
    {
        if ($this->organizationFor($lead) || ! $this->firstInvoicePaid($lead)) return null;
        $email = strtolower(trim((string) $lead->contact_email));
        if ($email === '') return null;
        $invite = \App\Models\ProgramRegistrationInvite::query()->whereRaw('LOWER(email) = ?', [$email])->whereNull('used_at')->whereNull('revoked_at')
            ->where('expires_at', '>', now())->latest('id')->first();
        if ($url = $invite?->url()) return $url;

        $user = ($lead->account_user_id ? User::find($lead->account_user_id) : null) ?? User::whereRaw('LOWER(email) = ?', [$email])->first();
        $trial = $user ? $this->requests->forTrialUser($user) : null;
        [, $token] = \App\Models\ProgramRegistrationInvite::issue($trial?->email ?? $email, $trial?->name ?? $lead->contact_name, $trial?->id, null,
            \App\Models\ProgramRegistrationInvite::PAID_VALID_DAYS);

        return \App\Models\ProgramRegistrationInvite::urlFor($token);
    }

    /** The demo organization of the customer's account or contact email, if that is all they have */
    private function demoOrganization(Lead $lead): ?Organization
    {
        $email = strtolower(trim((string) $lead->contact_email));
        $user = ($lead->account_user_id ? User::find($lead->account_user_id) : null) ?? ($email !== '' ? User::whereRaw('LOWER(email) = ?', [$email])->first() : null);
        $org = $user?->organization_id ? Organization::find($user->organization_id) : null;

        return $org && $org->is_trial ? $org : null;
    }

    /**
     * Emails the customer the link to their account (opened now when they have none): to fill in their request, or, once a
     * proposal is accepted, to open their workspace. Sending again replaces an unused earlier link.
     */
    public function invite(Lead $lead, ?int $adminId = null, bool $email = true): void
    {
        $accepted = $lead->proposals()->where('status', 'accepted')->exists();
        $email = strtolower(trim((string) $lead->contact_email));
        $user = ($lead->account_user_id ? User::find($lead->account_user_id) : null) ?? User::whereRaw('LOWER(email) = ?', [$email])->first();
        $trial = $accepted && $user ? $this->requests->forTrialUser($user) : null;
        // A demo customer opens the full account only once the first invoice is paid (owner, 2026-12-08)
        if ($trial && ! $this->firstInvoicePaid($lead)) throw new \DomainException('not_paid_yet:The link to open their full account goes out by itself once the first invoice is paid. Launch the contract to send that invoice.');
        try {
            if ($trial) {
                $this->requests->grantFullAccess($trial, $adminId, true, $email);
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
            if ($this->demoOnly($lead)) return 'They have only a demo account: their full account opens once the first invoice is paid. Create and launch the contract to send it.';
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
