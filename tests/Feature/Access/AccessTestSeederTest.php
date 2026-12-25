<?php

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Features;
use App\Modules\Access\Models\OrganizationFeature;
use App\Modules\Access\Modules;
use App\Service\Subscription\SubscriptionAccess;
use Database\Seeders\AccessTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * The seeder testers run on a test server (docs/program-expansion/PHASE1_GUIDE.md): an owner who signs in and works at
 * once, two programs with applications, a second organization with access off, and nothing twice.
 */

beforeEach(function () {
    Storage::fake('s3');
    config(['access.enabled' => true, 'access.all_organizations' => false, 'broadcasting.default' => 'null']);
    Role::forceCreate(['name' => 'super_admin', 'access_types' => '[]']);
    AccessEngine::forgetMemo();
    Features::forget();
    Modules::forget();
});

it('creates an owner who signs in and works at once, with programs, applications and a second organization', function () {
    $this->artisan('db:seed', ['--class' => 'AccessTestSeeder'])
        ->expectsQuestion(AccessTestSeeder::EMAIL_QUESTION, 'Wanjiru+Owner@Example.com')
        ->expectsQuestion(AccessTestSeeder::PASSWORD_QUESTION, 'Secret123')
        ->expectsOutputToContain('Test data created')
        ->assertSuccessful();

    $owner = User::where('email', 'wanjiru+owner@example.com')->firstOrFail();
    $organization = $owner->organization()->firstOrFail();
    expect((int) $owner->user_type_id)->toBe(4)
        ->and((int) $organization->owner_user_id)->toBe((int) $owner->id)
        ->and($owner->email_verified_at)->not->toBeNull()
        ->and(Hash::check('Secret123', $owner->password))->toBeTrue()
        // The organization's Super Admin, with a verified KYC and a plan: nothing holds them back
        ->and(OrganizationUserRole::where('user_id', $owner->id)->where('status', 'active')->value('role_id'))->toBe(Role::where('name', 'super_admin')->value('id'))
        ->and($owner->currentKycVerification()->value('status'))->toBe('verified')
        ->and(SubscriptionAccess::blocked($owner))->toBeFalse()
        ->and(AccessEngine::isSuperAdmin($owner))->toBeTrue();

    // Access on for Green Farms with every module; Blue Sky Trust off
    $other = User::where('email', AccessTestSeeder::OTHER_OWNER_EMAIL)->firstOrFail();
    expect(Features::on((int) $organization->id))->toBeTrue()
        ->and(Features::on((int) $other->organization_id))->toBeFalse()
        ->and(OrganizationFeature::where('organization_id', $organization->id)->whereIn('feature', Modules::ALL)->count())->toBe(count(Modules::ALL))
        ->and(OrganizationFeature::where('organization_id', $other->organization_id)->count())->toBe(0);

    // Two published programs, each with its first round, an empty wallet and three submitted applications
    $programs = Program::where('organization_id', $organization->id)->orderBy('id')->get();
    expect($programs->pluck('program_title')->all())->toBe(['Youth Agri Fund', 'Women in Trade']);
    foreach ($programs as $program) {
        expect($program->status)->toBe('published')
            ->and($program->rounds()->count())->toBe(1)
            ->and($program->rounds()->value('assignment_type'))->toBe('both')
            ->and($program->wallet()->exists())->toBeTrue()
            ->and(ProgramApplication::where('program_id', $program->id)->where('round_status', 'submitted')->where('current_round_id', $program->rounds()->value('id'))->count())->toBe(3);
    }
    expect(Program::where('organization_id', $other->organization_id)->count())->toBe(1)
        ->and(User::where('user_type_id', 1)->pluck('email')->every(fn ($email) => str_ends_with($email, '.invalid')))->toBeTrue();

    // The owner signs in with the password and reaches the access engine; the team list answers
    $this->app['auth']->shouldUse('web');
    $this->postJson('/api/v1/login', ['email' => 'wanjiru+owner@example.com', 'password' => 'Secret123', 'browserLoginCheck' => true])
        ->assertOk()->assertJsonPath('auth', true)->assertJsonStructure(['token']);
    $this->app['auth']->forgetGuards();
    AccessEngine::forgetMemo();
    $this->actingAs($owner->fresh(), 'sanctum')->getJson('/api/v1/access/roles')->assertOk();
    $this->actingAs($owner->fresh(), 'sanctum')->getJson("/api/v1/programs/get_program/{$programs[0]->id}")->assertOk();
    expect($this->actingAs($owner->fresh(), 'sanctum')->getJson("/api/v1/programs/{$programs[0]->id}/applications")->assertOk()->json())->not->toBeEmpty();

    // A Business Coach of the team can be added to a seeded round (the guide's coach test needs it)
    $coach = User::create(['first_name' => 'Faith', 'last_name' => 'Coach', 'email' => 'faith@example.com', 'password' => 'Secret123', 'user_type_id' => 4, 'organization_id' => $organization->id, 'email_verified_at' => now()]);
    OrganizationUserRole::create(['organization_id' => $organization->id, 'user_id' => $coach->id, 'status' => 'active', 'accepted_at' => now(),
        'role_id' => Role::forceCreate(['name' => 'internal_reviewer', 'access_types' => '[]'])->id]);
    AccessEngine::forgetMemo();
    $round = $programs[0]->rounds()->first();
    $this->actingAs($owner->fresh(), 'sanctum')->postJson("/api/v1/programs/rounds/{$round->id}/reviewers", ['order_type' => 'round_review', 'reviewer_type' => 'internal', 'user_id' => $coach->id, 'fee_currency' => 'kes'])
        ->assertSuccessful();
});

