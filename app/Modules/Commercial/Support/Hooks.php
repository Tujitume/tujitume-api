<?php

namespace App\Modules\Commercial\Support;

/**
 * Names of the container bindings core code calls through (approved seams). Core never references a module class:
 * it checks `app()->bound(<name>)` and calls the closure, so deleting the module (and its provider line) leaves core
 * working unchanged.
 *
 *   commercial.contract_access   fn(User): bool                          SubscriptionAccess::active()
 *   commercial.ai_review_gate    fn(ApplicationAiReview): ?array         AiReviewRunner (pre-flight; ['pause' => msg] to pause)
 *   commercial.ai_review_meter   fn(ApplicationAiReview, array): void    AiReviewRunner (after a run)
 *   commercial.ai_log_meter      fn(AiUsageLog): void                    AiUsageTrackingService (non-review calls)
 *   commercial.ai_task_meter     fn(array $usage): void                  import AI fixer, Google Form guesser
 *   commercial.ai_review_resume  fn(ApplicationAiReview): bool           AiReviewsSweep (may a paused review resume?)
 *   commercial.lead_from_demo    fn(DemoRequest): void                   DemoRequestService::submit
 */
final class Hooks
{
    public const CONTRACT_ACCESS = 'commercial.contract_access';
    public const AI_REVIEW_GATE = 'commercial.ai_review_gate';
    public const AI_REVIEW_METER = 'commercial.ai_review_meter';
    public const AI_LOG_METER = 'commercial.ai_log_meter';
    public const AI_TASK_METER = 'commercial.ai_task_meter';
    public const AI_REVIEW_RESUME = 'commercial.ai_review_resume';
    public const LEAD_FROM_DEMO = 'commercial.lead_from_demo';
}
