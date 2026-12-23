<?php

namespace App\Modules\Library\Services;

use App\Models\Auth\User;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Library\Models\LibraryChange;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\Library\Support\LibraryNotifier;
use App\Modules\Library\Support\Publication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Approval of changes to a published item (D-081). While an approval template covers library.publish for the item, a
 * change to its material content (its title or FAQ text, a new file or link, a new audience or a person given back
 * their access) is saved as a pending change and submitted through the Approvals module; the live item keeps serving
 * the old content. Approved: the change goes live (LibraryPublishHandler). Rejected, returned or withdrawn: the live
 * content stays and the change is marked so. Without a template a change goes live at once. Both steps are audited
 * (library_change_submitted, library_change_decided). Taking access away never waits (D-080).
 */
class ChangeService
{
    /** Item statuses whose content its audience sees, or will see on its date */
    public const GUARDED = ['published', 'scheduled'];

    /** A material change to this item goes live only after an approval */
    public function needsApproval(LibraryItem $item): bool
    {
        return in_array($item->status, self::GUARDED, true) && Publication::requires($item);
    }

    /** The change waiting for approval, or null (a change whose request closed without a decision is settled first) */
    public function pending(LibraryItem $item): ?LibraryChange
    {
        $change = LibraryChange::where('library_item_id', $item->id)->where('status', LibraryChange::PENDING)->orderByDesc('id')->first();

        return $change && ! $this->heal($change) ? $change : null;
    }

    /** One change waits per item: the next material change waits until it is decided or withdrawn */
    public function assertNone(LibraryItem $item): void
    {
        if ($this->pending($item)) {
            throw new AccessRefused('A change to this item is waiting for approval. Make the next change once it is decided, or withdraw it.', 'change_pending', 422);
        }
    }

    /**
     * Saves the change and submits it (inside the caller's transaction: nothing is kept if the submit fails). An approval
     * that needs no one (the submitter may bypass it) applies it at once, inside submit().
     *
     * @param  array<string,array{old:mixed,new:mixed}>  $audit  what changes, for the audit (never a file's contents or FAQ text)
     */
    public function submit(User $actor, LibraryItem $item, string $kind, array $payload, ?LibraryVersion $version, array $audit): LibraryChange
    {
        return DB::transaction(function () use ($actor, $item, $kind, $payload, $version, $audit) {
            $change = LibraryChange::create([
                'organization_id' => $item->organization_id,
                'program_id' => $item->program_id,
                'library_item_id' => $item->id,
                'kind' => $kind,
                'payload' => $payload,
                'library_version_id' => $version?->id,
                'status' => LibraryChange::PENDING,
                'created_by' => $actor->id,
            ]);
            AccessAudit::log((int) $item->organization_id, $actor, 'library_change_submitted', 'library_item', (int) $item->id, $item->title, $audit + [
                'change' => ['old' => null, 'new' => $kind],
                'approval' => ['old' => null, 'new' => 'pending'],
            ]);
            $request = Publication::submitChange($actor, $change, $item);
            LibraryChange::whereKey($change->id)->update(['approval_request_id' => $request->id]);

            return $change->fresh();
        });
    }

    /** The approvers approved: the change goes live (each change once) */
    public function approved(LibraryChange $change, ?User $approver): void
    {
        $item = LibraryItem::find($change->library_item_id);
        if (! $item) {
            $this->close($change, 'cancelled', $approver, null);

            return;
        }
        $applied = DB::transaction(function () use ($change, $item, $approver) {
            $moved = LibraryChange::whereKey($change->id)->where('status', LibraryChange::PENDING)
                ->update(['status' => 'approved', 'decided_by' => $approver?->id, 'decided_at' => now(), 'updated_at' => now()]);
            if (! $moved) {
                return null; // decided twice, or withdrawn meanwhile
            }

            return match ($change->kind) {
                'content' => $this->applyContent($change, $item, $approver),
                'version' => $this->applyVersion($change, $item),
                'audiences' => app(ShareService::class)->applyChange($approver, $item, (array) $change->payload, $change->created_by ? (int) $change->created_by : null),
                default => [],
            };
        });
        if ($applied === null) {
            return;
        }
        AccessAudit::log((int) $item->organization_id, $approver, 'library_change_decided', 'library_item', (int) $item->id, $item->fresh()->title, $applied + [
            'change' => ['old' => null, 'new' => $change->kind],
            'approval' => ['old' => 'pending', 'new' => 'approved'],
        ]);
        // An approval of the item itself that is still open saw the old content
        Publication::subjectChanged($item->fresh());
    }

