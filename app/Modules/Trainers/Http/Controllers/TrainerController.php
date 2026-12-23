<?php

namespace App\Modules\Trainers\Http\Controllers;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Organizations\OrganizationProvider;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerAssignment;
use App\Modules\Trainers\Models\TrainerDeliverable;
use App\Modules\Trainers\Models\TrainerRating;
use App\Modules\Trainers\Services\TrainerPerformance;
use App\Modules\Trainers\Services\TrainerService;
use App\Modules\Trainers\Support\TrainerPayload;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The organization's trainers: list (internal / external filter, status, topic, program, search), profile, add a
 * team member or a linked provider, invite an external trainer by email, edit, remove, export.
 */
class TrainerController extends TrainersBaseController
{
    public function __construct(private TrainerService $service)
    {
    }

    /** GET trainers?kind=&status=&topic=&program_id=&q=&page=&per_page= */
    public function index(Request $request)
    {
        $this->need($request, 'providers.view');
        $filters = $request->validate([
            'kind' => ['nullable', Rule::in(Trainer::KINDS)],
            'status' => ['nullable', Rule::in(Trainer::STATUSES)],
            'topic' => ['nullable', 'string', 'max:80'],
            'program_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $base = $this->scoped($request, 'providers.view');
        $query = $this->filtered(clone $base, $filters);

        $perPage = (int) ($filters['per_page'] ?? 25);
        $page = (int) ($filters['page'] ?? 1);
        $total = (clone $query)->count();
        $trainers = $query->with(['user', 'topics'])->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'invited' THEN 1 WHEN 'inactive' THEN 2 ELSE 3 END")
            ->orderByDesc('id')->skip(($page - 1) * $perPage)->take($perPage)->get();

        return $this->ok('Trainers.', [
            'items' => $this->listItems($trainers),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'stats' => [
                'total' => (clone $base)->count(),
                'internal' => (clone $base)->where('kind', 'internal')->count(),
                'external' => (clone $base)->where('kind', 'external')->count(),
                'active' => (clone $base)->where('status', 'active')->count(),
                'invited' => (clone $base)->where('status', 'invited')->count(),
            ],
            'topics' => \App\Modules\Trainers\Models\TrainerTopic::whereIn('trainer_id', (clone $base)->select('id'))
                ->distinct()->orderBy('name')->pluck('name')->take(200)->values()->all(),
        ]);
    }

    private function filtered($query, array $filters)
    {
        return $query
            ->when($filters['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['topic'] ?? null, fn ($q, $topic) => $q->whereHas('topics', fn ($t) => $t->whereRaw('LOWER(name) = ?', [Str::lower(trim($topic))])))
            ->when($filters['program_id'] ?? null, fn ($q, $programId) => $q->whereHas('assignments', fn ($a) => $a->where('program_id', (int) $programId)))
            ->when($filters['q'] ?? null, function ($q, $search) {
                $like = '%'.Str::lower(trim($search)).'%';
                $q->where(function ($w) use ($like) {
                    $w->whereRaw('LOWER(COALESCE(invite_email, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(invite_name, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(headline, \'\')) LIKE ?', [$like])
                        ->orWhereHas('user', fn ($u) => $u->where(fn ($n) => $n->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like])));
                });
            });
    }

    private function listItems($trainers): array
    {
        $ids = $trainers->pluck('id')->all();
        $assignments = TrainerAssignment::whereIn('trainer_id', $ids)->get();
        $titles = Program::whereIn('id', $assignments->pluck('program_id')->unique())->pluck('program_title', 'id');
        $ratings = TrainerRating::whereIn('trainer_id', $ids)->selectRaw('trainer_id, count(*) as c, avg(rating) as a')->groupBy('trainer_id')->get()->keyBy('trainer_id');
        $open = TrainerDeliverable::whereIn('trainer_id', $ids)->whereIn('status', ['pending', 'returned', 'submitted'])
            ->selectRaw('trainer_id, count(*) as c')->groupBy('trainer_id')->pluck('c', 'trainer_id');
        $min = TrainerPerformance::minGroup();

        return $trainers->map(function (Trainer $t) use ($assignments, $titles, $ratings, $open, $min) {
            $mine = $assignments->where('trainer_id', $t->id);
            $rating = $ratings[$t->id] ?? null;
            $count = $rating ? (int) $rating->c : 0;

            return TrainerPayload::trainer($t) + [
                'programs' => $mine->pluck('program_id')->unique()->map(fn ($id) => ['id' => (int) $id, 'title' => $titles[$id] ?? null])->values()->all(),
                'assignments_count' => $mine->count(),
                'open_deliverables' => (int) ($open[$t->id] ?? 0),
                'rating_count' => $count,
                'average_rating' => $count >= $min ? round((float) $rating->a, 2) : null,
            ];
        })->values()->all();
    }

    /** GET trainers/{trainer} */
    public function show(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.view');
        $user = $request->user();
        $assignments = $trainer->assignments()->orderByDesc('id')->get();

        return $this->ok('Trainer.', TrainerPayload::trainer($trainer) + [
            'roles' => TrainerPayload::roles($trainer),
            'assignments' => $assignments->map(fn ($a) => TrainerPayload::assignment($a))->values()->all(),
            'availability' => TrainerPayload::availability($trainer),
            'can' => [
                'edit' => AccessEngine::can($user, 'providers.edit', $trainer),
                'delete' => AccessEngine::can($user, 'providers.delete', $trainer),
                'assign' => AccessEngine::can($user, 'providers.assign', $trainer),
                'invite' => AccessEngine::can($user, 'providers.invite', $trainer),
                'contracts' => AccessEngine::can($user, 'providers.edit', $trainer),
            ],
        ]);
    }

    /** GET trainers/candidates?kind=internal|external: people who can be added (not trainers yet) */
    public function candidates(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'providers.create');
        $data = $request->validate(['kind' => ['required', Rule::in(Trainer::KINDS)], 'q' => ['nullable', 'string', 'max:120']]);
        $taken = Trainer::where('organization_id', $organizationId)->whereNotNull('user_id')->whereIn('status', ['active', 'inactive', 'invited'])->pluck('user_id')->all();

        if ($data['kind'] === 'internal') {
            $ids = OrganizationUserRole::where('organization_id', $organizationId)->where('status', 'active')->pluck('user_id')->all();
            $ids[] = (int) Organization::whereKey($organizationId)->value('owner_user_id');
        } else {
            $ids = OrganizationProvider::available() ? OrganizationProvider::where('organization_id', $organizationId)->pluck('user_id')->all() : [];
        }
        $people = User::whereIn('id', array_diff(array_unique(array_map('intval', $ids)), array_map('intval', $taken)))
            ->when($data['kind'] === 'external', fn ($q) => $q->where('user_type_id', TrainerService::SERVICE_PROVIDER))
            ->when($data['q'] ?? null, function ($q, $search) {
                $like = '%'.Str::lower(trim($search)).'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(first_name) LIKE ?', [$like])->orWhereRaw('LOWER(last_name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like]));
            })
            ->orderBy('first_name')->limit(100)->get();

        return $this->ok('Candidates.', ['items' => $people->map(fn (User $u) => [
            'id' => (int) $u->id, 'name' => self::personName($u), 'email' => $u->email, 'image' => $u->image,
        ])->values()->all()]);
    }

    /** POST trainers { kind, user_id, headline, bio, timezone, expertise[], topics[] } */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'providers.create');
        $data = $request->validate(['kind' => ['required', Rule::in(Trainer::KINDS)], 'user_id' => ['required', 'integer']] + self::profileRules());
        $profile = array_intersect_key($data, array_flip(['headline', 'bio', 'timezone', 'expertise', 'topics']));
        $trainer = $data['kind'] === 'internal'
            ? $this->service->addInternal($request->user(), $organizationId, (int) $data['user_id'], $profile)
            : $this->service->addExternal($request->user(), $organizationId, (int) $data['user_id'], $profile);

