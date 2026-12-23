<?php

namespace App\Modules\Trainers\Services;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerAssignment;
use App\Modules\Trainers\Models\TrainerAvailabilityException;
use App\Modules\Trainers\Models\TrainerAvailabilitySlot;
use App\Modules\Trainers\Models\TrainerContract;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Models\TrainerMaterial;
use App\Modules\Trainers\Models\TrainerRating;
use App\Modules\Trainers\Support\TrainerFiles;
use App\Modules\Trainers\Support\TrainerNotices;
use App\Modules\Trainers\Support\TrainerSessions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A trainer's work: assignments to programs and cohorts, availability, materials, deliverables, contracts and the
 * participants' ratings. Every change is audited with old and new values; amounts and comments never go to logs.
 */
class TrainerWorkService
{
    public function __construct(private TrainerFiles $files, private TrainerSessions $sessions)
    {
    }

    // ── Assignments ────────────────────────────────────────────────────────────────────────────────────

    public function assign(User $actor, Trainer $trainer, array $data): TrainerAssignment
    {
        $this->assertActive($trainer, 'program_id');
        $organizationId = (int) $trainer->organization_id;
        $program = $this->program($organizationId, $data['program_id'] ?? null, 'program_id');
        $cohortId = $this->cohortId($organizationId, (int) $program->id, $data['cohort_id'] ?? null, 'cohort_id');
        $duplicate = TrainerAssignment::where('trainer_id', $trainer->id)->where('program_id', $program->id)
            ->when($cohortId, fn ($q) => $q->where('cohort_id', $cohortId), fn ($q) => $q->whereNull('cohort_id'))->exists();
        if ($duplicate) {
            throw TrainerService::invalid('program_id', 'This trainer is already assigned here.', 'already_assigned');
        }

        $assignment = TrainerAssignment::create([
            'trainer_id' => $trainer->id,
            'organization_id' => $organizationId,
            'program_id' => $program->id,
            'cohort_id' => $cohortId,
            'role' => $data['role'] ?? 'lead',
            'starts_on' => $data['starts_on'] ?? null,
            'ends_on' => $data['ends_on'] ?? null,
            'note' => isset($data['note']) ? trim((string) $data['note']) : null,
            'assigned_by' => $actor->id,
        ]);
        AccessAudit::log($organizationId, $actor, 'trainer_assigned', 'trainer_assignment', (int) $assignment->id, $trainer->displayName(), [
            'program' => ['old' => null, 'new' => $program->program_title ?? ('#'.$program->id)],
            'cohort_id' => ['old' => null, 'new' => $cohortId],
            'role' => ['old' => null, 'new' => $assignment->role],
        ]);
        TrainerNotices::toTrainer($trainer, $actor, 'You were assigned to '.($program->program_title ?: 'a program'),
            TrainerNotices::organizationName($organizationId).' assigned you as '.str_replace('_', '-', $assignment->role).' trainer.', true);

        return $assignment;
    }

