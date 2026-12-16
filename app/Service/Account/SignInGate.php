<?php

namespace App\Service\Account;

use App\Http\Middleware\DemoEnded;
use App\Models\Auth\User;
use App\Modules\Commercial\Intake\DemoPaid;
use App\Modules\Commercial\Intake\ExpiredDemoAccess;
use App\Modules\Commercial\Intake\RequestOnly;
use App\Service\Organization\WorkspaceDirectory;

/**
 * Whether a person whose identity is proven (a password, or a sign-in carried over from tujitume.com to
 * business.tujitume.com) may have a session now. One place, so every way in refuses the same people the same way.
 */
class SignInGate
{
    /**
     * The response body to send instead of a session, or null when they may sign in.
     * $workspace: the workspace address they are signing in through (mastercard.tujitume.com), if any.
     */
    public static function refusal(User $user, ?string $workspace = null): ?array
    {
        // A team member whose access was deactivated cannot sign in; say so and who to ask
        if ($reason = self::deactivatedMessage($user)) {
            return ['message' => $reason, 'auth' => false];
        }

        // A demo whose customer paid for the full account is closed: they create that account from the paid invoice page
        if ($paid = DemoPaid::invoiceFor($user)) {
            return DemoPaid::response($paid) + ['auth' => false];
        }

        // A demo account whose end has passed cannot sign in again
        if (DemoEnded::endedFor($user)) {
            return [
                'message' => DemoEnded::MESSAGE, 'code' => DemoEnded::CODE, 'auth' => false,
                'proposal_access_token' => ExpiredDemoAccess::issue($user),
                'request_type' => ExpiredDemoAccess::requestType($user),
            ];
        }

        // An account opened by Request a Proposal / Start a Pilot: only its request, outside the dashboard, until its
        // first invoice is paid (or once its 7-day trial ended unpaid). No session; a short-lived request-only key takes it straight back to the request.
        if (RequestOnly::forUser($user)) {
            return [
                'message' => RequestOnly::messageFor($user), 'code' => RequestOnly::CODE, 'auth' => false,
                'proposal_access_token' => ExpiredDemoAccess::issue($user),
                'request_type' => ExpiredDemoAccess::requestType($user) ?? 'proposal',
            ];
        }

        // Signing in through an organisation's workspace page (mastercard.tujitume.com): only people who work
        // inside that organisation (owner, team members, external reviewers) may come in that way
        if ($reason = WorkspaceDirectory::denialFor($user, $workspace)) {
            return ['message' => $reason, 'auth' => false];
        }

        return null;
    }

    /**
     * Why this person may not sign in, or null when they may. "Deactivate" on Team Members sets the
     * membership to revoked, so that is the only access state an organization team member can be locked out by.
     */
    public static function deactivatedMessage(User $user): ?string
    {
        if ((int) $user->user_type_id !== 4) {
            return null;
        }

        $membership = $user->organizationRole()->with('organization:id,name,display_name')->first();

        if ($membership?->status !== 'revoked') {
            return null;
        }

        $org = $membership->organization?->display_name ?: $membership->organization?->name ?: 'your organization';

        return "Your account access to {$org} has been deactivated. Please contact {$org}'s administrator to have it restored.";
    }
}
