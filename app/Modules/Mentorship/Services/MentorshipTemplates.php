<?php

namespace App\Modules\Mentorship\Services;

use App\Models\Auth\User;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Features;
use App\Modules\Mentorship\Support\MentorshipModule;
use App\Modules\Mentorship\Support\ProgramCoaches;
use App\Service\File\FileUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mentorship milestones in Milestone Setup (Phase 10C). They are made, edited and deleted through the existing
 * template routes of the funding plan (POST/PATCH/DELETE programs/.../milestones/templates) with milestone_type
 * "mentorship"; ProgramMilestoneController hands them here. A mentorship milestone moves no money: no amount, purpose,
 * budget, suppliers, MPRV, mid or final check, and its fund release stays locked.
 */
class MentorshipTemplates
{
    /** Fields only a funding milestone takes */
    public const FUNDING_ONLY = [
        'purpose_type', 'supplier_id', 'assignment_type', 'payment_route', 'quoted_amount', 'is_locked',
        'mprv_notes', 'mid_milestone_notes', 'final_approval_notes', 'can_add_suppliers', 'can_add_budget_items',
    ];

    public const FUNDING_FLAGS = ['mprv_required', 'mid_milestone_required', 'final_approval_required'];

    /** What an applicant may be allowed to edit on a mentorship milestone (hybrid plans) */
    public const APPLICANT_EDITABLE = ['title', 'description', 'expected_outcomes', 'document', 'estimated_completion_date'];

    /** The fields of a mentorship milestone the owner sets */
    public const OWNER_FIELDS = [
        'title', 'description', 'expected_outcomes', 'coach_user_id', 'sessions_required', 'session_minutes', 'session_format',
        'session_place', 'session_address', 'topics', 'estimated_completion_date', 'completion_questions', 'allowed_edits',
        'coach_fee_per_session',
    ];

    // ── Create ───────────────────────────────────────────────────────────────────────────────────────────

    public function store(Request $request, ProgramApplication $application): JsonResponse
    {
        $user = $request->user();
        $this->assertOn($application);
        MentorshipModule::need($user, 'mentorship.create', $application);
        if ($application->funding_setup_status === 'completed') {
            throw new AccessRefused('The plan is active. Change the coach or the sessions from the milestone instead.', 'plan_active', 422);
        }

        $data = $this->payload($request);
        $this->refuseFundingFields($data);
        $validated = validator($data, $this->rules(true))->validate();
        $this->checkAllowedEdits($application, $validated['allowed_edits'] ?? []);
        $this->checkCoach($application, (int) $validated['coach_user_id']);

        $sequence = isset($validated['sequence_order']) ? (int) $validated['sequence_order'] : $this->nextSequence($application);
        if (ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)->where('sequence_order', $sequence)->exists()) {
            throw ValidationException::withMessages(['sequence_order' => ['Another milestone already has this place in the order.']]);
        }
        $this->checkTargetDate($application, $sequence, $validated['estimated_completion_date'] ?? null);

        $document = $request->file('document');
        $milestone = DB::transaction(function () use ($application, $validated, $sequence) {
            $milestone = ProgramMilestone::create($this->columns($validated) + [
                'app_id' => $application->id,
                'milestone_type' => ProgramMilestone::TYPE_MENTORSHIP,
                'sequence_order' => $sequence,
                'amount' => 0,
                'status' => 'pending',
                'fund_release_status' => 'locked',
                'is_template' => true,
                'created_by_role' => 'program_owner',
                'mprv_required' => false,
                'mid_milestone_required' => false,
                'final_approval_required' => false,
            ]);
            if ($application->funding_setup_status === 'not_started' || $application->funding_setup_status === null) {
                $application->update(['funding_setup_status' => 'in_progress']);
            }
            app(MentorshipService::class)->resetChoice($application, 'the plan changed');

            return $milestone;
        });

        if ($document instanceof UploadedFile && $document->isValid()) {
            $milestone->update(['document' => (new FileUploadService())->saveFile($document, "files/program/milestones/{$milestone->id}")]);
        }