    public function unassign(User $actor, Trainer $trainer, TrainerAssignment $assignment): void
    {
        $program = Program::find($assignment->program_id);
        $assignment->delete();
        AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_unassigned', 'trainer_assignment', (int) $assignment->id, $trainer->displayName(), [
            'program' => ['old' => $program?->program_title ?? ('#'.$assignment->program_id), 'new' => null],
            'cohort_id' => ['old' => $assignment->cohort_id ? (int) $assignment->cohort_id : null, 'new' => null],
        ]);
        TrainerNotices::toTrainer($trainer, $actor, 'You were taken off '.($program?->program_title ?: 'a program'),
            TrainerNotices::organizationName((int) $trainer->organization_id).' ended this assignment.');
    }

    // ── Availability ───────────────────────────────────────────────────────────────────────────────────

    /** Replaces the weekly slots and the date exceptions; the time zone too when given */
    public function setAvailability(User $actor, Trainer $trainer, array $data): void
    {
        $slots = array_values($data['slots'] ?? []);
        $exceptions = array_values($data['exceptions'] ?? []);
        foreach ($slots as $i => $slot) {
            if (strcmp($slot['starts_at'], $slot['ends_at']) >= 0) {
                throw TrainerService::invalid("slots.{$i}.ends_at", 'The end must be after the start.');
            }
            foreach ($slots as $j => $other) {
                if ($j > $i && (int) $other['weekday'] === (int) $slot['weekday']
                    && strcmp($other['starts_at'], $slot['ends_at']) < 0 && strcmp($slot['starts_at'], $other['ends_at']) < 0) {
                    throw TrainerService::invalid("slots.{$j}.starts_at", 'Two slots on the same day overlap.', 'overlap');
                }
            }
        }
        foreach ($exceptions as $i => $exception) {
            if (! empty($exception['available'])
                && (empty($exception['starts_at']) || empty($exception['ends_at']) || strcmp($exception['starts_at'], $exception['ends_at']) >= 0)) {
                throw TrainerService::invalid("exceptions.{$i}.ends_at", 'Give a start and an end, the end after the start.');
            }
        }

        $old = $this->availabilitySummary($trainer);
        DB::transaction(function () use ($trainer, $slots, $exceptions, $data) {
            if (! empty($data['timezone'])) {
                $trainer->update(['timezone' => $data['timezone']]);
            }
            TrainerAvailabilitySlot::where('trainer_id', $trainer->id)->delete();
            TrainerAvailabilityException::where('trainer_id', $trainer->id)->delete();
            foreach ($slots as $slot) {
                TrainerAvailabilitySlot::create(['trainer_id' => $trainer->id, 'organization_id' => $trainer->organization_id,
                    'weekday' => (int) $slot['weekday'], 'starts_at' => $slot['starts_at'], 'ends_at' => $slot['ends_at']]);
            }
            foreach ($exceptions as $exception) {
                $available = ! empty($exception['available']);
                TrainerAvailabilityException::create(['trainer_id' => $trainer->id, 'organization_id' => $trainer->organization_id,
                    'date' => $exception['date'], 'available' => $available,
                    'starts_at' => $available ? $exception['starts_at'] : null, 'ends_at' => $available ? $exception['ends_at'] : null,
                    'reason' => isset($exception['reason']) ? trim((string) $exception['reason']) : null]);
            }
        });
        $changes = AccessAudit::diff($old, $this->availabilitySummary($trainer->fresh()));
        if ($changes) {
            AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_availability_updated', 'trainer', (int) $trainer->id, $trainer->displayName(), $changes);
        }
    }

    private function availabilitySummary(Trainer $trainer): array
    {
        return [
            'timezone' => $trainer->timezone,
            'slots' => TrainerAvailabilitySlot::where('trainer_id', $trainer->id)->orderBy('weekday')->orderBy('starts_at')->get()
                ->map(fn ($s) => $s->weekday.' '.$s->starts_at.'-'.$s->ends_at)->implode(', ') ?: null,
            'exceptions' => TrainerAvailabilityException::where('trainer_id', $trainer->id)->count(),
        ];
    }

    // ── Materials ──────────────────────────────────────────────────────────────────────────────────────

    public function addMaterial(User $actor, Trainer $trainer, array $data, ?UploadedFile $file): TrainerMaterial
    {
        $organizationId = (int) $trainer->organization_id;
        [$programId, $cohortId] = $this->placement($organizationId, $data);
        $row = ['trainer_id' => $trainer->id, 'organization_id' => $organizationId, 'program_id' => $programId, 'cohort_id' => $cohortId,
            'kind' => $data['kind'], 'title' => trim($data['title']), 'description' => $data['description'] ?? null, 'created_by' => $actor->id];

        if ($data['kind'] === 'link') {
            $row['url'] = $data['url'] ?? null;
            if (! $row['url']) {
                throw TrainerService::invalid('url', 'Add the link.');
            }
        } elseif ($data['kind'] === 'library_item') {
            $row['library_item_id'] = $this->libraryItem($organizationId, $data['library_item_id'] ?? null);
        } else {
            if (! $file) {
                throw TrainerService::invalid('file', 'Choose a file.');
            }
            $stored = $this->files->store($file, $organizationId, $actor, 'material');
            $row['stored_file_id'] = $stored->id;
            $row['file_name'] = $stored->original_name ?? $file->getClientOriginalName();
        }

        $material = TrainerMaterial::create($row);
        AccessAudit::log($organizationId, $actor, 'trainer_material_added', 'trainer_material', (int) $material->id, $material->title, [
            'kind' => ['old' => null, 'new' => $material->kind],
            'trainer' => ['old' => null, 'new' => $trainer->displayName()],
        ]);

        return $material;
    }

    public function removeMaterial(User $actor, Trainer $trainer, TrainerMaterial $material): void
    {
        $material->delete();
        AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_material_removed', 'trainer_material', (int) $material->id, $material->title, [
            'kind' => ['old' => $material->kind, 'new' => null],
            'trainer' => ['old' => $trainer->displayName(), 'new' => null],
        ]);
    }

    // ── Deliverables ───────────────────────────────────────────────────────────────────────────────────

    public function createDeliverable(User $actor, Trainer $trainer, array $data): TrainerDeliverable
    {
        $this->assertActive($trainer, 'title');
        $organizationId = (int) $trainer->organization_id;
        [$programId, $cohortId] = $this->placement($organizationId, $data);
        $deliverable = TrainerDeliverable::create([
            'trainer_id' => $trainer->id, 'organization_id' => $organizationId, 'program_id' => $programId, 'cohort_id' => $cohortId,
            'title' => trim($data['title']), 'description' => $data['description'] ?? null, 'due_on' => $data['due_on'] ?? null,
            'status' => 'pending', 'created_by' => $actor->id,
        ]);
        AccessAudit::log($organizationId, $actor, 'trainer_deliverable_created', 'trainer_deliverable', (int) $deliverable->id, $deliverable->title, [
            'trainer' => ['old' => null, 'new' => $trainer->displayName()],
            'due_on' => ['old' => null, 'new' => $deliverable->due_on?->toDateString()],
            'status' => ['old' => null, 'new' => 'pending'],
        ]);
        TrainerNotices::toTrainer($trainer, $actor, 'New deliverable: '.$deliverable->title,
            $deliverable->due_on ? 'Due on '.$deliverable->due_on->format('d/m/Y').'.' : 'Open your trainer page to submit it.');

        return $deliverable;
    }

    public function updateDeliverable(User $actor, Trainer $trainer, TrainerDeliverable $deliverable, array $data): TrainerDeliverable
    {
        $fields = ['title', 'description', 'due_on', 'program_id', 'cohort_id'];
        $old = $this->deliverableValues($deliverable);
        if (array_key_exists('program_id', $data) || array_key_exists('cohort_id', $data)) {
            [$data['program_id'], $data['cohort_id']] = $this->placement((int) $trainer->organization_id, $data + $deliverable->only(['program_id', 'cohort_id']));
        }
        $deliverable->fill(array_intersect_key($data, array_flip($fields)))->save();
        $changes = AccessAudit::diff($old, $this->deliverableValues($deliverable->fresh()));
        if (isset($changes['description'])) {
            $changes['description'] = ['old' => $old['description'] ? 'set' : null, 'new' => 'changed'];
        }
        if ($changes) {
            AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_deliverable_updated', 'trainer_deliverable', (int) $deliverable->id, $deliverable->title, $changes);
        }

        return $deliverable->fresh();
    }

    private function deliverableValues(TrainerDeliverable $d): array
    {
        return ['title' => $d->title, 'description' => $d->description, 'due_on' => $d->due_on?->toDateString(),
            'program_id' => $d->program_id ? (int) $d->program_id : null, 'cohort_id' => $d->cohort_id ? (int) $d->cohort_id : null];
    }

    /** The trainer submits (again after a return): a link, a note and/or a file */
    public function submitDeliverable(User $trainerUser, Trainer $trainer, TrainerDeliverable $deliverable, array $data, ?UploadedFile $file): TrainerDeliverable
    {
        if (! in_array($deliverable->status, ['pending', 'returned'], true)) {
            throw new AccessRefused('This deliverable was already submitted.', 'already_submitted', 422);
        }
        if (empty($data['submission_url']) && empty($data['submission_note']) && ! $file) {
            throw TrainerService::invalid('submission_url', 'Add a link, a note or a file.');
        }
        $organizationId = (int) $trainer->organization_id;
        $row = ['submission_url' => $data['submission_url'] ?? null, 'submission_note' => $data['submission_note'] ?? null];
        if ($file) {
            $stored = $this->files->store($file, $organizationId, $trainerUser, 'deliverable');
            $row['stored_file_id'] = $stored->id;
            $row['file_name'] = $stored->original_name ?? $file->getClientOriginalName();
        }
        $old = $deliverable->status;
        $deliverable->fill($row + ['status' => 'submitted', 'submitted_at' => now(), 'submitted_by' => $trainerUser->id])->save();
        AccessAudit::log($organizationId, $trainerUser, 'trainer_deliverable_submitted', 'trainer_deliverable', (int) $deliverable->id, $deliverable->title, [
            'status' => ['old' => $old, 'new' => 'submitted'],
            'on_time' => ['old' => null, 'new' => $deliverable->onTime()],
        ]);
        TrainerNotices::toStaff($deliverable->created_by ? (int) $deliverable->created_by : null, $trainerUser,
            $trainer->displayName().' submitted '.$deliverable->title, 'Open Trainers to accept it or send it back.');

        return $deliverable;
    }

    /** Staff accept or return a submitted deliverable. Nobody reviews their own. */
    public function reviewDeliverable(User $actor, Trainer $trainer, TrainerDeliverable $deliverable, string $decision, ?string $comment): TrainerDeliverable
    {
        if ($deliverable->status !== 'submitted') {
            throw new AccessRefused('Only a submitted deliverable can be accepted or returned.', 'not_submitted', 422);
        }
        if ((int) $trainer->user_id === (int) $actor->id) {
            throw new AccessRefused('You cannot accept or return your own deliverable.', 'self_review', 422);
        }
        $comment = $comment !== null ? trim($comment) : null;
        if ($decision === 'return' && ! $comment) {
            throw TrainerService::invalid('comment', 'Say what needs to change.');
        }
        $status = $decision === 'accept' ? 'accepted' : 'returned';
        $deliverable->fill(['status' => $status, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_comment' => $comment ?: null])->save();
        AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_deliverable_'.$status, 'trainer_deliverable', (int) $deliverable->id, $deliverable->title, [
            'status' => ['old' => 'submitted', 'new' => $status],
        ]);
        TrainerNotices::toTrainer($trainer, $actor,
            $status === 'accepted' ? $deliverable->title.' was accepted' : $deliverable->title.' was sent back',
            $status === 'accepted' ? 'Thank you. Nothing more is needed.' : 'Read the comment, change it and submit again.', true);

        return $deliverable;
    }

    public function deleteDeliverable(User $actor, Trainer $trainer, TrainerDeliverable $deliverable): void
    {
        $deliverable->delete();
        AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_deliverable_deleted', 'trainer_deliverable', (int) $deliverable->id, $deliverable->title, [
            'status' => ['old' => $deliverable->status, 'new' => null],
        ]);
    }

    // ── Contracts ──────────────────────────────────────────────────────────────────────────────────────

    public function createContract(User $actor, Trainer $trainer, array $data, ?UploadedFile $file): TrainerContract
    {
        $this->assertActive($trainer, 'title');
        $organizationId = (int) $trainer->organization_id;
        $programId = isset($data['program_id']) && $data['program_id'] !== null ? (int) $this->program($organizationId, $data['program_id'], 'program_id')->id : null;
        $row = [
            'trainer_id' => $trainer->id, 'organization_id' => $organizationId, 'program_id' => $programId,
            'title' => trim($data['title']), 'fee_amount' => round((float) $data['fee_amount'], 2),
            'currency' => strtoupper((string) ($data['currency'] ?? '')) ?: $this->defaultCurrency($organizationId, $programId),
            'basis' => $data['basis'], 'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null,
            'status' => $data['status'] ?? 'draft', 'document_url' => $data['document_url'] ?? null, 'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ];
        if ($file) {
            $stored = $this->files->store($file, $organizationId, $actor, 'contract');
            $row['stored_file_id'] = $stored->id;
            $row['file_name'] = $stored->original_name ?? $file->getClientOriginalName();
        }
        $contract = TrainerContract::create($row);
        AccessAudit::log($organizationId, $actor, 'trainer_contract_created', 'trainer_contract', (int) $contract->id, $contract->title,
            AccessAudit::diff([], $this->contractValues($contract->fresh())));
        if ($contract->status !== 'draft') {
            $this->contractNotice($actor, $trainer, $contract);
        }

        return $contract;
    }

    public function updateContract(User $actor, Trainer $trainer, TrainerContract $contract, array $data, ?UploadedFile $file): TrainerContract
    {
        $old = $this->contractValues($contract);
        $oldStatus = $contract->status;
        if (array_key_exists('program_id', $data)) {
            $data['program_id'] = $data['program_id'] !== null ? (int) $this->program((int) $trainer->organization_id, $data['program_id'], 'program_id')->id : null;
        }
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        if (isset($data['fee_amount'])) {
            $data['fee_amount'] = round((float) $data['fee_amount'], 2);
        }
        $fields = ['title', 'fee_amount', 'currency', 'basis', 'starts_on', 'ends_on', 'status', 'document_url', 'notes', 'program_id'];
        $contract->fill(array_intersect_key($data, array_flip($fields)));
        if ($file) {
            $stored = $this->files->store($file, (int) $trainer->organization_id, $actor, 'contract');
            $contract->stored_file_id = $stored->id;
            $contract->file_name = $stored->original_name ?? $file->getClientOriginalName();
        }
        $contract->save();
        $changes = AccessAudit::diff($old, $this->contractValues($contract->fresh()));
        if ($changes) {
            AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_contract_updated', 'trainer_contract', (int) $contract->id, $contract->title, $changes);
        }
        if ($oldStatus === 'draft' && $contract->status === 'active') {
            $this->contractNotice($actor, $trainer, $contract);
        }

        return $contract->fresh();
    }

    public function deleteContract(User $actor, Trainer $trainer, TrainerContract $contract): void
    {
        if ($contract->status !== 'draft') {
            throw new AccessRefused('Only a draft contract can be deleted. Cancel it instead.', 'not_draft', 422);
        }
        $values = $this->contractValues($contract);
        $contract->delete();
        AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_contract_deleted', 'trainer_contract', (int) $contract->id, $contract->title,
            AccessAudit::diff($values, []));
    }

    /** Audit values of a contract (money is audited, never logged elsewhere) */
    private function contractValues(TrainerContract $c): array
    {
        return array_filter([
            'title' => $c->title, 'fee_amount' => number_format((float) $c->fee_amount, 2, '.', ''), 'currency' => $c->currency,
            'basis' => $c->basis, 'starts_on' => $c->starts_on?->toDateString(), 'ends_on' => $c->ends_on?->toDateString(),
            'status' => $c->status, 'program_id' => $c->program_id ? (int) $c->program_id : null,
            'document' => $c->stored_file_id ? 'file' : ($c->document_url ? 'link' : null),
        ], fn ($v) => $v !== null);
    }

    private function contractNotice(User $actor, Trainer $trainer, TrainerContract $contract): void
    {
        TrainerNotices::toTrainer($trainer, $actor, 'New contract: '.$contract->title,
            TrainerNotices::organizationName((int) $trainer->organization_id).' added a contract for you. Open your trainer page to read it.', true);
    }

    /** The program's currency, else the organization's (its owner's settings), else the app's */
    public function defaultCurrency(int $organizationId, ?int $programId): string
    {
        $currency = $programId ? Program::whereKey($programId)->value('currency') : null;
        if (! $currency) {
            $owner = \App\Models\Organizations\Organization::whereKey($organizationId)->value('owner_user_id');
            $currency = $owner ? DB::table('user_settings')->where('user_id', $owner)->value('currency') : null;
        }

        return strtoupper((string) ($currency ?: config('app.currency', 'KES')));
    }

    // ── Ratings ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A participant rates a trainer for a session: they attended it, the trainer facilitated it; once per session and
     * trainer (rating again changes the rating).
     */
    public function rate(User $rater, Trainer $trainer, int $sessionId, int $rating, ?string $comment): TrainerRating
    {
        if ((int) $trainer->user_id === (int) $rater->id) {
            throw new AccessRefused('You cannot rate yourself.', 'self_rating', 422);
        }
        $session = collect($this->sessions->forFacilitator((int) $trainer->user_id, (int) $trainer->organization_id))->firstWhere('id', $sessionId);
        if (! $session) {
            throw TrainerService::invalid('session_id', 'This trainer did not facilitate that session.', 'not_facilitator');
        }
        if (! $this->sessions->attended($sessionId, (int) $rater->id)) {
            throw new AccessRefused('Only participants who attended the session can rate it.', 'not_attended', 403);
        }

        $existing = TrainerRating::where('trainer_id', $trainer->id)->where('session_id', $sessionId)->where('rater_user_id', $rater->id)->first();
        $old = $existing?->rating;
        $row = TrainerRating::updateOrCreate(
            ['trainer_id' => $trainer->id, 'session_id' => $sessionId, 'rater_user_id' => $rater->id],
            ['organization_id' => $trainer->organization_id, 'program_id' => $session['program_id'], 'cohort_id' => $session['cohort_id'],
                'rating' => $rating, 'comment' => $comment !== null && trim($comment) !== '' ? trim($comment) : null],
        );
        // The rating value only: never the comment
        AccessAudit::log((int) $trainer->organization_id, $rater, 'trainer_rated', 'trainer_rating', (int) $row->id, $trainer->displayName(), [
            'rating' => ['old' => $old, 'new' => $rating],
            'session_id' => ['old' => null, 'new' => $sessionId],
        ]);

        return $row;
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    private function assertActive(Trainer $trainer, string $field): void
    {
        if (! in_array($trainer->status, ['active', 'inactive'], true) || ! $trainer->user_id) {
            throw TrainerService::invalid($field, 'This trainer has not accepted the invitation yet.', 'not_active');
        }
    }

    /** The organization's program, or 422 */
    public function program(int $organizationId, $programId, string $field): Program
    {
        $program = is_numeric($programId) ? Program::find((int) $programId) : null;
        if (! $program || $program->organizationId() !== $organizationId) {
            throw TrainerService::invalid($field, 'Choose one of your organization\'s programs.');
        }

        return $program;
    }

    /** The program's cohort id, null when none given, or 422 */
    private function cohortId(int $organizationId, ?int $programId, $cohortId, string $field): ?int
    {
        if ($cohortId === null || $cohortId === '') {
            return null;
        }
        $cohort = CohortDirectory::find($organizationId, $cohortId);
        if (! $cohort || ($programId && (int) $cohort->program_id !== $programId)) {
            throw TrainerService::invalid($field, 'Choose a cohort of this program.');
        }

        return (int) $cohort->id;
    }

    /** [program_id, cohort_id] from optional fields, both checked */
    private function placement(int $organizationId, array $data): array
    {
        $programId = isset($data['program_id']) && $data['program_id'] !== null && $data['program_id'] !== ''
            ? (int) $this->program($organizationId, $data['program_id'], 'program_id')->id : null;
        $cohortId = $this->cohortId($organizationId, $programId, $data['cohort_id'] ?? null, 'cohort_id');
        if ($cohortId && ! $programId) {
            $programId = (int) CohortDirectory::find($organizationId, $cohortId)->program_id;
        }

        return [$programId, $cohortId];
    }

    /** A Library item of the organization (checked when the Library module's table exists), or 422 */
    private function libraryItem(int $organizationId, $id): int
    {
        if (! is_numeric($id)) {
            throw TrainerService::invalid('library_item_id', 'Choose a Library item.');
        }
        if (Schema::hasTable('library_items')) {
            $exists = DB::table('library_items')->where('id', (int) $id)->where('organization_id', $organizationId)
                ->when(Schema::hasColumn('library_items', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))->exists();
            if (! $exists) {
                throw TrainerService::invalid('library_item_id', 'Choose one of your organization\'s Library items.');
            }
        }

        return (int) $id;
    }
}
