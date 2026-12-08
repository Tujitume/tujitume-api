<?php

namespace App\Modules\Commercial\Intake;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\DemoRequest;
use App\Models\Organizations\Organization;
use App\Models\Organizations\Workspace;
use App\Models\ProgramIndustry;
use App\Models\Programs\Program;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Pricing\LeadService;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\OrgAccess;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\RecipientUrl;
use App\Service\Organization\WorkspaceDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The account behind a website request. The basic form on the home page ("Start a Pilot" / "Request a Proposal") opens an
 * organization account (user, organization, workspace) for a new email address and emails one link: choose a password, then
 * the private form opens with everything already known filled in. An address that already has an organization account gets
 * a sign-in link to the same form. An account nobody opened is removed after a while (cleanUnclaimed).
 */
class RequestAccounts
{
    /** The workspace address of an account opened by a request, until its first invoice is paid */
    public const PLACEHOLDER = 'request-';

    public const TYPE_OF_REQUEST = [DemoRequest::TYPE_PILOT => 'pilot', DemoRequest::TYPE_PROPOSAL => 'proposal'];

    public function __construct(private LeadService $leads = new LeadService())
    {
    }

    /**
     * Before the website request is stored: null = not a pilot or proposal request, ['proceed' => true], or the answer to
     * send instead (['status', 'body']).
     */
    public function gate(array $data, ?string $ip): ?array
    {
        $type = self::TYPE_OF_REQUEST[$data['request_type'] ?? ''] ?? null;
        if (! $type) return null;
        $no = fn (int $status, string $code, string $message, array $extra = []) => ['status' => $status, 'body' => ['message' => $message, 'code' => $code] + $extra];

        $email = strtolower(trim((string) $data['email']));
        if (LeadService::isDisposable($email)) return $no(422, 'disposable_email', 'Please use your work email address.', ['errors' => ['email' => ['Please use your work email address.']]]);
        if (! $this->leads->verifyCaptcha($data['captcha_token'] ?? null, $ip)) return $no(422, 'captcha_failed', 'Please complete the verification and try again.');

        $user = $this->userByEmail($email);
        if ($user && ((int) $user->user_type_id !== 4 || ! $user->organization_id)) {
            return $no(409, 'email_in_use', 'This email address already has another kind of Tujitume account. Please use your organization\'s work email address.');
        }
        if ($user && ! OrgAccess::isAccountAdmin($user)) {
            return $no(409, 'not_account_admin', 'This email address belongs to a team member of an organization on Tujitume. Please ask your organization\'s account administrator to send the request.');
        }

        if ($open = $this->openLead($type, $email, $user)) {
            $label = LeadService::SOURCES[$open->source] ?? 'request';
            $recent = $this->recentlySent($open);
            $sent = $recent || $this->openSafely($open)['emailed'];

            return $no(409, 'request_already_open', 'You already have an open "'.$label.'" request. '.($sent
                ? ($recent ? 'We emailed you the link to continue it a few minutes ago: check the inbox of '.$email.'.' : 'We emailed the link to continue it to '.$email.'.')
                : 'Our team will contact you at '.$email.'.'), ['status' => $open->status]);
        }

        return ['proceed' => true];
    }

    /** A website request became a lead: opens (or finds) the account and emails the link. @return array{emailed:bool,message:?string,lead_id:int} */
    public function fromRequest(DemoRequest $r): ?array
    {
        $lead = $this->leads->fromDemoRequest($r);
        if (! $lead) return null;
        $sent = $this->openSafely($lead);
        $form = RequestForm::typeOf($lead->source) === 'pilot' ? 'pilot request' : 'proposal request';

        return ['lead_id' => $lead->id, 'emailed' => $sent['emailed'], 'message' => ! $sent['emailed'] ? null : ($sent['new_account']
            ? 'Thank you. We emailed a link to '.$r->email.'. Open it to choose a password and complete your '.$form.'.'
            : 'Thank you. We emailed a link to '.$r->email.'. Sign in with it to complete your '.$form.'.')];
    }

