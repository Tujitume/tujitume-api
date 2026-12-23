<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyTarget;
use App\Modules\Surveys\Services\SurveyRunner;
use App\Modules\Surveys\Services\SurveyService;
use App\Modules\Surveys\Support\OrganizationRecords;
use App\Modules\Surveys\Support\Segments;
use App\Modules\Surveys\Support\SurveyLanguages;
use App\Modules\Surveys\Support\SurveyPayload;
use App\Modules\Surveys\Support\SurveyQuestionTypes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Surveys and templates for the organization's staff: list, build, target, schedule, publish and close. */
class SurveyController extends SurveysBaseController
{
    public function __construct(private SurveyService $surveys, private SurveyRunner $runner)
    {
    }

    /** GET surveys?status=&program_id=&kind=survey|template&q= */
    public function index(Request $request)
    {
        $this->need($request, 'surveys.view');
        $data = $request->validate([
            'status' => ['nullable', Rule::in(Survey::STATUSES)],
            'program_id' => ['nullable', 'integer'],
            'kind' => ['nullable', Rule::in(['survey', 'template'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $base = $this->visible($request, 'surveys.view');
        $query = (clone $base)
            ->when($data['kind'] ?? null, fn ($q, $kind) => $q->where('is_template', $kind === 'template'))
            ->when($data['program_id'] ?? null, fn ($q, $id) => $q->where('program_id', (int) $id))
            ->when($data['q'] ?? null, fn ($q, $term) => $q->where('title', 'like', '%'.addcslashes($term, '%_\\').'%'));
        $counts = (clone $query)->where('is_template', false)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $items = $query->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(500)->get();

        return $this->ok('Surveys.', [
            'items' => $items->map(fn (Survey $s) => SurveyPayload::survey($s, $request->user()))->values()->all(),
            'stats' => collect(Survey::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
        ]);
    }

    /** GET surveys/{survey} */
    public function show(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.view');

        return $this->ok('Survey.', SurveyPayload::survey($survey, $request->user(), true) + [
            'problems' => $survey->status === 'draft' && ! $survey->is_template ? (object) $this->surveys->problems($survey) : (object) [],
        ]);
    }

    /** GET surveys/options: what the builder offers (types, triggers, languages, programs, cohorts, roles) */
    public function options(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'surveys.view');
        $user = $request->user();
        $programIds = AccessEngine::programIds($user, 'surveys.view');
        $programs = OrganizationRecords::programsQuery($organizationId)
            ->when($programIds !== null, fn ($q) => $q->whereIn('programs.id', $programIds ?: [0]))
            ->orderBy('program_title')->get(['programs.id', 'program_title', 'status']);
        $cohorts = CohortDirectory::ready()
            ? Cohort::where('organization_id', $organizationId)->whereIn('program_id', $programs->pluck('id')->all() ?: [0])
                ->orderBy('name')->get(['id', 'program_id', 'name', 'status', 'ends_on'])
            : collect();
        $roles = AccessRole::query()->availableTo($organizationId)->orderByDesc('is_system')->orderBy('name')->get(['id', 'key', 'name', 'is_system']);

        return $this->ok('Survey options.', [
            'question_types' => SurveyQuestionTypes::all(),
            'identifying_types' => SurveyQuestionTypes::IDENTIFYING,
            'triggers' => Survey::TRIGGERS,
            'follow_up_months' => Survey::FOLLOW_UP_MONTHS,
            'participation' => Survey::PARTICIPATION,
            'languages' => SurveyLanguages::all(),
            'target_types' => SurveyTarget::TYPES,
            'program_audiences' => SurveyTarget::PROGRAM_AUDIENCES,
            'dimensions' => Segments::DIMENSIONS,
            'min_group' => \App\Modules\Surveys\Services\SurveyResults::MIN_GROUP,
            'programs' => $programs->map(fn ($p) => ['id' => (int) $p->id, 'title' => $p->program_title, 'status' => $p->status])->values()->all(),
            'cohorts' => $cohorts->map(fn ($c) => ['id' => (int) $c->id, 'program_id' => (int) $c->program_id, 'name' => $c->name, 'status' => $c->status, 'ends_on' => $c->ends_on?->toDateString()])->values()->all(),
            'roles' => $roles->map(fn ($r) => ['id' => (int) $r->id, 'key' => $r->key, 'name' => $r->name, 'is_system' => (bool) $r->is_system])->values()->all(),
        ]);
    }

    /** GET surveys/audience/people?q=: people connected to the organization, to send a survey to by name */
    public function people(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'surveys.edit');
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $term = '%'.addcslashes($data['q'], '%_\\').'%';
        $programIds = OrganizationRecords::programIds($organizationId) ?: [0];
        $owner = (int) Organization::whereKey($organizationId)->value('owner_user_id');

        $people = User::query()
            ->where(function ($q) use ($organizationId, $programIds, $owner) {
                $q->where('users.id', $owner)
                    ->orWhereIn('users.id', OrganizationUserRole::where('organization_id', $organizationId)->where('status', 'active')->select('user_id'))
                    ->orWhereIn('users.id', ProgramApplication::whereIn('program_id', $programIds)->whereNotNull('user_id')->select('user_id'))
                    ->orWhereIn('users.id', RoundReviewer::whereIn('round_id', ProgramRound::whereIn('program_id', $programIds)->select('id'))->select('user_id'))
                    ->orWhereIn('users.id', DB::table('organization_providers')->where('organization_id', $organizationId)->select('user_id'));
                if (CohortDirectory::ready()) {
                    $q->orWhereIn('users.id', CohortMember::where('organization_id', $organizationId)->whereNotNull('user_id')->select('user_id'));
                }
            })
            ->where(fn ($q) => $q->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)
                ->orWhere('display_name', 'like', $term)->orWhere('email', 'like', $term))
            ->orderBy('first_name')->limit(20)->get(['id', 'first_name', 'last_name', 'display_name', 'email', 'user_type_id']);

        return $this->ok('People.', ['items' => $people->map(fn (User $u) => [
            'id' => (int) $u->id, 'name' => OrganizationRecords::personName($u), 'email' => $u->email, 'user_type_id' => (int) $u->user_type_id,
        ])->values()->all()]);
    }

    /** POST surveys */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'surveys.create');
        $data = $request->validate($this->rules(true));
        $user = $request->user();
        if (! empty($data['program_id'])) {
            $program = OrganizationRecords::program($organizationId, $data['program_id']);
            if (! $program) {
                throw new AccessRefused('Program not found in your organization.', 'not_found', 404);
            }
            if (! AccessEngine::can($user, 'surveys.create', $program)) {
                throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'surveys.create']);
            }
        } else {
            $scope = AccessEngine::scopeOf($user, 'surveys.create');
            if (! $scope['all'] && ! $scope['own']) {
                throw new AccessRefused('Choose one of your programs for this survey.', 'forbidden', 403, ['permission' => 'surveys.create', 'errors' => ['program_id' => ['Choose one of your programs for this survey.']]]);
            }
        }
        $survey = $this->surveys->create($user, $organizationId, $data);

