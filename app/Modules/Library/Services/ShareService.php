<?php

namespace App\Modules\Library\Services;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Library\Jobs\NotifyLibraryAudience;
use App\Modules\Library\Models\LibraryAudience;
use App\Modules\Library\Models\LibraryChange;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Support\Audiences;
use App\Modules\Library\Support\Publication;
use Illuminate\Support\Facades\DB;

/**
 * Who an item is shared with: add audiences (to one item or many at once), take one away, or revoke one person's
 * access while the rest of their audience keeps it. Audited (library_shared, library_access_revoked); people newly
 * reached by a live item are told.
 */
class ShareService
{
    /**
     * Checks one audience against the organization: the cohort, program or role must be its own (else 404), a person
     * must be known to it (422). Returns [type, target_id].
     */
    public function normalize(int $organizationId, array $audience): array
    {
        $type = (string) ($audience['type'] ?? '');
        $target = isset($audience['target_id']) && $audience['target_id'] !== '' && $audience['target_id'] !== null ? $audience['target_id'] : null;
        if (! in_array($type, LibraryAudience::TYPES, true)) {
            throw new AccessRefused('Unknown audience.', 'invalid', 422, ['errors' => ['audiences' => ['Choose who this is for.']]]);
        }
        if ($target !== null && ! is_numeric($target)) {
            throw new AccessRefused('Unknown audience.', 'invalid', 422, ['errors' => ['audiences' => ['Choose who this is for.']]]);
        }
        $target = $target !== null ? (int) $target : null;
        if (in_array($type, LibraryAudience::NEEDS_TARGET, true) && ! $target) {
            throw new AccessRefused('Choose who this is for.', 'invalid', 422, ['errors' => ['audiences' => ['Choose the '.$type.'.']]]);
        }
        if (in_array($type, [LibraryAudience::ORGANIZATION, LibraryAudience::TRAINERS], true)) {
            $target = null;
        }

        switch ($type) {
            case LibraryAudience::COHORT:
                if (! CohortDirectory::find($organizationId, $target)) {
                    throw new AccessRefused('Cohort not found in your organization.', 'not_found', 404);
                }
                break;
            case LibraryAudience::PARTICIPANTS:
            case LibraryAudience::COACHES:
                if ($target !== null && ! Audiences::programBelongs($organizationId, $target)) {
                    throw new AccessRefused('Program not found in your organization.', 'not_found', 404);
                }
                break;
            case LibraryAudience::ROLE:
                $role = AccessRole::find($target);
                if (! $role || ($role->organization_id !== null && (int) $role->organization_id !== $organizationId)) {
                    throw new AccessRefused('Role not found in your organization.', 'not_found', 404);
                }
                break;
            case LibraryAudience::USER:
                if (! Audiences::knownTo($organizationId, $target)) {
                    throw new AccessRefused('You can share only with people who work with your organization.', 'unknown_person', 422, ['errors' => ['audiences' => ['This person does not work with your organization.']]]);
                }
                break;
        }

        return [$type, $target];
    }

    /**
     * @param list<array{0:string, 1:int|null}> $audiences already normalized
     * @return list<LibraryAudience> the audiences added now (an existing one is not added twice)
     */
    public function add(User $actor, LibraryItem $item, array $audiences): array
    {
        return $this->share($actor, $item, $audiences)['added'];
    }

    /**
     * Adds audiences. On a published item covered by an approval template (D-081) the new audiences wait for approval
     * and are added when it is approved: the change is returned instead.
     *
     * @param list<array{0:string, 1:int|null}> $audiences already normalized
     * @return array{added: list<LibraryAudience>, change: LibraryChange|null}
     */
    public function share(User $actor, LibraryItem $item, array $audiences): array
    {
        $this->assertCanShare($item);
        $changes = app(ChangeService::class);
        if ($changes->needsApproval($item)) {
            $new = $this->notYetShared($item, $audiences);
            if (! $new) {
                return ['added' => [], 'change' => null];
            }
            $change = $changes->submit($actor, $item, 'audiences', ['add' => array_map(fn ($a) => ['type' => $a[0], 'target_id' => $a[1]], $new)], null, [
                'audiences' => ['old' => null, 'new' => array_map(fn ($a) => $this->label($this->draft($item, $a)), $new)],
            ]);

            return ['added' => [], 'change' => $change];
        }

        return ['added' => $this->apply($actor, $item, $audiences, (int) $actor->id), 'change' => null];
    }

