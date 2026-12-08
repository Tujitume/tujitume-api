<?php

namespace App\Console\Commands;

use App\Models\ProgramRegistrationInvite;
use App\Modules\Commercial\Models\Lead;
use Illuminate\Console\Command;

/**
 * One-off cleanup (owen, 2026-12-08: full access only through a proposal or a pilot). Demo-ready emails and the demo's
 * old "Get full access" button used to hand out a one-time sign-up link for the full account. This cancels those that
 * are still open. Kept: links an admin sent ("Give full access") and links sent after a proposal was accepted.
 * Reports first; changes only with --apply.
 */
class RevokeDemoDirectSignUps extends Command
{
    protected $signature = 'demo-trials:revoke-direct-signups {--apply : Cancel the links (otherwise only report)}';

    protected $description = 'Cancel open full-account sign-up links that a demo got without a proposal or pilot';

    public function handle(): int
    {
        $invites = ProgramRegistrationInvite::query()
            ->whereNotNull('demo_request_id')
            ->whereNull('created_by_admin_id')
            ->whereNull('used_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->get()
            ->reject(fn (ProgramRegistrationInvite $invite) => self::hasAcceptedProposal($invite));

        foreach ($invites as $invite) {
            $this->line("#{$invite->id} {$invite->email} (demo request {$invite->demo_request_id}, sent {$invite->created_at})");
        }

        if (! $this->option('apply')) {
            $this->info("{$invites->count()} link(s) would be cancelled. Run again with --apply to cancel them.");

            return self::SUCCESS;
        }

        ProgramRegistrationInvite::whereIn('id', $invites->pluck('id'))->update(['revoked_at' => now()]);
        $this->info("Cancelled {$invites->count()} link(s).");

        return self::SUCCESS;
    }

    /** A sign-up sent after a proposal was accepted (it is issued with no admin when sent automatically) */
    private static function hasAcceptedProposal(ProgramRegistrationInvite $invite): bool
    {
        return Lead::query()
            ->where(fn ($q) => $q->where('demo_request_id', $invite->demo_request_id)
                ->orWhereRaw('LOWER(contact_email) = ?', [strtolower($invite->email)]))
            ->whereHas('proposals', fn ($q) => $q->where('status', 'accepted'))
            ->exists();
    }
}
