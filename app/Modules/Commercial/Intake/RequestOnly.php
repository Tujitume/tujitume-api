<?php

namespace App\Modules\Commercial\Intake;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Models\Invoice;

/**
 * An account opened by "Request a Proposal" or "Start a Pilot" sees only its request form, outside the dashboard, until
 * its first invoice is paid (owner, 2026-12-08: "Request a Proposal no access dashboard, Start a Pilot no access dashboard,
 * Book a Demo yes"). Signing in takes it straight to its request; the first invoice is paid from its emailed link.
 */
class RequestOnly
{
    public const CODE = 'request_only';
    public const MESSAGE = 'Your account is for your request until your first invoice is paid. Continue your request, or pay the invoice from the link we emailed you.';

    public static function forUser(?User $user): bool
    {
        if (! $user || (int) $user->user_type_id !== 4 || ! $user->organization_id) return false;

        return self::forOrganization((int) $user->organization_id);
    }

    public static function forOrganization(?int $organizationId): bool
    {
        if (! $organizationId) return false;
        $org = Organization::query()->select(['id', 'opened_by_request', 'is_trial'])->whereKey($organizationId)->first();
        if (! $org || ! $org->opened_by_request || $org->is_trial) return false;

        return ! self::firstInvoicePaid($organizationId);
    }

    public static function firstInvoicePaid(int $organizationId): bool
    {
        return Invoice::where('organization_id', $organizationId)->where('kind', 'first')->where('status', 'paid')->exists();
    }
}
