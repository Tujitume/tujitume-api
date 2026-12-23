<?php

namespace App\Modules\Library\Http\Controllers;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Services\ShareService;
use App\Modules\Library\Support\Audiences;
use App\Modules\Library\Support\LibraryAccess;
use App\Modules\Library\Support\Payloads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Who items are shared with: the audience picker, an item's audiences, sharing many items at once, revoking access. */
class ShareController extends LibraryController
{
    public function __construct(private ShareService $share)
    {
    }

    /** GET library/audience-options?type=cohort|participants|coaches|role|user&q= */
    public function options(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.assign');
        $data = $request->validate([
            'type' => ['required', Rule::in(LibraryAudience::TYPES)],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $q = trim((string) ($data['q'] ?? ''));
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';

        switch ($data['type']) {
            case LibraryAudience::COHORT:
                $items = CohortDirectory::ready()
                    ? \App\Modules\Cohorts\Models\Cohort::where('organization_id', $organizationId)->when($q !== '', fn ($x) => $x->where('name', 'like', $like))
                        ->orderBy('name')->limit(50)->get()->map(fn ($c) => [
                            'id' => (int) $c->id, 'name' => $c->name, 'sub' => Program::whereKey($c->program_id)->value('program_title'),
                        ])->values()->all()
                    : [];
                break;
            case LibraryAudience::PARTICIPANTS:
            case LibraryAudience::COACHES:
                $items = Program::whereIn('id', Audiences::programIdsOf($organizationId))->when($q !== '', fn ($x) => $x->where('program_title', 'like', $like))
                    ->orderBy('program_title')->limit(50)->get(['id', 'program_title'])
                    ->map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->program_title, 'sub' => null])->values()->all();
                break;
            case LibraryAudience::ROLE:
                $items = AccessRole::where(fn ($x) => $x->whereNull('organization_id')->orWhere('organization_id', $organizationId))
                    ->when($q !== '', fn ($x) => $x->where('name', 'like', $like))->orderByDesc('is_system')->orderBy('name')->limit(50)->get()
                    ->map(fn (AccessRole $r) => ['id' => (int) $r->id, 'name' => $r->name, 'sub' => $r->is_system ? 'system' : 'custom'])->values()->all();
                break;
            case LibraryAudience::USER:
                $items = $this->people($organizationId, $q, $like);
                break;
            default:
                $items = [];
        }

        return $this->ok('Audience options.', ['items' => $items]);
    }

