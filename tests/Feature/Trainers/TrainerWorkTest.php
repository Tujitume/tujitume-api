<?php

namespace Tests\Feature\Trainers;

use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Trainers\Models\TrainerContract;
use App\Modules\Trainers\Models\TrainerDeliverable;
use Illuminate\Support\Facades\DB;

/**
 * A trainer's work for staff: assignments to programs and cohorts, availability, materials (links, Library references,
 * files only with the virus scanner), and contracts (providers.edit only, the currency never hard-coded).
 */
class TrainerWorkTest extends TrainersTestCase
{
    private function cohort(?int $programId = null, ?int $organizationId = null): Cohort
    {
        return Cohort::create(['organization_id' => $organizationId ?? $this->organization->id, 'program_id' => $programId ?? $this->program->id,
            'name' => 'Cohort A', 'status' => 'active', 'created_by' => $this->orgUser->id]);
    }

    public function test_assigning_to_a_program_and_a_cohort_with_audit_and_notice(): void
    {
        $trainer = $this->externalTrainer();
        $cohort = $this->cohort();
        $response = $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/assignments", [
            'program_id' => $this->program->id, 'cohort_id' => $cohort->id, 'role' => 'lead', 'starts_on' => '2027-01-10', 'ends_on' => '2027-03-10',
        ])->assertCreated()->assertJsonPath('data.cohort.id', (int) $cohort->id)->assertJsonPath('data.cohort.name', 'Cohort A');
        $changes = $this->auditChanges('trainer_assigned');
        $this->assertSame(['old' => null, 'new' => (int) $cohort->id], $changes['cohort_id']);
        $this->assertSame(1, DB::table('notifications')->where('receiver_id', $trainer->user_id)->where('text', 'like', 'You were assigned%')->count());

        // Duplicate, dates, another program's cohort, another organization's program
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/assignments", ['program_id' => $this->program->id, 'cohort_id' => $cohort->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'already_assigned');
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/assignments", ['program_id' => $this->program->id, 'starts_on' => '2027-02-01', 'ends_on' => '2027-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors(['ends_on']);
        $second = $this->secondProgram();
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/assignments", ['program_id' => $second->id, 'cohort_id' => $cohort->id])
            ->assertStatus(422)->assertJsonValidationErrors(['cohort_id']);
        [, $otherOrganization, $otherProgram] = $this->otherOrganization();
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/assignments", ['program_id' => $otherProgram->id])
            ->assertStatus(422)->assertJsonValidationErrors(['program_id']);
        $theirCohort = $this->cohort((int) $otherProgram->id, (int) $otherOrganization->id);
        $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/assignments", ['program_id' => $this->program->id, 'cohort_id' => $theirCohort->id])
            ->assertStatus(422)->assertJsonValidationErrors(['cohort_id']);

        // providers.assign: a Viewer cannot
        $this->as($this->member('viewer'))->postJson("/api/v1/trainers/{$trainer->id}/assignments", ['program_id' => $second->id])->assertForbidden();

        // The profile lists it; ending it is audited
        $id = $response->json('data.id');
        $this->as($this->orgUser)->getJson("/api/v1/trainers/{$trainer->id}")->assertJsonPath('data.assignments.0.id', $id);
        $this->as($this->orgUser)->deleteJson("/api/v1/trainers/{$trainer->id}/assignments/{$id}")->assertOk();
        $this->assertNotNull($this->auditRow('trainer_unassigned'));
        $this->as($this->orgUser)->deleteJson("/api/v1/trainers/{$trainer->id}/assignments/{$id}")->assertNotFound();
    }

    public function test_availability_with_weekly_slots_exceptions_and_time_zone(): void
    {
        $trainer = $this->internalTrainer();
        $url = "/api/v1/trainers/{$trainer->id}/availability";
        $this->as($this->orgUser)->putJson($url, [
            'timezone' => 'Africa/Nairobi',
            'slots' => [['weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '12:00'], ['weekday' => 1, 'starts_at' => '14:00', 'ends_at' => '17:00'], ['weekday' => 3, 'starts_at' => '08:30', 'ends_at' => '10:00']],
            'exceptions' => [['date' => '2027-01-04', 'available' => false, 'reason' => 'Public holiday'], ['date' => '2027-01-06', 'available' => true, 'starts_at' => '13:00', 'ends_at' => '15:00']],
        ])->assertOk()->assertJsonCount(3, 'data.slots')->assertJsonCount(2, 'data.exceptions')->assertJsonPath('data.exceptions.0.reason', 'Public holiday');
        $changes = $this->auditChanges('trainer_availability_updated');
        $this->assertSame(['old' => null, 'new' => '1 09:00-12:00, 1 14:00-17:00, 3 08:30-10:00'], $changes['slots']);
        $this->assertSame(['old' => 0, 'new' => 2], $changes['exceptions']);

        $this->as($this->orgUser)->putJson($url, ['slots' => [['weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '12:00'], ['weekday' => 1, 'starts_at' => '11:00', 'ends_at' => '13:00']]])
            ->assertStatus(422)->assertJsonPath('errors.code', 'overlap');
        $this->as($this->orgUser)->putJson($url, ['slots' => [['weekday' => 1, 'starts_at' => '12:00', 'ends_at' => '09:00']]])->assertStatus(422);
        $this->as($this->orgUser)->putJson($url, ['slots' => [['weekday' => 8, 'starts_at' => '25:00', 'ends_at' => '09:00']]])
            ->assertStatus(422)->assertJsonValidationErrors(['slots.0.weekday', 'slots.0.starts_at']);
        $this->as($this->orgUser)->putJson($url, ['slots' => [], 'exceptions' => [['date' => '2027-01-06', 'available' => true]]])->assertStatus(422);
        $this->as($this->member('viewer'))->putJson($url, ['slots' => []])->assertForbidden();

        // Clearing
        $this->as($this->orgUser)->putJson($url, ['slots' => []])->assertOk()->assertJsonCount(0, 'data.slots');
        $this->as($this->orgUser)->getJson("/api/v1/trainers/{$trainer->id}")->assertJsonPath('data.availability.timezone', 'Africa/Nairobi');
    }

    public function test_materials_links_library_references_and_files_only_with_a_scanner(): void
    {
        $trainer = $this->externalTrainer();
        $url = "/api/v1/trainers/{$trainer->id}/materials";
        $this->as($this->orgUser)->postJson($url, ['kind' => 'link', 'title' => 'Slides', 'url' => 'https://slides.example.com/deck', 'program_id' => $this->program->id])
            ->assertCreated()->assertJsonPath('data.url', 'https://slides.example.com/deck');
        $this->as($this->orgUser)->postJson($url, ['kind' => 'link', 'title' => 'Bad', 'url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->as($this->orgUser)->postJson($url, ['kind' => 'link', 'title' => 'No link'])->assertStatus(422);

        // A Library item of this organization only
        $itemId = DB::table('library_items')->insertGetId(array_merge($this->libraryRow((int) $this->organization->id)));
        $this->as($this->orgUser)->postJson($url, ['kind' => 'library_item', 'title' => 'Handbook', 'library_item_id' => $itemId])
            ->assertCreated()->assertJsonPath('data.library_item', ['type' => 'library_item', 'id' => $itemId]);
        [, $otherOrganization] = $this->otherOrganization();
        $theirs = DB::table('library_items')->insertGetId($this->libraryRow((int) $otherOrganization->id));
        $this->as($this->orgUser)->postJson($url, ['kind' => 'library_item', 'title' => 'Theirs', 'library_item_id' => $theirs])
            ->assertStatus(422)->assertJsonValidationErrors(['library_item_id']);

        // Files: refused until a virus scanner is configured (Q-17)
        $this->as($this->orgUser)->post($url, ['kind' => 'file', 'title' => 'Workbook', 'file' => \Illuminate\Http\UploadedFile::fake()->create('workbook.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'uploads_off');

        $list = $this->as($this->member('viewer'))->getJson($url)->assertOk()->json('data');
        $this->assertCount(2, $list['items']);
        $this->assertFalse($list['uploads_on']);
        $first = $list['items'][1]['id'];
        $this->as($this->member('viewer'))->deleteJson("{$url}/{$first}")->assertForbidden();
        $this->as($this->orgUser)->getJson("{$url}/{$first}/download")->assertNotFound(); // a link has no file
        $this->as($this->orgUser)->deleteJson("{$url}/{$first}")->assertOk();
        $this->assertSame(['old' => 'link', 'new' => null], $this->auditChanges('trainer_material_removed')['kind']);
    }

    private function libraryRow(int $organizationId): array
    {
        $row = ['organization_id' => $organizationId, 'created_at' => now(), 'updated_at' => now()];
        foreach (\Illuminate\Support\Facades\Schema::getColumnListing('library_items') as $column) {
            if (in_array($column, ['id', 'organization_id', 'created_at', 'updated_at', 'deleted_at'], true)) {
                continue;
            }
            $type = \Illuminate\Support\Facades\Schema::getColumnType('library_items', $column);
            $row[$column] = match (true) {
                $column === 'title' || $column === 'name' => 'Handbook',
                $column === 'status' => 'published',
                in_array($type, ['integer', 'bigint', 'smallint', 'boolean', 'tinyint'], true) => 0,
                in_array($type, ['datetime', 'timestamp', 'date'], true) => null,
                default => 'x',
            };
        }

        return $row;
    }

    public function test_contracts_need_providers_edit_use_the_right_currency_and_are_audited(): void
    {
        $trainer = $this->externalTrainer();
        $url = "/api/v1/trainers/{$trainer->id}/contracts";
        $this->as($this->member('viewer'))->getJson($url)->assertForbidden();
        $this->as($this->member('editor'))->postJson($url, ['title' => 'x', 'fee_amount' => 1, 'basis' => 'fixed'])->assertForbidden();

        $this->program->update(['currency' => 'USD']);
        $id = $this->as($this->orgUser)->postJson($url, [
            'title' => 'Facilitation fee', 'fee_amount' => 15000.5, 'basis' => 'per_session', 'program_id' => $this->program->id,
            'starts_on' => '2027-01-01', 'ends_on' => '2027-06-30', 'document_url' => 'https://docs.example.com/contract',
        ])->assertCreated()->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.status', 'draft')->assertJsonPath('data.fee_amount', 15000.5)->json('data.id');
        $changes = $this->auditChanges('trainer_contract_created');
        $this->assertSame(['old' => null, 'new' => '15000.50'], $changes['fee_amount']);
        $this->assertSame(['old' => null, 'new' => 'USD'], $changes['currency']);
        // A draft tells nobody
        $this->assertSame(0, DB::table('notifications')->where('receiver_id', $trainer->user_id)->where('text', 'like', 'New contract%')->count());

        // Without a program: the app's currency (never a hard-coded one)
        config(['app.currency' => 'TZS']);
        DB::table('user_settings')->where('user_id', $this->orgUser->id)->delete();
        $this->as($this->orgUser)->postJson($url, ['title' => 'Day rate', 'fee_amount' => 100, 'basis' => 'per_day'])->assertCreated()->assertJsonPath('data.currency', 'TZS');
        $this->as($this->orgUser)->postJson($url, ['title' => 'Bad', 'fee_amount' => -1, 'basis' => 'hourly', 'currency' => 'KESX'])
            ->assertStatus(422)->assertJsonValidationErrors(['fee_amount', 'basis', 'currency']);

        // Activating tells the trainer (without the amount); the change is audited with old and new values
        $this->as($this->orgUser)->patchJson("{$url}/{$id}", ['status' => 'active', 'fee_amount' => 16000])->assertOk()->assertJsonPath('data.status', 'active');
        $changes = $this->auditChanges('trainer_contract_updated');
        $this->assertSame(['old' => '15000.50', 'new' => '16000.00'], $changes['fee_amount']);
        $this->assertSame(['old' => 'draft', 'new' => 'active'], $changes['status']);
        $notice = DB::table('notifications')->where('receiver_id', $trainer->user_id)->where('text', 'like', 'New contract%')->value('text');
        $this->assertNotNull($notice);
        $this->assertStringNotContainsString('16000', $notice);

        // Only drafts are deleted
        $this->as($this->orgUser)->deleteJson("{$url}/{$id}")->assertStatus(422)->assertJsonPath('errors.code', 'not_draft');
        $draft = TrainerContract::where('trainer_id', $trainer->id)->where('status', 'draft')->value('id');
        $this->as($this->orgUser)->deleteJson("{$url}/{$draft}")->assertOk();
        $this->assertSame(['old' => 'Day rate', 'new' => null], $this->auditChanges('trainer_contract_deleted')['title']);

        // Uploading a contract document needs the scanner
        $this->as($this->orgUser)->post($url, ['title' => 'Signed', 'fee_amount' => 1, 'basis' => 'fixed',
            'file' => \Illuminate\Http\UploadedFile::fake()->create('signed.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.code', 'uploads_off');

        // Another organization's contract id under this trainer: not found
        $this->as($this->orgUser)->patchJson("{$url}/999999", ['title' => 'x'])->assertNotFound();
    }

    public function test_deliverables_list_edit_and_delete_for_staff(): void
    {
        $trainer = $this->externalTrainer();
        $url = "/api/v1/trainers/{$trainer->id}/deliverables";
        $id = $this->as($this->orgUser)->postJson($url, ['title' => 'Curriculum', 'due_on' => now()->subDay()->toDateString()])->assertCreated()->json('data.id');
        $this->as($this->orgUser)->getJson($url)->assertOk()->assertJsonPath('data.items.0.overdue', true);
        $this->as($this->orgUser)->patchJson("{$url}/{$id}", ['due_on' => now()->addWeek()->toDateString(), 'title' => 'Curriculum v2'])
            ->assertOk()->assertJsonPath('data.overdue', false);
        $this->assertSame(['old' => 'Curriculum', 'new' => 'Curriculum v2'], $this->auditChanges('trainer_deliverable_updated')['title']);
        $this->as($this->orgUser)->getJson("{$url}?status=accepted")->assertJsonCount(0, 'data.items');
        $this->as($this->member('editor'))->deleteJson("{$url}/{$id}")->assertForbidden();
        $this->as($this->orgUser)->deleteJson("{$url}/{$id}")->assertOk();
        $this->assertSoftDeleted('trainer_deliverables', ['id' => $id]);
        $this->assertSame(0, TrainerDeliverable::count());
    }

    public function test_files_with_the_virus_scanner_on_are_stored_and_downloaded_only_by_the_right_people(): void
    {
        config(['secure_files.scanner' => 'fake', 'secure_files.disk' => 's3']);
        $pdf = fn (string $name) => \Illuminate\Http\UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
        $provider = $this->provider();
        $trainer = $this->externalTrainer($provider);

        $material = $this->as($this->orgUser)->post("/api/v1/trainers/{$trainer->id}/materials", ['kind' => 'file', 'title' => 'Workbook', 'file' => $pdf('Workbook.pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.file.name', 'Workbook.pdf')->json('data.id');
        $this->as($this->member('viewer'))->get("/api/v1/trainers/{$trainer->id}/materials/{$material}/download")->assertOk();
        $this->as($provider)->get("/api/v1/my/trainer/{$trainer->id}/materials/{$material}/download")->assertOk();
        $this->as($this->provider())->get("/api/v1/my/trainer/{$trainer->id}/materials/{$material}/download")->assertNotFound();

        $deliverable = $this->as($this->orgUser)->postJson("/api/v1/trainers/{$trainer->id}/deliverables", ['title' => 'Report'])->json('data.id');
        $this->as($provider)->post("/api/v1/my/trainer/{$trainer->id}/deliverables/{$deliverable}/submit", ['file' => $pdf('Report.pdf')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.submission.file.name', 'Report.pdf');
        $this->as($this->orgUser)->get("/api/v1/trainers/{$trainer->id}/deliverables/{$deliverable}/download")->assertOk();

        $contract = $this->as($this->orgUser)->post("/api/v1/trainers/{$trainer->id}/contracts", ['title' => 'Signed', 'fee_amount' => 5000, 'basis' => 'fixed', 'status' => 'active', 'file' => $pdf('Contract.pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.document.kind', 'file')->json('data.id');
        $this->as($this->member('viewer'))->get("/api/v1/trainers/{$trainer->id}/contracts/{$contract}/download")->assertForbidden();
        $this->as($provider)->get("/api/v1/my/trainer/{$trainer->id}/contracts/{$contract}/download")->assertOk();

        // Another organization's staff never reach them
        [$otherOwner, $otherOrganization] = $this->otherOrganization();
        $this->moduleOn('trainers', $otherOrganization);
        $this->as($otherOwner)->get("/api/v1/trainers/{$trainer->id}/materials/{$material}/download")->assertNotFound();
    }
}
