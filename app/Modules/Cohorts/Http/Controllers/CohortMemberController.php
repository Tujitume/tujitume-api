<?php

namespace App\Modules\Cohorts\Http\Controllers;

use App\Models\Programs\ProgramApplication;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Services\MembershipService;
use App\Modules\Cohorts\Support\CohortAccess;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Cohorts\Support\CohortPresenter;
use App\Support\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** A cohort's participants: list, export, who may join, add (one or many), remove with a reason, move. */
class CohortMemberController extends CohortsController
{
    private const EXPORT_LIMIT = 5000;

    public function __construct(private MembershipService $memberships)
    {
    }

    /** GET cohorts/{cohort}/members?status=active|left|all&search= */
    public function index(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.view');
        $data = $this->filters($request);
        $members = $this->members($cohort->id, $data)->with(['application', 'user'])->orderByDesc('joined_at')->orderByDesc('id')->limit(1000)->get();

        return $this->ok('Cohort members.', [
            'items' => $members->map(fn (CohortMember $m) => CohortPresenter::member($m))->all(),
            'stats' => CohortPresenter::stats($cohort),
        ]);
    }

    /** GET cohorts/{cohort}/export?status=&search=: every matching row, flat, for the app's Export button (audited) */
    public function export(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.export');
        $data = $this->filters($request);
        $query = $this->members($cohort->id, $data);
        $total = (clone $query)->count();
        $rows = $query->with(['application', 'user'])->orderByDesc('joined_at')->orderByDesc('id')->limit(self::EXPORT_LIMIT)->get()
            ->map(fn (CohortMember $m) => CohortPresenter::exportRow($m))->all();
        // Q-06: exports of personal data are audited (the count, never the rows)
        AccessAudit::log((int) $cohort->organization_id, $request->user(), 'cohort_exported', 'cohort', (int) $cohort->id, $cohort->name, [
            'rows' => ['old' => null, 'new' => count($rows)],
            'status' => ['old' => null, 'new' => $data['status'] ?? 'active'],
        ]);

        return $this->ok('Cohort export.', ['items' => $rows, 'truncated' => $total > self::EXPORT_LIMIT]);
    }

    /** GET cohorts/{cohort}/candidates?search=: the program's applications that may join (not in a cohort of the program yet) */
    public function candidates(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.edit');
        $search = $request->validate(['search' => ['nullable', 'string', 'max:120']])['search'] ?? null;
        $taken = CohortMember::where('program_id', $cohort->program_id)->whereNull('left_at')->whereHas('cohort')->select('application_id');
        $items = ProgramApplication::where('program_id', $cohort->program_id)->whereIn('status', CohortAccess::ELIGIBLE)
            ->whereNotIn('id', $taken)
            ->when($search, function (Builder $q, $search) {
                foreach (ListQuery::words($search) as $word) {
                    $like = '%'.ListQuery::escapeLike($word).'%';
                    $q->where(fn ($w) => $w->where('startup_name', 'like', $like)->orWhere('contact_person_name', 'like', $like));
                }
            })
            ->orderBy('startup_name')->limit(500)->get(['id', 'startup_name', 'contact_person_name', 'sector', 'status', 'funding_setup_status', 'user_id']);

        return $this->ok('Applications that can join.', ['items' => $items->map(fn (ProgramApplication $a) => [
            'id' => (int) $a->id,
            'business_name' => $a->startup_name,
            'contact_name' => $a->contact_person_name,
            'sector' => $a->sector,
            'status' => \App\Support\ApiContract::statusMeta('program_application', $a->status),
            'funding_setup_status' => \App\Support\ApiContract::statusMeta('funding_setup', $a->funding_setup_status ?: 'not_started'),
            'has_account' => (bool) $a->user_id,
        ])->all()]);
    }

    /** POST cohorts/{cohort}/members { application_ids: [..] }: one or many (bulk add) */
    public function store(Request $request, $cohort)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.edit');
        $data = $request->validate([
            'application_ids' => ['required', 'array', 'min:1', 'max:200'],
            'application_ids.*' => ['integer', 'distinct'],
        ]);
        $result = $this->memberships->add($request->user(), $cohort, $data['application_ids']);
        $added = array_map(fn (CohortMember $m) => CohortPresenter::member($m->load(['application', 'user'])), $result['added']);

        return $this->ok(count($added) === 1 ? 'Participant added.' : count($added).' participants added.', [
            'added' => $added,
            'skipped' => $result['skipped'],
            'stats' => CohortPresenter::stats($cohort),
        ], 201);
    }

    /** POST cohorts/{cohort}/members/{member}/remove { reason } */
    public function remove(Request $request, $cohort, $member)
    {
        $cohort = $this->cohort($request, $cohort, 'cohorts.edit');
        $member = $this->memberOf($cohort, $member);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];
        $member = $this->memberships->remove($request->user(), $cohort, $member, trim($reason));

        return $this->ok('Participant removed from the cohort.', CohortPresenter::member($member));
    }

    /** POST cohorts/{cohort}/members/{member}/move { to_cohort_id, reason? } */
    public function move(Request $request, $cohort, $member)
    {
        $from = $this->cohort($request, $cohort, 'cohorts.edit');
        $member = $this->memberOf($from, $member);
        $data = $request->validate([
            'to_cohort_id' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ]);
        $to = CohortDirectory::find($this->organizationId($request), $data['to_cohort_id']);
        if (! $to || ! AccessEngine::can($request->user(), 'cohorts.view', $to)) {
            throw new AccessRefused('Cohort not found.', 'not_found', 404, ['errors' => ['to_cohort_id' => ['Cohort not found.']]]);
        }
        if (! AccessEngine::can($request->user(), 'cohorts.edit', $to)) {
            throw new AccessRefused('You do not have permission to change that cohort.', 'forbidden', 403, ['permission' => 'cohorts.edit']);
        }
        $moved = $this->memberships->move($request->user(), $from, $member, $to->load('program'), isset($data['reason']) ? trim($data['reason']) : null);

        return $this->ok('Participant moved.', CohortPresenter::member($moved));
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'status' => ['nullable', 'string', 'in:active,left,all'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
    }

    private function members(int $cohortId, array $data): Builder
    {
        $status = $data['status'] ?? 'active';

        return CohortMember::query()->where('cohort_id', $cohortId)
            ->when($status === 'active', fn ($q) => $q->whereNull('left_at'))
            ->when($status === 'left', fn ($q) => $q->whereNotNull('left_at'))
            ->when($data['search'] ?? null, function (Builder $q, $search) {
                foreach (ListQuery::words($search) as $word) {
                    $like = '%'.ListQuery::escapeLike($word).'%';
                    $q->whereHas('application', fn ($a) => $a->where(fn ($w) => $w->where('startup_name', 'like', $like)->orWhere('contact_person_name', 'like', $like)));
                }
            });
    }
}
