<?php

namespace App\Modules\Groups\Http\Controllers;

use App\Http\Resources\ApiResponseResource;
use App\Models\Auth\User;
use App\Modules\Access\AccessRefused;
use App\Modules\Groups\Events\GroupActivity;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupAttachment;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupMessage;
use App\Modules\Groups\Services\GroupService;
use App\Modules\Groups\Services\MessageService;
use App\Modules\Groups\Support\Attachments;
use App\Modules\Groups\Support\GroupAccess;
use App\Modules\Groups\Support\GroupPresenter;
use App\Modules\SecureFiles\SecureFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;

/**
 * The groups a person is a member of (/api/v1/my/groups): participants, coaches, external trainers and staff alike.
 * Every action checks live membership (GroupAccess::liveMembership): a group the person is not in, or no longer in,
 * is "not found", whatever organization it belongs to.
 */
class MyGroupController extends Controller
{
    private const PAGE = 30;

    public function __construct(private MessageService $messages, private GroupService $groups)
    {
    }

    /** GET my/groups?status=active|archived|all */
    public function index(Request $request)
    {
        $user = $request->user();
        $status = in_array($request->query('status'), ['active', 'archived', 'all'], true) ? $request->query('status') : 'all';
        $items = [];
        foreach ($this->liveRows($user) as [$group, $row]) {
            if ($status !== 'all' && $group->status !== $status) {
                continue;
            }
            $items[] = GroupPresenter::forMember($group, $row, $user);
        }
        usort($items, fn ($a, $b) => strcmp((string) ($b['last_message_at'] ?? $b['created_at']), (string) ($a['last_message_at'] ?? $a['created_at'])));

        return $this->ok('Your groups.', [
            'items' => $items,
            'unread_total' => array_sum(array_map(fn ($i) => $i['my']['muted'] ? 0 : $i['my']['unread_count'], $items)),
        ]);
    }

