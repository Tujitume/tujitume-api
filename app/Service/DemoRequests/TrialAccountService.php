<?php

namespace App\Service\DemoRequests;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Business\BusinessSubscriptions;
use App\Models\DemoRequest;
use App\Models\Organizations\Organization;
use App\Models\Organizations\Workspace;
use App\Models\ProgramIndustry;
use App\Models\Programs\Program;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Models\ReviewerOrder;
use App\Service\Account\ProgramDataPurger;
use App\Service\Notification\RecipientUrl;
use App\Service\Organization\WorkspaceDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The 7-day trial program-provider account behind an approved "Book a Demo" request.
 *
 *  create()  user (type 4, no password yet) + trial organization + workspace + super_admin membership whose
 *            invitation token is the "set your password" link + settings on the requester's zone + a 7-day trial
 *            subscription + two hidden sample programs (single and multi-round) with made-up coaches. No wallets:
 *            they set up their wallets and deposit test money themselves (DemoMoney).
 *  purge()   deletes all of it again: every person in the trial organization, its programs and applications.
 *
 * Programs of a trial organization never become visible to applicants (Program::saving).
 */
class TrialAccountService
{
    public function __construct(private ProgramDataPurger $programs = new ProgramDataPurger())
    {
    }

    /** @return string the link that lets the requester set a password and sign in */
    public function create(DemoRequest $request): string
    {
        if ($request->trial_user_id && User::whereKey($request->trial_user_id)->exists()) {
            throw new \RuntimeException('This request already has a trial account.');
        }
        if (User::whereRaw('LOWER(email) = ?', [strtolower($request->email)])->exists()) {
            throw new \RuntimeException('An account with '.$request->email.' already exists, so a trial account cannot be created for it.');
        }

        $token = Str::random(64);
        $expiresAt = now()->addDays(DemoRequest::TRIAL_DAYS);
        $industryId = $request->program_industry_id
            ?: ProgramIndustry::where('url', 'other')->value('id');

        DB::transaction(function () use ($request, $token, $expiresAt, $industryId) {
            [$first, $last] = $this->splitName($request->name);

            $user = User::create([
                'first_name' => $first,
                'last_name' => $last,
                'display_name' => $request->org,
                'email' => strtolower(trim($request->email)),
                'password' => null,
                'user_type_id' => 4,
                'email_verified_at' => now(),
                'invited_at' => now(),
            ]);

            $organization = Organization::create([
                'owner_user_id' => $user->id,
                'name' => $request->org,
                'legal_name' => $request->org,
                'organization_type' => 'other',
                'email' => $user->email,
                'program_industry_id' => $industryId,
                'focus_sectors' => [],
                'operating_countries' => [],
                'target_regions' => [],
                'financial_year_start_month' => 1,
                'status' => 'pending_verification',
                'is_trial' => true,
                'trial_expires_at' => $expiresAt,
            ]);

            Workspace::create([
                'organization_id' => $organization->id,
                'name' => $request->org,
                'slug' => $slug = $this->uniqueSlug($request->org),
                'subdomain' => $slug,
                'domain_status' => 'pending',
                'workspace_status' => 'pending_verification',
            ]);

            $user->update(['organization_id' => $organization->id]);

            // The owner's membership starts pending: accepting its invitation (setting a password) makes it active
            OrganizationUserRole::create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role_id' => Role::where('name', 'super_admin')->value('id')
                    ?? throw new \RuntimeException('The super_admin role has not been seeded.'),
                'status' => 'pending',
                'invitation_token_hash' => hash('sha256', $token),
                'invitation_expires_at' => $expiresAt,
            ]);

            UserSetting::create([
                'user_id' => $user->id,
                'timezone' => $request->displayTimezone(),
                'currency' => 'KES',
            ]);

            BusinessSubscriptions::create([
                'plan' => 'gold',
                'investor_id' => $user->id,
                'amount' => 0,
                'method' => 'lipr',
                'start_date' => now(),
                'expire_date' => $expiresAt,
                'token_remaining' => config('subscriptions.tokens.gold') ?? 0,
                'trial' => 1,
                'lipr_payment_id' => null,
            ]);

            $this->createSamplePrograms($user, $organization, $industryId);
            // Sample services for their industry, from a made-up provider: only this demo sees and books them
            \App\Service\Demo\DemoServices::create($organization, $industryId ? ProgramIndustry::whereKey($industryId)->value('url') : null, self::FAKE_EMAIL_DOMAIN);

            $request->update([
                'status' => DemoRequest::STATUS_TRIAL_ACTIVE,
                'trial_user_id' => $user->id,
                'trial_organization_id' => $organization->id,
                'trial_started_at' => now(),
                'trial_expires_at' => $expiresAt,
                'trial_reminder_sent_at' => null,
                'trial_closed_at' => null,
            ]);
        });

        return $this->accessLink($request->fresh(), $token);
    }

    /** A fresh "set your password" link (the old one stops working). Only while the password has not been set. */
    public function resendAccess(DemoRequest $request): ?string
    {
        $membership = OrganizationUserRole::where('user_id', $request->trial_user_id)
            ->where('organization_id', $request->trial_organization_id)
            ->where('status', 'pending')
            ->first();
        if (! $membership) return null;

        $token = Str::random(64);
        $membership->update([
            'invitation_token_hash' => hash('sha256', $token),
            'invitation_expires_at' => $request->trial_expires_at,
        ]);

        return $this->accessLink($request, $token);
    }

    public function extend(DemoRequest $request, int $days): void
    {
        $expiresAt = ($request->trial_expires_at && $request->trial_expires_at->isFuture() ? $request->trial_expires_at : now())
            ->copy()->addDays($days);

        $this->setExpiry($request, $expiresAt);
    }

    /** Set the trial's exact end, keeping every access record on the same expiry. */
    public function setExpiry(DemoRequest $request, \DateTimeInterface $expiresAt): void
    {
        $expiresAt = \Carbon\Carbon::instance($expiresAt)->utc();

        DB::transaction(function () use ($request, $expiresAt) {
            $request->update(['trial_expires_at' => $expiresAt, 'trial_reminder_sent_at' => null]);
            Organization::whereKey($request->trial_organization_id)->update(['trial_expires_at' => $expiresAt]);
            OrganizationUserRole::where('organization_id', $request->trial_organization_id)
                ->where('status', 'pending')->whereNotNull('invitation_token_hash')
                ->update(['invitation_expires_at' => $expiresAt]);
            BusinessSubscriptions::where('investor_id', $request->trial_user_id)->where('trial', 1)
                ->update(['expire_date' => $expiresAt, 'active' => 1]);
        });
    }

    /**
     * Deletes the trial account and everything made in it. The request keeps its history; only the links to the
     * deleted rows are cleared.
     */
    public function purge(DemoRequest $request, string $finalStatus): void
    {
        $organizationId = $request->trial_organization_id;

        DB::transaction(function () use ($request, $organizationId, $finalStatus) {
            if ($organizationId && Organization::whereKey($organizationId)->where('is_trial', true)->exists()) {
                $userIds = User::where('organization_id', $organizationId)->pluck('id')
                    ->merge(OrganizationUserRole::where('organization_id', $organizationId)->pluck('user_id'))
                    ->push($request->trial_user_id)->filter()->unique()->values()->all();

                $this->programs->forOrganization($organizationId, $userIds);
                \App\Service\Demo\DemoMoney::forget($organizationId, $userIds);
                \App\Service\Demo\DemoServices::forget($userIds);

                BusinessSubscriptions::whereIn('investor_id', $userIds)->delete();
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                    ->whereIn('tokenable_id', $userIds)->delete();
                OrganizationUserRole::where('organization_id', $organizationId)->delete();
                Workspace::where('organization_id', $organizationId)->delete();
                Organization::whereKey($organizationId)->delete();
                // Only the trial's own people: an account that also belongs elsewhere would never be in a trial org
                User::whereIn('id', $userIds)->where(fn ($q) => $q->where('organization_id', $organizationId)
                    ->orWhereNull('organization_id'))->delete();
            }

            $request->update([
                'status' => $finalStatus,
                'trial_closed_at' => now(),
            ]);
        });
    }

    /**
     * Frees the trial's email address so the requester can sign up for real with it (the invite-only
     * /auth/create/program page). The trial account stops being reachable; its data is deleted after payment,
     * or when the trial would have ended.
     */
    public function releaseEmail(DemoRequest $request): void
    {
        $user = $request->trial_user_id ? User::find($request->trial_user_id) : null;
        if (! $user || ! str_contains((string) $user->email, '@') || str_ends_with($user->email, '@trial.invalid')) return;

        // The phone goes with the email: the full account usually signs up with the same one
        $user->update(['email' => 'trial-'.$user->id.'-'.Str::lower(Str::random(6)).'@trial.invalid', 'phone' => null]);
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->delete();
    }

    private function accessLink(DemoRequest $request, string $token): string
    {
        $user = User::find($request->trial_user_id);

        return RecipientUrl::url('organization-invitations/accept?token='.$token, $user);
    }

    /** Fake people of a demo use this domain: reserved, so nothing sent to them can ever be delivered. */
    public const FAKE_EMAIL_DOMAIN = 'demo.invalid';

    /**
     * The demo's two sample programs (owner, 2026-12-07), both only ever visible inside the demo:
     *  - a single-round program, fully set up but not published, so they can publish it themselves;
     *  - a multi-round program that is live: Round 1 is open and reviewed by AI only, Round 2 is reviewed by team
     *    members and outside Business Coaches, Round 3 by team members only.
     * The team members and Business Coaches are made-up people (@demo.invalid, no password, nothing ever sent),
     * in the demo organization, so they are deleted with it.
     */
    private function createSamplePrograms(User $user, Organization $organization, ?int $industryId): void
    {
        $industry = $industryId ? ProgramIndustry::find($industryId) : null;
        $label = $industry && $industry->url !== 'other' ? $industry->name : 'Capital';
        $team = [
            $this->fakeTeamMember($user, $organization, 'Grace', 'Wanjiru'),
            $this->fakeTeamMember($user, $organization, 'Daniel', 'Otieno'),
        ];
        $coaches = [
            $this->fakeCoach($organization, 'Amina', 'Hassan'),
            $this->fakeCoach($organization, 'Peter', 'Kamau'),
        ];

        $single = $this->sampleProgram($user, $organization, $industryId, $label.' Grant (single round)', 'single_round', 1, 2500000, 250000,
            'A one-round sample program, fully set up and ready to publish. Publish it to see how applications come in, '
            .'and edit anything you like first.');
        $this->sampleRound($single, $user, 1, 'Applications', now(), now()->addDays(30), [
            'status' => 'draft', 'assignment_type' => 'owner_only', 'review_method' => 'manual',
        ], $this->applicationQuestions());

        $multi = $this->sampleProgram($user, $organization, $industryId, $label.' Accelerator (three rounds)', 'multi_round', 3, 5000000, 500000,
            'A three-round sample program that is already live, with sample applicants. Round 1 takes applications and is reviewed by AI only; '
            .'Round 2 is reviewed by your team and outside Business Coaches; Round 3 by your team only.');
        $multi->forceFill(['status' => 'published'])->save();
        $round1 = $this->sampleRound($multi, $user, 1, 'Round 1: Applications (AI review)', now(), now()->addDays(21), [
            'status' => 'published', 'assignment_type' => 'owner_only', 'review_method' => 'ai_only',
            'ai_only_acknowledged_at' => now(), 'ai_only_acknowledged_by' => $user->id,
            'advancement_mode' => 'score_threshold', 'score_threshold' => 60,
        ], $this->applicationQuestions());
        $round2 = $this->sampleRound($multi, $user, 2, 'Round 2: Business Coach review', now()->addDays(24), now()->addDays(38), [
            'status' => 'draft', 'assignment_type' => 'both', 'assignment_method' => 'round_robin', 'review_method' => 'manual',
            'min_reviewers_required' => 2, 'advancement_mode' => 'fixed_quota', 'max_advancing' => 10,
        ], [
            ['How will you use the funding? Break it down by the main costs.', 'long_answer'],
            ['What results do you expect in the first six months?', 'long_answer'],
            ['Upload your latest financial statement or bank statement.', 'file_upload'],
        ]);
        $round3 = $this->sampleRound($multi, $user, 3, 'Round 3: Team decision', now()->addDays(42), now()->addDays(56), [
            'status' => 'draft', 'assignment_type' => 'internal', 'assignment_method' => 'load_balanced', 'review_method' => 'manual',
            'min_reviewers_required' => 1, 'advancement_mode' => 'manual',
        ], [
            ['Share a link to a short pitch video (up to 3 minutes).', 'video_link'],
            ['Who else on your team will run this project?', 'long_answer'],
        ]);

        foreach ([...$team, ...$coaches] as $person) {
            $this->sampleCoach($multi, $round2, $person, in_array($person, $team, true));
        }
        foreach ($team as $person) {
            $this->sampleCoach($multi, $round3, $person, true);
        }

        // Made-up applicants in Round 1: some already scored by the AI, some still waiting
        \App\Service\Demo\DemoApplicants::create($multi, $round1);
    }

    private function sampleProgram(User $user, Organization $organization, ?int $industryId, string $title, string $type, int $rounds, float $total, float $perBusiness, string $about): Program
    {
        $program = Program::create([
            'user_id' => $user->id,
            'organization_id' => $organization->id,
            'program_industry_id' => $industryId,
            'program_title' => 'Sample: '.$title,
            'program_description' => $about.' It is a demo: only your demo account sees it, no applicant ever does, '
                .'and it is deleted with the demo.',
            // Tujitume works in Kenyan shillings for now
            'total_program_amount' => $total,
            'available_amount' => $total,
            'funding_per_business' => $perBusiness,
            'max_awardees' => (int) floor($total / $perBusiness),
            'program_type' => $type,
            'total_rounds' => $rounds,
            'application_start_date' => now()->toDateString(),
            'application_deadline' => now()->addDays($type === 'single_round' ? 30 : 21)->toDateString(),
            'require_kyc_verification_to_apply' => false,
            'use_match_score' => false,
            'status' => 'draft',
            'visible' => false,
            'currency' => 'KES',
        ]);
        \App\Models\Programs\ProgramWallet::create([
            'program_id' => $program->id, 'total_deposited' => 0, 'total_disbursed' => 0, 'total_reserved' => 0,
            'balance' => 0, 'status' => 'inactive', 'currency' => 'KES',
        ]);

        return $program;
    }

    /** A round set up the way Round Config saves it, with every setup step confirmed. */
    private function sampleRound(Program $program, User $user, int $number, string $name, \DateTimeInterface $opens, \DateTimeInterface $closes, array $rules, array $questions): ProgramRound
    {
        $round = ProgramRound::create($rules + [
            'program_id' => $program->id,
            'round_number' => $number,
            'round_name' => $name,
            'open_date' => \Carbon\Carbon::instance($opens)->toDateString(),
            'close_date' => \Carbon\Carbon::instance($closes)->toDateString(),
            'rubric_mode' => 'weighted',
            'scoring_criteria' => [
                ['name' => 'Business viability', 'description' => 'Is there a real market, and does the business earn from it?', 'weight' => 40, 'scoreRange' => '0-10'],
                ['name' => 'Use of funds', 'description' => 'Is the plan for the money clear and realistic?', 'weight' => 30, 'scoreRange' => '0-10'],
                ['name' => 'Impact', 'description' => 'Jobs, income and community benefit the business brings.', 'weight' => 30, 'scoreRange' => '0-10'],
            ],
            'assignment_method' => $rules['assignment_method'] ?? 'manual',
            'min_reviewers_required' => $rules['min_reviewers_required'] ?? 1,
            'advancement_mode' => $rules['advancement_mode'] ?? 'manual',
            'confirmed_steps' => \App\Service\Program\RoundConfiguration::CONFIRMABLE_STEPS,
        ]);
        foreach ($questions as $i => [$text, $type]) {
            RoundCustomQuestion::create([
                'round_id' => $round->id, 'question_text' => $text, 'question_type' => $type,
                'is_required' => true, 'display_order' => $i + 1,
            ]);
        }

        return $round;
    }

    private function applicationQuestions(): array
    {
        return [
            ['Describe your business and the problem it solves.', 'long_answer'],
            ['How long has the business been operating?', 'short_answer'],
            ['How many people does the business employ today?', 'number'],
        ];
    }

    /** A made-up team member who reviews (internal Business Coach): active in the demo team, cannot sign in. */
    private function fakeTeamMember(User $owner, Organization $organization, string $first, string $last): User
    {
        $user = $this->fakePerson($organization, $first, $last, 4);
        OrganizationUserRole::create([
            'organization_id' => $organization->id, 'user_id' => $user->id,
            'role_id' => Role::where('name', 'internal_reviewer')->value('id')
                ?? throw new \RuntimeException('The internal_reviewer role has not been seeded.'),
            'status' => 'active', 'invited_by_user_id' => $owner->id,
        ]);

        return $user;
    }

    /** A made-up outside Business Coach of the demo organization, cannot sign in. */
    private function fakeCoach(Organization $organization, string $first, string $last): User
    {
        return $this->fakePerson($organization, $first, $last, \App\Service\Program\ImportCoachAccount::COACH_TYPE);
    }

    private function fakePerson(Organization $organization, string $first, string $last, int $type): User
    {
        $user = User::create([
            'first_name' => $first,
            'last_name' => $last,
            'email' => Str::lower($first.'.'.$last.'.'.$organization->id).'@'.self::FAKE_EMAIL_DOMAIN,
            'password' => null,
            'user_type_id' => $type,
            'organization_id' => $organization->id,
        ]);
        UserSetting::create(['user_id' => $user->id]);

        return $user;
    }

    /** Puts a made-up person on a round, accepted, with an unpaid work order (KSh 0: no money to anyone). */
    private function sampleCoach(Program $program, ProgramRound $round, User $person, bool $internal): void
    {
        $reviewer = RoundReviewer::create([
            'round_id' => $round->id,
            'user_id' => $person->id,
            'reviewer_type' => $internal ? 'internal' : 'external',
            'reviewer_fee' => 0,
            'fee_type' => 'flat',
            'fee_currency' => 'kes',
            'acceptance_status' => 'accepted',
            'accepted_at' => now(),
        ]);
        ReviewerOrder::create([
            'organization_id' => $program->organization_id,
            'reviewer_id' => $person->id,
            'program_id' => $program->id,
            'order_type' => 'round_review',
            'round_id' => $round->id,
            'round_reviewer_id' => $reviewer->id,
            'fee_amount' => 0,
            'fee_type' => 'flat',
            'work_status' => 'assigned',
            'acceptance_status' => 'accepted',
            'accepted_at' => now(),
            'payment_status' => 'unpaid',
            'deadline' => $round->close_date,
            'currency' => 'KES',
        ]);
    }

    private function uniqueSlug(string $org): string
    {
        $base = Str::slug($org) ?: 'demo';
        $base = substr($base, 0, 60).'-demo';

        do {
            $slug = $base.'-'.Str::lower(Str::random(4));
        } while (Workspace::where('slug', $slug)->exists() || in_array($slug, WorkspaceDirectory::RESERVED_SLUGS, true));

        return $slug;
    }

    /** @return array{0:string,1:string} */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [];

        return [$parts[0] ?? $name, $parts[1] ?? ''];
    }
}
