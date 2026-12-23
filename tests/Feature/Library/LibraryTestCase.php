<?php

namespace Tests\Feature\Library;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationAuditLog;
use App\Models\Programs\ProgramApplication;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\Library\Support\Audiences;
use App\Modules\SecureFiles\Scanners\FakeScanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Access\AccessTestCase;

/**
 * The Program Library switched on for the fixture organization (AccessTestCase: the engine on, its owner, a program,
 * a round, an application), with the private disk faked and the fake virus scanner (EICAR = infected).
 */
abstract class LibraryTestCase extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        config(['secure_files.scanner' => 'fake', 'secure_files.disk' => 's3']);
        app()->forgetInstance(\App\Modules\SecureFiles\Scanners\Scanner::class);
        CohortDirectory::forget();
        Audiences::forget();
        $this->moduleOn('library');
    }

    protected function as(User $user): static
    {
        Audiences::forget();

        return parent::as($user);
    }

    /** An item made directly (draft), with a URL version when the type takes one */
    protected function item(array $attributes = [], ?string $url = 'https://example.org/guide'): LibraryItem
    {
        $item = LibraryItem::create($attributes + [
            'organization_id' => $this->organization->id,
            'type' => 'link',
            'title' => 'Guide '.uniqid(),
            'status' => 'draft',
            'created_by' => $this->orgUser->id,
        ]);
        if ($item->type === 'faq') {
            $item->update(['body' => $attributes['body'] ?? 'The answer.']);
        } elseif ($url) {
            $version = LibraryVersion::create([
                'library_item_id' => $item->id, 'organization_id' => $item->organization_id, 'number' => 1, 'kind' => 'url',
                'url' => $url, 'status' => 'ready', 'created_by' => $this->orgUser->id,
            ]);
            $item->update(['current_version_id' => $version->id, 'version_count' => 1]);
        }

        return $item->fresh();
    }

    protected function shareWith(LibraryItem $item, string $type, ?int $target = null, string $effect = 'include'): LibraryAudience
    {
        return LibraryAudience::create([
            'library_item_id' => $item->id, 'organization_id' => $item->organization_id, 'type' => $type,
            'target_id' => $target, 'effect' => $effect, 'created_by' => $this->orgUser->id,
        ]);
    }

    /** A live item shared with the audience */
    protected function published(string $type = LibraryAudience::ORGANIZATION, ?int $target = null, array $attributes = []): LibraryItem
    {
        $item = $this->item($attributes + ['status' => 'published', 'published_at' => now()->subMinute()]);
        $this->shareWith($item, $type, $target);

        return $item->fresh();
    }

    protected function participant(string $status = 'awarded'): User
    {
        $person = User::factory()->create(['user_type_id' => 1]);
        ProgramApplication::factory()->create([
            'program_id' => $this->program->id, 'user_id' => $person->id, 'program_owner_id' => $this->orgUser->id,
            'current_round_id' => $this->round->id, 'status' => $status, 'round_status' => 'advanced',
        ]);

        return $person;
    }

    protected function coach(string $acceptance = 'accepted'): User
    {
        $person = User::factory()->create(['user_type_id' => 6]);
        \App\Models\Programs\Rounds\RoundReviewer::create([
            'round_id' => $this->round->id, 'user_id' => $person->id, 'reviewer_type' => 'external', 'acceptance_status' => $acceptance,
        ]);

        return $person;
    }

    protected function cohort(): Cohort
    {
        return Cohort::create([
            'organization_id' => $this->organization->id, 'program_id' => $this->program->id, 'name' => 'Cohort '.uniqid(),
            'status' => 'active', 'created_by' => $this->orgUser->id,
        ]);
    }

    protected function joinCohort(Cohort $cohort, User $person): CohortMember
    {
        $application = ProgramApplication::where('user_id', $person->id)->where('program_id', $cohort->program_id)->first()
            ?? ProgramApplication::factory()->create([
                'program_id' => $cohort->program_id, 'user_id' => $person->id, 'program_owner_id' => $this->orgUser->id,
                'current_round_id' => $this->round->id, 'status' => 'awarded', 'round_status' => 'advanced',
            ]);

        return CohortMember::create([
            'cohort_id' => $cohort->id, 'organization_id' => $cohort->organization_id, 'program_id' => $cohort->program_id,
            'application_id' => $application->id, 'user_id' => $person->id, 'joined_at' => now(),
        ]);
    }

    protected function pdf(string $name = 'policy.pdf', string $text = 'Policy'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n"
            ."% {$text}\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    protected function eicar(string $name = 'notes.txt'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "Meeting notes\n".FakeScanner::eicar()."\n");
    }

    protected function audit(string $action): ?OrganizationAuditLog
    {
        return OrganizationAuditLog::where('organization_id', $this->organization->id)->where('action', $action)->latest('id')->first();
    }

    /** ids of the items on the person's own Library page */
    protected function myLibraryIds(User $user): array
    {
        $res = $this->as($user)->getJson('/api/v1/my/library')->assertOk();

        return collect($res->json('data.items'))->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }
}
