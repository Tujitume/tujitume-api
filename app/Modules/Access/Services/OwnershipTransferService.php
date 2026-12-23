<?php

namespace App\Modules\Access\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\OwnershipTransfer;
use App\Modules\Access\Revocation;
use App\Modules\Access\Safeguards;
use App\Modules\Access\Versions;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Ownership transfer (Q-13), in three steps:
 *   1. start    the owner names an active Super Admin and enters their password; a 6-digit code is emailed to them;
 *   2. confirm  the owner enters the code (15 minutes, 5 tries); the receiver is told;
 *   3. accept   the receiver accepts within 7 days. In one transaction the organization, its plan, its organization
 *               verification, its look and the owner's programs move to them. The old owner stays a Super Admin.
 * Either of them can cancel while it is open. One open transfer per organization. Everything is audited; the code is
 * stored only as a keyed hash and never logged.
 */
class OwnershipTransferService
{
    /** user_settings columns that are the organization's look and preferences (the rest stay personal) */
    private const ORGANIZATION_SETTINGS = [
        'theme', 'accent_color', 'logo', 'bg_color', 'font_weight', 'profile_visibility', 'currency', 'timezone',
        'date_format', 'time_format', 'supported_currencies', 'supported_languages', 'custom', 'subscription_status',
    ];

    public function current(User $user, int $organizationId): ?OwnershipTransfer
    {
        $transfer = OwnershipTransfer::where('organization_id', $organizationId)->whereIn('status', OwnershipTransfer::OPEN)->latest('id')->first();
        if ($transfer && $this->expireIfPast($transfer)) {
            return null;
        }
        if ($transfer && ! in_array((int) $user->id, [(int) $transfer->from_user_id, (int) $transfer->to_user_id], true)
            && ! Safeguards::holdsSuperAdmin($organizationId, (int) $user->id)) {
            return null;
        }

        return $transfer;
    }

    public function start(User $owner, int $organizationId, User $receiver, string $password): OwnershipTransfer
    {
        $organization = $this->ownedBy($owner, $organizationId);
        if (! Hash::check($password, (string) $owner->getAuthPassword())) {
            throw new AccessRefused('That password is not right.', 'wrong_password', 422, ['errors' => ['password' => ['That password is not right.']]]);
        }
        $this->assertCanMove($organization, $owner, $receiver);
        if ($this->current($owner, $organizationId)) {
            throw new AccessRefused('A transfer is already open. Cancel it first.', 'transfer_open', 422);
        }
        if (! filled($owner->email)) {
            throw new AccessRefused('Your account has no email to send the code to.', 'invalid', 422);
        }

        $code = (string) random_int(100000, 999999);
        $minutes = (int) config('access.transfer.code_minutes', 15);
        $transfer = OwnershipTransfer::create([
            'organization_id' => $organizationId,
            'from_user_id' => $owner->id,
            'to_user_id' => $receiver->id,
            'status' => OwnershipTransfer::AWAITING_CODE,
            'code_hash' => $this->hash($code),
            'code_expires_at' => now()->addMinutes($minutes),
            'code_attempts' => 0,
        ]);

        $sent = app(EmailService::class)->send('Confirm the ownership transfer', 'organization.ownership_transfer_code', [
            'name' => $this->name($owner),
            'organization' => $organization->name ?: $organization->display_name,
            'receiver' => $this->name($receiver),
            'code' => $code,
            'minutes' => $minutes,
        ], $owner->email);
        if (! $sent) {
            $transfer->delete();
            throw new AccessRefused('The code email could not be sent. Try again.', 'email_failed', 422);
        }

        AccessAudit::log($organizationId, $owner, 'transfer_started', 'organization', $organizationId, $organization->name, [
            'owner' => ['old' => $this->name($owner), 'new' => $this->name($receiver)],
        ]);

        return $transfer;
    }

