<?php

namespace App\Modules\Cohorts\Http\Controllers;

use App\Models\Programs\Program;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Services\CohortService;
use App\Modules\Cohorts\Support\CohortAccess;
use App\Modules\Cohorts\Support\CohortPresenter;
use App\Models\Programs\ProgramApplication;
use App\Support\ListQuery;
use Illuminate\Http\Request;

/** Cohorts of the organization's programs: list, create, read, change, archive, delete. */
class CohortController extends CohortsController
{
    public function __construct(private CohortService $cohorts)
    {
    }

    /** GET cohorts/programs: the programs whose cohorts the person may see, for the program picker */
    public function programs(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'cohorts.view');
        $user = $request->user();
        $ids = CohortAccess::programIds($user, $organizationId);
        $query = Program::ofOrganization($user);
        if ($ids !== null) {
            // A role given for some programs or cohorts: only those programs, still only the organization's own
            $query = Program::query()->whereIn('id', $ids ?: [0]);
        }
        $programs = $query->orderByDesc('programs.id')->get(['programs.id', 'programs.program_title', 'programs.status', 'programs.user_id', 'programs.organization_id'])
            ->filter(fn (Program $p) => $p->organizationId() === $organizationId)->values();
        $counts = CohortAccess::scope(Cohort::query(), $user, $organizationId, 'cohorts.view')
            ->whereIn('program_id', $programs->pluck('id'))->selectRaw('program_id, count(*) as total')->groupBy('program_id')->pluck('total', 'program_id');

        return $this->ok('Programs.', ['items' => $programs->map(fn (Program $p) => [
            'id' => (int) $p->id,
            'title' => $p->program_title,
            'status' => \App\Support\ApiContract::statusMeta('program', $p->status),
            'cohorts_count' => (int) ($counts[$p->id] ?? 0),
            'can_create' => AccessEngine::can($user, 'cohorts.create', $p),
        ])->all()]);
    }

    /** GET cohorts?program_id=&status=&search=: the cohorts the person reaches, newest first, with totals */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'cohorts.view');
        $data = $request->validate([
            'program_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:'.implode(',', Cohort::STATUSES)],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
        $user = $request->user();
        $base = CohortAccess::scope(Cohort::query(), $user, $organizationId, 'cohorts.view')
            ->when($data['program_id'] ?? null, fn ($q, $id) => $q->where('program_id', $id));
        $items = (clone $base)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['search'] ?? null, function ($q, $search) {
                foreach (ListQuery::words($search) as $word) {
                    $q->where('name', 'like', '%'.ListQuery::escapeLike($word).'%');
                }
            })
            ->with('program:id,program_title')->withCount('activeMembers')->orderByDesc('id')->limit(500)->get();

        $byStatus = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $stats = [
            'cohorts' => (int) $byStatus->sum(),
            'by_status' => array_map('intval', array_merge(array_fill_keys(Cohort::STATUSES, 0), $byStatus->all())),
            'participants' => CohortMember::whereIn('cohort_id', (clone $base)->select('cohorts.id'))->whereNull('left_at')->count(),
        ];
        if (! empty($data['program_id'])) {
            $program = Program::find($data['program_id']);
            if ($program && $program->organizationId() === $organizationId && AccessEngine::can($user, 'cohorts.view', $program)) {
                $stats['eligible_without_cohort'] = ProgramApplication::where('program_id', $program->id)->whereIn('status', CohortAccess::ELIGIBLE)
                    ->whereNotIn('id', CohortMember::where('program_id', $program->id)->whereNull('left_at')->whereHas('cohort')->select('application_id'))
                    ->count();
            }
        }

        return $this->ok('Cohorts.', [
            'items' => $items->map(fn (Cohort $c) => CohortPresenter::cohort($c, $user))->all(),
            'stats' => $stats,
        ]);
    }

    /** POST cohorts */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'cohorts.create');
        $data = $request->validate($this->rules(true));
        $program = Program::find($data['program_id']);
        if (! $program || $program->organizationId() !== $organizationId) {
            throw new AccessRefused('Program not found.', 'not_found', 404);
        }
        if (! AccessEngine::can($request->user(), 'cohorts.create', $program)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'cohorts.create']);
        }
        $cohort = $this->cohorts->create($request->user(), $organizationId, $program, $data);

        return $this->ok('Cohort created.', CohortPresenter::cohort($cohort, $request->user(), true), 201);
    }

    /** GET cohorts/{cohort} */
    public function show(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.view');

        return $this->ok('Cohort.', CohortPresenter::cohort($cohort, $request->user(), true));
    }

    /** PATCH cohorts/{cohort} */
    public function update(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.edit');
        $data = $request->validate($this->rules(false));
        $cohort = $this->cohorts->update($request->user(), $cohort, $data);

        return $this->ok('Cohort updated.', CohortPresenter::cohort($cohort, $request->user(), true));
    }

    /** POST cohorts/{cohort}/archive */
    public function archive(Request $request, $cohort)
    {
        $cohort = $this->cohorts->archive($request->user(), $this->cohort($request, $cohort, 'cohorts.edit'));

        return $this->ok('Cohort archived.', CohortPresenter::cohort($cohort, $request->user(), true));
    }

    /** DELETE cohorts/{cohort} */
    public function destroy(Request $request, $cohort)
    {
        $this->cohorts->delete($request->user(), $this->cohort($request, $cohort, 'cohorts.delete'));

        return $this->ok('Cohort deleted.');
    }

    private function rules(bool $creating): array
    {
        $sometimes = $creating ? [] : ['sometimes'];

        return [
            'program_id' => $creating ? ['required', 'integer'] : ['prohibited'],
            'name' => [...$sometimes, 'required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', 'string', 'in:'.implode(',', CohortService::EDITABLE_STATUSES)],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }
}
