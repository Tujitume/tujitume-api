<?php

namespace Tests\Flow\Hooks;

use App\Service\LiprMpesa\LiprCallback;
use Illuminate\Support\Facades\DB;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\Placeholders;

/** Payment helpers for the spec (`do: php`). */
class Payments
{
    /**
     * A correctly signed callback URI for a LIPR callback path (args: path, e.g. /lipr-callback/reviewer-payment-leg2),
     * for routes the stub never calls. Returns {uri}.
     */
    public function signedCallback(Context $ctx, array $args, Placeholders $ph): array
    {
        $path = '/'.ltrim((string) $args['path'], '/');

        return ['uri' => '/api'.$path.'?sig='.LiprCallback::signature($path)];
    }

    /**
     * Workaround for F-903 on SQLite only: release-funds looks for the escrow payment with status 'completed' or
     * 'SUCCESSFUL'; the callback stores LIPR's 'Successful'. MySQL (utf8mb4_unicode_ci) compares without case, SQLite
     * does not. This stores the status the way MySQL would match it (args: reference). No-op on MySQL.
     */
    public function matchEscrowStatusLikeMysql(Context $ctx, array $args, Placeholders $ph): array
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return ['changed' => 0, 'driver' => DB::connection()->getDriverName()];
        }
        $changed = DB::table('lipr_payments')->where('reference_id', (string) $args['reference'])
            ->whereRaw('lower(status) = ?', ['successful'])->update(['status' => 'SUCCESSFUL']);

        return ['changed' => $changed, 'driver' => 'sqlite'];
    }

    /** The supplier's receipt-confirmation token for a disbursement, as the confirm email builds it (args: id). */
    public function supplierConfirmToken(Context $ctx, array $args, Placeholders $ph): array
    {
        $d = \App\Models\Programs\Disbursement::findOrFail((int) $args['id']);

        return ['token' => hash('sha256', $d->id.$d->created_at.config('app.key'))];
    }

    /** Money moved for one reference (args: reference): transactions rows and LIPR payment rows. */
    public function moneyFor(Context $ctx, array $args, Placeholders $ph): array
    {
        $ref = (string) $args['reference'];

        return [
            'transactions' => DB::table('transactions')->where('reference_id', $ref)->count(),
            'types' => DB::table('transactions')->where('reference_id', $ref)->orderBy('id')->pluck('type')->all(),
        ];
    }
}