        return $this->ok('Trainer added.', TrainerPayload::trainer($trainer), 201);
    }

    /** POST trainers/invite { email, name, headline, bio, timezone, expertise[], topics[] } */
    public function invite(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'providers.invite');
        $data = $request->validate(['email' => ['required', 'email', 'max:191'], 'name' => ['nullable', 'string', 'max:160']] + self::profileRules());
        [$trainer] = $this->service->invite($request->user(), $organizationId, $data['email'], $data['name'] ?? null,
            array_intersect_key($data, array_flip(['headline', 'bio', 'timezone', 'expertise', 'topics'])));

        return $this->ok('Invitation sent.', TrainerPayload::trainer($trainer), 201);
    }

    /** POST trainers/{trainer}/resend-invite */
    public function resendInvite(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.invite');

        return $this->ok('Invitation sent again.', TrainerPayload::trainer($this->service->resend($request->user(), $trainer)));
    }

    /** PATCH trainers/{trainer} { headline, bio, timezone, expertise[], topics[], status: active|inactive } */
    public function update(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.edit');
        $data = $request->validate(self::profileRules() + ['status' => ['sometimes', Rule::in(['active', 'inactive'])]]);

        return $this->ok('Saved.', TrainerPayload::trainer($this->service->update($request->user(), $trainer, $data)));
    }

    /** DELETE trainers/{trainer}: the record is kept for history, the account is untouched */
    public function destroy(Request $request, $trainer)
    {
        $trainer = $this->trainer($request, $trainer, 'providers.delete');
        $this->service->remove($request->user(), $trainer);

        return $this->ok('Trainer removed.', ['id' => (int) $trainer->id]);
    }

    /** GET trainers/export (CSV of the list with the same filters; no contract amounts) */
    public function export(Request $request): StreamedResponse
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'providers.export');
        $filters = $request->validate([
            'kind' => ['nullable', Rule::in(Trainer::KINDS)], 'status' => ['nullable', Rule::in(Trainer::STATUSES)],
            'topic' => ['nullable', 'string', 'max:80'], 'program_id' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:120'],
        ]);
        $trainers = $this->filtered($this->scoped($request, 'providers.export'), $filters)->with(['user', 'topics'])->orderBy('id')->limit(5000)->get();
        $rows = $this->listItems($trainers);
        AccessAudit::log($organizationId, $request->user(), 'trainers_exported', 'trainer', null, 'Trainers', ['rows' => ['old' => null, 'new' => count($rows)]]);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Name', 'Email', 'Kind', 'Status', 'Headline', 'Expertise', 'Topics', 'Programs', 'Open deliverables', 'Ratings', 'Average rating']);
            foreach ($rows as $r) {
                fputcsv($out, array_map([self::class, 'cell'], [
                    $r['name'], $r['email'], $r['kind'], $r['status'], $r['headline'], implode('; ', $r['expertise']), implode('; ', $r['topics']),
                    implode('; ', array_filter(array_column($r['programs'], 'title'))), $r['open_deliverables'], $r['rating_count'], $r['average_rating'],
                ]));
            }
            fclose($out);
        }, 'trainers-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** A spreadsheet never runs a cell as a formula */
    private static function cell($value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@'], true) ? "'".$value : $value;
    }
}
