<?php

namespace Tests\Flow\Hooks;

use App\Models\Auth\User;
use App\Modules\Commercial\Credits\CreditGate;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\MissingValue;
use Tests\Flow\Runner\Placeholders;

/** Read-only probes for the S14 cross-cutting stage (`do: php`). They change nothing. */
class CrossCutting
{
    /**
     * What the credit gate decides for an AI action of an actor's organization (args: actor, action, units). An
     * organization only reaches AI through a whole AI round, so NEG-3 asks the gate directly, as the review pipeline does.
     */
    public function gateDecision(Context $ctx, array $args, Placeholders $ph): array
    {
        $email = $ctx->dataset['accounts'][$args['actor'] ?? 'po_other']['email'] ?? null;
        $user = $email ? User::where('email', $email)->first() : null;
        if (! $user || ! $user->organization_id) {
            throw new MissingValue("no organization for {$email}");
        }
        $decision = app(CreditGate::class)->authorize((int) $user->organization_id, (string) ($args['action'] ?? 'application_review'), (int) ($args['units'] ?? 1));

        return $decision->toArray() + ['organization_id' => $user->organization_id];
    }
}