        return response()->json([
            'message' => 'Mentorship milestone created successfully',
            'data' => ProgramMilestone::find($milestone->id),
        ], 201);
    }

    // ── Edit (the program owner, before the plan is active) ─────────────────────────────────────────────

    public function update(Request $request, ProgramMilestone $milestone, array $requestData, ?UploadedFile $document): JsonResponse
    {
        $user = $request->user();
        $application = $milestone->application;
        $this->assertOn($application);
        MentorshipModule::need($user, 'mentorship.edit', $milestone);
        if ($application->funding_setup_status === 'completed') {
            return response()->json(['error' => 'Funding setup is completed. Milestones cannot be edited or deleted.'], 403);
        }

        $this->refuseFundingFields($requestData);
        $validated = validator($requestData, $this->rules(false))->validate();
        if (array_key_exists('allowed_edits', $validated)) {
            $this->checkAllowedEdits($application, $validated['allowed_edits'] ?? []);
        }
        if (array_key_exists('coach_user_id', $validated)) {
            $this->checkCoach($application, (int) $validated['coach_user_id']);
        }
        if (array_key_exists('estimated_completion_date', $validated)) {
            $this->checkTargetDate($application, (int) $milestone->sequence_order, $validated['estimated_completion_date'], (int) $milestone->id);
        }
        $place = $validated['session_place'] ?? $milestone->session_place;
        $address = array_key_exists('session_address', $validated) ? $validated['session_address'] : $milestone->session_address;
        if ($place === 'in_person' && trim((string) $address) === '') {
            throw ValidationException::withMessages(['session_address' => ['Add the address of the in-person sessions.']]);
        }

        $columns = $this->columns($validated);
        if ($place !== 'in_person' && array_key_exists('session_place', $validated)) {
            $columns['session_address'] = null;
        }
        if ($document instanceof UploadedFile && $document->isValid()) {
            $columns['document'] = (new FileUploadService())->saveFile($document, "files/program/milestones/{$milestone->id}");
        }
        if ($columns) {
            $milestone->update($columns);
        }

        return response()->json([
            'message' => 'Milestone updated successfully',
            'data' => ProgramMilestone::find($milestone->id),
        ], 200);
    }

    /** Deleting a mentorship milestone needs mentorship.delete (the template route checked funding.delete) */
    public function beforeDestroy(User $user, ProgramMilestone $milestone): void
    {
        if (Features::onFor($user)) {
            MentorshipModule::need($user, 'mentorship.delete', $milestone);
        }
    }

    // ── Activation ───────────────────────────────────────────────────────────────────────────────────────

    /**
     * Before the plan is activated: with award option "choice" the awardee must have picked; a plan with mentorship
     * milestones needs the module on and every coach still a coach of the program.
     */
    public function assertActivatable(ProgramApplication $application, Collection $templates): void
    {
        if (($application->award_option ?? 'all') === 'choice' && ! $application->award_choice) {
            throw new AccessRefused('The awardee has not chosen funding or mentorship yet. Send them the plan to choose.', 'award_choice_required', 422);
        }
        $mentorship = $templates->filter(fn (ProgramMilestone $m) => $m->isMentorship());
        if ($mentorship->isEmpty()) {
            return;
        }
        if (! MentorshipModule::on($application)) {
            throw new AccessRefused('This plan has mentorship milestones, but mentorship is switched off for your organization.', 'mentorship_off', 422);
        }
        foreach ($mentorship as $milestone) {
            if (! ProgramCoaches::isCoachOf((int) $application->program_id, $milestone->coach_user_id ? (int) $milestone->coach_user_id : null)) {
                throw new AccessRefused("The coach of \"{$milestone->title}\" is no longer a Business Coach of this program. Choose another coach.", 'coach_not_available', 422, [
                    'milestone_id' => (int) $milestone->id,
                ]);
            }
        }
    }

    // ── Rules ────────────────────────────────────────────────────────────────────────────────────────────

    public function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes|required';

        return [
            'title' => $required.'|string|max:255',
            'description' => $required.'|string|max:1000',
            'expected_outcomes' => $required.'|string|max:5000',
            'coach_user_id' => $required.'|integer',
            'sessions_required' => $required.'|integer|min:1|max:'.MentorshipModule::MAX_SESSIONS,
            'session_minutes' => [$creating ? 'required' : 'sometimes', 'integer', Rule::in(MentorshipModule::MINUTES)],
            'session_format' => [$creating ? 'required' : 'sometimes', Rule::in(MentorshipModule::FORMATS)],
            'session_place' => [$creating ? 'required' : 'sometimes', Rule::in(MentorshipModule::PLACES)],
            'session_address' => ($creating ? 'required_if:session_place,in_person|' : '').'nullable|string|max:500',
            'topics' => 'nullable|string|max:2000',
            'estimated_completion_date' => 'nullable|date',
            'document' => 'nullable|file|mimes:pdf,doc,docx,ppt,pptx|max:10240',
            'sequence_order' => 'nullable|integer|min:1',
            'completion_questions' => 'nullable|array|max:'.MentorshipModule::MAX_QUESTIONS,
            'completion_questions.*' => 'array',
            'completion_questions.*.id' => 'nullable|string|max:40',
            'completion_questions.*.question' => 'required|string|max:1000',
            'completion_questions.*.type' => ['required', Rule::in(MentorshipModule::QUESTION_TYPES)],
            'completion_questions.*.required' => 'sometimes|boolean',
            'allowed_edits' => 'nullable|array',
            'allowed_edits.*' => ['string', Rule::in(self::APPLICANT_EDITABLE)],
            'coach_fee_per_session' => 'nullable|numeric|min:0|max:10000000',
        ];
    }

    /** The request's fields, with the target date under its column name (target_completion_date is accepted too) */
    private function payload(Request $request): array
    {
        $data = $request->except(['_method', 'milestone_type']);
        if ($request->hasFile('document')) {
            $data['document'] = $request->file('document');
        }

        return self::withDateAlias($data);
    }

    /** target_completion_date (the create form's name) and estimated_completion_date (the column) mean the same */
    public static function withDateAlias(array $data): array
    {
        if (array_key_exists('target_completion_date', $data) && ! array_key_exists('estimated_completion_date', $data)) {
            $data['estimated_completion_date'] = $data['target_completion_date'];
        }
        unset($data['target_completion_date']);

        return $data;
    }

    private function refuseFundingFields(array $data): void
    {
        $refused = [];
        foreach (self::FUNDING_ONLY as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '' && $data[$field] !== []) {
                $refused[] = $field;
            }
        }
        foreach (self::FUNDING_FLAGS as $flag) {
            if (array_key_exists($flag, $data) && filter_var($data[$flag], FILTER_VALIDATE_BOOLEAN)) {
                $refused[] = $flag;
            }
        }
        if (array_key_exists('amount', $data) && (float) $data['amount'] > 0) {
            $refused[] = 'amount';
        }
        if (! empty($data['verification_questions'])) {
            $refused[] = 'verification_questions';
        }
        if ($refused) {
            throw new AccessRefused('A mentorship milestone has no amount, purpose, budget, suppliers or funding checks: '.implode(', ', $refused).'.', 'not_for_mentorship', 422, [
                'errors' => array_fill_keys($refused, ['Not used by a mentorship milestone.']),
            ]);
        }
    }

    private function checkAllowedEdits(ProgramApplication $application, array $allowed): void
    {
        if ($allowed && $application->planning_mode !== 'hybrid') {
            throw ValidationException::withMessages(['allowed_edits' => ['What the applicant can edit applies to hybrid plans only.']]);
        }
    }

    private function checkCoach(ProgramApplication $application, int $coachId): void
    {
        if (! ProgramCoaches::isCoachOf((int) $application->program_id, $coachId)) {
            throw ValidationException::withMessages(['coach_user_id' => ['Choose a Business Coach of this program (one who accepted a round).']]);
        }
    }

    /** A mentorship milestone's target date is not before the target date of the milestone before it */
    private function checkTargetDate(ProgramApplication $application, int $sequence, ?string $date, ?int $exceptId = null): void
    {
        if (! $date) {
            return;
        }
        $previous = ProgramMilestone::where('app_id', $application->id)->where('sequence_order', '<', $sequence)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->whereNotNull('estimated_completion_date')->orderByDesc('sequence_order')->first();
        if ($previous && strtotime(substr((string) $previous->estimated_completion_date, 0, 10)) > strtotime($date)) {
            throw ValidationException::withMessages(['estimated_completion_date' => ['The target date cannot be before the target date of the milestone before it ('.substr((string) $previous->estimated_completion_date, 0, 10).').']]);
        }
    }

    private function nextSequence(ProgramApplication $application): int
    {
        return (int) ProgramMilestone::withoutGlobalScope('chosen')->where('app_id', $application->id)->max('sequence_order') + 1;
    }

    /** Validated fields → columns (questions get a stable id each, for the answers) */
    private function columns(array $validated): array
    {
        $columns = [];
        foreach (self::OWNER_FIELDS as $field) {
            if (array_key_exists($field, $validated)) {
                $columns[$field] = $validated[$field];
            }
        }
        if (array_key_exists('completion_questions', $columns)) {
            $columns['completion_questions'] = self::questions($columns['completion_questions'] ?? []);
        }
        if (array_key_exists('allowed_edits', $columns)) {
            $columns['allowed_edits'] = $columns['allowed_edits'] ? array_values(array_unique($columns['allowed_edits'])) : null;
        }
        if (array_key_exists('coach_fee_per_session', $columns) && $columns['coach_fee_per_session'] !== null) {
            $columns['coach_fee_per_session'] = round((float) $columns['coach_fee_per_session'], 2);
            if ($columns['coach_fee_per_session'] <= 0) {
                $columns['coach_fee_per_session'] = null;
            }
        }
        if (array_key_exists('session_place', $columns) && $columns['session_place'] !== 'in_person') {
            $columns['session_address'] = null;
        }

        return $columns;
    }

    /** @return list<array{id:string, question:string, type:string, required:bool}>|null */
    public static function questions(?array $questions): ?array
    {
        if (! $questions) {
            return null;
        }
        $out = [];
        $used = [];
        foreach (array_values($questions) as $index => $question) {
            $id = isset($question['id']) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', (string) $question['id']) ? (string) $question['id'] : 'q'.($index + 1);
            while (isset($used[$id])) {
                $id = 'q'.Str::lower(Str::random(6));
            }
            $used[$id] = true;
            $out[] = [
                'id' => $id,
                'question' => trim((string) $question['question']),
                'type' => (string) $question['type'],
                'required' => filter_var($question['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $out;
    }

    private function assertOn(?ProgramApplication $application): void
    {
        if (! $application || ! MentorshipModule::on($application)) {
            throw ValidationException::withMessages(['milestone_type' => ['Mentorship milestones are not switched on for your organization.']]);
        }
    }
}