    public function confirm(User $owner, OwnershipTransfer $transfer, string $code): OwnershipTransfer
    {
        $organization = $this->ownedBy($owner, (int) $transfer->organization_id);
        if ((int) $transfer->from_user_id !== (int) $owner->id || $transfer->status !== OwnershipTransfer::AWAITING_CODE) {
            throw new AccessRefused('This transfer is not waiting for a code.', 'invalid_state', 422);
        }

        // A wrong code, an expiry or the last try must be saved, so the refusal is returned from the transaction and
        // thrown after its commit (thrown inside, it would roll the count back and the tries would never run out)
        $result = DB::transaction(function () use ($owner, $transfer, $code, $organization) {
            $transfer = OwnershipTransfer::whereKey($transfer->id)->lockForUpdate()->first();
            if ($transfer->status !== OwnershipTransfer::AWAITING_CODE) {
                return new AccessRefused('This transfer is not waiting for a code.', 'invalid_state', 422);
            }
            if (! $transfer->code_expires_at || $transfer->code_expires_at->isPast()) {
                $transfer->update(['status' => OwnershipTransfer::EXPIRED, 'code_hash' => null, 'decided_at' => now()]);

                return new AccessRefused('The code has expired. Start the transfer again.', 'code_expired', 422);
            }
            if (! hash_equals((string) $transfer->code_hash, $this->hash(trim($code)))) {
                $attempts = (int) $transfer->code_attempts + 1;
                $max = (int) config('access.transfer.code_attempts', 5);
                if ($attempts >= $max) {
                    $transfer->update(['status' => OwnershipTransfer::CANCELLED, 'code_hash' => null, 'code_attempts' => $attempts, 'decided_at' => now(), 'decided_by' => $owner->id]);

                    return new AccessRefused('Too many wrong codes. The transfer was cancelled; start it again.', 'too_many_attempts', 422);
                }
                $transfer->update(['code_attempts' => $attempts]);

                return new AccessRefused('That code is not right. '.($max - $attempts).' tries left.', 'wrong_code', 422, ['attempts_left' => $max - $attempts]);
            }

            $transfer->update([
                'status' => OwnershipTransfer::AWAITING_ACCEPTANCE,
                'code_hash' => null,
                'confirmed_at' => now(),
                'expires_at' => now()->addDays((int) config('access.transfer.accept_days', 7)),
            ]);
            AccessAudit::log((int) $transfer->organization_id, $owner, 'transfer_confirmed', 'organization', (int) $transfer->organization_id, $organization->name, null);

            return $transfer;
        });
        if ($result instanceof AccessRefused) {
            throw $result;
        }
        $this->tellReceiver($result, $organization, $owner); // after the commit: the email and notification name a saved transfer

        return $result;
    }

    public function accept(User $receiver, OwnershipTransfer $transfer): OwnershipTransfer
    {
        if ((int) $transfer->to_user_id !== (int) $receiver->id) {
            throw new AccessRefused('Transfer not found.', 'not_found', 404);
        }
        if ($this->expireIfPast($transfer) || $transfer->status !== OwnershipTransfer::AWAITING_ACCEPTANCE) {
            throw new AccessRefused('This transfer can no longer be accepted.', 'invalid_state', 422);
        }

        $transfer = DB::transaction(function () use ($receiver, $transfer) {
            $organization = Organization::whereKey($transfer->organization_id)->lockForUpdate()->firstOrFail();
            $transfer = OwnershipTransfer::whereKey($transfer->id)->lockForUpdate()->first();
            if ($transfer->status !== OwnershipTransfer::AWAITING_ACCEPTANCE) {
                throw new AccessRefused('This transfer can no longer be accepted.', 'invalid_state', 422);
            }
            $owner = User::findOrFail($transfer->from_user_id);
            if ((int) $organization->owner_user_id !== (int) $owner->id) {
                throw new AccessRefused('The organization changed owner since this transfer started.', 'invalid_state', 422);
            }
            $this->assertCanMove($organization, $owner, $receiver);

            $moved = $this->move($organization, $owner, $receiver);
            $transfer->update([
                'status' => OwnershipTransfer::ACCEPTED,
                'decided_at' => now(),
                'decided_by' => $receiver->id,
                'moved' => $moved,
            ]);
            AccessAudit::log((int) $organization->id, $receiver, 'transfer_accepted', 'organization', (int) $organization->id, $organization->name, [
                'owner' => ['old' => $this->name($owner), 'new' => $this->name($receiver)],
                'moved' => ['old' => null, 'new' => $this->summary($moved)],
            ]);

            return $transfer;
        });

        // Both people's access changed (and the team page of everyone else shows the new owner)
        Versions::bumpOrganization((int) $transfer->organization_id);
        Revocation::refresh([(int) $transfer->from_user_id, (int) $transfer->to_user_id]);
        $this->notify((int) $transfer->from_user_id, (int) $receiver->id, $this->name($receiver).' accepted the ownership transfer. They now own the organization; you stay a Super Admin.');

        return $transfer;
    }

