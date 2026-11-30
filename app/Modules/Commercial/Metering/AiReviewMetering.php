<?php

namespace App\Modules\Commercial\Metering;

use App\Models\AiUsageLog;
use App\Models\Programs\Ai\ApplicationAiReview;
use App\Models\Programs\Program;
use App\Modules\Commercial\Credits\CreditGate;
use App\Modules\Commercial\Credits\GateDecision;
use App\Modules\Commercial\Credits\ThresholdAlerts;
use App\Modules\Commercial\Models\UsageEvent;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use App\Modules\Commercial\Support\OrgAccess;
use App\Service\Misc\AutomatedAccounts;
use App\Service\Misc\ErrorLogService;

/**
 * The module side of the AI pipeline seams (S1, S2, S6). Core calls these through container closures (Support\Hooks).
 *
 *   gate()   before a review runs: CreditGate pre-flight; on pause the core runner moves the review to
 *            `paused_credits` (not failed). For AI-only rounds the program owner is told at once (Q-PAUSEBEHAVIOR).
 *   meter()  after a run: ONE usage event per run (action application_review), tokens/cost summed from the run's
 *            ai_usage_logs rows (chunk, repair and failed calls are cost components, never extra charges), OCR and
 *            extraction pages as their own non-billable events (idempotent per file hash, so cached files never
 *            count twice).
 *   aiLog()  every other router call logged to ai_usage_logs (provider probes) → system usage.
 */
class AiReviewMetering
{
    public function __construct(private UsageMeter $meter = new UsageMeter(), private CreditGate $gate = new CreditGate())
    {
    }

    public static function organizationFor(?Program $program): ?int
    {
        return $program?->organizationId();
    }

    public static function referenceKey(ApplicationAiReview $review): string
    {
        // One key per run: started_at is set when a run begins, so a re-queued attempt never reuses an earlier reservation
        return 'ai_review:'.$review->id.':'.substr((string) $review->input_hash, 0, 16).':'.($review->started_at?->format('YmdHis') ?? '0');
    }

