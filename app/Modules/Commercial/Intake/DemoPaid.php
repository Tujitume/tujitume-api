<?php

namespace App\Modules\Commercial\Intake;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Lead;

/**
 * A demo customer who paid the first invoice of their contract: the demo is closed from that moment, even with days
 * left (owner, 2026-12-08: "if I was in demo and still running that account is dead and done"). Signing in to it, or
 * using a session still open, sends them to their paid invoice page, where they create their full account.
 */
class DemoPaid
{
    public const CODE = 'demo_paid';
    public const MESSAGE = 'You paid for your full Tujitume account, so your demo is closed. Create your full account from your invoice page; the details you already gave are filled in for you.';

    /** The paid first invoice of a person still in a demo, not yet moved to a full account */
    public static function invoiceFor(?User $user): ?Invoice
    {
        if (! $user || ! $user->organization_id) return null;
        $org = Organization::query()->select(['id', 'is_trial'])->whereKey($user->organization_id)->first();
        if (! $org || ! $org->is_trial) return null;
        $email = strtolower(trim((string) $user->email));
        $leads = Lead::query()->where(fn ($q) => $q->where('account_user_id', $user->id)->orWhereRaw('LOWER(contact_email) = ?', [$email]))->select('id');

        return Invoice::query()->where('kind', 'first')->where('status', 'paid')->whereNull('organization_id')
            ->whereIn('contract_id', Contract::query()->whereIn('lead_id', $leads)->select('id'))->latest('id')->first();
    }

    /** What sign-in and the API answer with */
    public static function response(Invoice $invoice): array
    {
        $invoice->payUrl();

        return ['message' => self::MESSAGE, 'code' => self::CODE, 'invoice_path' => '/invoice/'.$invoice->pay_token];
    }
}