    /** GET my/groups/search?q= : messages in every group the person is in */
    public function search(Request $request)
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $user = $request->user();
        $groups = collect($this->liveRows($user))->mapWithKeys(fn ($pair) => [$pair[0]->id => $pair[0]]);
        if ($groups->isEmpty()) {
            return $this->ok('Results.', ['items' => []]);
        }
        $hits = MessageGroupMessage::whereIn('group_id', $groups->keys())->whereNull('removed_at')
            ->where('body', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], trim($data['q'])).'%')
            ->orderByDesc('id')->limit(50)->get();
        $out = [];
        foreach (GroupPresenter::messages($hits, $user, collect()) as $payload) {
            $group = $groups->get($payload['group_id']);
            $out[] = $payload + ['group' => ['id' => (int) $group->id, 'name' => $group->name, 'kind' => $group->kind]];
        }

        return $this->ok('Results.', ['items' => $out]);
    }

    /** GET my/groups/{group}: the group, my membership, the members, the pinned messages */
    public function show(Request $request, $group)
    {
        [$group, $row] = $this->membership($request, $group);
        $user = $request->user();
        $members = $this->openMembers($group);
        $users = User::whereIn('id', $members->pluck('user_id'))->get()->keyBy('id');
        $pinned = MessageGroupMessage::where('group_id', $group->id)->whereNotNull('pinned_at')->whereNull('removed_at')->orderByDesc('pinned_at')->get();

        return $this->ok('Group.', GroupPresenter::forMember($group, $row, $user) + [
            'members' => $members->map(fn ($m) => GroupPresenter::member($m, $users->get($m->user_id)))->values()->all(),
            'pinned' => GroupPresenter::messages($pinned, $user, $members),
            'uploads_on' => Attachments::uploadsOn(),
            'max_message_length' => (int) config('groups_module.max_message_length', 4000),
        ]);
    }

    /** GET my/groups/{group}/messages?before=&after=&q=&limit= : top-level messages, newest first */
    public function messages(Request $request, $group)
    {
        [$group] = $this->membership($request, $group);
        $data = $request->validate([
            'before' => ['nullable', 'integer'], 'after' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $limit = (int) ($data['limit'] ?? self::PAGE);
        $query = MessageGroupMessage::where('group_id', $group->id)->whereNull('parent_id')
            ->when($data['before'] ?? null, fn ($q, $id) => $q->where('id', '<', (int) $id))
            ->when($data['after'] ?? null, fn ($q, $id) => $q->where('id', '>', (int) $id))
            ->when(trim((string) ($data['q'] ?? '')) !== '', fn ($q) => $q->whereNull('removed_at')
                ->where('body', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], trim($data['q'])).'%'));
        $rows = $query->orderByDesc('id')->limit($limit + 1)->get();

        return $this->ok('Messages.', [
            'items' => GroupPresenter::messages($rows->take($limit), $request->user(), $this->openMembers($group)),
            'has_more' => $rows->count() > $limit,
        ]);
    }

    /** GET my/groups/{group}/messages/{message}/thread : the message and its replies, oldest first */
    public function thread(Request $request, $group, $message)
    {
        [$group] = $this->membership($request, $group);
        $root = $this->findMessage($group, $message);
        if ($root->parent_id) {
            $root = $this->findMessage($group, $root->parent_id);
        }
        $replies = MessageGroupMessage::where('group_id', $group->id)->where('parent_id', $root->id)->orderBy('id')->limit(500)->get();
        $members = $this->openMembers($group);

        return $this->ok('Thread.', [
            'message' => GroupPresenter::messages(collect([$root]), $request->user(), $members)[0],
            'replies' => GroupPresenter::messages($replies, $request->user(), $members),
        ]);
    }

    /** GET my/groups/{group}/messages/{message}/reads : who read it (its author and moderators) */
    public function reads(Request $request, $group, $message)
    {
        [$group, $row] = $this->membership($request, $group);
        $message = $this->findMessage($group, $message);
        $user = $request->user();
        if ((int) $message->user_id !== (int) $user->id && ! GroupAccess::moderates($group, $user, $row)) {
            throw new AccessRefused('Only the author and moderators see who read a message.', 'forbidden', 403);
        }
        $members = $this->openMembers($group)->filter(fn ($m) => (int) $m->user_id !== (int) $message->user_id);
        $users = User::whereIn('id', $members->pluck('user_id'))->get()->keyBy('id');
        $read = $members->filter(fn ($m) => (int) $m->last_read_message_id >= (int) $message->id);

        return $this->ok('Read receipts.', [
            'read' => $read->map(fn ($m) => ['id' => (int) $m->user_id, 'name' => GroupAccess::personName($users->get($m->user_id)), 'read_at' => $m->last_read_at?->toISOString()])->values()->all(),
            'not_read_count' => $members->count() - $read->count(),
        ]);
    }

    /** POST my/groups/{group}/messages {body, parent_id, mentions[], attachment_ids[]} */
    public function post(Request $request, $group)
    {
        [$group, $row] = $this->membership($request, $group);
        $max = (int) config('groups_module.max_message_length', 4000);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:'.$max],
            'parent_id' => ['nullable', 'integer'],
            'mentions' => ['nullable', 'array', 'max:50'],
            'mentions.*' => ['integer'],
            'attachment_ids' => ['nullable', 'array', 'max:'.(int) config('groups_module.max_attachments', 10)],
            'attachment_ids.*' => ['integer'],
        ]);
        $message = $this->messages->post($request->user(), $group, $row, $data['body'] ?? null, $data['parent_id'] ?? null, $data['mentions'] ?? [], $data['attachment_ids'] ?? []);

        return $this->ok('Sent.', GroupPresenter::messages(collect([$message->fresh()]), $request->user(), $this->openMembers($group))[0], 201);
    }

    /** PATCH my/groups/{group}/messages/{message} {body} */
    public function edit(Request $request, $group, $message)
    {
        [$group] = $this->membership($request, $group);
        $message = $this->findMessage($group, $message);
        $data = $request->validate(['body' => ['present', 'nullable', 'string', 'max:'.(int) config('groups_module.max_message_length', 4000)]]);
        $message = $this->messages->edit($request->user(), $group, $message, (string) ($data['body'] ?? ''));

        return $this->ok('Saved.', GroupPresenter::messages(collect([$message->fresh()]), $request->user(), $this->openMembers($group))[0]);
    }

    /** DELETE my/groups/{group}/messages/{message} : the author, or a moderator */
    public function remove(Request $request, $group, $message)
    {
        [$group, $row] = $this->membership($request, $group);
        $message = $this->messages->remove($request->user(), $group, $row, $this->findMessage($group, $message));

        return $this->ok('Message removed.', GroupPresenter::messages(collect([$message->fresh()]), $request->user(), $this->openMembers($group))[0]);
    }

    /** POST my/groups/{group}/messages/{message}/pin */
    public function pin(Request $request, $group, $message)
    {
        return $this->pinned($request, $group, $message, true);
    }

    /** DELETE my/groups/{group}/messages/{message}/pin */
    public function unpin(Request $request, $group, $message)
    {
        return $this->pinned($request, $group, $message, false);
    }

    /** POST my/groups/{group}/read {message_id} : read up to this message (default: everything) */
    public function read(Request $request, $group)
    {
        [$group, $row] = $this->membership($request, $group);
        $data = $request->validate(['message_id' => ['nullable', 'integer']]);
        $row = $this->messages->markRead($request->user(), $group, $row, $data['message_id'] ?? null);

        return $this->ok('Read.', ['last_read_message_id' => $row->last_read_message_id ? (int) $row->last_read_message_id : null]);
    }

    /** POST my/groups/{group}/typing : nothing is stored */
    public function typing(Request $request, $group)
    {
        [$group, $row] = $this->membership($request, $group);
        $user = $request->user();
        if (! $group->isArchived() && (! $group->announcementOnly() || GroupAccess::moderates($group, $user, $row))) {
            GroupActivity::send((int) $group->id, 'typing', null, null, (int) $user->id, GroupAccess::personName($user));
        }

        return $this->ok('Ok.', ['ok' => true]);
    }

    /** PATCH my/groups/{group}/membership {muted, hours} : mute (hours: 8, 24, 168; none = until unmuted) */
    public function membershipUpdate(Request $request, $group)
    {
        [$group, $row] = $this->membership($request, $group);
        $data = $request->validate(['muted' => ['required', 'boolean'], 'hours' => ['nullable', 'integer', 'in:1,8,24,168']]);
        $row->update(['muted_until' => $data['muted'] ? (isset($data['hours']) ? now()->addHours((int) $data['hours']) : now()->addYears(100)) : null]);

        return $this->ok('Saved.', GroupPresenter::forMember($group, $row->fresh(), $request->user()));
    }

    /** POST my/groups/{group}/leave : private groups only (channels follow cohort membership; mute them instead) */
    public function leave(Request $request, $group)
    {
        [$group, $row] = $this->membership($request, $group);
        if ($group->kind !== 'private' || $row->source !== 'manual') {
            throw new AccessRefused('You are in this channel through your cohort or program. You can mute it instead.', 'channel_locked', 422);
        }
        $this->groups->removeMember($request->user(), $group, $row, 'left', false);

        return $this->ok('You left the group.', ['id' => (int) $group->id]);
    }

    /** GET my/groups/{group}/files?kind= : the files shared in the group */
    public function files(Request $request, $group)
    {
        [$group] = $this->membership($request, $group);
        $kind = in_array($request->query('kind'), MessageGroupAttachment::KINDS, true) ? $request->query('kind') : null;
        $rows = MessageGroupAttachment::where('group_id', $group->id)->whereNotNull('message_id')
            ->whereIn('message_id', MessageGroupMessage::where('group_id', $group->id)->whereNull('removed_at')->select('id'))
            ->when($kind, fn ($q) => $q->where('kind', $kind))->orderByDesc('id')->limit(200)->get();

        return $this->ok('Files.', ['items' => $rows->map(fn ($a) => Attachments::payload(Attachments::refresh($a)))->values()->all()]);
    }

    /** POST my/groups/{group}/attachments (multipart: file) : into quarantine; send it with the next message */
    public function upload(Request $request, $group)
    {
        [$group, $row] = $this->membership($request, $group);
        $this->messages->assertCanPost($group, $request->user(), $row);
        if (! Attachments::uploadsOn()) {
            throw new AccessRefused('File uploads are switched off until virus scanning is set up. You can still send text and links.', 'uploads_off', 422, ['errors' => ['file' => ['File uploads are switched off.']]]);
        }
        $request->validate(['file' => ['required', 'file']]);
        $attachment = Attachments::store($request->file('file'), $group, $request->user());

        return $this->ok('File received. It is checked for viruses before anyone can open it.', Attachments::payload($attachment), 201);
    }

    /** GET my/groups/{group}/attachments/{attachment}?inline=1 : the file itself, when clean */
    public function download(Request $request, $group, $attachment)
    {
        [$group] = $this->membership($request, $group);
        $a = is_numeric($attachment) ? MessageGroupAttachment::where('group_id', $group->id)->find((int) $attachment) : null;
        $sentAndVisible = $a && ($a->message_id
            ? MessageGroupMessage::whereKey($a->message_id)->whereNull('removed_at')->exists()
            : (int) $a->uploaded_by === (int) $request->user()->id);
        if (! $sentAndVisible) {
            throw new AccessRefused('File not found.', 'not_found', 404);
        }
        $stored = Attachments::storedFile(Attachments::refresh($a));
        if (! $stored) {
            throw new AccessRefused('File not found.', 'not_found', 404);
        }

        return SecureFiles::download($stored, $a->name, $request->boolean('inline'));
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    private function pinned(Request $request, $group, $message, bool $pin)
    {
        [$group, $row] = $this->membership($request, $group);
        $message = $this->messages->pin($request->user(), $group, $row, $this->findMessage($group, $message), $pin);

        return $this->ok($pin ? 'Pinned.' : 'Unpinned.', GroupPresenter::messages(collect([$message->fresh()]), $request->user(), $this->openMembers($group))[0]);
    }

    /** @return array{0:MessageGroup, 1:MessageGroupMember} or 404 */
    private function membership(Request $request, $id): array
    {
        $group = is_numeric($id) ? MessageGroup::find((int) $id) : null;
        $row = $group ? GroupAccess::liveMembership($group, $request->user()) : null;
        if (! $row) {
            throw new AccessRefused('Group not found.', 'not_found', 404);
        }

        return [$group, $row];
    }

    private function findMessage(MessageGroup $group, $id): MessageGroupMessage
    {
        $message = is_numeric($id) ? MessageGroupMessage::where('group_id', $group->id)->find((int) $id) : null;
        if (! $message) {
            throw new AccessRefused('Message not found.', 'not_found', 404);
        }

        return $message;
    }

    /** @return Collection<int,MessageGroupMember> */
    private function openMembers(MessageGroup $group): Collection
    {
        $rows = MessageGroupMember::where('group_id', $group->id)->whereNull('left_at')->get();
        $users = User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $rows->filter(fn ($r) => ($u = $users->get($r->user_id)) && GroupAccess::rowIsLive($r, $group, $u))->values();
    }

    /** @return list<array{0:MessageGroup, 1:MessageGroupMember}> the person's live groups */
    private function liveRows(User $user): array
    {
        $rows = MessageGroupMember::where('user_id', $user->id)->whereNull('left_at')->get();
        $groups = MessageGroup::whereIn('id', $rows->pluck('group_id'))->get()->keyBy('id');
        $on = [];
        $out = [];
        foreach ($rows as $row) {
            $group = $groups->get($row->group_id);
            if (! $group) {
                continue;
            }
            $org = (int) $group->organization_id;
            $on[$org] ??= \App\Modules\Access\Modules::on('groups', $org);
            if ($on[$org] && GroupAccess::rowIsLive($row, $group, $user)) {
                $out[] = [$group, $row];
            }
        }

        return $out;
    }

    private function ok(string $message, $data = null, int $status = 200): JsonResponse
    {
        return ApiResponseResource::success($message, $data, $status);
    }
}