    /** Rejected or returned: the live content stays; the change and its version are marked so and the submitter is told */
    public function sentBack(LibraryChange $change, ?User $decider, string $outcome, ?string $reason): void
    {
        if (! $this->close($change, $outcome, $decider, $reason)) {
            return;
        }
        $item = LibraryItem::find($change->library_item_id);
        if ($item) {
            LibraryNotifier::changeDecided($item, $change->created_by ? (int) $change->created_by : null, $decider?->id, $outcome, $reason);
        }
        if ($outcome === 'returned') {
            // A returned change is not sent again: the next change is a new one, so the request does not stay open
            Publication::close($change->approval_request_id, 'The library change was sent back; a new change replaces it.');
        }
    }

    /** The person who made the change takes it back before it is decided */
    public function withdraw(User $actor, LibraryItem $item): LibraryChange
    {
        $change = $this->pending($item);
        if (! $change) {
            throw new AccessRefused('No change to this item is waiting for approval.', 'not_found', 404);
        }
        if ((int) $change->created_by !== (int) $actor->id) {
            throw new AccessRefused('Only the person who made the change can withdraw it.', 'not_submitter', 403);
        }
        $this->close($change, 'cancelled', $actor, null);
        Publication::close($change->approval_request_id, 'Withdrawn in the library.');

        return $change->fresh();
    }

    /** The new file of a waiting change is infected or could not be checked: the change cannot go live */
    public function blocked(LibraryVersion $version): void
    {
        $change = LibraryChange::where('library_version_id', $version->id)->where('status', LibraryChange::PENDING)->first();
        if ($change && $this->close($change, 'cancelled', null, 'The new file did not pass its virus check.')) {
            Publication::close($change->approval_request_id, 'The new file did not pass its virus check.');
        }
    }

    /** The item was deleted: its waiting change is withdrawn */
    public function itemDeleted(User $actor, LibraryItem $item): void
    {
        foreach (LibraryChange::where('library_item_id', $item->id)->where('status', LibraryChange::PENDING)->get() as $change) {
            if ($this->close($change, 'cancelled', $actor, null)) {
                Publication::close($change->approval_request_id, 'The library item was deleted.');
            }
        }
    }

    /** How a version of a waiting change moves once its file is clean: approved already → ready, else it keeps waiting */
    public function statusOnClean(LibraryVersion $version): string
    {
        $change = LibraryChange::where('library_version_id', $version->id)->orderByDesc('id')->first();

        return $change && $change->isPending() ? 'pending_approval' : 'ready';
    }

    /**
     * A change still marked as waiting whose request is no longer open is settled (withdrawn or voided in the Approvals
     * module, or decided while its callback failed), so an item never stays stuck. Returns true when it was settled.
     */
    public function heal(LibraryChange $change): bool
    {
        if (! $change->isPending()) {
            return true;
        }
        if (! Publication::gateReady()) {
            return $this->close($change, 'cancelled', null, null);
        }
        $request = Publication::request($change->approval_request_id);
        if (! $request) {
            // Submitted inside a transaction that is still running (the request id is set at its end)
            return $change->approval_request_id ? $this->close($change, 'cancelled', null, null) : false;
        }

        return match ($request->status) {
            'pending' => false,
            'approved' => $request->action_status === 'done' ? $this->close($change, 'cancelled', null, null) : false,
            'rejected' => $this->close($change, 'rejected', null, null),
            'returned' => $this->sentBackLater($change),
            default => $this->close($change, 'cancelled', null, null), // cancelled, voided
        };
    }