it('creates nothing the second time', function () {
    $this->artisan('db:seed', ['--class' => 'AccessTestSeeder'])
        ->expectsQuestion(AccessTestSeeder::EMAIL_QUESTION, 'owner@example.com')
        ->expectsQuestion(AccessTestSeeder::PASSWORD_QUESTION, 'Secret123')
        ->assertSuccessful();
    $users = User::count();

    $this->artisan('db:seed', ['--class' => 'AccessTestSeeder'])
        ->expectsQuestion(AccessTestSeeder::EMAIL_QUESTION, 'owner@example.com')
        ->expectsOutputToContain('already exists')
        ->assertSuccessful();

    expect(User::count())->toBe($users)->and(Program::count())->toBe(3);
});

it('refuses a bad email or a short password, and makes a strong password when none is typed', function () {
    $bad = new AccessTestSeeder;
    $bad->ownerEmail = 'not-an-email';
    $bad->password = 'Secret123';
    expect(fn () => $bad->run())->toThrow(InvalidArgumentException::class);

    $short = new AccessTestSeeder;
    $short->ownerEmail = 'someone@example.com';
    $short->password = 'abc';
    expect(fn () => $short->run())->toThrow(InvalidArgumentException::class)
        ->and(User::count())->toBe(0);

    $seeder = new AccessTestSeeder;
    $seeder->ownerEmail = 'owner@example.com';
    $seeder->password = '';
    $seeder->run();

    $password = $seeder->created['password'];
    expect($password)->toMatch('/[A-Z]/')->toMatch('/[a-z]/')->toMatch('/\d/')
        ->and(strlen($password))->toBeGreaterThanOrEqual(12)
        ->and(Hash::check($password, User::where('email', 'owner@example.com')->value('password')))->toBeTrue()
        ->and(Hash::check($password, User::where('email', AccessTestSeeder::OTHER_OWNER_EMAIL)->value('password')))->toBeTrue();
});

it('lets a Program Manager given for one seeded program reject there and nowhere else (guide test 4)', function () {
    $seeder = new AccessTestSeeder;
    $seeder->ownerEmail = 'owner@example.com';
    $seeder->password = 'Secret123';
    $seeder->run();
    ['owner' => $owner, 'organization' => $organization, 'programs' => [$youth, $women]] = $seeder->created;

    // Faith: invited as Viewer, given "Program Manager" for Youth Agri Fund only, as the guide's set-up says
    $faith = User::create(['first_name' => 'Faith', 'last_name' => 'Test', 'email' => 'faith@example.com', 'password' => 'Secret123', 'user_type_id' => 4, 'organization_id' => $organization->id, 'email_verified_at' => now()]);
    OrganizationUserRole::create(['organization_id' => $organization->id, 'user_id' => $faith->id, 'status' => 'active', 'accepted_at' => now(),
        'role_id' => Role::forceCreate(['name' => 'viewer', 'access_types' => '[]'])->id]);
    $permissions = collect(['programs.view', 'applications.view', 'applications.edit', 'applications.approve', 'applications.reject', 'reviews.view', 'reviews.assign', 'monitoring.view', 'monitoring.edit'])
        ->mapWithKeys(fn ($p) => [$p => 'assignment'])->all();
    $role = app(\App\Modules\Access\Services\RoleService::class)->create($owner, (int) $organization->id, 'Program Manager', null, $permissions);
    app(\App\Modules\Access\Services\AssignmentService::class)->give($owner, (int) $organization->id, $faith, $role, 'programs', [(int) $youth->id]);
    AccessEngine::forgetMemo();

    $inYouth = ProgramApplication::where('program_id', $youth->id)->firstOrFail();
    $inWomen = ProgramApplication::where('program_id', $women->id)->firstOrFail();
    $this->actingAs($faith->fresh(), 'sanctum')->postJson("/api/v1/programs/applications/{$inYouth->id}/reject")->assertOk();
    AccessEngine::forgetMemo();
    $this->actingAs($faith->fresh(), 'sanctum')->postJson("/api/v1/programs/applications/{$inWomen->id}/reject")->assertForbidden();

    expect($inYouth->fresh()->round_status)->toBe('not_selected')
        ->and($inWomen->fresh()->round_status)->toBe('submitted');
});
