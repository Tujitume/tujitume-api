<?php

namespace App\Modules\Commercial\Intake;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use Carbon\Carbon;

/**
 * An account opened by "Request a Proposal" or "Start a Pilot" sees only its request form, outside the dashboard, until
 * its first invoice is paid (owner, 2026-12-08: "Request a Proposal no access dashboard, Start a Pilot no access dashboard,
 * Book a Demo yes"). Signing in takes it straight to its request; the first invoice is paid from its emailed link.
 *
 * When the customer chose the 7-day trial on accepting the proposal, the account works during the trial; if the trial
 * ends before the first invoice is paid, it is locked again until it is paid (owner, 2026-12-15: "if not pay first
 * invoice by trial period, they can't access the site until they pay. only applicable to request a proposal & pilot").
 */
class RequestOnly
{
    public const CODE = 'request_only';
    public const MESSAGE = 'Your account is for your request until your first invoice is paid. Continue your request, or pay the invoice from the link we emailed you.';
    public const TRIAL_ENDED_MESSAGE = 'Your 7-day trial has ended and your first invoice is not paid yet, so your account is locked. Pay the invoice from the link we emailed you to continue using Tujitume.';

    public static function forUser(?User $user): bool
    {
        if (! $user || (int) $user->user_type_id !== 4 || ! $user->organization_id) return false;

        return self::forOrganization((int) $user->organization_id);
    }

    public static function forOrganization(?int $organizationId): bool
    {
        if (! self::openedByRequest($organizationId)) return false;

        return ! self::firstInvoicePaid((int) $organizationId) && ! self::trialRunning((int) $organizationId);
    }

    public static function firstInvoicePaid(int $organizationId): bool
    {
        return Invoice::where('organization_id', $organizationId)->where('kind', 'first')->where('status', 'paid')->exists();
    }

    /** Opened by a request (proposal or pilot), not a demo: the accounts this lock is for. */
    public static function openedByRequest(?int $organizationId): bool
    {
        if (! $organizationId) return false;
        $org = Organization::query()->select(['id', 'opened_by_request', 'is_trial'])->whereKey($organizationId)->first();

        return $org && $org->opened_by_request && ! $org->is_trial;
    }

    /** The 7-day trial the customer chose is running: its first invoice is open and not yet due (the due date is the last day). */
    public static function trialRunning(int $organizationId): bool
    {
        $first = self::openTrialInvoice($organizationId);

        return $first !== null && $first->due_date !== null && ! $first->due_date->lt(Carbon::today());
    }

    /** The trial ended before the first invoice was paid: the account is locked until it is paid. */
    public static function trialEnded(int $organizationId): bool
    {
        if (! self::openedByRequest($organizationId) || self::firstInvoicePaid($organizationId)) return false;
        $first = self::openTrialInvoice($organizationId);

        return $first !== null && $first->due_date !== null && $first->due_date->lt(Carbon::today());
    }

    /** What the person is told when the account is locked. */
    public static function messageFor(?User $user): string
    {
        return $user && $user->organization_id && self::trialEnded((int) $user->organization_id) ? self::TRIAL_ENDED_MESSAGE : self::MESSAGE;
    }

    /** The open first invoice of a running contract that started with the 7-day trial. */
    private static function openTrialInvoice(int $organizationId): ?Invoice
    {
        $first = Invoice::where('organization_id', $organizationId)->where('kind', 'first')->whereIn('status', ['issued', 'overdue'])
            ->whereColumn('amount_paid_minor', '<', 'total_minor')->orderBy('id')->first();
        if (! $first) return null;
        $contract = Contract::find($first->contract_id);

        return $contract && $contract->status === 'active' && $contract->startsWithTrial() ? $first : null;
    }
}