    /** Sharing waits while the item itself waits for approval, or while a change to a published item waits (D-081) */
    public function assertCanShare(LibraryItem $item): void
    {
        if ($item->status === 'pending_approval' && app(LibraryService::class)->heal($item)->status === 'pending_approval') {
            throw new AccessRefused('This item is waiting for approval. Add people once it is decided.', 'pending_approval', 422);
        }
        $changes = app(ChangeService::class);
        if ($changes->needsApproval($item)) {
            $changes->assertNone($item);
        }
    }

    /**
     * An approved audience change goes live (ChangeService): new audiences are added and told, people are given back
     * their access. Returns what changed, for the audit.
     *
     * @return array<string,array{old:mixed,new:mixed}>
     */
    public function applyChange(?User $approver, LibraryItem $item, array $payload, ?int $submitterId): array
    {
        $changes = [];
        $add = [];
        foreach ((array) ($payload['add'] ?? []) as $a) {
            $add[] = [(string) $a['type'], isset($a['target_id']) ? (int) $a['target_id'] : null];
        }
        if ($add) {
            $added = $this->apply($approver, $item, $add, $submitterId);
            if ($added) {
                $changes['audiences'] = ['old' => null, 'new' => array_map(fn (LibraryAudience $a) => $this->label($a), $added)];
            }
        }
        $restored = [];
        foreach ((array) ($payload['restore'] ?? []) as $userId) {
            $gone = LibraryAudience::where('library_item_id', $item->id)->where('type', LibraryAudience::USER)->where('target_id', (int) $userId)->where('effect', 'exclude')->delete();
            if ($gone) {
                $restored[] = $this->personName((int) $userId);
                AccessAudit::log((int) $item->organization_id, $approver, 'library_shared', 'library_item', (int) $item->id, $item->title, [
                    'person' => ['old' => null, 'new' => $this->personName((int) $userId)],
                    'effect' => ['old' => 'exclude', 'new' => null],
                ]);
            }
        }
        if ($restored) {
            $changes['restored'] = ['old' => null, 'new' => $restored];
        }

        return $changes;
    }

    /** @return list<LibraryAudience> */
    private function apply(?User $actor, LibraryItem $item, array $audiences, ?int $createdBy): array
    {
        $added = DB::transaction(function () use ($actor, $item, $audiences, $createdBy) {
            $added = [];
            foreach ($audiences as [$type, $target]) {
                if ($type === LibraryAudience::USER) {
                    // Sharing with someone whose access was revoked gives it back
                    LibraryAudience::where('library_item_id', $item->id)->where('type', LibraryAudience::USER)->where('target_id', $target)->where('effect', 'exclude')->delete();
                }
                $exists = LibraryAudience::where('library_item_id', $item->id)->where('type', $type)->where('effect', 'include')
                    ->when($target === null, fn ($q) => $q->whereNull('target_id'), fn ($q) => $q->where('target_id', $target))->exists();
                if ($exists) {
                    continue;
                }
                $added[] = LibraryAudience::create([
                    'library_item_id' => $item->id, 'organization_id' => $item->organization_id,
                    'type' => $type, 'target_id' => $target, 'effect' => 'include', 'created_by' => $createdBy,
                ]);
            }
            if ($added) {
                AccessAudit::log((int) $item->organization_id, $actor, 'library_shared', 'library_item', (int) $item->id, $item->title, [
                    'audiences' => ['old' => null, 'new' => array_map(fn (LibraryAudience $a) => $this->label($a), $added)],
                ]);
            }

            return $added;
        });

        if ($added && $item->fresh()?->isLive()) {
            $ids = [];
            foreach ($added as $audience) {
                $ids = array_merge($ids, Audiences::members($audience));
            }
            if ($ids) {
                NotifyLibraryAudience::dispatch((int) $item->id, array_values(array_unique($ids)), $createdBy ?? $actor?->id)->afterCommit();
            }
        }

        return $added;
    }

    /** @return list<array{0:string, 1:int|null}> the audiences the item does not have yet (or a revoked person) */
    private function notYetShared(LibraryItem $item, array $audiences): array
    {
        $new = [];
        foreach ($audiences as [$type, $target]) {
            $exists = LibraryAudience::where('library_item_id', $item->id)->where('type', $type)->where('effect', 'include')
                ->when($target === null, fn ($q) => $q->whereNull('target_id'), fn ($q) => $q->where('target_id', $target))->exists();
            $key = $type.':'.($target ?? '*');
            if (! $exists && ! isset($new[$key])) {
                $new[$key] = [$type, $target];
            }
        }

        return array_values($new);
    }

    private function draft(LibraryItem $item, array $audience): LibraryAudience
    {
        return new LibraryAudience(['organization_id' => $item->organization_id, 'type' => $audience[0], 'target_id' => $audience[1], 'effect' => 'include']);
    }

