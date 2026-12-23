<?php

namespace App\Modules\Trainers\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Organizations\OrganizationProvider;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerTopic;
use App\Modules\Trainers\Support\TrainerNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Trainer records: add an internal trainer (a team member), add an external trainer (a service provider already in
 * the organization's provider list) or invite one by email, accept or decline the invitation, edit the profile,
 * remove. A trainer record never gives access (D-017).
 */
class TrainerService
{
    public const SERVICE_PROVIDER = 3;

    public const PROFILE_FIELDS = ['headline', 'bio', 'timezone'];

    /** Internal trainer: an active team member of the organization, or its owner */
    public function addInternal(User $actor, int $organizationId, int $userId, array $profile): Trainer
    {
        $owner = (int) Organization::whereKey($organizationId)->value('owner_user_id') === $userId;
        $member = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')->exists();
        if (! $owner && ! $member) {
            throw self::invalid('user_id', 'Choose an active member of your team.', 'not_a_member');
        }

        return $this->create($actor, $organizationId, 'internal', $userId, $profile);
    }

    /** External trainer: a service provider account already in the organization's provider list */
    public function addExternal(User $actor, int $organizationId, int $userId, array $profile): Trainer
    {
        $provider = User::find($userId);
        if (! $provider || (int) $provider->user_type_id !== self::SERVICE_PROVIDER || ! OrganizationProvider::has($organizationId, $userId)) {
            throw self::invalid('user_id', 'Choose a service provider from your provider list, or invite them by email.', 'not_a_provider');
        }

        return $this->create($actor, $organizationId, 'external', $userId, $profile);
    }

    private function create(User $actor, int $organizationId, string $kind, int $userId, array $profile): Trainer
    {
        $trainer = DB::transaction(function () use ($actor, $organizationId, $kind, $userId, $profile) {
            $existing = Trainer::withTrashed()->where('organization_id', $organizationId)->where('user_id', $userId)->lockForUpdate()->first();
            if ($existing && ! $existing->trashed() && $existing->status !== 'declined') {
                throw self::invalid('user_id', 'This person is already one of your trainers.', 'already_trainer');
            }
            $old = $existing ? ($existing->trashed() ? 'removed' : $existing->status) : null;
            $trainer = $existing ?? new Trainer(['organization_id' => $organizationId, 'user_id' => $userId]);
            if ($existing?->trashed()) {
                $trainer->restore();
            }
            $trainer->fill([
                'kind' => $kind,
                'status' => 'active',
                'accepted_at' => now(),
                'invite_token_hash' => null,
                'invite_expires_at' => null,
                'created_by' => $trainer->created_by ?: $actor->id,
                'timezone' => $profile['timezone'] ?? $trainer->timezone ?? $this->defaultTimezone($organizationId),
            ] + array_intersect_key($profile, array_flip(['headline', 'bio'])))->save();
            $this->syncTopics($trainer, $profile);

            AccessAudit::log($organizationId, $actor, 'trainer_added', 'trainer', (int) $trainer->id, $trainer->displayName(), [
                'kind' => ['old' => null, 'new' => $kind],
                'status' => ['old' => $old, 'new' => 'active'],
            ]);

            return $trainer;
        });

        TrainerNotices::toTrainer($trainer->fresh('user'), $actor, TrainerNotices::organizationName($organizationId).' added you as a trainer',
            'You can now see the programs, sessions and deliverables you are given there.');

        return $trainer->fresh(['user', 'topics']);
    }

    /**
     * Invite an external trainer by email. An account with that email must be a service provider account; without an
     * account, the email asks them to create one. Inviting the same email again sends a new link.
     *
     * @return array{0: Trainer, 1: string} the trainer and the token (sent by email only, never returned to the browser)
     */
    public function invite(User $actor, int $organizationId, string $email, ?string $name, array $profile): array
    {
        $email = Str::lower(trim($email));
        $account = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if ($account && (int) $account->user_type_id !== self::SERVICE_PROVIDER) {
            throw self::invalid('email', 'This email belongs to an account that is not a service provider. Add a team member as an internal trainer, or ask them to use a service provider account.', 'not_a_provider');
        }
        $token = Str::random(48);

        $trainer = DB::transaction(function () use ($actor, $organizationId, $email, $name, $profile, $account, $token) {
            $existing = $account
                ? Trainer::withTrashed()->where('organization_id', $organizationId)->where('user_id', $account->id)->lockForUpdate()->first()
                : null;
            $existing ??= Trainer::where('organization_id', $organizationId)->whereNull('user_id')->where('invite_email', $email)->lockForUpdate()->first();
            if ($existing && ! $existing->trashed() && in_array($existing->status, ['active', 'inactive'], true)) {
                throw self::invalid('email', 'This person is already one of your trainers.', 'already_trainer');
            }
            $old = $existing ? ($existing->trashed() ? 'removed' : $existing->status) : null;
            $trainer = $existing ?? new Trainer(['organization_id' => $organizationId]);
            if ($existing?->trashed()) {
                $trainer->restore();
            }
            $trainer->fill([
                'kind' => 'external',
                'user_id' => $account?->id,
                'invite_email' => $email,
                'invite_name' => $name !== null && trim($name) !== '' ? trim($name) : $trainer->invite_name,
                'invite_token_hash' => hash('sha256', $token),
                'invite_expires_at' => now()->addDays((int) config('trainers_module.invite_days', 14)),
                'invited_by' => $actor->id,
                'status' => 'invited',
                'created_by' => $trainer->created_by ?: $actor->id,
                'timezone' => $profile['timezone'] ?? $trainer->timezone ?? $this->defaultTimezone($organizationId),
            ] + array_intersect_key($profile, array_flip(['headline', 'bio'])))->save();
            $this->syncTopics($trainer, $profile);

            AccessAudit::log($organizationId, $actor, 'trainer_invited', 'trainer', (int) $trainer->id, $trainer->displayName(), [
                'email' => ['old' => null, 'new' => $email],
                'status' => ['old' => $old, 'new' => 'invited'],
            ]);

            return $trainer;
        });

        TrainerNotices::invitation($trainer, $actor, $token, $account);

        return [$trainer->fresh(['user', 'topics']), $token];
    }

    /** A new link for a waiting invitation */
    public function resend(User $actor, Trainer $trainer): Trainer
    {
        if ($trainer->status !== 'invited') {
            throw new AccessRefused('Only a waiting invitation can be sent again.', 'not_invited', 422);
        }

        return $this->invite($actor, (int) $trainer->organization_id, (string) $trainer->invite_email, $trainer->invite_name, [])[0];
    }

    /** The invitation the token opens (any organization), or null */
    public function byToken(string $token): ?Trainer
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        return Trainer::where('invite_token_hash', hash('sha256', $token))->where('status', 'invited')->first();
    }

    /** Is this invitation addressed to the person (their account, or their account's email)? */
    public function addressedTo(Trainer $trainer, User $user): bool
    {
        if ($trainer->user_id) {
            return (int) $trainer->user_id === (int) $user->id;
        }

        return $trainer->invite_email !== null && Str::lower((string) $user->email) === $trainer->invite_email;
    }

    public function accept(User $user, Trainer $trainer): Trainer
    {
        $this->assertOpen($trainer);
        if ((int) $user->user_type_id !== self::SERVICE_PROVIDER) {
            throw new AccessRefused('Sign in with a service provider account to accept.', 'not_a_provider', 422);
        }
        $organizationId = (int) $trainer->organization_id;

        $trainer = DB::transaction(function () use ($user, $trainer, $organizationId) {
            $other = Trainer::withTrashed()->where('organization_id', $organizationId)->where('user_id', $user->id)->where('id', '!=', $trainer->id)->lockForUpdate()->first();
            if ($other && ! $other->trashed() && in_array($other->status, ['active', 'inactive'], true)) {
                throw new AccessRefused('You are already a trainer of this organization.', 'already_trainer', 422);
            }
            if ($other) {
                // An older removed or declined record of the same person keeps its history: the invitation moves into it
                if ($other->trashed()) {
                    $other->restore();
                }
                if (TrainerTopic::where('trainer_id', $trainer->id)->exists()) {
                    TrainerTopic::where('trainer_id', $other->id)->delete();
                    TrainerTopic::where('trainer_id', $trainer->id)->update(['trainer_id' => $other->id]);
                }
                $other->fill(['kind' => 'external', 'invite_email' => $trainer->invite_email, 'invite_name' => $trainer->invite_name, 'invited_by' => $trainer->invited_by]
                    + array_filter($trainer->only(['headline', 'bio', 'timezone'])));
                $trainer->forceDelete();
                $trainer = $other;
            }
            $trainer->fill([
                'user_id' => $user->id,
                'status' => 'active',
                'accepted_at' => now(),
                'invite_token_hash' => null,
                'invite_expires_at' => null,
            ])->save();
            if (OrganizationProvider::available()) {
                // The existing provider list: the organization can also send them review and audit work
                OrganizationProvider::firstOrCreate(['organization_id' => $organizationId, 'user_id' => $user->id], ['added_by' => $trainer->invited_by]);
            }
            AccessAudit::log($organizationId, $user, 'trainer_invite_accepted', 'trainer', (int) $trainer->id, $trainer->displayName(), [
                'status' => ['old' => 'invited', 'new' => 'active'],
            ]);

            return $trainer;
        });

        TrainerNotices::toStaff($trainer->invited_by, $user, TrainerNotices::name($user).' accepted your trainer invitation',
            'They are now one of your trainers.');

        return $trainer->fresh(['user', 'topics']);
    }

    public function decline(User $user, Trainer $trainer): Trainer
    {
        $this->assertOpen($trainer, false);
        $trainer->fill(['status' => 'declined', 'invite_token_hash' => null, 'invite_expires_at' => null])->save();
        AccessAudit::log((int) $trainer->organization_id, $user, 'trainer_invite_declined', 'trainer', (int) $trainer->id, $trainer->displayName(), [
            'status' => ['old' => 'invited', 'new' => 'declined'],
        ]);
        TrainerNotices::toStaff($trainer->invited_by, $user, TrainerNotices::name($user).' declined your trainer invitation', 'You can invite someone else.');

        return $trainer;
    }

    private function assertOpen(Trainer $trainer, bool $checkExpiry = true): void
    {
        if ($trainer->status !== 'invited') {
            throw new AccessRefused('This invitation is no longer open.', 'invite_closed', 422);
        }
        if ($checkExpiry && $trainer->invite_expires_at && $trainer->invite_expires_at->isPast()) {
            throw new AccessRefused('This invitation has expired. Ask the organization to send a new one.', 'invite_expired', 422);
        }
    }

    /**
     * Profile changes (staff: also status active | inactive; the trainer: headline, bio, time zone, topics).
     */
    public function update(User $actor, Trainer $trainer, array $data): Trainer
    {
        $fields = array_merge(self::PROFILE_FIELDS, ['status']);
        $old = $trainer->only($fields) + $this->topicValues($trainer);
        if (isset($data['status']) && ! in_array($trainer->status, ['active', 'inactive'], true)) {
            throw self::invalid('status', 'An invitation that was not accepted cannot be switched on or off.', 'not_active');
        }

        DB::transaction(function () use ($trainer, $data, $fields) {
            $trainer->fill(array_intersect_key($data, array_flip($fields)))->save();
            $this->syncTopics($trainer, $data);
        });
        $trainer->refresh();
        $changes = AccessAudit::diff($old, $trainer->only($fields) + $this->topicValues($trainer));
        if (isset($changes['bio'])) {
            $changes['bio'] = ['old' => $old['bio'] ? 'set' : null, 'new' => $trainer->bio ? 'changed' : null]; // long text: not copied
        }
        if ($changes) {
            AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_updated', 'trainer', (int) $trainer->id, $trainer->displayName(), $changes);
        }

        return $trainer->fresh(['user', 'topics']);
    }

    /** Remove: the record is kept for history (soft deleted), its assignments end. The account is untouched. */
    public function remove(User $actor, Trainer $trainer): void
    {
        DB::transaction(function () use ($actor, $trainer) {
            $assignments = $trainer->assignments()->count();
            $trainer->assignments()->delete();
            $status = $trainer->status;
            $trainer->delete();
            AccessAudit::log((int) $trainer->organization_id, $actor, 'trainer_removed', 'trainer', (int) $trainer->id, $trainer->displayName(), [
                'status' => ['old' => $status, 'new' => 'removed'],
                'assignments' => ['old' => $assignments, 'new' => 0],
            ]);
        });
    }

    /** Replace the expertise and topics given ("expertise": [...], "topics": [...]); a list not given is kept */
    private function syncTopics(Trainer $trainer, array $data): void
    {
        foreach (['expertise' => 'expertise', 'topics' => 'topic'] as $key => $type) {
            if (! array_key_exists($key, $data) || ! is_array($data[$key])) {
                continue;
            }
            $names = [];
            foreach ($data[$key] as $name) {
                $name = Str::limit(trim((string) $name), 80, '');
                if ($name !== '' && ! in_array(Str::lower($name), array_map([Str::class, 'lower'], $names), true)) {
                    $names[] = $name;
                }
            }
            TrainerTopic::where('trainer_id', $trainer->id)->where('type', $type)->delete();
            foreach ($names as $name) {
                TrainerTopic::create(['trainer_id' => $trainer->id, 'organization_id' => $trainer->organization_id, 'type' => $type, 'name' => $name]);
            }
        }
    }

    private function topicValues(Trainer $trainer): array
    {
        $topics = TrainerTopic::where('trainer_id', $trainer->id)->orderBy('id')->get();

        return [
            'expertise' => $topics->where('type', 'expertise')->pluck('name')->values()->all(),
            'topics' => $topics->where('type', 'topic')->pluck('name')->values()->all(),
        ];
    }

    /** The organization's time zone (its owner's settings), else the app's */
    public function defaultTimezone(int $organizationId): string
    {
        $owner = Organization::whereKey($organizationId)->value('owner_user_id');
        $zone = $owner ? DB::table('user_settings')->where('user_id', $owner)->value('timezone') : null;

        return $zone ?: (string) config('app.timezone', 'UTC');
    }

    public static function invalid(string $field, string $message, string $code = 'invalid'): AccessRefused
    {
        return new AccessRefused($message, $code, 422, ['errors' => [$field => [$message]]]);
    }
}