    /**
     * Opens or finds the account of this lead and emails the link to its form.
     * @return array{emailed:bool,new_account:bool}
     */
    public function open(Lead $lead, string $event = 'commercial.request_link'): array
    {
        $email = strtolower(trim((string) $lead->contact_email));
        $user = $this->userFor($lead, $email);
        if ($user && ((int) $user->user_type_id !== 4 || ! $user->organization_id)) {
            throw new \DomainException('email_in_use:'.$email.' already has another kind of Tujitume account. Ask the customer for their organization\'s work email address, change the contact email on this request, then send the link again.');
        }
        $request = $lead->demo_request_id ? DemoRequest::find($lead->demo_request_id) : null;
        $token = null;
        if (! $user) {
            [$user, $token] = $this->create($lead, $email, $request);
            Audit::record('lead.account_opened', $lead, null, ['user_id' => $user->id, 'organization_id' => $user->organization_id], ['system', null]);
        } elseif (! $this->claimed($user)) {
            $token = $this->newToken($user);
        }
        $this->attach($lead, $user);

        $path = 'request/'.(RequestForm::typeOf($lead->source) ?? 'proposal');
        $link = $token
            ? RecipientUrl::url('organization-invitations/accept?token='.$token.'&next='.rawurlencode('/'.$path), $user)
            : RecipientUrl::url($path, $user);
        // To the account's own address: the link signs that account in
        $sent = app(CommercialNotifier::class)->customer($event, [$user->email], [
            'source' => $lead->source, 'name' => $user->first_name, 'org_name' => $lead->org_name, 'email' => $user->email, 'url' => $link,
            'new_account' => (bool) $token, 'valid_until' => $token ? $this->expiryOf($user)?->toDateString() : null,
        ]);
        $lead->update(['access_sent_at' => now()]);

        return ['emailed' => $sent > 0, 'new_account' => (bool) $token];
    }

    /** The person behind the request never chose a password (so a sign-in link would not work for them). */
    public function unclaimed(?Lead $lead): bool
    {
        $user = $lead?->account_user_id ? User::find($lead->account_user_id) : null;

        return $user && ! $this->claimed($user);
    }

    /** For staff: the account of this lead and whether it has been opened. */
    public function summary(Lead $lead): ?array
    {
        $user = $lead->account_user_id ? User::find($lead->account_user_id) : null;
        if (! $user) return null;

        return ['user_id' => $user->id, 'email' => $user->email, 'organization_id' => $user->organization_id, 'claimed' => $this->claimed($user),
            'link_sent_at' => $lead->access_sent_at?->toIso8601String(), 'link_expires_at' => $this->claimed($user) ? null : $this->expiryOf($user)?->toIso8601String()];
    }

    /** What the "choose a password" page of this account needs (null: not an account opened by a request). */
    public function invitationInfo(OrganizationUserRole $membership): ?array
    {
        $lead = Lead::where('account_user_id', $membership->user_id)->latest('id')->first();
        if (! $lead) return null;

        return ['password_only' => true, 'can_resend' => true, 'next' => '/request/'.(RequestForm::typeOf($lead->source) ?? 'proposal')];
    }

    /** "Email me a new link" on an expired link. */
    public function resend(OrganizationUserRole $membership): bool
    {
        $lead = Lead::where('account_user_id', $membership->user_id)->latest('id')->first();
        if (! $lead) return false;

        return $this->recentlySent($lead) || $this->openSafely($lead)['emailed'];
    }

