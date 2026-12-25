<?php

namespace Database\Seeders;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Business\BusinessSubscriptions;
use App\Models\Kyc\KycVerification;
use App\Models\Organizations\Organization;
use App\Models\Organizations\Workspace;
use App\Models\ProgramIndustry;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramWallet;
use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Access\Services\SystemRoleSync;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Test data for trying team access (Phase 1, docs/program-expansion/PHASE1_GUIDE.md) on a test server:
 *
 *   php artisan db:seed --class=AccessTestSeeder
 *
 * It asks for the owner's email (use a real inbox: the ownership transfer code is sent there) and a password (leave it
 * blank and one is made and shown). It creates:
 *   - "Green Farms Foundation": the access engine and every program module switched on for it; its owner (the
 *     organization's Super Admin) with a verified KYC and an active plan, so nothing holds them back; two published
 *     programs, "Youth Agri Fund" and "Women in Trade", each with an open first round and three submitted applications;
 *   - "Blue Sky Trust": the access engine OFF, its owner (same password) and one program, to compare;
 *   - three applicants at greenfarms-test.invalid: no email ever goes to them (AppServiceProvider drops .invalid), and
 *     nobody needs to sign in as them.
 * The team itself (Super Admin, Admin, member) is invited from the app, as the guide says. Running it again creates
 * nothing (it stops when the owner's email exists). DatabaseSeeder never calls it. No factories: the server has no Faker.
 */
class AccessTestSeeder extends Seeder
{
    public const OWNER_EMAIL = 'owner@greenfarms-test.invalid';

    public const OTHER_OWNER_EMAIL = 'owner@bluesky-test.invalid';

    public const APPLICANT_DOMAIN = 'greenfarms-test.invalid';

    public const EMAIL_QUESTION = 'Owner email (a real inbox: the ownership transfer code is sent there)';

    public const PASSWORD_QUESTION = 'Password for the two owners (leave blank to make one)';

    /** Set these to skip the questions (tests, scripts) */
    public ?string $ownerEmail = null;

    public ?string $password = null;

    /** What was created, for the summary and for tests */
    public array $created = [];

    public function run(): void
    {
        if (! Schema::hasTable('access_roles') || ! Schema::hasTable('organization_features')) {
            throw new \RuntimeException('The access engine tables are missing. Run php artisan migrate first.');
        }
        $superAdminRoleId = Role::where('name', 'super_admin')->value('id')
            ?? throw new \RuntimeException('The super_admin role is missing (php artisan db:seed --class=RoleSeeder).');

        $email = strtolower(trim((string) ($this->ownerEmail
            ?? $this->command?->ask(self::EMAIL_QUESTION, self::OWNER_EMAIL)
            ?? self::OWNER_EMAIL)));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException("\"{$email}\" is not an email address.");
        }
        foreach ([$email, self::OTHER_OWNER_EMAIL] as $address) {
            if (User::whereRaw('LOWER(email) = ?', [$address])->exists()) {
                $this->command?->warn("An account with {$address} already exists, so nothing was created. Use that account, or run it again with another email.");

                return;
            }
        }

        $typed = $this->password ?? $this->command?->secret(self::PASSWORD_QUESTION);
        $password = ($typed === null || $typed === '') ? $this->makePassword() : (string) $typed;
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('The password needs at least 8 characters.');
        }

        SystemRoleSync::run();
        $industryId = ProgramIndustry::where('url', 'other')->value('id') ?? ProgramIndustry::query()->value('id');

        DB::transaction(function () use ($email, $password, $superAdminRoleId, $industryId) {
            [$owner, $organization] = $this->organization('Green Farms Foundation', 'green-farms-test', $email, 'Wanjiru', 'Owner', $password, $superAdminRoleId, $industryId);
            [$otherOwner, $other] = $this->organization('Blue Sky Trust', 'blue-sky-test', self::OTHER_OWNER_EMAIL, 'Baraka', 'Owner', $password, $superAdminRoleId, $industryId);

            $applicants = collect([['Amina', 'Wekesa', 'Amina Poultry'], ['Brian', 'Otieno', 'Brian Agro Supplies'], ['Chebet', 'Kirui', 'Chebet Tailoring']])
                ->map(fn (array $a) => ['user' => $this->applicant($a[0], $a[1]), 'business' => $a[2]]);

            $programs = [];
            foreach (['Youth Agri Fund', 'Women in Trade'] as $title) {
                $program = $this->program($owner, $organization, $title, $industryId);
                foreach ($applicants as $applicant) {
                    $this->application($program, $owner, $applicant['user'], $applicant['business']);
                }
                $programs[] = $program;
            }
            $this->program($otherOwner, $other, 'Blue Sky Starter Fund', $industryId);

            // On for Green Farms only: the access engine, and every program module (each works once its platform
            // switch is on in .env). Blue Sky Trust stays off, to compare.
            Features::switch((int) $organization->id, true, null);
            foreach (Modules::ALL as $module) {
                Modules::switch((int) $organization->id, $module, true, null);
            }

            $this->created = [
                'owner' => $owner, 'organization' => $organization, 'other_owner' => $otherOwner, 'other_organization' => $other,
                'programs' => $programs, 'applicants' => $applicants->pluck('user')->all(), 'password' => $password,
            ];
        });

        $this->command?->info('Test data created. Sign in with:');
        $this->command?->table(['Organization', 'Who', 'Email', 'Password'], [
            ['Green Farms Foundation (access ON)', 'Wanjiru, the owner', $email, $password],
            ['Blue Sky Trust (access OFF)', 'Baraka, the owner', self::OTHER_OWNER_EMAIL, $password],
        ]);
        $this->command?->line('Programs: Youth Agri Fund and Women in Trade, 3 submitted applications each. Next: invite your team (docs/program-expansion/PHASE1_GUIDE.md).');
    }

    /** An organization as sign-up makes it (RegisterService::registerOrganization), already verified and on a plan */
    private function organization(string $name, string $slug, string $email, string $first, string $last, string $password, int $roleId, ?int $industryId): array
    {
        $owner = User::create([
            'first_name' => $first, 'last_name' => $last, 'display_name' => $name, 'email' => $email,
            'password' => Hash::make($password), 'user_type_id' => 4, 'email_verified_at' => now(),
        ]);
        $organization = Organization::create([
            'owner_user_id' => $owner->id, 'name' => $name, 'legal_name' => $name, 'organization_type' => 'other',
            'email' => $email, 'country' => 'KE', 'region' => 'Nairobi', 'city' => 'Nairobi',
            'program_industry_id' => $industryId, 'focus_sectors' => [], 'operating_countries' => [], 'target_regions' => [],
            'financial_year_start_month' => 1, 'status' => 'pending_verification',
        ]);
        $slug = $this->freeSlug($slug);
        Workspace::create([
            'organization_id' => $organization->id, 'name' => $name, 'slug' => $slug, 'subdomain' => $slug,
            'domain_status' => 'pending', 'workspace_status' => 'pending_verification',
        ]);
        $owner->update(['organization_id' => $organization->id]);
        OrganizationUserRole::create([
            'organization_id' => $organization->id, 'user_id' => $owner->id, 'role_id' => $roleId,
            'status' => 'active', 'invited_at' => now(), 'accepted_at' => now(),
        ]);
        UserSetting::create(['user_id' => $owner->id, 'currency' => 'KES', 'timezone' => 'Africa/Nairobi']);
        // Verified as the admin's KYC review leaves it, and a plan: creating and publishing programs is not held back
        KycVerification::create([
            'user_id' => $owner->id, 'organization_id' => $organization->id, 'verification_type' => 'organization',
            'status' => 'verified', 'submitted_at' => now(), 'reviewed_at' => now(),
        ]);
        BusinessSubscriptions::create([
            'plan' => 'gold', 'investor_id' => $owner->id, 'amount' => 0, 'method' => null, 'start_date' => now(),
            'expire_date' => now()->addYear(), 'token_remaining' => config('subscriptions.tokens.gold') ?? 0, 'trial' => 0, 'active' => 1,
        ]);

        return [$owner->fresh(), $organization->fresh()];
    }

    private function applicant(string $first, string $last): User
    {
        $user = User::create([
            'first_name' => $first, 'last_name' => $last, 'display_name' => "{$first} {$last}",
            'email' => strtolower("{$first}.{$last}").'@'.self::APPLICANT_DOMAIN,
            'password' => Hash::make(Str::random(32)), 'user_type_id' => 1, 'email_verified_at' => now(),
        ]);
        KycVerification::create([
            'user_id' => $user->id, 'verification_type' => 'entrepreneur', 'status' => 'verified',
            'submitted_at' => now(), 'reviewed_at' => now(),
        ]);

        return $user;
    }

    /** A published program as the create form makes it (ProgramController::store): its first round and an empty wallet */
    private function program(User $owner, Organization $organization, string $title, ?int $industryId): Program
    {
        $opens = now()->subDays(7)->toDateString();
        $closes = now()->addDays(30)->toDateString();
        $program = Program::create([
            'user_id' => $owner->id, 'organization_id' => $organization->id, 'program_title' => $title,
            'program_description' => "Test program for trying team access ({$title}).",
            'program_industry_id' => $industryId, 'total_program_amount' => 1000000, 'available_amount' => 1000000,
            'funding_per_business' => 100000, 'max_awardees' => 10, 'program_type' => 'single_round', 'total_rounds' => 1,
            'application_start_date' => $opens, 'application_deadline' => $closes, 'require_kyc_verification_to_apply' => false,
            'use_match_score' => false, 'match_score_limit' => null, 'status' => 'published', 'visible' => 1, 'currency' => 'KES',
        ]);
        $program->rounds()->create([
            'round_name' => 'Round 1', 'round_number' => 1, 'open_date' => $opens, 'close_date' => $closes,
            'rubric_mode' => 'weighted', 'scoring_criteria' => [['name' => 'Impact', 'weight' => 100, 'score_range' => 10]],
            // Team members and Business Coaches may review (the form's default, owner_only, refuses coaches)
            'assignment_type' => 'both', 'assignment_method' => 'manual', 'min_reviewers_required' => 1,
            'advancement_mode' => 'manual', 'status' => 'published',
        ]);
        ProgramWallet::create([
            'program_id' => $program->id, 'total_deposited' => 0, 'total_disbursed' => 0, 'total_reserved' => 0,
            'balance' => 0, 'status' => 'inactive', 'currency' => 'KES',
        ]);

        return $program->fresh();
    }

    private function application(Program $program, User $owner, User $applicant, string $business): ProgramApplication
    {
        return ProgramApplication::create([
            'program_id' => $program->id, 'user_id' => $applicant->id, 'program_owner_id' => $owner->id,
            'startup_name' => $business, 'sector' => 'Agriculture', 'headquarters_location' => 'Nairobi',
            'total_amount_requested' => 100000, 'status' => 'pending', 'planning_mode' => 'locked',
            'current_round_id' => $program->rounds()->value('id'), 'round_status' => 'submitted',
        ]);
    }

    private function freeSlug(string $slug): string
    {
        $candidate = $slug;
        while (Workspace::where('slug', $candidate)->exists()) {
            $candidate = $slug.'-'.Str::lower(Str::random(4));
        }

        return $candidate;
    }

    /** Upper and lower case letters and numbers, as the sign-up rules want */
    private function makePassword(): string
    {
        return 'Gf'.Str::random(8).random_int(10, 99).'x';
    }
}
