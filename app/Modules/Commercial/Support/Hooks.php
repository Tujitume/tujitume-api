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
 *   commercial.ai_action_gate    fn(?int $orgId, string $action): ?string  DocumentVerifier (pre-flight; a message when credits block it)
 *   commercial.ai_review_resume  fn(ApplicationAiReview): bool           AiReviewsSweep (may a paused review resume?)
 *   commercial.ai_choice         fn(int $organizationId): ?string        AiRoundSettings (null: AI review may be chosen; else why not)
 *   commercial.request_gate      fn(array $data, ?string $ip): ?array    DemoRequestController::store (null: not handled; ['proceed' => true]; or ['status', 'body'] to answer)
 *   commercial.lead_from_demo    fn(DemoRequest): ?array                 DemoRequestService::submit (['lead_id', 'emailed', 'message']: the customer was sent their link)
 *   commercial.request_status    fn(int[] $demoRequestIds): array        admin Demo Requests pages (by id: ['url', 'reference', 'step'] of requests handled in Commercial)
 *   commercial.lead_for_demo     fn(DemoRequest, string $kind, ?int $adminId): array  admin demo page: the team starts a proposal / pilot for a demo's person (['lead_id', 'url'])
 *   commercial.leads_for_demo    fn(DemoRequest): array                  admin demo page: proposals / pilots for that demo's person (['url', 'reference', 'source', 'step'])
 *   commercial.todo_count        fn(): int                               admin menu badge (requests, or approvals with four eyes, waiting for staff)
 *   commercial.invitation_info   fn(OrganizationUserRole): ?array        UserController invitation page (['password_only', 'next', 'can_resend'])
 *   commercial.invitation_resend fn(OrganizationUserRole): bool          UserController, a new link for an expired one
 */
final class Hooks
{
    public const CONTRACT_ACCESS = 'commercial.contract_access';
    public const AI_REVIEW_GATE = 'commercial.ai_review_gate';
    public const AI_REVIEW_METER = 'commercial.ai_review_meter';
    public const AI_LOG_METER = 'commercial.ai_log_meter';
    public const AI_TASK_METER = 'commercial.ai_task_meter';
    public const AI_ACTION_GATE = 'commercial.ai_action_gate';
    public const AI_REVIEW_RESUME = 'commercial.ai_review_resume';
    public const AI_CHOICE = 'commercial.ai_choice';
    public const REQUEST_GATE = 'commercial.request_gate';
    public const LEAD_FROM_DEMO = 'commercial.lead_from_demo';
    public const REQUEST_STATUS = 'commercial.request_status';
    public const LEAD_FOR_DEMO = 'commercial.lead_for_demo';
    public const LEADS_FOR_DEMO = 'commercial.leads_for_demo';
    public const TODO_COUNT = 'commercial.todo_count';
    public const INVITATION_INFO = 'commercial.invitation_info';
    public const INVITATION_RESEND = 'commercial.invitation_resend';
}
