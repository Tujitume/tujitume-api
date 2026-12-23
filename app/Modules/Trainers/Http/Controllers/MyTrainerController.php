<?php

namespace App\Modules\Trainers\Http\Controllers;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Modules;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerContract;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Models\TrainerMaterial;
use App\Modules\Trainers\Services\TrainerPerformance;
use App\Modules\Trainers\Services\TrainerService;
use App\Modules\Trainers\Services\TrainerWorkService;
use App\Modules\Trainers\Support\TrainerFiles;
use App\Modules\Trainers\Support\TrainerNotices;
use App\Modules\Trainers\Support\TrainerPayload;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The trainer's own side (audience routes, my/trainer...): their trainer records in organizations where the module is
 * on, their invitations, profile and availability, assigned programs, cohorts and sessions, materials, deliverables to
 * submit and their contracts. Nothing else of the organization. Another person's record is "not found".
 */
class MyTrainerController extends TrainersBaseController
{
    public function __construct(private TrainerService $service, private TrainerWorkService $work, private TrainerPerformance $performance, private TrainerFiles $files)
    {
    }

    /** GET my/trainer: the person's trainer records and the invitations waiting for them */
    public function index(Request $request)
    {
        $user = $request->user();
        $records = Trainer::where('user_id', $user->id)->whereIn('status', ['active', 'inactive'])->with(['user', 'topics'])->get()
            ->filter(fn (Trainer $t) => $this->reachable($t));
        $email = Str::lower((string) $user->email);
        $invitations = Trainer::where('status', 'invited')
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere(fn ($w) => $w->whereNull('user_id')->where('invite_email', $email)))
            ->get()->filter(fn (Trainer $t) => Modules::on('trainers', (int) $t->organization_id));

