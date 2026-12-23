<?php

namespace App\Modules\Library\Approvals;

use App\Modules\Approvals\Contracts\ApprovalHandler;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryChange;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Models\LibraryVersion;
use App\Modules\Library\Services\ChangeService;
use App\Modules\Library\Services\LibraryService;
use Illuminate\Database\Eloquent\Model;

/**
 * Approval before publication (Approvals module, permission library.publish). Approved: the item is published (or
 * scheduled for its date). Rejected or returned: it goes back to draft with the reason, and the submitter is told.
 * The same permission covers a change to a published item (D-081; the subject is then a LibraryChange): approved, the
 * change goes live; rejected or returned, the live content stays and the change is marked so (ChangeService).
 */
class LibraryPublishHandler implements ApprovalHandler
{
    public function approved(ApprovalRequest $request): void
    {
        $change = $this->change($request);
        if ($change) {
            app(ChangeService::class)->approved($change, $this->decider($request));

            return;
        }
        $item = $this->item($request);
        if ($item) {
            app(LibraryService::class)->approvalApproved($item, $this->decider($request));
        }
    }

    public function rejected(ApprovalRequest $request): void
    {
        $this->sentBack($request, 'rejected');
    }

    public function returned(ApprovalRequest $request): void
    {
        $this->sentBack($request, 'returned');
    }

    public function label(Model $subject): string
    {
        if ($subject instanceof LibraryChange) {
            $title = LibraryItem::withTrashed()->whereKey($subject->library_item_id)->value('title');
            $what = match ($subject->kind) {
                'content' => 'new title or text',
                'version' => 'new version '.(int) LibraryVersion::whereKey($subject->library_version_id)->value('number'),
                default => 'new audience',
            };

            return 'Library change: '.$title.' ('.$what.')';
        }

        return $subject instanceof LibraryItem ? 'Library: '.$subject->title : 'Library item';
    }

    /** What the approvers approved: editing any of it voids the approval */
    public function snapshot(Model $subject): array
    {
        if ($subject instanceof LibraryChange) {
            // A change is never edited: withdrawn or blocked, it is no longer waiting
            return [
                'item' => (int) $subject->library_item_id,
                'kind' => $subject->kind,
                'payload' => md5((string) json_encode($subject->payload)),
                'version' => $subject->library_version_id ? (int) $subject->library_version_id : null,
                'status' => $subject->status,
            ];
        }
        if (! $subject instanceof LibraryItem) {
            return [];
        }

        return [
            'title' => $subject->title,
            'type' => $subject->type,
            'description' => $subject->description,
            'body' => $subject->body !== null ? md5((string) $subject->body) : null,
            'current_version_id' => $subject->current_version_id ? (int) $subject->current_version_id : null,
            'allow_download' => (bool) $subject->allow_download,
            'audiences' => LibraryAudience::where('library_item_id', $subject->id)->orderBy('type')->orderBy('target_id')
                ->get(['type', 'target_id', 'effect'])->map(fn ($a) => $a->effect.':'.$a->type.':'.($a->target_id ?? '*'))->values()->all(),
        ];
    }

    private function sentBack(ApprovalRequest $request, string $outcome): void
    {
        $change = $this->change($request);
        if ($change) {
            $last = $request->decisions()->get()->last();
            app(ChangeService::class)->sentBack($change, $this->decider($request), $outcome, $last->comment ?? null);

            return;
        }
        $item = $this->item($request);
        if (! $item) {
            return;
        }
        $last = $request->decisions()->get()->last();
        app(LibraryService::class)->approvalSentBack($item, $this->decider($request), $outcome, $last->comment ?? null, $request->submitted_by ? (int) $request->submitted_by : null);
    }

    private function change(ApprovalRequest $request): ?LibraryChange
    {
        $subject = $request->subject();

        return $subject instanceof LibraryChange ? $subject : null;
    }

    private function item(ApprovalRequest $request): ?LibraryItem
    {
        $subject = $request->subject();

        return $subject instanceof LibraryItem ? $subject : null;
    }

    private function decider(ApprovalRequest $request): ?\App\Models\Auth\User
    {
        $last = $request->decisions()->get()->last();

        return $last ? \App\Models\Auth\User::find($last->user_id) : null;
    }
}