        return $this->ok('Survey created.', SurveyPayload::survey($survey, $user, true), 201);
    }

    /** PATCH surveys/{survey} */
    public function update(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.edit');
        $data = $request->validate($this->rules(false));
        if (array_key_exists('program_id', $data) && $data['program_id'] !== null) {
            $program = OrganizationRecords::program((int) $survey->organization_id, $data['program_id']);
            if (! $program) {
                throw new AccessRefused('Program not found in your organization.', 'not_found', 404);
            }
            if (! AccessEngine::can($request->user(), 'surveys.edit', $program)) {
                throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'surveys.edit']);
            }
        }
        if ($survey->isPublished() && array_key_exists('anonymous', $data) && (bool) $data['anonymous'] !== (bool) $survey->anonymous) {
            throw new AccessRefused('Anonymity cannot change once the survey has gone out.', 'published', 422, ['errors' => ['anonymous' => ['Anonymity cannot change once the survey has gone out.']]]);
        }
        $survey = $this->surveys->update($request->user(), $survey, $data);

        return $this->ok('Saved.', SurveyPayload::survey($survey, $request->user(), true));
    }

    /** PUT surveys/{survey}/questions: the whole list, in order */
    public function questions(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.edit');
        $data = $request->validate(['questions' => ['present', 'array', 'max:'.SurveyService::MAX_QUESTIONS]]);
        $survey = $this->surveys->replaceQuestions($request->user(), $survey, $data['questions']);

        return $this->ok('Saved.', SurveyPayload::survey($survey, $request->user(), true));
    }

    /** PUT surveys/{survey}/targets */
    public function targets(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.edit');
        $data = $request->validate(['targets' => ['present', 'array', 'max:'.SurveyService::MAX_TARGETS]]);
        $survey = $this->surveys->replaceTargets($request->user(), $survey, $data['targets']);

        return $this->ok('Saved.', SurveyPayload::survey($survey, $request->user(), true));
    }

    /** POST surveys/{survey}/publish */
    public function publish(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.publish');
        $survey = $this->surveys->publish($request->user(), $survey);

        return $this->ok($survey->status === 'open' ? 'The survey is open.' : 'The survey is scheduled.', SurveyPayload::survey($survey, $request->user(), true));
    }

    /** POST surveys/{survey}/close */
    public function close(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.publish');
        $survey = $this->surveys->close($request->user(), $survey);

        return $this->ok('The survey is closed.', SurveyPayload::survey($survey, $request->user(), true));
    }

    /** POST surveys/{survey}/reopen { closes_at? } */
    public function reopen(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.publish');
        $data = $request->validate(['closes_at' => ['nullable', 'date']]);
        $survey = $this->surveys->reopen($request->user(), $survey, $data['closes_at'] ?? null);

        return $this->ok('The survey is open again.', SurveyPayload::survey($survey, $request->user(), true));
    }

    /** POST surveys/{survey}/archive */
    public function archive(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.publish');
        $survey = $this->surveys->archive($request->user(), $survey);

        return $this->ok('Archived.', SurveyPayload::survey($survey, $request->user()));
    }

    /** POST surveys/{survey}/remind: a reminder now to everyone who has not answered */
    public function remind(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.publish');
        if ($survey->status !== 'open') {
            throw new AccessRefused('Reminders go out only while the survey is open.', 'invalid_status', 422);
        }
        $sent = $this->runner->remindNow($request->user(), $survey);

        return $this->ok($sent === 1 ? '1 reminder sent.' : "{$sent} reminders sent.", ['sent' => $sent]);
    }

    /** DELETE surveys/{survey} */
    public function destroy(Request $request, $survey)
    {
        $survey = $this->survey($request, $survey, 'surveys.delete');
        $this->surveys->delete($request->user(), $survey);

        return $this->ok('Deleted.', ['id' => (int) $survey->id]);
    }

    /** POST surveys/{survey}/duplicate { title?, as_template?, program_id? }: a survey from a template, or a copy (surveys.duplicate, Phase 10A) */
    public function duplicate(Request $request, $survey)
    {
        $source = $this->survey($request, $survey, 'surveys.view');
        $this->need($request, 'surveys.duplicate');
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'as_template' => ['nullable', 'boolean'],
            'program_id' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        $programId = array_key_exists('program_id', $data) ? $data['program_id'] : ($source->is_template ? null : $source->program_id);
        if (! empty($data['as_template']) || ! $programId) {
            $scope = AccessEngine::scopeOf($user, 'surveys.duplicate');
            if (! $scope['all'] && ! $scope['own']) {
                throw new AccessRefused('Choose one of your programs for this survey.', 'forbidden', 403, ['permission' => 'surveys.duplicate', 'errors' => ['program_id' => ['Choose one of your programs for this survey.']]]);
            }
        } else {
            $program = OrganizationRecords::program((int) $source->organization_id, $programId);
            if (! $program) {
                throw new AccessRefused('Program not found in your organization.', 'not_found', 404);
            }
            if (! AccessEngine::can($user, 'surveys.duplicate', $program)) {
                throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'surveys.duplicate']);
            }
        }
        $copy = $this->surveys->duplicate($user, $source, $data + ['program_id' => $programId]);

        return $this->ok('Survey created.', SurveyPayload::survey($copy, $user, true), 201);
    }

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$req, 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_template' => ['sometimes', 'boolean'],
            'program_id' => ['sometimes', 'nullable', 'integer'],
            'translations' => ['sometimes', 'nullable', 'array'],
            'languages' => ['sometimes', 'nullable', 'array'],
            'languages.*' => ['string', Rule::in(SurveyLanguages::all())],
            'trigger_type' => ['sometimes', 'required', Rule::in(Survey::TRIGGERS)],
            'trigger_session_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'follow_up_months' => ['sometimes', 'nullable', 'integer', Rule::in(Survey::FOLLOW_UP_MONTHS)],
            'anchor_date' => ['sometimes', 'nullable', 'date'],
            'anchor_cohort_id' => ['sometimes', 'nullable', 'integer'],
            'opens_at' => ['sometimes', 'nullable', 'date'],
            'closes_at' => ['sometimes', 'nullable', 'date'],
            'respond_within_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'anonymous' => ['sometimes', 'boolean'],
            'participation' => ['sometimes', 'required', Rule::in(Survey::PARTICIPATION)],
            'consent_text' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'consent_required' => ['sometimes', 'boolean'],
            'link_outcomes' => ['sometimes', 'boolean'],
            'reminder_days' => ['sometimes', 'nullable', 'array', 'max:5'],
            'reminder_days.*' => ['integer', 'min:1', 'max:90'],
            'questions' => [$creating ? 'sometimes' : 'prohibited', 'array', 'max:'.SurveyService::MAX_QUESTIONS],
        ];
    }
}