        return $this->ok('Your trainer work.', [
            'items' => $records->map(fn (Trainer $t) => TrainerPayload::trainer($t) + [
                'organization' => $this->organization((int) $t->organization_id),
                'assignments_count' => $t->assignments()->count(),
                'open_deliverables' => TrainerDeliverable::where('trainer_id', $t->id)->whereIn('status', ['pending', 'returned'])->count(),
            ])->values()->all(),
            'invitations' => $invitations->map(fn (Trainer $t) => $this->invitationPayload($t))->values()->all(),
        ]);
    }

    /** POST my/trainer/invitations/accept { token } or { trainer_id } (an invitation addressed to the signed-in account) */
    public function accept(Request $request)
    {
        $data = $request->validate(['token' => ['nullable', 'string', 'max:200'], 'trainer_id' => ['nullable', 'integer']]);
        $user = $request->user();
        $trainer = ! empty($data['token']) ? $this->service->byToken($data['token']) : null;
        if (! $trainer && ! empty($data['trainer_id'])) {
            $candidate = Trainer::where('status', 'invited')->find((int) $data['trainer_id']);
            $trainer = $candidate && $this->service->addressedTo($candidate, $user) ? $candidate : null;
        }
        if (! $trainer || ! Modules::on('trainers', (int) $trainer->organization_id)) {
            throw new AccessRefused('This invitation was not found, or it is no longer open.', 'not_found', 404);
        }
        $trainer = $this->service->accept($user, $trainer);

        return $this->ok('You are now a trainer of '.TrainerNotices::organizationName((int) $trainer->organization_id).'.', TrainerPayload::trainer($trainer) + [
            'organization' => $this->organization((int) $trainer->organization_id),
        ]);
    }

    /** POST my/trainer/invitations/{trainer}/decline */
    public function decline(Request $request, $trainer)
    {
        $candidate = is_numeric($trainer) ? Trainer::where('status', 'invited')->find((int) $trainer) : null;
        if (! $candidate || ! $this->service->addressedTo($candidate, $request->user()) || ! Modules::on('trainers', (int) $candidate->organization_id)) {
            throw new AccessRefused('This invitation was not found, or it is no longer open.', 'not_found', 404);
        }
        $this->service->decline($request->user(), $candidate);

        return $this->ok('Invitation declined.', ['id' => (int) $candidate->id]);
    }

    /** GET my/trainer/{trainer}: profile, assignments, sessions, materials, availability, performance */
    public function show(Request $request, $trainer)
    {
        $trainer = $this->mine($request, $trainer);
        $assignments = $trainer->assignments()->orderByDesc('id')->get();

        return $this->ok('Trainer.', TrainerPayload::trainer($trainer) + [
            'organization' => $this->organization((int) $trainer->organization_id),
            'assignments' => $assignments->map(fn ($a) => TrainerPayload::assignment($a))->values()->all(),
            'availability' => TrainerPayload::availability($trainer),
            'sessions' => $this->performance->sessions($trainer),
            'materials' => TrainerMaterial::where('trainer_id', $trainer->id)->orderByDesc('id')->get()->map(fn ($m) => TrainerPayload::material($m))->values()->all(),
            'performance' => $this->performance->summary($trainer, false),
            'uploads_on' => $this->files->uploadsOn(),
        ]);
    }

    /** PATCH my/trainer/{trainer} { headline, bio, timezone, expertise[], topics[] } */
    public function update(Request $request, $trainer)
    {
        $trainer = $this->mine($request, $trainer);
        $data = $request->validate(self::profileRules());

        return $this->ok('Saved.', TrainerPayload::trainer($this->service->update($request->user(), $trainer, $data)));
    }

    /** PUT my/trainer/{trainer}/availability */
    public function availability(Request $request, $trainer)
    {
        $trainer = $this->mine($request, $trainer);
        $data = $request->validate(self::availabilityRules());
        $this->work->setAvailability($request->user(), $trainer, $data);

        return $this->ok('Saved.', TrainerPayload::availability($trainer->fresh()));
    }

    /** GET my/trainer/{trainer}/deliverables */
    public function deliverables(Request $request, $trainer)
    {
        $trainer = $this->mine($request, $trainer);
        $items = TrainerDeliverable::where('trainer_id', $trainer->id)->orderByRaw("CASE status WHEN 'returned' THEN 0 WHEN 'pending' THEN 1 WHEN 'submitted' THEN 2 ELSE 3 END")
            ->orderByRaw('due_on IS NULL')->orderBy('due_on')->get();
        $titles = Program::whereIn('id', $items->pluck('program_id')->filter()->unique())->pluck('program_title', 'id');

        return $this->ok('Deliverables.', ['items' => $items->map(fn ($d) => TrainerPayload::deliverable($d) + [
            'program' => $d->program_id ? ['id' => (int) $d->program_id, 'title' => $titles[$d->program_id] ?? null] : null,
        ])->values()->all(), 'uploads_on' => $this->files->uploadsOn()]);
    }

    /** POST my/trainer/{trainer}/deliverables/{deliverable}/submit { submission_url, submission_note, file } */
    public function submit(Request $request, $trainer, $deliverable)
    {
        $trainer = $this->mine($request, $trainer);
        $deliverable = $this->child(TrainerDeliverable::class, $trainer, $deliverable);
        $data = $request->validate([
            'submission_url' => ['nullable', 'url', 'max:2000', 'starts_with:https://,http://'],
            'submission_note' => ['nullable', 'string', 'max:5000'],
            'file' => ['nullable', 'file', 'max:'.(int) config('trainers_module.max_file_kb', 20480)],
        ]);

        return $this->ok('Submitted.', TrainerPayload::deliverable($this->work->submitDeliverable($request->user(), $trainer, $deliverable, $data, $request->file('file'))));
    }

    /** GET my/trainer/{trainer}/deliverables/{deliverable}/download */
    public function downloadDeliverable(Request $request, $trainer, $deliverable)
    {
        $trainer = $this->mine($request, $trainer);
        $deliverable = $this->child(TrainerDeliverable::class, $trainer, $deliverable);

        return $this->files->download((int) $trainer->organization_id, $deliverable->stored_file_id ? (int) $deliverable->stored_file_id : null, $deliverable->file_name);
    }

    /** GET my/trainer/{trainer}/contracts: their own contracts, drafts excluded */
    public function contracts(Request $request, $trainer)
    {
        $trainer = $this->mine($request, $trainer);

        return $this->ok('Contracts.', ['items' => TrainerContract::where('trainer_id', $trainer->id)->where('status', '!=', 'draft')->orderByDesc('id')->get()
            ->map(fn ($c) => array_diff_key(TrainerPayload::contract($c), ['notes' => true]))->values()->all()]);
    }

    /** GET my/trainer/{trainer}/contracts/{contract}/download */
    public function downloadContract(Request $request, $trainer, $contract)
    {
        $trainer = $this->mine($request, $trainer);
        $contract = $this->child(TrainerContract::class, $trainer, $contract);
        if ($contract->status === 'draft') {
            throw new AccessRefused('Not found.', 'not_found', 404);
        }

        return $this->files->download((int) $trainer->organization_id, $contract->stored_file_id ? (int) $contract->stored_file_id : null, $contract->file_name);
    }

    /** GET my/trainer/{trainer}/materials/{material}/download */
    public function downloadMaterial(Request $request, $trainer, $material)
    {
        $trainer = $this->mine($request, $trainer);
        $material = $this->child(TrainerMaterial::class, $trainer, $material);

        return $this->files->download((int) $trainer->organization_id, $material->stored_file_id ? (int) $material->stored_file_id : null, $material->file_name);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    /** The person's own trainer record (accepted), in an organization where the module is on, or 404 */
    private function mine(Request $request, $id): Trainer
    {
        $trainer = is_numeric($id) ? Trainer::where('user_id', $request->user()->id)->whereIn('status', ['active', 'inactive'])->with(['user', 'topics'])->find((int) $id) : null;
        if (! $trainer || ! $this->reachable($trainer)) {
            throw new AccessRefused('Not found.', 'not_found', 404);
        }

        return $trainer;
    }

    /** The module is on there, and an internal trainer is still on the team */
    private function reachable(Trainer $trainer): bool
    {
        if (! Modules::on('trainers', (int) $trainer->organization_id)) {
            return false;
        }
        if ($trainer->kind !== 'internal') {
            return true;
        }
        $organizationId = (int) $trainer->organization_id;

        return (int) Organization::whereKey($organizationId)->value('owner_user_id') === (int) $trainer->user_id
            || OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $trainer->user_id)->where('status', 'active')->exists();
    }

    private function organization(int $organizationId): array
    {
        return ['id' => $organizationId, 'name' => TrainerNotices::organizationName($organizationId)];
    }

    private function invitationPayload(Trainer $t): array
    {
        $inviter = $t->invited_by ? \App\Models\Auth\User::find($t->invited_by) : null;

        return [
            'id' => (int) $t->id,
            'organization' => $this->organization((int) $t->organization_id),
            'invited_by' => $inviter ? self::personName($inviter) : null,
            'headline' => $t->headline,
            'expires_at' => $t->invite_expires_at?->toISOString(),
            'expired' => (bool) $t->invite_expires_at?->isPast(),
        ];
    }
}
