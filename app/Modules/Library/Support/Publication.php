<?php

namespace App\Modules\Library\Support;

use App\Models\Auth\User;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryChange;
use App\Modules\Library\Models\LibraryItem;

/**
 * Approval before publication, through the Approvals module (Phase 2) when it is installed: if the organization has
 * an approval template for library.publish (for the item's program), publishing submits a request and
 * Approvals\LibraryPublishHandler publishes on approval. Without the Approvals module, publishing is direct.
 */
final class Publication
{
    public const PERMISSION = 'library.publish';

    private const GATE = 'App\\Modules\\Approvals\\ApprovalGate';

    public static function gateReady(): bool
    {
        return class_exists(self::GATE);
    }

    public static function requires(LibraryItem $item): bool
    {
        if (! self::gateReady()) {
            return false;
        }

        return (bool) call_user_func([self::GATE, 'requires'], (int) $item->organization_id, self::PERMISSION,
            $item->program_id ? (int) $item->program_id : null, self::context($item));
    }

    /** @return \App\Modules\Approvals\Models\ApprovalRequest|null */
    public static function submit(User $submitter, LibraryItem $item)
    {
        return call_user_func([self::GATE, 'submit'], $submitter, self::PERMISSION, $item, self::context($item), [
            'publish_at' => $item->publish_at?->toJSON(),
            'expires_at' => $item->expires_at?->toJSON(),
        ]);
    }

    /**
     * A change to a published item's material content waits for approval (D-081): the change is the subject, so the
     * item's own publish approval and its changes never block each other.
     *
     * @return \App\Modules\Approvals\Models\ApprovalRequest
     */
    public static function submitChange(User $submitter, LibraryChange $change, LibraryItem $item)
    {
        return call_user_func([self::GATE, 'submit'], $submitter, self::PERMISSION, $change, self::context($item), ['change' => $change->kind]);
    }

    /** @return \App\Modules\Approvals\Models\ApprovalRequest|null */
    public static function request(?int $id)
    {
        return $id && self::gateReady() ? \App\Modules\Approvals\Models\ApprovalRequest::find($id) : null;
    }

    /**
     * Closes an open request whose change no longer stands (withdrawn, its file blocked, its item deleted, or sent back):
     * withdrawn in its submitter's name, so only approvers still waiting are told. Never throws.
     */
    public static function close(?int $requestId, string $reason): void
    {
        $request = self::request($requestId);
        if (! $request || ! $request->isOpen()) {
            return;
        }
        try {
            $engine = app('App\\Modules\\Approvals\\Services\\Engine');
            $submitter = $request->submitter;
            $submitter ? $engine->cancel($submitter, $request, $reason) : $engine->void($request, $reason);
        } catch (\Throwable $e) {
            \App\Service\Misc\ErrorLogService::report($e, ['library_approval_close' => $requestId]);
        }
    }

    /** The open request (waiting for approvers, or returned for changes) of the item, or null */
    public static function openFor(LibraryItem $item)
    {
        return self::gateReady() ? call_user_func([self::GATE, 'openFor'], $item) : null;
    }

    /** The item changed: an open approval whose material fields changed is void at once */
    public static function subjectChanged(LibraryItem $item): void
    {
        if (self::gateReady()) {
            try {
                call_user_func([self::GATE, 'subjectChanged'], $item);
            } catch (\Throwable $e) {
                \App\Service\Misc\ErrorLogService::report($e, ['library_approval_void' => $item->id]);
            }
        }
    }

    /** A request returned for changes goes back to its approvers (only its submitter may do this) */
    public static function resubmit(User $submitter, $request, LibraryItem $item)
    {
        return app('App\\Modules\\Approvals\\Services\\Engine')->resubmit($submitter, $request, [
            'publish_at' => $item->publish_at?->toJSON(),
            'expires_at' => $item->expires_at?->toJSON(),
        ]);
    }

    /** What an approval template's conditions may look at */
    public static function context(LibraryItem $item): array
    {
        return [
            'type' => $item->type,
            'required_reading' => (bool) $item->required_reading,
            'audiences' => LibraryAudience::where('library_item_id', $item->id)->where('effect', 'include')->pluck('type')->unique()->values()->all(),
        ];
    }

    public static function register(): void
    {
        if (self::gateReady() && interface_exists('App\\Modules\\Approvals\\Contracts\\ApprovalHandler')) {
            call_user_func([self::GATE, 'handler'], self::PERMISSION, \App\Modules\Library\Approvals\LibraryPublishHandler::class);
        }
    }
}
