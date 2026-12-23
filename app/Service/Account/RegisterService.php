<?php

namespace App\Service\Account;

use App\Support\Options;
use App\Http\Resources\User\UserResource;
use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Organizations\Organization;
use App\Models\Organizations\Workspace;
use App\Models\Users\InvestorProfile;
use App\Models\Users\ServiceProviderProfile;
use App\Service\File\ImageUploadService;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailBrand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class RegisterService
{
    public function __construct(private ImageUploadService $imageUpload) {}

    // ─── Business Owner ──────────────────────────────────────────────────
    public function registerBusinessOwner(Request $request)
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'gender' => ['nullable', \App\Support\Options::rule('genders')],
            'dob' => ['nullable', 'date'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()],
            'phone' => ['nullable', 'string', 'max:50'],
            'country' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:100'],
            'website' => ['nullable', 'url', 'max:255'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],
        ]);

        $uploadedImage = null;

        DB::beginTransaction();
        try {
            $image = $data['image'] ?? null;

            if ($image) {
                $uploadedImage = $this->imageUpload->save($image, 'images/users');
            }

            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'gender' => $data['gender'] ?? null,
                'dob' => $data['dob'] ?? null,
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'phone' => $data['phone'] ?? null,
                'country' => $data['country'] ?? null,
                'city' => $data['city'] ?? null,
                'website' => $data['website'] ?? null,
                'user_type_id' => 1,
                'image' => $uploadedImage,
            ]);

            // Applications are claimable only after this exact email completed the existing OTP flow.
            if (\App\Models\EmailVerificationCode::whereRaw('LOWER(email) = ?', [strtolower($user->email)])
                ->whereNotNull('verified_at')->exists()) {
                \App\Models\Programs\ProgramApplication::whereNull('user_id')
                    ->whereRaw('LOWER(email) = ?', [strtolower($user->email)])
                    ->get()
                    ->each(function ($application) use ($user) {
                        $application->forceFill(['user_id' => $user->id])->save();
                        $application->adoptApplicantName($user);
                    });
            }

            UserSetting::create(['user_id' => $user->id, 'timezone' => \App\Support\ProgramSchedule::deviceZone()]); // their device's zone, not always Nairobi

            DB::commit();

            return response()->json([
                'message' => 'Registration successful.',
                'user' => $user,
                'token' => $user->createToken('main')->plainTextToken,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteUploadedImage($uploadedImage);
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // ─── Investor ────────────────────────────────────────────────────────
    public function registerInvestor(Request $request)
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'gender' => ['required', \App\Support\Options::rule('genders')],
            'dob' => ['required', 'date'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'],
            'country' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:100'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],

            // Investor profile
            'inv_range' => ['required', 'array'],
            'turnover_range' => ['required', 'array'],
            'interested_sectors' => ['required', 'array'],
            'stage' => ['required', 'array'],
            'regions_focus' => ['required', 'array'],
            'social_impact_areas' => ['nullable', 'array'],
            'past_investment' => ['nullable', 'string', 'max:1000'],
        ]);

        $uploadedImage = null;

        DB::beginTransaction();
        try {
            $image = $data['image'] ?? null;

            if ($image) {
                $uploadedImage = $this->imageUpload->save($image, 'images/users');
            }

            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'gender' => $data['gender'],
                'dob' => $data['dob'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'country' => $data['country'] ?? null,
                'city' => $data['city'] ?? null,
                'user_type_id' => 2,
                'image' => $uploadedImage,
            ]);

            InvestorProfile::create([
                'user_id' => $user->id,
                'inv_range' => $data['inv_range'],
                'turnover_range' => $data['turnover_range'],
                'interested_sectors' => $data['interested_sectors'],
                'stage' => $data['stage'],
                'regions_focus' => $data['regions_focus'],
                'social_impact_areas' => $data['social_impact_areas'] ?? null,
                'past_investment' => $data['past_investment'] ?? null,
            ]);

            UserSetting::create(['user_id' => $user->id, 'timezone' => \App\Support\ProgramSchedule::deviceZone()]); // their device's zone, not always Nairobi

            DB::commit();

            return response()->json([
                'message' => 'Registration successful.',
                'user' => $user,
                'token' => $user->createToken('main')->plainTextToken,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteUploadedImage($uploadedImage);
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // ─── Service Provider ────────────────────────────────────────────────
    public function registerServiceProvider(Request $request)
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'gender' => ['required', \App\Support\Options::rule('genders')],
            'dob' => ['required', 'date'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'],
            'country' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:100'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],

            // SP profile
            'supplier_type' => ['required', Options::in('supplier_types')],
            'bio' => ['nullable', 'string', 'max:1000'],
            'region' => ['nullable', 'string', 'max:100'],
            'service_areas' => ['nullable', 'array'],
            'work_mode' => ['nullable', 'in:remote,onsite,hybrid'],
            'available_days' => ['nullable', 'array'],
            'available_from' => ['nullable', 'string', 'max:10'],
            'available_to' => ['nullable', 'string', 'max:10'],
        ]);

        $uploadedImage = null;

        DB::beginTransaction();
        try {
            $image = $data['image'] ?? null;

            if ($image) {
                $uploadedImage = $this->imageUpload->save($image, 'images/users');
            }

            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'display_name' => $data['display_name'] ?? null,
                'gender' => $data['gender'],
                'dob' => $data['dob'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'country' => $data['country'] ?? null,
                'city' => $data['city'] ?? null,
                'user_type_id' => 3,
                'image' => $uploadedImage,
            ]);

            ServiceProviderProfile::create([
                'user_id' => $user->id,
                'supplier_type' => $data['supplier_type'],
                'bio' => $data['bio'] ?? null,
                'region' => $data['region'] ?? null,
                'service_areas' => $data['service_areas'] ?? null,
                'work_mode' => $data['work_mode'] ?? 'hybrid',
                'available_days' => $data['available_days'] ?? null,
                'available_from' => $data['available_from'] ?? null,
                'available_to' => $data['available_to'] ?? null,
            ]);

            UserSetting::create(['user_id' => $user->id, 'timezone' => \App\Support\ProgramSchedule::deviceZone()]); // their device's zone, not always Nairobi

            DB::commit();

            return response()->json([
                'message' => 'Registration successful.',
                'user' => $user,
                'token' => $user->createToken('main')->plainTextToken,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteUploadedImage($uploadedImage);
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // ─── Organization ────────────────────────────────────────────────────
    public function registerOrganization(Request $request)
    {
        // Program-provider accounts are created by invitation only: a one-time link for one email address
        // (ProgramRegistrationInvite, sent from the admin or by "Get full access" in a demo account).
        $invite = \App\Models\ProgramRegistrationInvite::findUsable($request->input('invite_token'));
        if (! $invite) {
            return response()->json([
                'message' => 'Program provider accounts are created by invitation. Open the link in your invitation email, or request one from our website.',
                'errors' => ['invite_token' => ['This invitation link is invalid, has expired or has already been used.']],
            ], 403);
        }
        if (strcasecmp(trim((string) $request->input('email')), $invite->email) !== 0) {
            return response()->json([
                'message' => 'This invitation is for '.$invite->email.'. Sign up with that email address.',
                'errors' => ['email' => ['This invitation is for '.$invite->email.'.']],
            ], 422);
        }
        // A demo (trial) account still holds this address until the new account is created
        $trialUserId = $invite->demoRequest?->hasTrial() ? $invite->demoRequest->trial_user_id : null;
        // The password they set for the demo carries over, so the sign-up does not ask for one again
        $demoPasswordHash = $trialUserId ? \Illuminate\Support\Facades\DB::table('users')->where('id', $trialUserId)->value('password') : null;

        $data = $request->validate([
            // Owner
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', \Illuminate\Validation\Rule::unique('users', 'email')->ignore($trialUserId)],
            'password' => [$demoPasswordHash ? 'nullable' : 'required', 'string', Password::min(8)->mixedCase()->numbers()],
            'phone' => ['nullable', 'string', 'max:50'],

            // Organization
            'org_name' => ['required', 'string', 'max:255'],
            'org_display_name' => ['required', 'string', 'max:255'],
            'org_legal_name' => ['required', 'string', 'max:255'],
            'organization_type' => ['required', \App\Support\Options::rule('organization_types')],
            'year_established' => ['required', 'integer', 'min:1800', 'max:'.date('Y')],
            'org_email' => ['required', 'email'],
            'org_phone' => ['required', 'string', 'max:50'],
            'org_website' => ['required', 'url', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],

            // Industry
            'program_industry_id' => ['required', 'integer', 'exists:program_industries,id'],
            'focus_sectors' => ['required', 'array'],
            'operating_countries' => ['required', 'array'],
            'target_regions' => ['required', 'array'],

            // Location
            'country' => ['required', 'string', 'max:10'],
            'region' => ['required', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:100'],

            // Financial
            'financial_year_start_month' => ['required', 'integer', 'min:1', 'max:12'],

            // Workspace
            'workspace_slug' => [
                'required',
                'string',
                'max:100',
                'unique:workspaces,slug',
                'regex:/^[a-z0-9\-]+$/',
                // "request-…" is the placeholder of an unpaid request account
                'not_regex:/^request-/',
                // Names the platform uses for its own addresses (www, api, ...) cannot be taken
                \Illuminate\Validation\Rule::notIn(\App\Service\Organization\WorkspaceDirectory::RESERVED_SLUGS),
            ],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],
        ]);

        $uploadedImage = null;

        DB::beginTransaction();
        try {
            $image = $data['image'] ?? null;

            if ($image) {
                $uploadedImage = $this->imageUpload->save($image, 'images/users');
            }

            $demoRequests = app(\App\Service\DemoRequests\DemoRequestService::class);
            $demoRequests->prepareRegistration($invite);

            // Create owner user
            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'display_name' => $data['org_display_name'] ?? $data['org_name'],
                'email' => $data['email'],
                'password' => ! empty($data['password']) ? Hash::make($data['password']) : null,
                'phone' => $data['phone'] ?? null,
                'user_type_id' => 4,
                'image' => $uploadedImage,
            ]);
            if (empty($data['password']) && $demoPasswordHash) {
                // stored as it is (already hashed), not hashed again by the model's cast
                DB::table('users')->where('id', $user->id)->update(['password' => $demoPasswordHash]);
            }

            // Create organization
            $organization = Organization::create([
                'owner_user_id' => $user->id,
                'name' => $data['org_name'],
                // 'display_name'               => $data['org_display_name'] ?? $data['org_name'],
                'legal_name' => $data['org_legal_name'] ?? null,
                'organization_type' => $data['organization_type'],
                'year_established' => $data['year_established'] ?? null,
                'email' => $data['org_email'] ?? null,
                'phone' => $data['org_phone'] ?? null,
                'website' => $data['org_website'] ?? null,
                'description' => $data['description'] ?? null,
                'program_industry_id' => $data['program_industry_id'] ?? null,
                'focus_sectors' => $data['focus_sectors'] ?? null,
                'operating_countries' => $data['operating_countries'] ?? null,
                'target_regions' => $data['target_regions'] ?? null,
                'country' => $data['country'] ?? null,
                'region' => $data['region'] ?? null,
                'city' => $data['city'] ?? null,
                'financial_year_start_month' => $data['financial_year_start_month'] ?? 1,
                'status' => 'pending_verification',
            ]);

            // Create workspace
            Workspace::create([
                'organization_id' => $organization->id,
                'name' => $data['org_name'],
                'slug' => $data['workspace_slug'],
                'subdomain' => $data['workspace_slug'],
                'domain_status' => 'pending',
                'workspace_status' => 'pending_verification',
            ]);

            // Link user to org
            $user->update(['organization_id' => $organization->id]);

            // Every organization user has an explicit organization-scoped role.
            // The registering owner is always the organization's super admin.
            OrganizationUserRole::create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role_id' => Role::where('name', 'super_admin')->value('id')
                    ?? throw new \RuntimeException('The super_admin role has not been seeded.'),
                'status' => 'active',
            ]);

            // Create default settings
            UserSetting::create([
                'user_id' => $user->id,
                'default_currency' => $data['default_currency'] ?? 'USD',
                'default_language' => $data['default_language'] ?? 'en',
            ]);

            // The invitation works once: it is used up by this account
            $demoRequests->markRegistered($invite->fresh(), $user);

            DB::commit();

            // A customer who paid their first invoice before having an account: their contract (with its invoices and
            // payments) moves to the new organization and the credits start. Never breaks the sign-up.
            try {
                app(\App\Modules\Commercial\Pricing\ContractService::class)->linkAfterSignUp($user->fresh());
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['area' => 'commercial.link_after_sign_up', 'user_id' => $user->id]);
            }

            return response()->json([
                'message' => 'Organization registered successfully.',
                'user' => new UserResource($user->load('organizationRoles.role')),
                'organization' => $organization->load('workspaces'),
                'token' => $user->createToken('main')->plainTextToken,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            $this->deleteUploadedImage($uploadedImage);

            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // ─── Capital provider ────────────────────────────────────────────────
    /**
     * A capital provider (user type 5): the person signing up is the owner of the capital organization. Their
     * CapitalProfile (no role = owner) holds the investment preferences; the investment guidelines file goes to s3.
     */
    public function registerCapital(Request $request)
    {
        $data = $request->validate([
            // The person (owner)
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'],
            'country' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:100'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],

            // The capital organization
            'org_name' => ['required', 'string', 'max:255'],
            'org_type' => ['required', \App\Support\Options::rule('capital_org_types')],
            'inv_range' => ['required', 'array', 'min:1'],
            'inv_range.*' => ['string', 'max:100'],
            'sectors' => ['required', 'array', 'min:1'],
            'sectors.*' => ['string', 'max:255'],
            'startup_stage' => ['required', 'array', 'min:1'],
            'startup_stage.*' => ['string', 'max:100'],
            'regions' => ['required', 'array', 'min:1'],
            'regions.*' => ['string', 'max:255'],
            'eng_prefer' => ['required', 'array', 'min:1'],
            'eng_prefer.*' => ['string', 'max:255'],
            'turnover_range' => ['nullable', 'array'],
            'turnover_range.*' => ['string', 'max:100'],
            'social_impact_areas' => ['nullable', 'array'],
            'social_impact_areas.*' => ['string', 'max:255'],
            'investment_guidelines' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:5120'],
        ]);

        $uploadedImage = null;
        $guidelines = null;

        DB::beginTransaction();
        try {
            if ($image = $data['image'] ?? null) {
                $uploadedImage = $this->imageUpload->save($image, 'images/users');
            }

            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'] ?? null,
                'display_name' => $data['org_name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'country' => $data['country'] ?? null,
                'city' => $data['city'] ?? null,
                'user_type_id' => 5,
                'image' => $uploadedImage,
            ]);

            $guidelines = \App\Service\Capital\CapitalFiles::store($data['investment_guidelines'] ?? null, 'files/capitalProfiles/'.$user->id);

            \App\Models\Capital\CapitalProfile::create([
                'user_id' => $user->id,
                'role_id' => null, // the owner
                'capital_owner_id' => null,
                'org_name' => $data['org_name'],
                'org_type' => $data['org_type'],
                'inv_range' => array_values($data['inv_range']),
                'sectors' => array_values($data['sectors']),
                'startup_stage' => array_values($data['startup_stage']),
                'regions' => array_values($data['regions']),
                'eng_prefer' => array_values($data['eng_prefer']),
                'turnover_range' => isset($data['turnover_range']) ? array_values($data['turnover_range']) : null,
                'social_impact_areas' => isset($data['social_impact_areas']) ? array_values($data['social_impact_areas']) : null,
                'investment_guidelines' => $guidelines,
                'active' => 1,
            ]);

            UserSetting::create(['user_id' => $user->id, 'timezone' => \App\Support\ProgramSchedule::deviceZone()]);

            DB::commit();

            return response()->json([
                'message' => 'Registration successful.',
                'user' => new UserResource($user->load('capital_profile')),
                'token' => $user->createToken('main')->plainTextToken,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteUploadedImage($uploadedImage);
            \App\Service\Capital\CapitalFiles::delete($guidelines);
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token', 'investment_guidelines', 'image'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    private function deleteUploadedImage(?string $uploadedImage): void
    {
        try {
            $this->imageUpload->delete($uploadedImage);
        } catch (\Throwable $cleanupException) {
            ErrorLogService::report($cleanupException, ['image' => $uploadedImage]);
        }
    }

    // ─── Org Role User (team member) ─────────────────────────────────────
    public function registerOrgRoleUser(Request $request)
    {
        $data = $request->validate([
            'user_type_id' => ['required', 'integer', 'in:4,6'],
            'organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
            'email' => ['required', 'email', 'max:255'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],
        ]);

        $organization = Organization::findOrFail($data['organization_id']);
        $inviter = $request->user();
        $isOrganizationOwner = $inviter?->id === $organization->owner_user_id;
        $isOrganizationAdmin = $inviter?->organizationRole()
            ->where('organization_id', $organization->id)
            ->where('status', 'active')
            ->whereHas('role', fn ($query) => $query->where('name', 'super_admin'))
            ->exists();

        if (! \App\Modules\Access\TeamSeams::allows($inviter, (int) $organization->id, 'team.invite', fn () => $isOrganizationOwner || $isOrganizationAdmin)) {
            return response()->json(['message' => 'Only an organization super admin can invite team members.'], 403);
        }
        // Access engine on: no self-escalation, and only the owner or a Super Admin invites a Super Admin
        if ($refusal = \App\Modules\Access\TeamSeams::inviteRefusal($inviter, (int) $data['role_id'])) {
            return $refusal;
        }
        // One account belongs to one organization: say clearly when the email is already used
        if ($conflict = \App\Service\Organization\InviteEmailCheck::conflict($data['email'], (int) $organization->id)) {
            return response()->json(['message' => $conflict, 'errors' => ['email' => [$conflict]]], 422);
        }

        $uploadedImage = null;

        DB::beginTransaction();
        try {
            $image = $data['image'] ?? null;

            if ($image) {
                $uploadedImage = $this->imageUpload->save($image, 'images/users');
            }

            $invitationToken = Str::random(64);

            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'password' => null,
                'user_type_id' => $data['user_type_id'] ?? 4, // Default to organization user
                'organization_id' => $organization->id,
                'image' => $uploadedImage,
            ]);

            UserSetting::create(['user_id' => $user->id, 'timezone' => \App\Support\ProgramSchedule::deviceZone()]); // their device's zone, not always Nairobi

            OrganizationUserRole::create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role_id' => $data['role_id'],
                'status' => 'pending',
                'invited_by_user_id' => $inviter->id,
                'invited_at' => now(),
                'invitation_token_hash' => hash('sha256', $invitationToken),
                'invitation_expires_at' => now()->addDays(7),
            ]);

            DB::commit();

            // A team member signs in on the organisation's workspace address when it has one
            $invitationUrl = \App\Service\Notification\RecipientUrl::url('organization-invitations/accept?token='.$invitationToken, $user);

            $emailSent = true;

            try {
                Mail::send('organization_team_invitation', [
                    'brand' => EmailBrand::forOrganization($organization),
                    'teamMember' => $user,
                    'organization' => $organization,
                    'inviter' => $inviter,
                    'role' => Role::find($data['role_id'])->name,
                    'invitationUrl' => $invitationUrl,
                    'expiresAt' => now()->addDays(7),
                ], function ($message) use ($user, $organization): void {
                    $message->to($user->email)
                        ->subject("You've been invited to join {$organization->name}");
                });
            } catch (\Throwable $mailException) {
                // The pending membership remains valid so the invite can be resent.
                $emailSent = false;
                ErrorLogService::report($mailException, [
                    'organization_id' => $organization->id,
                    'team_member_id' => $user->id,
                ]);
            }

            return response()->json([
                'message' => $emailSent
                    ? 'Team member invited successfully.'
                    : 'Team member added, but the invitation email could not be sent. Check the mail settings, then resend the invite.',
                'email_sent' => $emailSent,
                'user' => new UserResource($user->load('organizationRoles.role')),
                'invitation_expires_at' => now()->addDays(7)->toISOString(),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteUploadedImage($uploadedImage);
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // ─── External Reviewer ───────────────────────────────────────────────
    public function registerExternalReviewer(Request $request)
    {
        $data = $request->validate([
            'user_type_id' => ['required', 'integer', 'in:6'],
            'organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'email' => ['required', 'email', 'max:255'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],
        ]);

        $organization = Organization::findOrFail($data['organization_id']);
        $inviter = $request->user();
        $isOrganizationOwner = $inviter?->id === $organization->owner_user_id;
        $isOrganizationAdmin = $inviter?->organizationRole()
            ->where('organization_id', $organization->id)
            ->where('status', 'active')
            ->whereHas('role', fn($query) => $query->where('name', 'super_admin'))
            ->exists();

        if (! \App\Modules\Access\TeamSeams::allows($inviter, (int) $organization->id, 'reviews.invite', fn () => $isOrganizationOwner || $isOrganizationAdmin)) {
            return response()->json(['message' => 'Only an organization super admin can invite reviewers.'], 403);
        }
        // One account belongs to one organization: say clearly when the email is already used
        if ($conflict = \App\Service\Organization\InviteEmailCheck::conflict($data['email'], (int) $organization->id)) {
            return response()->json(['message' => $conflict, 'errors' => ['email' => [$conflict]]], 422);
        }

        $uploadedImage = null;

        DB::beginTransaction();
        try {
            $image = $data['image'] ?? null;

            if ($image) {
                $uploadedImage = $this->imageUpload->save($image, 'images/users');
            }

            $invitationToken = Str::random(64);

            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'password' => null,
                'user_type_id' => $data['user_type_id'] ?? 4, // Default to organization user
                'organization_id' => $organization->id,
                'image' => $uploadedImage,
                
                'invited_at' => now(),
                'invitation_token_hash' => hash('sha256', $invitationToken),
                'invitation_expires_at' => now()->addDays(7),
            ]);

            UserSetting::create(['user_id' => $user->id, 'timezone' => \App\Support\ProgramSchedule::deviceZone()]); // their device's zone, not always Nairobi

            DB::commit();

            // External Business Coaches are not the organisation's own people: main site (see RecipientUrl)
            $invitationUrl = \App\Service\Notification\RecipientUrl::url('organization-invitations/accept?token=' . $invitationToken, $user);

            $emailSent = true;

            try {
                Mail::send('external_reviewer_invitation', [
                    'brand' => EmailBrand::forOrganization($organization),
                    'teamMember' => $user,
                    'organization' => $organization,
                    'inviter' => $inviter,
                    'role' => 'Business Coach',
                    'invitationUrl' => $invitationUrl,
                    'expiresAt' => now()->addDays(7),
                ], function ($message) use ($user, $organization): void {
                    $message->to($user->email)
                        ->subject("You've been invited to join Tujitume as a Business Coach for {$organization->name}");
                });
            } catch (\Throwable $mailException) {
                // The pending membership remains valid so the invite can be resent.
                $emailSent = false;
                ErrorLogService::report($mailException, [
                    'organization_id' => $organization->id,
                    'team_member_id' => $user->id,
                ]);
            }

            return response()->json([
                'message' => $emailSent
                    ? 'External reviewer invited successfully.'
                    : 'Reviewer added, but the invitation email could not be sent. Check the mail settings, then resend the invite.',
                'email_sent' => $emailSent,
                'user' => new UserResource($user->load('organizationRoles.role')),
                'invitation_expires_at' => now()->addDays(7)->toISOString(),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->deleteUploadedImage($uploadedImage);
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /** Convert the authenticated external reviewer account into an independent service provider account. */
    public function switchExternalReviewerToServiceProvider(Request $request)
    {
        $data = $request->validate([
            // External reviewer invitations do not collect these provider registration details.
            'gender' => ['required', \App\Support\Options::rule('genders')],
            'dob' => ['required', 'date'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'],
            'country' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:100'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg', 'max:2048'],

            // Service provider profile
            'supplier_type' => ['required', Options::in('supplier_types')],
            'bio' => ['nullable', 'string', 'max:1000'],
            'region' => ['nullable', 'string', 'max:100'],
            'service_areas' => ['nullable', 'array'],
            'work_mode' => ['nullable', 'in:remote,onsite,hybrid'],
            'available_days' => ['nullable', 'array'],
            'available_from' => ['nullable', 'string', 'max:10'],
            'available_to' => ['nullable', 'string', 'max:10'],
        ]);

        $uploadedImage = null;

        try {
            $user = DB::transaction(function () use ($request, $data, &$uploadedImage) {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);

                if ((int) $user->user_type_id !== 6) {
                    abort(422, 'Only an external reviewer can switch to a service provider account.');
                }

                if ($user->service_provider_profile()->exists()) {
                    abort(422, 'A service provider profile already exists for this account.');
                }

                if (!empty($data['image'])) {
                    $uploadedImage = $this->imageUpload->save($data['image'], 'images/users');
                }

                $userUpdates = [
                    'user_type_id' => 3,
                    'gender' => $data['gender'],
                    'dob' => $data['dob'],
                    // Service providers are independent accounts, not members of the inviting organization.
                    'organization_id' => null,
                    'invited_at' => null,
                    'invitation_token_hash' => null,
                    'invitation_expires_at' => null,
                ];

                foreach (['display_name', 'phone', 'website', 'country', 'city'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $userUpdates[$field] = $data[$field];
                    }
                }

                if ($uploadedImage) {
                    $userUpdates['image'] = $uploadedImage;
                }

                $user->update($userUpdates);

                $user->service_provider_profile()->create([
                    'supplier_type' => $data['supplier_type'],
                    'bio' => $data['bio'] ?? null,
                    'region' => $data['region'] ?? null,
                    'service_areas' => $data['service_areas'] ?? null,
                    'work_mode' => $data['work_mode'] ?? 'hybrid',
                    'available_days' => $data['available_days'] ?? null,
                    'available_from' => $data['available_from'] ?? null,
                    'available_to' => $data['available_to'] ?? null,
                ]);

                return $user->fresh()->load('service_provider_profile');
            });

            return response()->json([
                'message' => 'Your account is now registered as a service provider.',
                'user' => new UserResource($user),
            ], 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->deleteUploadedImage($uploadedImage);
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            $this->deleteUploadedImage($uploadedImage);
            ErrorLogService::report($e, ['user_id' => $request->user()?->id]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }
}