    /**
     * Removes accounts opened by a request that nobody ever signed in to and that hold nothing, so the email address and the
     * workspace name are free again. The request itself stays (a new link opens a new account).
     */
    public function cleanUnclaimed(): int
    {
        $before = now()->subDays(max(1, (int) config('commercial.requests.unclaimed_days', 60)));
        $n = 0;
        foreach (Lead::whereNotNull('account_user_id')->where('created_at', '<', $before)->distinct()->pluck('account_user_id') as $userId) {
            $user = User::find($userId);
            $org = $user?->organization_id ? Organization::find($user->organization_id) : null;
            if (! $user || ! $org || $this->claimed($user) || $org->is_trial || (int) $org->owner_user_id !== (int) $user->id) continue;
            $leads = Lead::where('account_user_id', $user->id)->orWhere('organization_id', $org->id)->get();
            $used = $leads->contains(fn (Lead $l) => $l->form_submitted_at || $l->created_at?->gte($before) || $l->access_sent_at?->gte($before) || $l->proposals()->exists())
                || Contract::where('organization_id', $org->id)->exists() || Program::ofOrganization($user)->exists()
                || User::where('organization_id', $org->id)->where('id', '!=', $user->id)->exists()
                || OrganizationUserRole::where('organization_id', $org->id)->where(fn ($q) => $q->where('status', '!=', 'pending')->orWhere('user_id', '!=', $user->id))->exists();
            if ($used) continue;
            DB::transaction(function () use ($leads, $user, $org) {
                foreach ($leads as $lead) {
                    $lead->update(['account_user_id' => null, 'organization_id' => null]);
                    Audit::record('lead.unclaimed_account_removed', $lead, ['user_id' => $user->id, 'organization_id' => $org->id], null, ['system', null]);
                }
                OrganizationUserRole::where('organization_id', $org->id)->delete();
                Workspace::where('organization_id', $org->id)->delete();
                UserSetting::where('user_id', $user->id)->delete();
                $user->update(['organization_id' => null]);
                $org->delete();
                $user->delete();
            });
            $n++;
        }

        return $n;
    }

    // ── internals ───────────────────────────────────────────────────────────

    /** Never breaks the website form: a failure is reported and the team follows up by hand. */
    private function openSafely(Lead $lead): array
    {
        try {
            return $this->open($lead);
        } catch (\Throwable $e) {
            if (! $e instanceof \DomainException) ErrorLogService::report($e, ['area' => 'commercial.request_account', 'lead_id' => $lead->id]);

            return ['emailed' => false, 'new_account' => false];
        }
    }

    /** An open request of this kind from the same address, account or organization. */
    private function openLead(string $type, string $email, ?User $user): ?Lead
    {
        $trial = $user?->organization_id && Organization::whereKey($user->organization_id)->where('is_trial', true)->exists();

        return Lead::where('source', RequestForm::SOURCES[$type])->whereIn('status', Lead::OPEN_STATUSES)->where(function ($q) use ($email, $user, $trial) {
            $q->whereRaw('LOWER(contact_email) = ?', [$email]);
            if ($user) $q->orWhere('account_user_id', $user->id);
            if ($user?->organization_id && ! $trial) $q->orWhere('organization_id', $user->organization_id);
        })->latest('id')->first();
    }

    private function recentlySent(Lead $lead): bool
    {
        return $lead->access_sent_at !== null && $lead->access_sent_at->gt(now()->subMinutes((int) config('commercial.requests.resend_minutes', 10)));
    }

    private function userByEmail(string $email): ?User
    {
        return $email === '' ? null : User::whereRaw('LOWER(email) = ?', [$email])->first();
    }

    private function userFor(Lead $lead, string $email): ?User
    {
        return ($lead->account_user_id ? User::find($lead->account_user_id) : null) ?? $this->userByEmail($email);
    }

    private function claimed(User $user): bool
    {
        return ! empty($user->getAttributes()['password'] ?? null);
    }

    private function attach(Lead $lead, User $user): void
    {
        // A trial organization is deleted when the trial ends: it is never the customer's organization
        $org = Organization::find($user->organization_id);
        $lead->update(array_filter(['account_user_id' => $user->id, 'organization_id' => $lead->organization_id ?? ($org && ! $org->is_trial ? $org->id : null)]));
    }

    private function pendingMembership(User $user): ?OrganizationUserRole
    {
        return OrganizationUserRole::where('user_id', $user->id)->where('organization_id', $user->organization_id)->where('status', 'pending')->first();
    }

    private function expiryOf(User $user): ?\Illuminate\Support\Carbon
    {
        return $this->pendingMembership($user)?->invitation_expires_at;
    }

