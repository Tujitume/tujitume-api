<?php

namespace App\Modules\Commercial\Credits;

/** Result of CreditGate::authorize(): allow (with a charge basis), pause (with a reason), or pending approval. */
final class GateDecision
{
    public const ALLOW = 'allow';
    public const PAUSE = 'pause';
    public const PENDING_APPROVAL = 'pending_approval';

    private function __construct(
        public readonly string $decision,
        public readonly string $chargeBasis = 'none',
        public readonly ?string $reason = null,
        public readonly ?int $reservationId = null,
        public readonly ?string $reservationKey = null,
        public readonly bool $shadow = false,
        public readonly ?string $warning = null,
        public readonly ?int $contractId = null,
    ) {
    }

    public static function allow(string $basis, ?int $reservationId = null, ?string $key = null, bool $shadow = false, ?string $warning = null, ?int $contractId = null): self
    {
        return new self(self::ALLOW, $basis, null, $reservationId, $key, $shadow, $warning, $contractId);
    }

    public static function pause(string $reason, ?int $contractId = null): self
    {
        return new self(self::PAUSE, 'none', $reason, null, null, false, null, $contractId);
    }

    public static function pendingApproval(?int $contractId = null): self
    {
        return new self(self::PENDING_APPROVAL, 'none', 'pending_approval', null, null, false, null, $contractId);
    }

    public function allowed(): bool { return $this->decision === self::ALLOW; }

    public function message(): ?string
    {
        return match ($this->reason) {
            'credits_exhausted' => 'AI actions are paused because your AI credits are used up. Add credits in Billing & AI usage to continue.',
            'pending_approval' => 'AI actions are paused because your AI credits are used up. An administrator can approve more credits in Billing & AI usage.',
            'monthly_cap_reached' => 'AI actions are paused because this month\'s pay-as-you-go spending cap is reached.',
            'contract_suspended' => 'AI actions are paused because your Tujitume contract is suspended.',
            'invoice_overdue' => 'AI actions are paused because an invoice is overdue. Pay it in Billing & AI usage to continue.',
            default => null,
        };
    }

    public function toArray(): array
    {
        return ['decision' => $this->decision, 'charge_basis' => $this->chargeBasis, 'reason' => $this->reason, 'reservation_key' => $this->reservationKey, 'shadow' => $this->shadow, 'warning' => $this->warning];
    }
}