    /** @return LibraryChange|null the change waiting for approval when giving a person back their access must wait (D-081) */
    public function remove(User $actor, LibraryItem $item, LibraryAudience $audience): ?LibraryChange
    {
        if ($audience->isExclude()) {
            return $this->restorePerson($actor, $item, $audience);
        }
        $label = $this->label($audience);
        $audience->delete();
        AccessAudit::log((int) $item->organization_id, $actor, 'library_access_revoked', 'library_item', (int) $item->id, $item->title, [
            'audience' => ['old' => $label, 'new' => null],
            'effect' => ['old' => $audience->effect, 'new' => null],
        ]);
        $this->changed($item);

        return null;
    }

    /**
     * Removing a revocation gives the person their access back. It widens the audience: not while the item waits for
     * approval, and on a published item covered by an approval template it waits for approval itself (D-081).
     */
    private function restorePerson(User $actor, LibraryItem $item, LibraryAudience $exclude): ?LibraryChange
    {
        if ($item->status === 'pending_approval' && app(LibraryService::class)->heal($item)->status === 'pending_approval') {
            throw new AccessRefused('This item is waiting for approval. Give access back once it is decided.', 'pending_approval', 422);
        }
        $changes = app(ChangeService::class);
        if ($changes->needsApproval($item)) {
            $changes->assertNone($item);

            return $changes->submit($actor, $item, 'audiences', ['restore' => [(int) $exclude->target_id]], null, [
                'person' => ['old' => null, 'new' => $this->personName((int) $exclude->target_id)],
                'effect' => ['old' => 'exclude', 'new' => null],
            ]);
        }
        $exclude->delete();
        AccessAudit::log((int) $item->organization_id, $actor, 'library_shared', 'library_item', (int) $item->id, $item->title, [
            'person' => ['old' => null, 'new' => $this->personName((int) $exclude->target_id)],
            'effect' => ['old' => 'exclude', 'new' => null],
        ]);

        return null;
    }

    /** Taking access away is always allowed; an approval that covered the old audience is void */
    private function changed(LibraryItem $item): void
    {
        if ($item->status === 'pending_approval') {
            Publication::subjectChanged($item);
            app(LibraryService::class)->heal($item->fresh());
        }
    }

    /** One person loses access to the item, whatever audience gave it to them */
    public function revokePerson(User $actor, LibraryItem $item, int $userId): LibraryAudience
    {
        $row = DB::transaction(function () use ($actor, $item, $userId) {
            LibraryAudience::where('library_item_id', $item->id)->where('type', LibraryAudience::USER)->where('target_id', $userId)->where('effect', 'include')->delete();
            $row = LibraryAudience::firstOrCreate(
                ['library_item_id' => $item->id, 'type' => LibraryAudience::USER, 'target_id' => $userId, 'effect' => 'exclude'],
                ['organization_id' => $item->organization_id, 'created_by' => $actor->id]
            );
            AccessAudit::log((int) $item->organization_id, $actor, 'library_access_revoked', 'library_item', (int) $item->id, $item->title, [
                'person' => ['old' => $this->personName($userId), 'new' => null],
                'user_id' => ['old' => $userId, 'new' => null],
            ]);

            return $row;
        });
        $this->changed($item);

        return $row;
    }

    // ── Labels ─────────────────────────────────────────────────────────────────────────────────────────

    /** The audience's target name (cohort, program, role, person), or null for the whole organization / every program */
    public function targetName(LibraryAudience $audience): ?string
    {
        $target = $audience->target_id ? (int) $audience->target_id : null;
        if (! $target) {
            return null;
        }

        switch ($audience->type) {
            case LibraryAudience::COHORT:
                return CohortDirectory::find((int) $audience->organization_id, $target)?->name;
            case LibraryAudience::PARTICIPANTS:
            case LibraryAudience::COACHES:
            case LibraryAudience::TRAINERS:
                return Program::whereKey($target)->value('program_title');
            case LibraryAudience::ROLE:
                return AccessRole::withTrashed()->whereKey($target)->value('name');
            case LibraryAudience::USER:
                return $this->personName($target);
        }

        return null;
    }

    public function label(LibraryAudience $audience): string
    {
        $name = $this->targetName($audience);

        return $audience->type.($name !== null ? ': '.$name : ($audience->target_id ? ': #'.$audience->target_id : ''));
    }

    public function personName(int $userId): string
    {
        $user = User::find($userId);
        if (! $user) {
            return '#'.$userId;
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: '#'.$userId);
    }
}
