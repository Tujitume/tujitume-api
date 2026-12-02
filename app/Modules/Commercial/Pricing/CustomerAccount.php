<?php

namespace App\Modules\Commercial\Pricing;

use App\Models\Auth\User;
use App\Models\DemoRequest;
use App\Models\Organizations\Organization;
use App\Models\ProgramRegistrationInvite;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Support\Audit;
use App\Service\DemoRequests\DemoRequestService;

/**
 * The Tujitume organization behind a lead. Accepting a proposal creates no account: the customer registers the
 * organization through the existing one-time sign-up link, and the contract is then linked to it.
 * Trial organizations are never linked (they are deleted when the trial ends).
 */
class CustomerAccount
{
    public function __construct(private DemoRequestService $requests) {}

    /** Linked by staff, else registered through a sign-up link sent to the lead's contact, else that contact's own organization. */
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
            'invite' => $invite ? ['state' => $invite->state(), 'sent_at' => $invite->created_at?->toIso8601String(), 'expires_at' => $invite->expires_at?->toIso8601String()] : null];
    }

    /** Emails the one-time organization sign-up link to the lead's contact (a new one replaces the earlier link). */
    public function invite(Lead $lead, ?int $adminId = null): void
    {
        if ($org = $this->organizationFor($lead)) throw new \DomainException('customer_registered:This customer already has the organization "'.$org->name.'" (id '.$org->id.').');

        $email = strtolower(trim((string) $lead->contact_email));
        $accepted = $lead->proposals()->where('status', 'accepted')->exists();
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        $request = $user ? $this->requests->forTrialUser($user) : ($lead->demo_request_id ? DemoRequest::find($lead->demo_request_id) : null);
        if ($user && ! $request) {
            throw new \DomainException('email_in_use:An account with '.$email.' already exists, so it cannot register a new organization. Link an existing organization, or send a sign-up link to another address from Demo Requests > Sign-up links.');
        }

        try {
            $request && ! in_array($request->status, [DemoRequest::STATUS_REJECTED, DemoRequest::STATUS_EXPIRED, DemoRequest::STATUS_CLOSED, DemoRequest::STATUS_CONVERTED, DemoRequest::STATUS_REGISTERED], true)
                ? $this->requests->grantFullAccess($request, $adminId, $accepted)
                : $this->requests->inviteEmail($email, $lead->contact_name, $adminId, $accepted);
        } catch (\RuntimeException $e) {
            throw new \DomainException('invite_failed:'.$e->getMessage());
        }
        Audit::record('lead.customer_invited', $lead, null, ['email' => $email], $adminId ? ['admin', $adminId] : ['system', null]);
    }

    /**
     * Sent by itself when a proposal is accepted. Never breaks the acceptance.
     * @return string what happened, for the staff notice
     */
    public function inviteOnAcceptance(Lead $lead): string
    {
        try {
            $this->invite($lead);

            return 'The sign-up link was emailed to '.$lead->contact_email.'.';
        } catch (\DomainException $e) {
            return 'No sign-up link was sent. '.(explode(':', $e->getMessage(), 2)[1] ?? '');
        } catch (\Throwable $e) {
            \App\Service\Misc\ErrorLogService::report($e, ['area' => 'commercial.invite', 'lead_id' => $lead->id]);

            return 'The sign-up link could not be sent; send it from the lead or contract page.';
        }
    }
}
