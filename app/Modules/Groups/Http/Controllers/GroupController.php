<?php

namespace App\Modules\Groups\Http\Controllers;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupSettings;
use App\Modules\Groups\Services\ChannelSync;
use App\Modules\Groups\Services\GroupService;
use App\Modules\Groups\Support\Attachments;
use App\Modules\Groups\Support\GroupAccess;
use App\Modules\Groups\Support\GroupPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff managing the organization's groups (/api/v1/groups): list, create, change, archive, delete; members and
 * roles; the people who can be added; settings (retention, files, automatic channels); channel sync. Staff read a
 * group's messages only as its members (/api/v1/my/groups). Every record is looked up inside the person's
 * organization: another organization's group is "not found".
 */
class GroupController extends AccessController
{
    public function __construct(private GroupService $groups)
    {
    }

    /** GET groups?status=active|archived|all&kind=&program_id=&search=&page=&per_page= */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'messaging.view');
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'archived', 'all'])],
            'kind' => ['nullable', Rule::in(MessageGroup::KINDS)],
            'program_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();
        $query = MessageGroup::where('organization_id', $organizationId);
        $this->scope($query, $user, 'messaging.view');
        $status = $data['status'] ?? 'active';
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        $query->when($data['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->when($data['program_id'] ?? null, fn ($q, $id) => $q->where('program_id', (int) $id))
            ->when(trim((string) ($data['search'] ?? '')), fn ($q, $s) => $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $s).'%'));

        $perPage = (int) ($data['per_page'] ?? 25);
        $page = (int) ($data['page'] ?? 1);
        $total = (clone $query)->count();
        $groups = $query->orderByRaw('last_message_at IS NULL')->orderByDesc('last_message_at')->orderByDesc('id')
            ->skip(($page - 1) * $perPage)->take($perPage)->get();
        $memberOf = MessageGroupMember::whereIn('group_id', $groups->pluck('id'))->where('user_id', $user->id)->whereNull('left_at')->pluck('role', 'group_id');

        return $this->ok('Groups.', [
            'items' => $groups->map(fn (MessageGroup $g) => GroupPresenter::group($g) + [
                'my_role' => $memberOf[$g->id] ?? null,
                'can' => $this->can($user, $g),
            ])->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    /** POST groups */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'messaging.create');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'audience' => ['nullable', Rule::in(MessageGroup::AUDIENCES)],
            'posting' => ['nullable', Rule::in(MessageGroup::POSTING)],
            'program_id' => ['nullable', 'integer'],
            'member_ids' => ['nullable', 'array', 'max:'.(int) config('groups_module.max_group_size', 2000)],
            'member_ids.*' => ['integer'],
            'moderator_ids' => ['nullable', 'array', 'max:50'],
            'moderator_ids.*' => ['integer'],
        ]);
        if (trim($data['name']) === '') {
            throw new AccessRefused('Give the group a name.', 'invalid', 422, ['errors' => ['name' => ['Give the group a name.']]]);
        }
        $this->assertProgram($request, $organizationId, $data['program_id'] ?? null, 'messaging.create');

        $group = $this->groups->create($request->user(), $organizationId, $data, $data['member_ids'] ?? [], $data['moderator_ids'] ?? []);

        return $this->ok('Group created.', $this->detail($request->user(), $group), 201);
    }

    /** GET groups/{group} */
    public function show(Request $request, $group)
    {
        $group = $this->find($request, $group, 'messaging.view');

        return $this->ok('Group.', $this->detail($request->user(), $group));
    }

    /** PATCH groups/{group} */
    public function update(Request $request, $group)
    {
        $group = $this->find($request, $group, 'messaging.edit');
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'audience' => ['sometimes', 'required', Rule::in(MessageGroup::AUDIENCES)],
            'posting' => ['sometimes', 'required', Rule::in(MessageGroup::POSTING)],
            'program_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        if (array_key_exists('program_id', $data) && ! $group->isChannel()) {
            $this->assertProgram($request, (int) $group->organization_id, $data['program_id'], 'messaging.edit');
        }
        $this->groups->update($request->user(), $group, $data);

        return $this->ok('Saved.', $this->detail($request->user(), $group->fresh()));
    }

    /** POST groups/{group}/archive */
    public function archive(Request $request, $group)
    {
        $group = $this->find($request, $group, 'messaging.edit');

        return $this->ok('Archived.', $this->detail($request->user(), $this->groups->archive($request->user(), $group)));
    }

    /** POST groups/{group}/restore */
    public function restore(Request $request, $group)
    {
        $group = $this->find($request, $group, 'messaging.edit');

        return $this->ok('Restored.', $this->detail($request->user(), $this->groups->restore($request->user(), $group)));
    }

    /** DELETE groups/{group} */
    public function destroy(Request $request, $group)
    {
        $group = $this->find($request, $group, 'messaging.delete');
        $this->groups->delete($request->user(), $group);

        return $this->ok('Deleted.', ['id' => (int) $group->id]);
    }

    // ── Members ────────────────────────────────────────────────────────────────────────────────────────

    /** GET groups/{group}/members?include_left=1 */
    public function members(Request $request, $group)
    {
        $group = $this->find($request, $group, 'messaging.view');
        $rows = MessageGroupMember::where('group_id', $group->id)
            ->when(! $request->boolean('include_left'), fn ($q) => $q->whereNull('left_at'))
            ->orderByRaw("CASE role WHEN 'owner' THEN 0 WHEN 'moderator' THEN 1 ELSE 2 END")->orderBy('id')->get();
        $users = User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $this->ok('Members.', ['items' => $rows->map(fn ($r) => GroupPresenter::member($r, $users->get($r->user_id), true))->values()->all()]);
    }

    /** POST groups/{group}/members {user_ids, role} */
    public function addMembers(Request $request, $group)
    {
        $group = $this->findForMembers($request, $group);
        $data = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:'.(int) config('groups_module.max_group_size', 2000)],
            'user_ids.*' => ['integer'],
            'role' => ['nullable', Rule::in(['member', 'moderator'])],
        ]);
        $rows = $this->groups->addMembers($request->user(), $group, $data['user_ids'], $data['role'] ?? 'member');
        $users = User::whereIn('id', collect($rows)->pluck('user_id'))->get()->keyBy('id');

        return $this->ok('Members added.', ['items' => collect($rows)->map(fn ($r) => GroupPresenter::member($r, $users->get($r->user_id), true))->values()->all()], 201);
    }

    /** PATCH groups/{group}/members/{member} {role} */
    public function updateMember(Request $request, $group, $member)
    {
        $group = $this->findForMembers($request, $group);
        $row = $this->findMember($group, $member);
        $data = $request->validate(['role' => ['required', Rule::in(\App\Modules\Groups\Models\MessageGroupMember::ROLES)]]);
        $this->groups->changeRole($request->user(), $group, $row, $data['role']);

        return $this->ok('Saved.', GroupPresenter::member($row->fresh(), User::find($row->user_id), true));
    }

    /** DELETE groups/{group}/members/{member} */
    public function removeMember(Request $request, $group, $member)
    {
        $group = $this->findForMembers($request, $group);
        $row = $this->findMember($group, $member);
        if ($row->source !== 'manual') {
            throw new AccessRefused('This person is in the channel through their cohort. They leave it when they leave the cohort.', 'channel_locked', 422);
        }
        $this->groups->removeMember($request->user(), $group, $row);

        return $this->ok('Removed.', ['id' => (int) $row->id]);
    }

    /**
     * GET groups/people?type=staff|participant|coach|trainer&search=&group_id=
     * The people who can be added: connected to the organization, fitting the group's audience, not in it yet.
     */
    public function people(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'messaging.create', 'messaging.edit');
        $data = $request->validate([
            'type' => ['nullable', Rule::in(MessageGroupMember::TYPES)],
            'search' => ['nullable', 'string', 'max:120'],
            'group_id' => ['nullable', 'integer'],
            'audience' => ['nullable', Rule::in(MessageGroup::AUDIENCES)],
        ]);
        $group = isset($data['group_id']) ? $this->find($request, $data['group_id'], 'messaging.view') : null;
        $audience = $group?->audience ?? ($data['audience'] ?? 'mixed');
        $taken = $group ? MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->pluck('user_id')->map(fn ($id) => (int) $id)->all() : [];

        $types = $this->connectedPeople($organizationId);
        $ids = [];
        foreach ($types as $id => $type) {
            if (in_array($id, $taken, true) || ! GroupAccess::audienceTakes($audience, $type) || (isset($data['type']) && $data['type'] !== $type)) {
                continue;
            }
            $ids[] = $id;
        }
        $search = trim((string) ($data['search'] ?? ''));
        $users = User::whereIn('id', $ids ?: [0])
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $q->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                    ->orWhere('display_name', 'like', $like)->orWhere('email', 'like', $like));
            })
            ->orderBy('first_name')->limit(50)->get(['id', 'first_name', 'last_name', 'display_name', 'email', 'image']);

        return $this->ok('People.', ['items' => $users->map(fn (User $u) => [
            'id' => (int) $u->id,
            'name' => GroupAccess::personName($u),
            'email' => $u->email,
            'image' => $u->image,
            'type' => $types[(int) $u->id],
        ])->values()->all()]);
    }

    // ── Settings and channels ──────────────────────────────────────────────────────────────────────────

    /** GET groups/settings */
    public function settings(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'messaging.view');

        return $this->ok('Group settings.', $this->settingsPayload(MessageGroupSettings::for($organizationId)));
    }

    /** PATCH groups/settings */
    public function updateSettings(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'messaging.delete');
        $data = $request->validate([
            'retention_months' => ['sometimes', 'required', 'integer', 'min:'.(int) config('groups_module.retention.min', 6), 'max:'.(int) config('groups_module.retention.max', 60)],
            'auto_channels' => ['sometimes', 'required', 'boolean'],
            'max_file_mb' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.(int) config('groups_module.max_file_mb', 50)],
            'allowed_kinds' => ['sometimes', 'array'],
            'allowed_kinds.*' => [Rule::in(array_keys((array) config('groups_module.kinds')))],
        ]);
        $settings = $this->groups->updateSettings($request->user(), $organizationId, $data);

        return $this->ok('Saved.', $this->settingsPayload($settings));
    }

    /** POST groups/channels/sync: create and fill the program and cohort channels from cohort membership */
    public function syncChannels(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'messaging.create');
        $sync = app(ChannelSync::class);
        if (! MessageGroupSettings::for($organizationId)->auto_channels) {
            throw new AccessRefused('Automatic channels are switched off in the group settings.', 'auto_channels_off', 422);
        }
        if (! \App\Modules\Cohorts\Support\CohortDirectory::ready()) {
            throw new AccessRefused('Cohorts are not set up yet.', 'cohorts_unavailable', 422);
        }

        return $this->ok('Channels synced.', $sync->sync($organizationId, $request->user()));
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    private function find(Request $request, $id, string $permission): MessageGroup
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, $permission);
        $group = is_numeric($id) ? MessageGroup::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $group) {
            throw new AccessRefused('Group not found.', 'not_found', 404);
        }
        if (! GroupAccess::staffCan($request->user(), $permission, $group)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }

        return $group;
    }

    /** messaging.edit on the group, or a staff owner or moderator of it */
    private function findForMembers(Request $request, $id): MessageGroup
    {
        $organizationId = $this->organizationId($request);
        $group = is_numeric($id) ? MessageGroup::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $group) {
            throw new AccessRefused('Group not found.', 'not_found', 404);
        }
        $user = $request->user();
        if (GroupAccess::staffCan($user, 'messaging.edit', $group)) {
            return $group;
        }
        $row = GroupAccess::liveMembership($group, $user);
        if ($row && $row->member_type === 'staff' && $row->moderates()) {
            return $group;
        }
        throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => 'messaging.edit']);
    }

    private function findMember(MessageGroup $group, $member): MessageGroupMember
    {
        $row = is_numeric($member) ? MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->find((int) $member) : null;
        if (! $row) {
            throw new AccessRefused('Member not found in this group.', 'not_found', 404);
        }

        return $row;
    }

    private function assertProgram(Request $request, int $organizationId, $programId, string $permission): void
    {
        if ($programId === null || $programId === '') {
            return;
        }
        if (! GroupAccess::programBelongs((int) $programId, $organizationId)) {
            throw new AccessRefused('Program not found in your organization.', 'not_found', 404, ['errors' => ['program_id' => ['Program not found.']]]);
        }
        $ids = AccessEngine::programIds($request->user(), $permission);
        if ($ids !== null && ! in_array((int) $programId, $ids, true)) {
            throw new AccessRefused('You do not have permission to do this for that program.', 'forbidden', 403, ['permission' => $permission]);
        }
    }

    /** A list shows only the groups the person's scope reaches */
    private function scope($query, User $user, string $permission): void
    {
        $scope = AccessEngine::scopeOf($user, $permission);
        if ($scope['all']) {
            return;
        }
        $programIds = AccessEngine::programIds($user, $permission) ?? [];
        $query->where(function ($q) use ($programIds, $scope, $user) {
            $q->whereIn('program_id', $programIds ?: [0])
                ->orWhereIn('cohort_id', $scope['cohorts'] ?: [0]);
            if ($scope['own']) {
                $q->orWhere('created_by', $user->id);
            }
        });
    }

    private function can(User $user, MessageGroup $group): array
    {
        return [
            'edit' => GroupAccess::staffCan($user, 'messaging.edit', $group),
            'delete' => ! $group->isChannel() && GroupAccess::staffCan($user, 'messaging.delete', $group),
        ];
    }

    private function detail(User $user, MessageGroup $group): array
    {
        $row = MessageGroupMember::where('group_id', $group->id)->where('user_id', $user->id)->whereNull('left_at')->first();

        return GroupPresenter::group($group) + [
            'my_role' => $row?->role,
            'can' => $this->can($user, $group),
            'uploads_on' => Attachments::uploadsOn(),
        ];
    }

    private function settingsPayload(MessageGroupSettings $s): array
    {
        return [
            'retention_months' => (int) $s->retention_months,
            'retention' => ['min' => (int) config('groups_module.retention.min', 6), 'max' => (int) config('groups_module.retention.max', 60), 'default' => (int) config('groups_module.retention.default', 24)],
            'auto_channels' => (bool) $s->auto_channels,
            'max_file_mb' => $s->fileLimitMb(),
            'max_file_mb_cap' => (int) config('groups_module.max_file_mb', 50),
            'allowed_kinds' => $s->kinds(),
            'kinds' => array_keys((array) config('groups_module.kinds')),
            'uploads_on' => Attachments::uploadsOn(),
            'max_message_length' => (int) config('groups_module.max_message_length', 4000),
            'updated_at' => $s->updated_at?->toISOString(),
        ];
    }

    /** @return array<int,string> user id => how they are connected (staff first, as GroupAccess::connectionOf) */
    private function connectedPeople(int $organizationId): array
    {
        $programIds = GroupAccess::programIds($organizationId);
        $out = [];
        $trainers = DB::table('organization_providers')->where('organization_id', $organizationId)->pluck('user_id')->all();
        $coaches = array_merge(
            User::where('user_type_id', 6)->where('organization_id', $organizationId)->pluck('id')->all(),
            $programIds ? RoundReviewer::where('acceptance_status', 'accepted')->whereIn('round_id', ProgramRound::whereIn('program_id', $programIds)->select('id'))->pluck('user_id')->all() : []
        );
        // Cohort members are applicants of the organization's programs too (each joins with their application)
        $participants = $programIds ? ProgramApplication::whereIn('program_id', $programIds)->where('status', '!=', 'draft')->whereNotNull('user_id')->pluck('user_id')->all() : [];
        $staff = OrganizationUserRole::where('organization_id', $organizationId)->whereNotIn('status', ['revoked', 'declined'])->pluck('user_id')->all();
        $staff[] = Organization::whereKey($organizationId)->value('owner_user_id');

        foreach ([[$trainers, 'trainer'], [$coaches, 'coach'], [$participants, 'participant']] as [$ids, $type]) {
            foreach ($ids as $id) {
                $out[(int) $id] = $type;
            }
        }
        $staffUsers = User::whereIn('id', array_filter($staff) ?: [0])->get();
        foreach ($staffUsers as $u) {
            if (GroupAccess::isStaff($u, $organizationId)) {
                $out[(int) $u->id] = 'staff';
            } elseif (($out[(int) $u->id] ?? null) !== null && in_array((int) $u->user_type_id, [4, 5], true)) {
                unset($out[(int) $u->id]);
            }
        }
        // Another organization's staff never count as participants, coaches or trainers here
        $foreignStaff = User::whereIn('id', array_keys($out) ?: [0])->whereIn('user_type_id', [4, 5])->pluck('id')->all();
        foreach ($foreignStaff as $id) {
            if (($out[(int) $id] ?? null) !== 'staff') {
                unset($out[(int) $id]);
            }
        }

        return $out;
    }
}