    /** A fresh "choose a password" link; the earlier one stops working. */
    private function newToken(User $user): ?string
    {
        $membership = $this->pendingMembership($user);
        if (! $membership) return null;
        $token = Str::random(64);
        $expires = now()->addDays((int) config('commercial.requests.link_days', 14));
        $trialEnd = Organization::whereKey($user->organization_id)->where('is_trial', true)->value('trial_expires_at');
        if ($trialEnd) $expires = $expires->min(\Carbon\Carbon::parse($trialEnd));
        $membership->update(['invitation_token_hash' => hash('sha256', $token), 'invitation_expires_at' => $expires]);

        return $token;
    }

    /** @return array{0:User,1:string} the account and its one-time link token */
    private function create(Lead $lead, string $email, ?DemoRequest $r): array
    {
        $token = Str::random(64);
        $user = DB::transaction(function () use ($lead, $email, $r, $token) {
            [$first, $last] = array_pad(preg_split('/\s+/', trim((string) $lead->contact_name), 2) ?: [], 2, '');
            $user = User::create(['first_name' => $first !== '' ? $first : $lead->org_name, 'last_name' => $last, 'display_name' => $lead->org_name, 'email' => $email, 'password' => null,
                'user_type_id' => 4, 'phone' => null, 'invited_at' => now()]);
            $org = Organization::create(['owner_user_id' => $user->id, 'name' => $lead->org_name, 'legal_name' => $lead->org_name, 'organization_type' => 'other', 'email' => $email,
                'program_industry_id' => $r?->program_industry_id ?: ProgramIndustry::where('url', 'other')->value('id'), 'focus_sectors' => [], 'operating_countries' => [], 'target_regions' => [],
                'financial_year_start_month' => 1, 'status' => 'pending_verification']);
            // Only the request form, outside the dashboard, until the first invoice is paid (RequestOnly)
            $org->forceFill(['opened_by_request' => true])->save();
            // No real address until the first invoice is paid: a placeholder holds the place (claimWorkspace)
            $slug = self::PLACEHOLDER.Str::lower(Str::random(10));
            Workspace::create(['organization_id' => $org->id, 'name' => $lead->org_name, 'slug' => $slug, 'subdomain' => $slug, 'domain_status' => 'pending', 'workspace_status' => 'pending_verification']);
            $user->update(['organization_id' => $org->id]);
            // The owner's membership starts pending: choosing a password makes it active
            OrganizationUserRole::create(['organization_id' => $org->id, 'user_id' => $user->id,
                'role_id' => Role::where('name', 'super_admin')->value('id') ?? throw new \RuntimeException('The super_admin role has not been seeded.'),
                'status' => 'pending', 'invitation_token_hash' => hash('sha256', $token), 'invitation_expires_at' => now()->addDays((int) config('commercial.requests.link_days', 14))]);
            UserSetting::create(['user_id' => $user->id, 'timezone' => $r ? $r->displayTimezone() : config('app.display_timezone', 'Africa/Nairobi'), 'currency' => 'KES']);

            return $user;
        });

        return [$user, $token];
    }

    /**
     * The first invoice of an account opened by a request is paid: it now owns a workspace address made from its name
     * ("sitijewelry", or "sitijewelry-2" when taken). Until then it held only a placeholder, so an unpaid request never
     * takes a name someone else may pay for first (owner, 2026-12-08). Returns the address, or null when it had one.
     */
    public function claimWorkspace(Organization $org): ?string
    {
        $workspace = Workspace::where('organization_id', $org->id)->first();
        if (! $workspace || ! str_starts_with((string) $workspace->slug, self::PLACEHOLDER)) return null;
        $slug = $this->uniqueSlug($org->display_name ?: $org->name);
        $workspace->update(['slug' => $slug, 'subdomain' => $slug]);

        return $slug;
    }

    private function uniqueSlug(string $org): string
    {
        $base = trim(substr(Str::slug($org) ?: 'organization', 0, 60), '-');
        $taken = fn (string $slug) => str_starts_with($slug, self::PLACEHOLDER) || Workspace::where('slug', $slug)->exists() || in_array($slug, WorkspaceDirectory::RESERVED_SLUGS, true);
        for ($n = 1; $n <= 50; $n++) {
            $slug = $n === 1 ? $base : $base.'-'.$n;
            if (! $taken($slug)) return $slug;
        }

        return $base.'-'.Str::lower(Str::random(4));
    }
}