    /** The owner cancels, or the receiver declines, while it is open */
    public function cancel(User $user, OwnershipTransfer $transfer): OwnershipTransfer
    {
        $involved = in_array((int) $user->id, [(int) $transfer->from_user_id, (int) $transfer->to_user_id], true);
        if (! $involved) {
            throw new AccessRefused('Transfer not found.', 'not_found', 404);
        }
        if ($this->expireIfPast($transfer) || ! in_array($transfer->status, OwnershipTransfer::OPEN, true)) {
            throw new AccessRefused('This transfer is already closed.', 'invalid_state', 422);
        }
        $transfer->update(['status' => OwnershipTransfer::CANCELLED, 'code_hash' => null, 'decided_at' => now(), 'decided_by' => $user->id]);
        $organization = Organization::find($transfer->organization_id);
        AccessAudit::log((int) $transfer->organization_id, $user, 'transfer_cancelled', 'organization', (int) $transfer->organization_id, $organization?->name, [
            'by' => ['old' => null, 'new' => (int) $user->id === (int) $transfer->from_user_id ? 'owner' : 'receiver'],
        ]);
        $other = (int) $user->id === (int) $transfer->from_user_id ? (int) $transfer->to_user_id : (int) $transfer->from_user_id;
        if ($transfer->status === OwnershipTransfer::CANCELLED && $transfer->confirmed_at) {
            $this->notify($other, (int) $user->id, 'The ownership transfer of '.($organization?->name ?? 'your organization').' was cancelled.');
        }

        return $transfer;
    }

    // ── Checks ─────────────────────────────────────────────────────────────────────────────────────────

    private function ownedBy(User $owner, int $organizationId): Organization
    {
        $organization = Organization::find($organizationId);
        if (! $organization || (int) $organization->owner_user_id !== (int) $owner->id) {
            throw new AccessRefused('Only the organization owner can transfer ownership.', 'owner_only', 403);
        }

        return $organization;
    }

