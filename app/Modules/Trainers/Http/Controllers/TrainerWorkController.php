<?php

namespace App\Modules\Trainers\Http\Controllers;

use App\Modules\Trainers\Models\TrainerAssignment;
use App\Modules\Trainers\Models\TrainerContract;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Models\TrainerMaterial;
use App\Modules\Trainers\Services\TrainerPerformance;
use App\Modules\Trainers\Services\TrainerWorkService;
use App\Modules\Trainers\Support\TrainerFiles;
use App\Modules\Trainers\Support\TrainerPayload;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A trainer's work, for staff: assignments, availability, session schedule with attendance, materials, deliverables,
 * contracts (only with providers.edit), ratings and performance history.
 */
class TrainerWorkController extends TrainersBaseController
{
    public function __construct(private TrainerWorkService $work, private TrainerPerformance $performance, private TrainerFiles $files)
    {
    }

    // ── Assignments ────────────────────────────────────────────────────────────────────────────────────

    /** POST trainers/{trainer}/assignments { program_id, cohort_id, role, starts_on, ends_on, note } */
    public function assign(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.assign');
        $data = $request->validate([
            'program_id' => ['required', 'integer'],
            'cohort_id' => ['nullable', 'integer'],
            'role' => ['nullable', Rule::in(TrainerAssignment::ROLES)],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->ok('Assigned.', TrainerPayload::assignment($this->work->assign($request->user(), $trainer, $data)), 201);
    }

    /** DELETE trainers/{trainer}/assignments/{assignment} */
    public function unassign(Request $request, $trainer, $assignment)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.assign');
        $assignment = $this->child(TrainerAssignment::class, $trainer, $assignment);
        $this->work->unassign($request->user(), $trainer, $assignment);

        return $this->ok('Assignment ended.', ['id' => (int) $assignment->id]);
    }

    // ── Availability and sessions ──────────────────────────────────────────────────────────────────────

    /** PUT trainers/{trainer}/availability { timezone, slots: [{weekday, starts_at, ends_at}], exceptions: [...] } */
    public function availability(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $data = $request->validate(self::availabilityRules());
        $this->work->setAvailability($request->user(), $trainer, $data);

        return $this->ok('Saved.', TrainerPayload::availability($trainer->fresh()));
    }

    /** GET trainers/{trainer}/sessions: the schedule from the Calendar module, with attendance counts */
    public function sessions(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.view');

        return $this->ok('Sessions.', ['items' => $this->performance->sessions($trainer), 'calendar_connected' => app(\App\Modules\Trainers\Support\TrainerSessions::class)->available()]);
    }

    // ── Materials ──────────────────────────────────────────────────────────────────────────────────────

    /** GET trainers/{trainer}/materials */
    public function materials(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.view');

        return $this->ok('Materials.', [
            'items' => TrainerMaterial::where('trainer_id', $trainer->id)->orderByDesc('id')->get()->map(fn ($m) => TrainerPayload::material($m))->values()->all(),
            'uploads_on' => $this->files->uploadsOn(),
        ]);
    }

    /** POST trainers/{trainer}/materials { kind: link|library_item|file, title, description, url, library_item_id, file, program_id, cohort_id } */
    public function addMaterial(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $data = $request->validate([
            'kind' => ['required', Rule::in(TrainerMaterial::KINDS)],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'url' => ['nullable', 'url', 'max:2000', 'starts_with:https://,http://'],
            'library_item_id' => ['nullable', 'integer'],
            'file' => ['nullable', 'file', 'max:'.(int) config('trainers_module.max_file_kb', 20480)],
            'program_id' => ['nullable', 'integer'],
            'cohort_id' => ['nullable', 'integer'],
        ]);

        return $this->ok('Material added.', TrainerPayload::material($this->work->addMaterial($request->user(), $trainer, $data, $request->file('file'))), 201);
    }

    /** DELETE trainers/{trainer}/materials/{material} */
    public function removeMaterial(Request $request, $trainer, $material)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $material = $this->child(TrainerMaterial::class, $trainer, $material);
        $this->work->removeMaterial($request->user(), $trainer, $material);

        return $this->ok('Material removed.', ['id' => (int) $material->id]);
    }

    /** GET trainers/{trainer}/materials/{material}/download */
    public function downloadMaterial(Request $request, $trainer, $material)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.view');
        $material = $this->child(TrainerMaterial::class, $trainer, $material);

