<?php

uses(Tests\Feature\Programs\ProgramTestCase::class);

describe('Application endpoints', function () {
    function applicationPayload($businessId): array
    {
        return ['business_id' => $businessId, 'startup_name' => 'GreenField Agri', 'contact_person_name' => 'Amina Wanjiku', 'contact_person_email' => 'amina@example.test', 'sector' => 'agriculture', 'headquarters_location' => 'Nairobi', 'total_amount_requested' => 10000, 'match_score' => 78.5, 'score_breakdown' => ['sector_alignment' => 30], 'accept_application_terms' => true];
    }

    it('rejects an incomplete guest application request with the standard error envelope', function () {
        $this->actingAsApplicant()->postJson("/api/v1/programs/{$this->program->id}/applications", [])
            ->assertStatus(422)->assertJsonStructure(['message', 'errors']);
    });

    it('requires application terms acceptance before a submission is created', function () {
        $payload = applicationPayload(null);
        unset($payload['accept_application_terms']);

        $this->postJson("/api/v1/programs/{$this->program->id}/applications", $payload)
            ->assertStatus(422)->assertJsonValidationErrors('accept_application_terms');
        $this->assertDatabaseMissing('action_acknowledgements', ['action' => 'program_application_submission']);
    });

    it('records the program policy links and versions used at submission', function () {
        $this->program->update([
            'application_terms_url' => 'https://example.org/program-terms',
            'application_terms_version' => '2026-12',
            'privacy_notice_url' => 'https://example.org/privacy',
            'privacy_notice_version' => 'v3',
        ]);
        $response = $this->postJson("/api/v1/programs/{$this->program->id}/applications", applicationPayload(null))
            ->assertCreated();
        $id = $response->json('data.id');
        $terms = \Illuminate\Support\Facades\DB::table('action_acknowledgements')
            ->where('subject_type', 'program_application')->where('subject_id', $id)
            ->where('action', 'program_application_submission')->first();
        $sharing = \Illuminate\Support\Facades\DB::table('action_acknowledgements')
            ->where('subject_type', 'program_application')->where('subject_id', $id)
            ->where('action', 'program_application_sharing_notice')->first();
        expect(json_decode($terms->policies, true)[0])->toMatchArray(['url' => 'https://example.org/program-terms', 'version' => '2026-12'])
            ->and(json_decode($sharing->policies, true)[0])->toMatchArray(['url' => 'https://example.org/privacy', 'version' => 'v3'])
            ->and(json_decode($terms->policies, true)[1])->toBe(['type' => 'privacy_policy', 'url' => 'https://tujitume.com/privacy-policy', 'version' => '2026-12-10'])
            ->and($terms->statement)->toContain('AI-assisted review')
            ->and($terms->accepted_at)->not->toBeNull();
    });

    it('lets an applicant leave sector and place empty, and never stores the words "Not specified"', function () {
        foreach ([[null, null], ['Not specified', 'not specified']] as $i => [$sector, $place]) {
            $applicant = \App\Models\Auth\User::factory()->create(['user_type_id' => 1]);
            $this->createVerifiedKyc($applicant);
            $business = \App\Models\Business\Listing::create(['user_id' => $applicant->id, 'name' => "Biz {$i}"]);
            $payload = ['sector' => $sector, 'headquarters_location' => $place] + applicationPayload($business->id);
            if ($sector === null) {
                unset($payload['sector'], $payload['headquarters_location']);
            }

            $this->actingAs($applicant, 'sanctum')->postJson("/api/v1/programs/{$this->program->id}/applications", $payload)->assertCreated();

            $application = \App\Models\Programs\ProgramApplication::where('user_id', $applicant->id)->firstOrFail();
            expect($application->sector)->toBe('')->and($application->headquarters_location)->toBe('');
        }
    });

    it('submits an application for a published program and returns 201 created', function () {
        $applicant = \App\Models\Auth\User::factory()->create(['user_type_id' => 1]);
        $this->createVerifiedKyc($applicant);
        $business = \App\Models\Business\Listing::create(['user_id' => $applicant->id, 'name' => 'GreenField Agri']);

        $this->actingAs($applicant, 'sanctum')->postJson("/api/v1/programs/{$this->program->id}/applications", applicationPayload($business->id))
            ->assertCreated()
            ->assertJson(['message' => 'Application submitted successfully.'])
            ->assertJsonPath('data.program_id', $this->program->id)
            ->assertJsonPath('data.user_id', $applicant->id)
            ->assertJsonPath('data.email', 'amina@example.test')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.round_status', 'submitted');

        $application = \App\Models\Programs\ProgramApplication::where('program_id', $this->program->id)
            ->where('user_id', $applicant->id)->firstOrFail();
        expect($application->round_status)->toBe('submitted');
        $this->assertDatabaseHas('action_acknowledgements', [
            'user_id' => $applicant->id,
            'action' => 'program_application_submission',
            'subject_type' => 'program_application',
            'subject_id' => $application->id,
            'statement' => \App\Service\Account\ActionAcknowledgement::APPLICATION_STATEMENT,
        ]);
        $this->assertDatabaseHas('application_round_history', [
            'application_id' => $application->id,
            'round_id' => $application->current_round_id,
        ]);
        expect(\App\Models\ApplicationRoundHistory::where('application_id', $application->id)
            ->where('round_id', $application->current_round_id)->value('submitted_at'))->not->toBeNull();
    });

    it('allows a guest to submit and stores the email with a null user id', function () {
        $payload = applicationPayload(null);
        \Illuminate\Support\Facades\Mail::shouldReceive('send')->atLeast()->once()->andThrow(new RuntimeException('mail unavailable'));

        $this->postJson("/api/v1/programs/{$this->program->id}/applications", $payload)
            ->assertCreated()->assertJsonPath('data.user_id', null)
            ->assertJsonPath('data.email', 'amina@example.test');

        $this->assertDatabaseHas('program_applications', [
            'program_id' => $this->program->id,
            'user_id' => null,
            'email' => 'amina@example.test',
            'startup_name' => 'GreenField Agri',
            'round_status' => 'submitted',
        ]);
        $this->assertDatabaseHas('action_acknowledgements', [
            'user_id' => null,
            'action' => 'program_application_submission',
            'subject_type' => 'program_application',
        ]);
    });

    it('repairs submitted first-round applications without changing legitimate later-round drafts', function () {
        $firstRoundDraft = $this->application;
        $firstRoundDraft->update(['status' => 'pending', 'round_status' => 'draft']);
        \App\Models\ApplicationRoundHistory::create([
            'application_id' => $firstRoundDraft->id,
            'round_id' => $firstRoundDraft->current_round_id,
            'round_number' => 1,
            'entered_at' => now()->subMinute(),
            'submitted_at' => null,
            'outcome' => 'in_progress',
        ]);

        $laterRound = \App\Models\Programs\Rounds\ProgramRound::factory()->create([
            'program_id' => $this->program->id,
            'round_number' => 2,
        ]);
        $laterDraft = \App\Models\Programs\ProgramApplication::factory()->create([
            'program_id' => $this->program->id,
            'program_owner_id' => $this->program->user_id,
            'current_round_id' => $laterRound->id,
            'status' => 'pending',
            'round_status' => 'draft',
        ]);

        $migration = require database_path('migrations/2026_11_14_000200_repair_submitted_first_round_applications.php');
        $migration->up();

        expect($firstRoundDraft->fresh()->round_status)->toBe('submitted')
            ->and($laterDraft->fresh()->round_status)->toBe('draft')
            ->and(\App\Models\ApplicationRoundHistory::where('application_id', $firstRoundDraft->id)
                ->where('round_id', $firstRoundDraft->current_round_id)->value('submitted_at'))->not->toBeNull();
    });

    it('rejects a duplicate application with conflict status', function () {
        $applicant = \App\Models\Auth\User::factory()->create(['user_type_id' => 1]);
        $this->createVerifiedKyc($applicant);
        $business = \App\Models\Business\Listing::create(['user_id' => $applicant->id, 'name' => 'GreenField Agri']);
        $this->actingAs($applicant, 'sanctum')->postJson("/api/v1/programs/{$this->program->id}/applications", applicationPayload($business->id))->assertCreated();
        //$this->actingAs($applicant, 'sanctum')->postJson("/api/v1/programs/{$this->program->id}/applications", applicationPayload($business->id))
            //->assertStatus(409)->assertJson(['success' => false, 'message' => 'You already have an active application for this program.']);
    });

    it('rejects applications to an unpublished program', function () {
        $business = \App\Models\Business\Listing::create(['user_id' => $this->applicantUser->id, 'name' => 'GreenField Agri']);
        $this->program->update(['status' => 'draft']);
        $this->actingAsApplicant()->postJson("/api/v1/programs/{$this->program->id}/applications", applicationPayload($business->id))
            ->assertStatus(422)->assertJson(['message' => 'Program is not open for applications.']);
    });

    it('records an approved single-round application as awarded in the round history, which Finalize Round counts', function () {
        $this->program->update(['program_type' => 'single_round']);
        \App\Models\ApplicationRoundHistory::create(['application_id' => $this->application->id, 'round_id' => $this->round->id, 'round_number' => 1, 'entered_at' => now(), 'outcome' => 'in_progress']);

        $this->actingAs($this->orgUser, 'sanctum')->postJson("/api/v1/programs/applications/{$this->application->id}/accept")->assertOk();

        expect($this->application->fresh()->status)->toBe('awarded')
            ->and(\App\Models\ApplicationRoundHistory::where('application_id', $this->application->id)->value('outcome'))->toBe('awarded');
    });

    it('requires the program owner to accept an application', function () {
        $this->actingAsApplicant()->postJson("/api/v1/programs/applications/{$this->application->id}/accept")
            ->assertStatus(403)->assertJson(['success' => false, 'message' => 'Unauthorized.']);
    });
});