    /** The receiver must be an active Super Admin of this organization, and nothing of theirs may be overwritten */
    private function assertCanMove(Organization $organization, User $owner, User $receiver): void
    {
        $organizationId = (int) $organization->id;
        if ((int) $receiver->id === (int) $owner->id) {
            throw new AccessRefused('Choose another Super Admin.', 'invalid', 422, ['errors' => ['to_user_id' => ['Choose another Super Admin.']]]);
        }
        if ($organization->is_trial ?? false) {
            throw new AccessRefused('A trial organization cannot change owner. Ask Tujitume support.', 'trial', 422);
        }
        $active = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $receiver->id)->where('status', 'active')->exists();
        if (! $active || (int) $receiver->organization_id !== $organizationId || (int) $receiver->user_type_id !== 4
            || ! in_array((int) $receiver->id, Safeguards::superAdminMemberIds($organizationId), true)) {
            throw new AccessRefused('Ownership can only go to an active Super Admin of your organization.', 'invalid', 422, ['errors' => ['to_user_id' => ['Choose an active Super Admin.']]]);
        }
        if (DB::table('business_subscriptions')->where('investor_id', $receiver->id)->exists()) {
            throw new AccessRefused('This person has a plan of their own, which the organization\'s plan would replace. Ask Tujitume support to move it.', 'receiver_has_plan', 422);
        }
        if (Schema::hasTable('kyc_verifications') && DB::table('kyc_verifications')->where('user_id', $receiver->id)->where('verification_type', 'organization')->exists()) {
            throw new AccessRefused('This person has an organization verification of their own. Ask Tujitume support to move ownership.', 'receiver_has_verification', 422);
        }
    }

    // ── The move ───────────────────────────────────────────────────────────────────────────────────────

    /** Everything keyed by the owner's account that belongs to the organization. Personal money and verification stay. */
    private function move(Organization $organization, User $owner, User $receiver): array
    {
        $from = (int) $owner->id;
        $to = (int) $receiver->id;
        $organizationId = (int) $organization->id;
        $moved = [];

        $organization->owner_user_id = $to;
        $organization->save();

        // The plan (and its tokens) belongs to the organization, through its owner
        $moved['plans'] = DB::table('business_subscriptions')->where('investor_id', $from)->update(['investor_id' => $to]);

        // The organization's verification (the person's own verification stays with them)
        $moved['verification'] = Schema::hasTable('kyc_verifications')
            ? DB::table('kyc_verifications')->where('user_id', $from)->where('verification_type', 'organization')
                ->where(fn ($q) => Schema::hasColumn('kyc_verifications', 'organization_id')
                    ? $q->where('organization_id', $organizationId)->orWhereNull('organization_id') : $q)
                ->update(['user_id' => $to])
            : 0;

        // The organization's look, currency and time settings
        $moved['settings'] = $this->copySettings($from, $to);

        // The programs the owner created, and the money side of their applications
        $programIds = DB::table('programs')->where('user_id', $from)->pluck('id')->filter(function ($id) use ($organizationId) {
            $program = \App\Models\Programs\Program::find($id);

            return $program && $program->organizationId() === $organizationId;
        })->values()->all();
        if ($programIds) {
            DB::table('programs')->whereIn('id', $programIds)->whereNull('organization_id')->update(['organization_id' => $organizationId]);
            DB::table('programs')->whereIn('id', $programIds)->update(['user_id' => $to]);
            DB::table('program_applications')->whereIn('program_id', $programIds)->where('program_owner_id', $from)->update(['program_owner_id' => $to]);
            if (Schema::hasTable('service_proposals')) {
                $moved['proposals'] = DB::table('service_proposals')->where('recipient_id', $from)->where('status', 'pending')
                    ->where('target_type', 'program')->whereIn('target_id', $programIds)->update(['recipient_id' => $to]);
            }
        }
        $moved['programs'] = count($programIds);

        // A sales lead of this organization keyed by the owner's account
        if (Schema::hasTable('commercial_leads') && Schema::hasColumn('commercial_leads', 'account_user_id') && Schema::hasColumn('commercial_leads', 'organization_id')) {
            DB::table('commercial_leads')->where('account_user_id', $from)->whereNull('organization_id')->update(['organization_id' => $organizationId]);
        }

        // The old owner stays a Super Admin
        $superAdminRole = DB::table('roles')->where('name', 'super_admin')->value('id');
        $membership = OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $from)->first();
        if ($superAdminRole) {
            if ($membership) {
                $membership->update(['role_id' => $superAdminRole, 'status' => 'active', 'revoked_at' => null]);
            } else {
                OrganizationUserRole::create([
                    'organization_id' => $organizationId, 'user_id' => $from, 'role_id' => $superAdminRole,
                    'status' => 'active', 'accepted_at' => now(), 'invited_at' => now(),
                ]);
            }
        }
        if ((int) $owner->organization_id !== $organizationId) {
            $owner->forceFill(['organization_id' => $organizationId])->save();
        }

        return $moved;
    }

    private function copySettings(int $from, int $to): int
    {
        if (! Schema::hasTable('user_settings')) {
            return 0;
        }
        $source = DB::table('user_settings')->where('user_id', $from)->first();
        if (! $source) {
            return 0;
        }
        $columns = array_intersect(self::ORGANIZATION_SETTINGS, Schema::getColumnListing('user_settings'));
        $values = [];
        foreach ($columns as $column) {
            $values[$column] = $source->{$column};
        }
        if (! $values) {
            return 0;
        }
        $values['updated_at'] = now();
        if (DB::table('user_settings')->where('user_id', $to)->exists()) {
            DB::table('user_settings')->where('user_id', $to)->update($values);
        } else {
            DB::table('user_settings')->insert($values + ['user_id' => $to, 'created_at' => now()]);
        }

        return 1;
    }

    private function summary(array $moved): string
    {
        return collect($moved)->map(fn ($v, $k) => "{$k}: {$v}")->implode(', ');
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    private function expireIfPast(OwnershipTransfer $transfer): bool
    {
        $past = ($transfer->status === OwnershipTransfer::AWAITING_ACCEPTANCE && $transfer->expires_at && $transfer->expires_at->isPast())
            || ($transfer->status === OwnershipTransfer::AWAITING_CODE && $transfer->code_expires_at && $transfer->code_expires_at->isPast());
        if ($past) {
            $transfer->update(['status' => OwnershipTransfer::EXPIRED, 'code_hash' => null, 'decided_at' => now()]);
        }

        return $past;
    }

    private function tellReceiver(OwnershipTransfer $transfer, Organization $organization, User $owner): void
    {
        $receiver = User::find($transfer->to_user_id);
        if (! $receiver) {
            return;
        }
        $text = $this->name($owner).' wants to make you the owner of '.$organization->name.'. Open Team to accept or decline by '.$transfer->expires_at->toFormattedDateString().'.';
        $this->notify((int) $receiver->id, (int) $owner->id, $text);
        if ($receiver->email) {
            app(EmailService::class)->send('You are invited to own '.$organization->name, 'organization.ownership_transfer_invite', [
                'name' => $this->name($receiver),
                'owner' => $this->name($owner),
                'organization' => $organization->name ?: $organization->display_name,
                'expires' => $transfer->expires_at->toFormattedDateString(),
            ], $receiver->email);
        }
    }

    private function notify(int $to, int $from, string $text): void
    {
        try {
            (new NotificationService())->create($to, $from, $text, 'dashboard.programOrg.userManagement', 'organization');
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['ownership_transfer_notice' => $to]);
        }
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function name(User $user): string
    {
        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }
}