        return $this->files->download((int) $trainer->organization_id, $material->stored_file_id ? (int) $material->stored_file_id : null, $material->file_name);
    }

    // ── Deliverables ───────────────────────────────────────────────────────────────────────────────────

    /** GET trainers/{trainer}/deliverables?status= */
    public function deliverables(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.view');
        $status = $request->validate(['status' => ['nullable', Rule::in(TrainerDeliverable::STATUSES)]])['status'] ?? null;

        return $this->ok('Deliverables.', ['items' => TrainerDeliverable::where('trainer_id', $trainer->id)->when($status, fn ($q) => $q->where('status', $status))
            ->orderByRaw('due_on IS NULL')->orderBy('due_on')->orderByDesc('id')->get()->map(fn ($d) => TrainerPayload::deliverable($d))->values()->all()]);
    }

    /** POST trainers/{trainer}/deliverables { title, description, due_on, program_id, cohort_id } */
    public function addDeliverable(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $data = $request->validate($this->deliverableRules(true));

        return $this->ok('Deliverable added.', TrainerPayload::deliverable($this->work->createDeliverable($request->user(), $trainer, $data)), 201);
    }

    /** PATCH trainers/{trainer}/deliverables/{deliverable} */
    public function updateDeliverable(Request $request, $trainer, $deliverable)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $deliverable = $this->child(TrainerDeliverable::class, $trainer, $deliverable);
        $data = $request->validate($this->deliverableRules(false));

        return $this->ok('Saved.', TrainerPayload::deliverable($this->work->updateDeliverable($request->user(), $trainer, $deliverable, $data)));
    }

    /** POST trainers/{trainer}/deliverables/{deliverable}/review { decision: accept|return, comment } */
    public function reviewDeliverable(Request $request, $trainer, $deliverable)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $deliverable = $this->child(TrainerDeliverable::class, $trainer, $deliverable);
        $data = $request->validate(['decision' => ['required', Rule::in(['accept', 'return'])], 'comment' => ['nullable', 'string', 'max:2000']]);

        return $this->ok($data['decision'] === 'accept' ? 'Accepted.' : 'Sent back.',
            TrainerPayload::deliverable($this->work->reviewDeliverable($request->user(), $trainer, $deliverable, $data['decision'], $data['comment'] ?? null)));
    }

    /** DELETE trainers/{trainer}/deliverables/{deliverable} */
    public function deleteDeliverable(Request $request, $trainer, $deliverable)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.delete');
        $deliverable = $this->child(TrainerDeliverable::class, $trainer, $deliverable);
        $this->work->deleteDeliverable($request->user(), $trainer, $deliverable);

        return $this->ok('Deliverable deleted.', ['id' => (int) $deliverable->id]);
    }

    /** GET trainers/{trainer}/deliverables/{deliverable}/download (the submitted file) */
    public function downloadDeliverable(Request $request, $trainer, $deliverable)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.view');
        $deliverable = $this->child(TrainerDeliverable::class, $trainer, $deliverable);

        return $this->files->download((int) $trainer->organization_id, $deliverable->stored_file_id ? (int) $deliverable->stored_file_id : null, $deliverable->file_name);
    }

    private function deliverableRules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'program_id' => ['sometimes', 'nullable', 'integer'],
            'cohort_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    // ── Contracts (providers.edit only) ────────────────────────────────────────────────────────────────

    /** GET trainers/{trainer}/contracts */
    public function contracts(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');

        return $this->ok('Contracts.', [
            'items' => TrainerContract::where('trainer_id', $trainer->id)->orderByDesc('id')->get()->map(fn ($c) => TrainerPayload::contract($c))->values()->all(),
            'default_currency' => $this->work->defaultCurrency((int) $trainer->organization_id, null),
            'uploads_on' => $this->files->uploadsOn(),
        ]);
    }

    /** POST trainers/{trainer}/contracts { title, fee_amount, currency, basis, starts_on, ends_on, status, document_url, file, notes, program_id } */
    public function addContract(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $data = $request->validate($this->contractRules(true));

        return $this->ok('Contract added.', TrainerPayload::contract($this->work->createContract($request->user(), $trainer, $data, $request->file('file'))), 201);
    }

    /** PATCH trainers/{trainer}/contracts/{contract} (POST with _method=PATCH to send a file) */
    public function updateContract(Request $request, $trainer, $contract)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $contract = $this->child(TrainerContract::class, $trainer, $contract);
        $data = $request->validate($this->contractRules(false));

        return $this->ok('Saved.', TrainerPayload::contract($this->work->updateContract($request->user(), $trainer, $contract, $data, $request->file('file'))));
    }

    /** DELETE trainers/{trainer}/contracts/{contract} (drafts only) */
    public function deleteContract(Request $request, $trainer, $contract)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.delete');
        $this->allow($request, 'providers.edit', $trainer);
        $contract = $this->child(TrainerContract::class, $trainer, $contract);
        $this->work->deleteContract($request->user(), $trainer, $contract);

        return $this->ok('Contract deleted.', ['id' => (int) $contract->id]);
    }

    /** GET trainers/{trainer}/contracts/{contract}/download */
    public function downloadContract(Request $request, $trainer, $contract)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $contract = $this->child(TrainerContract::class, $trainer, $contract);

        return $this->files->download((int) $trainer->organization_id, $contract->stored_file_id ? (int) $contract->stored_file_id : null, $contract->file_name);
    }

    private function contractRules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:160'],
            'fee_amount' => [$required, 'numeric', 'min:0', 'max:999999999999'],
            'currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'basis' => [$required, Rule::in(TrainerContract::BASES)],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'status' => ['sometimes', Rule::in(TrainerContract::STATUSES)],
            'document_url' => ['sometimes', 'nullable', 'url', 'max:2000', 'starts_with:https://,http://'],
            'file' => ['sometimes', 'nullable', 'file', 'max:'.(int) config('trainers_module.max_file_kb', 20480)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'program_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    // ── Ratings and performance ────────────────────────────────────────────────────────────────────────

    /** GET trainers/{trainer}/ratings?program_id=: count always; average, distribution and comments (no names) from 3 up */
    public function ratings(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.view');
        $programId = $request->validate(['program_id' => ['nullable', 'integer']])['program_id'] ?? null;

        return $this->ok('Ratings.', $this->performance->ratings($trainer, $programId ? (int) $programId : null));
    }

    /** GET trainers/{trainer}/performance */
    public function performance(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.view');

        return $this->ok('Performance.', $this->performance->summary($trainer));
    }
}