    /** @return array{pause:string}|null */
    public function gate(ApplicationAiReview $review): ?array
    {
        try {
            $review->loadMissing('round.program');
            $orgId = self::organizationFor($review->round?->program);
            if ($this->isTest($review)) return null;
            $decision = $this->gate->authorize($orgId, 'application_review', 1, ['reference_key' => self::referenceKey($review)]);
            if ($decision->allowed()) return null;
            $this->deadlineNotice($review, $decision);

            return ['pause' => $decision->message() ?? 'AI actions are paused: credits exhausted.', 'reason' => $decision->reason];
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['area' => 'commercial.gate', 'review_id' => $review->id]);

            return null; // the gate must never break the pipeline
        }
    }

    /** @param array $run {status: ready|needs_attention|failed|queued, ai_called: bool, documents: array} */
    public function meter(ApplicationAiReview $review, array $run): void
    {
        try {
            $review->loadMissing('round.program');
            $program = $review->round?->program;
            $orgId = self::organizationFor($program);
            $logs = AiUsageLog::where('evaluation_run_id', $review->id)->where('created_at', '>=', $review->started_at ?? now()->subDay())->get();
            $success = in_array($run['status'] ?? '', ['ready', 'needs_attention'], true) && ($run['ai_called'] ?? false);
            $key = self::referenceKey($review);
            $delivered = UsageEvent::where('reference_type', 'ai_review')->where('reference_id', (string) $review->id)
                ->where('usage_class', 'customer')->where('meta->input_hash', $review->input_hash)->exists();
            $ok = $logs->where('status', '!=', 'failed');
            $base = [
                'organization_id' => $orgId, 'program_id' => $program?->id, 'round_id' => $review->round_id, 'application_id' => $review->application_id,
                'user_id' => $review->initiated_by_user_id, 'reference_type' => 'ai_review', 'reference_id' => $review->id, 'attempt' => $review->attempts,
                'is_test' => $this->isTest($review),
            ];

            if ($logs->isNotEmpty() || $success || ($run['status'] ?? '') === 'failed') {
                $this->meter->record($base + [
                    'idempotency_key' => $key.':review', 'action_type' => 'application_review', 'units' => 1,
                    'status' => $success ? 'success' : 'failed', 'already_delivered' => $delivered,
                    'provider' => $ok->last()?->provider ?? $review->provider, 'model' => $ok->last()?->model ?? $review->model,
                    // provider-reported tokens from the run's ai_usage_logs, else the review's own counters (same run)
                    'tokens_in' => (int) $ok->sum('input_tokens') ?: (int) ($review->usage['tokens_in'] ?? 0),
                    'tokens_out' => (int) $ok->sum('output_tokens') ?: (int) ($review->usage['tokens_out'] ?? 0),
                    'reservation_key' => $key,
                    'meta' => ['input_hash' => $review->input_hash, 'calls' => $logs->count(), 'failed_calls' => $logs->where('status', 'failed')->count(),
                        'ai_usage_log_ids' => $logs->pluck('id')->all()],
                ]);
            } else {
                // Nothing ran (e.g. no provider): give the reservation back
                $this->meter->record($base + ['idempotency_key' => $key.':review', 'action_type' => 'application_review', 'units' => 1,
                    'status' => 'cancelled', 'reservation_key' => $key, 'meta' => ['input_hash' => $review->input_hash]]);
            }

            foreach ($run['documents'] ?? [] as $doc) {
                if (empty($doc['file_hash']) || (int) ($doc['page_count'] ?? 0) <= 0) continue;
                $isOcr = ($doc['method'] ?? '') === 'ocr' || ($doc['status'] ?? '') === 'ocr_ok';
                $this->meter->record($base + [
                    'idempotency_key' => 'doc_extract:'.$doc['file_hash'].':'.($orgId ?? 0), 'action_type' => $isOcr ? 'ocr_page' : 'document_analysis',
                    'units' => (int) $doc['page_count'], 'pages' => (int) $doc['page_count'], 'ocr_pages' => $isOcr ? (int) $doc['page_count'] : 0,
                    'status' => in_array($doc['status'] ?? '', ['ok', 'ocr_ok'], true) ? 'success' : 'failed', 'provider' => null,
                    'reference_type' => 'document', 'reference_id' => substr((string) $doc['file_hash'], 0, 64),
                    'meta' => ['method' => $doc['method'] ?? null, 'review_id' => $review->id],
                ]);
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['area' => 'commercial.meter.review', 'review_id' => $review->id]);
        }
    }

    public function aiLog(AiUsageLog $log): void
    {
        if ($log->operation === 'review') return; // metered per run by meter()
        $orgId = $log->workspace_id ? \App\Models\Organizations\Workspace::whereKey($log->workspace_id)->value('organization_id') : null;
        $this->meter->record([
            'idempotency_key' => 'ai_usage_log:'.$log->id, 'organization_id' => $orgId, 'program_id' => $log->program_id, 'user_id' => $log->user_id,
            'action_type' => ActionCatalog::actionFor((string) $log->operation), 'units' => 1, 'status' => $log->status === 'failed' ? 'failed' : 'success',
            'system' => $log->operation === 'provider_probe', 'provider' => $log->provider, 'model' => $log->model,
            'tokens_in' => (int) $log->input_tokens, 'tokens_out' => (int) $log->output_tokens, 'reference_type' => 'ai_usage_log', 'reference_id' => $log->id,
        ]);
    }

    /** Import AI and Google Form guessing (M10/M11): metered, non-billable (Q-IMPORTAI). */
    public function task(array $usage): void
    {
        $user = isset($usage['user_id']) ? \App\Models\Auth\User::find($usage['user_id']) : null;
        $this->meter->record([
            'idempotency_key' => $usage['idempotency_key'] ?? ('ai_task:'.($usage['operation'] ?? 'task').':'.($usage['request_id'] ?? uniqid('', true))),
            'organization_id' => $usage['organization_id'] ?? OrgAccess::organizationId($user) ?? $user?->organization_id,
            'program_id' => $usage['program_id'] ?? null, 'user_id' => $usage['user_id'] ?? null,
            'action_type' => ActionCatalog::actionFor((string) ($usage['operation'] ?? 'task')), 'units' => 1,
            'status' => $usage['status'] ?? 'success', 'provider' => $usage['provider'] ?? null, 'model' => $usage['model'] ?? null,
            'tokens_in' => (int) ($usage['tokens_in'] ?? 0), 'tokens_out' => (int) ($usage['tokens_out'] ?? 0),
            'text_chars' => $usage['text_chars'] ?? null, 'output_chars' => $usage['output_chars'] ?? null,
            'reference_type' => $usage['reference_type'] ?? ($usage['operation'] ?? null), 'reference_id' => $usage['reference_id'] ?? null,
        ]);
    }

    /** May a paused review run again now? (S6) */
    public function mayResume(ApplicationAiReview $review): bool
    {
        $review->loadMissing('round.program');

        return ! $this->gate->pauseState(self::organizationFor($review->round?->program))['paused'];
    }

    private function isTest(ApplicationAiReview $review): bool
    {
        $application = $review->application;

        return $application && method_exists(AutomatedAccounts::class, 'forApplication') && AutomatedAccounts::forApplication($application);
    }

    private function deadlineNotice(ApplicationAiReview $review, GateDecision $decision): void
    {
        $round = $review->round;
        if (! $round || ! method_exists($round, 'isAiOnly') || ! $round->isAiOnly() || ! $decision->contractId) return;
        if (! ThresholdAlerts::once($decision->contractId, now()->toDateString(), 'paused_round_'.$round->id)) return;
        $owner = $round->program?->owner ?? \App\Models\Auth\User::find($round->program?->user_id);
        $recipients = collect([$owner])->filter()->merge(OrgAccess::accountAdmins((int) ($decision->contractId ? \App\Modules\Commercial\Models\Contract::whereKey($decision->contractId)->value('organization_id') : 0)))->unique('id');
        app(CommercialNotifier::class)->customer('commercial.ai_paused_deadline', $recipients, [
            'round_name' => $round->round_name ?? 'this round', 'review_end' => optional($round->review_period_end)->toDateString() ?? 'soon',
        ]);
    }
}