    private function sentBackLater(LibraryChange $change): bool
    {
        $this->close($change, 'returned', null, null);
        Publication::close($change->approval_request_id, 'The library change was sent back; a new change replaces it.');

        return true;
    }

    /** Marks a waiting change (and its version) as decided, once; audited. False when it was no longer waiting. */
    private function close(LibraryChange $change, string $status, ?User $by, ?string $reason): bool
    {
        $moved = LibraryChange::whereKey($change->id)->where('status', LibraryChange::PENDING)->update([
            'status' => $status, 'decided_by' => $by?->id, 'decided_at' => now(), 'updated_at' => now(),
            'review_note' => $reason ? Str::limit($reason, 1000, '') : null,
        ]);
        if (! $moved) {
            return false;
        }
        if ($change->library_version_id) {
            LibraryVersion::whereKey($change->library_version_id)->whereIn('status', ['pending_scan', 'pending_approval'])
                ->update(['status' => $status, 'updated_at' => now()]);
        }
        $item = LibraryItem::withTrashed()->find($change->library_item_id);
        if ($item) {
            AccessAudit::log((int) $item->organization_id, $by, 'library_change_decided', 'library_item', (int) $item->id, $item->title, array_filter([
                'change' => ['old' => null, 'new' => $change->kind],
                'version' => $change->library_version_id ? ['old' => null, 'new' => (int) LibraryVersion::whereKey($change->library_version_id)->value('number')] : null,
                'approval' => ['old' => 'pending', 'new' => $status],
                'reason' => $reason ? ['old' => null, 'new' => Str::limit($reason, 500)] : null,
            ]));
        }
        $change->setRawAttributes(LibraryChange::find($change->id)->getAttributes(), true);

        return true;
    }

    /** @return array<string,array{old:mixed,new:mixed}> */
    private function applyContent(LibraryChange $change, LibraryItem $item, ?User $approver): array
    {
        $payload = (array) $change->payload;
        $changes = [];
        $fill = ['updated_by' => $change->created_by ?? $approver?->id];
        if (array_key_exists('title', $payload) && $payload['title'] !== $item->title) {
            $changes['title'] = ['old' => $item->title, 'new' => $payload['title']];
            $fill['title'] = $payload['title'];
        }
        if (array_key_exists('body', $payload) && $item->type === 'faq' && $payload['body'] !== $item->body) {
            $changes['body'] = ['old' => '(text)', 'new' => '(text changed)']; // the text itself is not copied into the audit
            $fill['body'] = $payload['body'];
        }
        $item->forceFill($fill)->save();

        return $changes;
    }

    /** @return array<string,array{old:mixed,new:mixed}> */
    private function applyVersion(LibraryChange $change, LibraryItem $item): array
    {
        $version = $change->library_version_id ? LibraryVersion::find($change->library_version_id) : null;
        if (! $version) {
            return [];
        }
        $changes = ['version' => ['old' => null, 'new' => (int) $version->number]];
        if (! empty($change->payload['ask_again']) && $item->requires_acknowledgement) {
            $changes['ack_from_version'] = ['old' => (int) $item->ack_from_version, 'new' => (int) $version->number];
            $item->forceFill(['ack_from_version' => $version->number])->save();
        }
        if ($version->status === 'pending_approval') {
            LibraryVersion::whereKey($version->id)->update(['status' => 'ready', 'updated_at' => now()]);
            $changes['status'] = ['old' => 'pending_approval', 'new' => 'ready'];
            $changes += $this->makeCurrent($item, $version);
        } elseif ($version->status === 'pending_scan') {
            $changes['status'] = ['old' => 'pending_scan', 'new' => 'pending_scan']; // it becomes current once its file is clean
        }

        return $changes;
    }

    /** @return array<string,array{old:mixed,new:mixed}> */
    public function makeCurrent(LibraryItem $item, LibraryVersion $version): array
    {
        $current = $item->current_version_id ? LibraryVersion::find($item->current_version_id) : null;
        if ($current && $current->number >= $version->number) {
            return [];
        }
        $item->forceFill(['current_version_id' => $version->id])->save();

        return ['current_version_id' => ['old' => $current?->id, 'new' => (int) $version->id]];
    }
}