    /** People who work with the organization, by name: staff, applicants and participants, coaches, trainers, providers */
    private function people(int $organizationId, string $q, string $like): array
    {
        if (strlen($q) < 2) {
            return [];
        }
        $programs = Audiences::programIdsOf($organizationId) ?: [0];
        $ids = collect(Audiences::staffIds($organizationId))
            ->merge(DB::table('program_applications')->whereIn('program_id', $programs)->where('status', '!=', 'draft')->whereNotNull('user_id')->pluck('user_id'))
            ->merge(DB::table('round_reviewers as rr')->join('program_rounds as r', 'r.id', '=', 'rr.round_id')->whereIn('r.program_id', $programs)->pluck('rr.user_id'))
            ->merge(DB::table('organization_providers')->where('organization_id', $organizationId)->pluck('user_id'))
            ->merge(Audiences::trainerIds($organizationId))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        $staff = Audiences::staffIds($organizationId);

        return User::whereIn('id', $ids)->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
            ->orWhere('display_name', 'like', $like)->orWhere('email', 'like', $like))
            ->orderBy('first_name')->limit(20)->get()
            ->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => trim(($u->first_name ?? '').' '.($u->last_name ?? '')) ?: ($u->display_name ?: null),
                'sub' => in_array((int) $u->id, $staff, true) ? 'staff' : match ((int) $u->user_type_id) { 1 => 'participant', 3 => 'provider', 6 => 'coach', default => null },
            ])->values()->all();
    }

    /** GET library/items/{item}/audiences */
    public function index(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.view');
        $item = $this->findItem($organizationId, $item, 'library.view');
        $rows = LibraryAudience::where('library_item_id', $item->id)->orderBy('effect')->orderBy('id')->get();
        $reach = Audiences::reach($item);

        return $this->ok('Audiences.', [
            'items' => $rows->map(fn (LibraryAudience $a) => Payloads::audience($a, $this->share,
                $a->isExclude() ? null : count(array_intersect(Audiences::members($a), $reach))))->values()->all(),
            'people' => count($reach),
        ]);
    }

    /** POST library/items/{item}/audiences { audiences: [{type, target_id?}] } */
    public function store(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.assign');
        $item = $this->findItem($organizationId, $item, 'library.assign');
        $audiences = $this->validated($request, $organizationId);
        ['added' => $added, 'change' => $change] = $this->share->share($request->user(), $item, $audiences);
        if ($change && $change->status === 'pending_approval') {
            return $this->ok('Sent for approval. They get access once it is approved.', ['added' => [], 'pending_change' => Payloads::change($change)], 202);
        }

        return $this->ok($added || $change ? 'Shared.' : 'Already shared with them.', [
            'added' => array_map(fn (LibraryAudience $a) => Payloads::audience($a, $this->share), $added),
        ], $added || $change ? 201 : 200);
    }

    /** POST library/items/share { item_ids: [], audiences: [] }: many items with the same people at once */
    public function bulk(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.assign');
        $data = $request->validate([
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => ['integer'],
        ]);
        $audiences = $this->validated($request, $organizationId);
        $items = [];
        foreach (array_unique(array_map('intval', $data['item_ids'])) as $id) {
            $items[] = $this->findItem($organizationId, $id, 'library.assign'); // all or nothing: one item not found or not allowed stops it
        }
        foreach ($items as $item) {
            $this->share->assertCanShare($item); // all or nothing: an item waiting for an approval stops it before any change
        }
        $results = [];
        foreach ($items as $item) {
            ['added' => $added, 'change' => $change] = $this->share->share($request->user(), $item, $audiences);
            $results[] = ['item_id' => (int) $item->id, 'added' => count($added), 'pending_approval' => $change !== null && $change->status === 'pending_approval'];
        }

        return $this->ok('Shared.', ['items' => $results]);
    }

    /** DELETE library/items/{item}/audiences/{audience} */
    public function destroy(Request $request, $item, $audience)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.assign');
        $item = $this->findItem($organizationId, $item, 'library.assign');
        $row = is_numeric($audience) ? LibraryAudience::where('library_item_id', $item->id)->find((int) $audience) : null;
        if (! $row) {
            throw new AccessRefused('Audience not found.', 'not_found', 404);
        }
        $change = $this->share->remove($request->user(), $item, $row);
        if ($change && $change->status === 'pending_approval') {
            return $this->ok('Sent for approval. They get access back once it is approved.', ['id' => (int) $row->id, 'pending_change' => Payloads::change($change)], 202);
        }

        return $this->ok($row->isExclude() ? 'Access given back.' : 'Access removed.', ['id' => (int) $row->id]);
    }

    /** POST library/items/{item}/revoke { user_id }: this person loses access, whatever audience gave it */
    public function revoke(Request $request, $item)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'library.assign');
        $item = $this->findItem($organizationId, $item, 'library.assign');
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        if (! Audiences::knownTo($organizationId, (int) $data['user_id']) && ! in_array((int) $data['user_id'], Audiences::reach($item), true)) {
            throw new AccessRefused('Person not found.', 'not_found', 404);
        }
        $row = $this->share->revokePerson($request->user(), $item, (int) $data['user_id']);

        return $this->ok('Access revoked.', Payloads::audience($row, $this->share));
    }

    /** @return list<array{0:string,1:?int}> */
    private function validated(Request $request, int $organizationId): array
    {
        $data = $request->validate([
            'audiences' => ['required', 'array', 'min:1', 'max:50'],
            'audiences.*.type' => ['required', Rule::in(LibraryAudience::TYPES)],
            'audiences.*.target_id' => ['nullable', 'integer'],
        ]);

        return array_map(fn ($a) => $this->share->normalize($organizationId, $a), $data['audiences']);
    }
}
