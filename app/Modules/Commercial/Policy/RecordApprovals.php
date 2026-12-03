<?php

namespace App\Modules\Commercial\Policy;

use App\Modules\Commercial\Credits\CreditLedger;
use App\Modules\Commercial\Models\AiCostRate;
use App\Modules\Commercial\Models\AllocationRule;
use App\Modules\Commercial\Models\Approval;
use App\Modules\Commercial\Models\Contract;
use App\Modules\Commercial\Models\Policy;
use App\Modules\Commercial\Models\RateCard;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Support\Audit;
use App\Modules\Commercial\Support\StaffAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Policy, rate-card, cost-rate and allocation-rule changes go through approvals too (Section 4), with four-eyes:
 * draft → pending_approval → active (the previous active version is retired) | rejected (back to draft).
 * Manual credit adjustments (goodwill / adjustment) are approval requests executed on approval.
 * In one-admin mode a request is decided at once by the same person (still recorded and audited).
 */
class RecordApprovals
{
    public const TYPES = ['policy' => Policy::class, 'rate_card' => RateCard::class, 'ai_cost_rate' => AiCostRate::class, 'allocation_rule' => AllocationRule::class];

    public function request(string $type, Model $record, int $adminId): Approval
    {
        if ($record->status !== 'draft') throw new \DomainException('record_not_editable');
        if ($record instanceof Policy && (new PricingPolicy($record))->missing()) throw new \DomainException('policy_values_missing_for_activation');
        if ($record instanceof RateCard && $record->lines()->count() === 0) throw new \DomainException('reference_costs_missing');

        return DB::transaction(function () use ($type, $record, $adminId) {
            $record->update(['status' => 'pending_approval']);
            Audit::record($type.'.approval_requested', $record, ['status' => 'draft'], ['status' => 'pending_approval']);
            $approval = Approval::create(['subject_type' => $type, 'subject_id' => $record->id, 'requested_by' => $adminId]);

            return StaffAccess::single() ? $this->decide($approval, $adminId, true) : $approval;
        });
    }

    public function decide(Approval $approval, int $adminId, bool $approve, ?string $comment = null): Approval
    {
        if ($approval->decision !== null) throw new \DomainException('record_not_pending');
        if (! StaffAccess::single() && (int) $approval->requested_by === $adminId) throw new \DomainException('four_eyes');

        return DB::transaction(function () use ($approval, $adminId, $approve, $comment) {
            if ($approval->subject_type === 'credit_adjustment') {
                if ($approve) $this->executeAdjustment($approval, $adminId);
            } else {
                $class = self::TYPES[$approval->subject_type] ?? throw new \DomainException('record_not_pending');
                $record = $class::lockForUpdate()->findOrFail($approval->subject_id);
                if ($record->status !== 'pending_approval') throw new \DomainException('record_not_pending');
                if ($approve) {
                    $this->retirePrevious($record);
                    $extra = in_array('approved_by', $record->getConnection()->getSchemaBuilder()->getColumnListing($record->getTable()), true) ? ['approved_by' => $adminId] : [];
                    if (in_array('activated_at', $record->getConnection()->getSchemaBuilder()->getColumnListing($record->getTable()), true)) $extra['activated_at'] = now();
                    $record->update(['status' => 'active'] + $extra);
                } else {
                    $record->update(['status' => 'draft']);
                }
                Audit::record($approval->subject_type.($approve ? '.approved' : '.rejected'), $record, ['status' => 'pending_approval'], ['status' => $record->status, 'comment' => $comment]);
            }
            $approval->update(['decided_by' => $adminId, 'decision' => $approve ? 'approved' : 'rejected', 'comment' => $comment, 'decided_at' => now()]);

            return $approval->fresh();
        });
    }

    /** Manual allot / adjustment request (executed when another approver approves; at once in one-admin mode). */
    public function requestAdjustment(Contract $contract, string $source, string $credits, string $reason, ?string $expiresAt, int $adminId): Approval
    {
        return DB::transaction(function () use ($contract, $source, $credits, $reason, $expiresAt, $adminId) {
            $approval = Approval::create(['subject_type' => 'credit_adjustment', 'subject_id' => $contract->id, 'requested_by' => $adminId,
                'violations' => ['source' => $source, 'credits' => Credits::of($credits)->value, 'reason' => $reason, 'expires_at' => $expiresAt]]);
            Audit::record('credits.adjustment_requested', $contract, null, $approval->violations);

            return StaffAccess::single() ? $this->decide($approval, $adminId, true) : $approval;
        });
    }

    private function executeAdjustment(Approval $approval, int $adminId): void
    {
        $p = $approval->violations;
        $contract = Contract::findOrFail($approval->subject_id);
        $credits = Credits::of($p['credits']);
        $ledger = new CreditLedger();
        $key = 'approval:'.$approval->id;
        if ($p['source'] === 'goodwill' || ($p['source'] === 'adjustment' && $credits->isPositive())) {
            $ledger->allot($contract, $p['source'], $credits, now(), ! empty($p['expires_at']) ? \Carbon\Carbon::parse($p['expires_at'])->endOfDay() : null, $key,
                ['note' => $p['reason'], 'created_by' => $adminId, 'price_minor' => 0]);
        } else {
            $ledger->adjust($contract, $credits, $key, $p['reason'], $adminId);
        }
        if ($contract->organization_id) app(\App\Modules\Commercial\Credits\PausedWork::class)->resume((int) $contract->organization_id);
    }

    private function retirePrevious(Model $record): void
    {
        $q = $record::query()->where('status', 'active')->where('id', '!=', $record->id);
        if ($record instanceof AiCostRate) $q->where('provider', $record->provider)->where('model', $record->model)->where('unit', $record->unit);
        if ($record instanceof AllocationRule) $q->where('component', $record->component);
        $q->update(['status' => 'retired', 'updated_at' => now()]);
        if ($record instanceof AiCostRate || $record instanceof AllocationRule) {
            // close the previous effective window the day before the new one starts
            $record::query()->where('status', 'retired')->whereNull('effective_to')->where('effective_from', '<', $record->effective_from)
                ->when($record instanceof AiCostRate, fn ($q) => $q->where('provider', $record->provider)->where('model', $record->model)->where('unit', $record->unit))
                ->when($record instanceof AllocationRule, fn ($q) => $q->where('component', $record->component))
                ->update(['effective_to' => \Carbon\Carbon::parse($record->effective_from)->subDay()->toDateString()]);
        }
    }
}
