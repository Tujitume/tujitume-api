<?php

namespace App\Service\Account;

use App\Models\Misc\Prospects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use App\Service\Misc\ErrorLogService;

class MarketingSubscription
{
    public function recordOptIn(string $email, string $locale = 'en', ?int $userId = null): string
    {
        $email = strtolower(trim($email));
        $token = Str::random(64);

        DB::transaction(function () use ($email, $locale, $userId, $token): void {
            Prospects::query()->upsert([['email' => $email, 'created_at' => now(), 'updated_at' => now()]], ['email'], ['updated_at']);
            $prospect = Prospects::query()->where('email', $email)->lockForUpdate()->firstOrFail();
            $prospect->update(['consent_at' => now(), 'confirmed_at' => null, 'withdrawn_at' => null, 'unsubscribe_token_hash' => hash('sha256', $token)]);
            ActionAcknowledgement::record($userId, 'marketing_subscription', $locale === 'sw' ? ActionAcknowledgement::MARKETING_STATEMENT_SW : ActionAcknowledgement::MARKETING_STATEMENT, [
                ['type' => 'privacy_policy', 'url' => 'https://tujitume.com/privacy-policy', 'version' => ActionAcknowledgement::TUJITUME_POLICY_VERSION],
            ], 'marketing_prospect', $prospect->id);
        });

        return $token;
    }

    public function sendConfirmation(string $email, string $token): void
    {
        $confirmUrl = url('/api/v1/marketing/confirm/'.$token);
        $unsubscribeUrl = url('/api/v1/marketing/unsubscribe/'.$token);
        try {
            Mail::send('emails.marketing-subscription', ['confirmUrl' => $confirmUrl, 'unsubscribeUrl' => $unsubscribeUrl], function ($message) use ($email): void {
                $message->to($email)->subject('Tujitume email subscription');
            });
        } catch (\Throwable $exception) {
            ErrorLogService::report($exception, ['marketing_confirmation' => 'send_failed']);
        }
    }

    public function confirm(string $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            $prospect = Prospects::query()->where('unsubscribe_token_hash', hash('sha256', $token))->whereNull('withdrawn_at')->lockForUpdate()->first();
            if (! $prospect) return false;
            if (! $prospect->confirmed_at) {
                $prospect->update(['confirmed_at' => now()]);
                ActionAcknowledgement::record(null, 'marketing_email_confirmed', 'I confirmed the email address for my Tujitume news and promotional emails subscription.', [], 'marketing_prospect', $prospect->id);
            }

            return true;
        });
    }

    public function withdraw(string $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            $prospect = Prospects::query()->where('unsubscribe_token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $prospect) return false;

            $prospect->update(['withdrawn_at' => now(), 'unsubscribe_token_hash' => null]);
            ActionAcknowledgement::record(null, 'marketing_withdrawal', 'I no longer want to receive Tujitume news and promotional emails.', [], 'marketing_prospect', $prospect->id);

            return true;
        });
    }
}
