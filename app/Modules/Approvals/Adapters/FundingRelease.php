<?php

namespace App\Modules\Approvals\Adapters;

use App\Http\Controllers\Program\ProgramDisbursementController;
use App\Http\Resources\ApiResponseResource;
use App\Models\Auth\User;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Features;
use App\Modules\Approvals\ActionFailed;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Contracts\ApprovalHandler;
use App\Modules\Approvals\Contracts\ProvidesContext;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Services\Engine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The first adapter (Q-04): releasing a milestone's funds (funding.pay) with an amount threshold.
 *
 *   POST programs/milestones/{milestone}/release-funds runs every check it always ran, then asks intercept(): when an
 *   active template's steps apply to {amount, currency: KES}, the release is sent for approval (202) and no money
 *   moves. After the last approval, approved() runs the same release again, as the person who asked for it, through
 *   the same controller (so every check runs again: the creator, the milestone's status and order, the wallets and
 *   the balance), exactly once (Engine::runAction claims it under a row lock).
 *
 * The card paths (program-milestone, program-milestone-release-bulk) charge a single-use card token at once, so they
 * cannot wait: while a template covers them they are refused with 409 approval_required.
 */
final class FundingRelease implements ApprovalHandler, ProvidesContext
{
    public const PERMISSION = 'funding.pay';

    /** The approval request whose release is running now (the release lets itself through) */
    private static ?int $running = null;

    /** The release's own answer, when it ran inside the submit (a bypass) */
    private static ?JsonResponse $lastResponse = null;

    /** The values a template's conditions can test (the editor offers them) */
    public static function contextFields(): array
    {
        return [['field' => 'amount', 'type' => 'number', 'unit' => 'KES'], ['field' => 'currency', 'type' => 'text', 'values' => ['KES']]];
    }

    // ── The seams ────────────────────────────────────────────────────────────────────────────────────────

    /** null: release as today. A response: stop and answer it (202 sent for approval, or a refusal). */
    public static function intercept(Request $request, ProgramMilestone $milestone, int $amountKes): ?JsonResponse
    {
        if (self::$running !== null) {
            return null;
        }
        $user = $request->user();
        $program = $milestone->application?->program;
        $organizationId = $program?->organizationId();
        if (! $user || ! $program || ! $organizationId) {
            return null;
        }
        $context = ['amount' => $amountKes, 'currency' => 'KES', 'program_id' => (int) $program->id];
        if (! ApprovalGate::requires((int) $organizationId, self::PERMISSION, (int) $program->id, $context)) {
            return null;
        }
        $payload = ['type' => (string) $request->input('type')];

        try {
            $open = ApprovalGate::openFor($milestone);
            if ($open && $open->status === ApprovalRequest::PENDING) {
                return self::sent($open, 'This release is already waiting for approval.');
            }
            if ($open) { // returned for changes: the submitter's new click sends it again
                if ((int) $open->submitted_by !== (int) $user->id) {
                    throw new AccessRefused('This release was sent back for changes to the person who asked for it.', 'approval_returned', 409, ['approval_request_id' => (int) $open->id]);
                }

                return self::after(app(Engine::class)->resubmit($user, $open, $payload));
            }

            return self::after(ApprovalGate::submit($user, self::PERMISSION, $milestone, $context, $payload));
        } catch (AccessRefused $e) {
            return $e->render();
        } finally {
            self::$lastResponse = null;
        }
    }

    /** The card paths: null to go on, or 409 when an approval would be needed (a card charge cannot wait for it) */
    public static function holdCardRelease(?User $user, ProgramMilestone $milestone, float $amountKes): ?JsonResponse
    {
        $program = $milestone->application?->program;
        $organizationId = $program?->organizationId();
        if (! $user || ! $program || ! $organizationId) {
            return null;
        }
        $context = ['amount' => (int) round($amountKes), 'currency' => 'KES', 'program_id' => (int) $program->id];
        if (! ApprovalGate::requires((int) $organizationId, self::PERMISSION, (int) $program->id, $context)) {
            return null;
        }

        return (new AccessRefused('This release needs approval first. Release it from the program wallet to send it for approval; a card payment cannot wait for approvers.',
            'approval_required', 409))->render();
    }

    private static function after(ApprovalRequest $approval): JsonResponse
    {
        if ($approval->status === ApprovalRequest::APPROVED) { // a bypass role, or no step applies any more: it ran now
            if (self::$lastResponse) {
                return self::$lastResponse;
            }
            if ($approval->action_status === ApprovalRequest::ACTION_FAILED) {
                return response()->json(['message' => (string) $approval->action_error], 422);
            }
        }

        return self::sent($approval, 'Sent for approval. The funds are released after the last approval.');
    }

    private static function sent(ApprovalRequest $approval, string $message): JsonResponse
    {
        return ApiResponseResource::success($message, ['approval_request_id' => (int) $approval->id, 'status' => 'pending_approval'], 202);
    }

    // ── The handler ──────────────────────────────────────────────────────────────────────────────────────

    public function approved(ApprovalRequest $request): void
    {
        $milestone = ProgramMilestone::find($request->subject_id);
        if (! $milestone) {
            throw new ActionFailed('The milestone no longer exists.');
        }
        $submitter = User::find($request->submitted_by);
        if (! $submitter) {
            throw new ActionFailed('The person who asked for this release no longer has an account.');
        }
        if (Features::onFor($submitter) && ! AccessEngine::can($submitter, self::PERMISSION, $milestone)) {
            throw new ActionFailed('The person who asked for this release may no longer release funds.');
        }
        $amount = (int) round((float) $milestone->amount);
        if ($amount !== (int) ($request->context['amount'] ?? -1)) {
            throw new ActionFailed('The milestone amount changed after it was approved. Send it for approval again.');
        }

        $type = (string) ($request->payload['type'] ?? 'pay_from_wallet');
        $response = self::runAs($submitter, $milestone, $type, (int) $request->id);
        $body = (array) $response->getData(true);
        if ($response->getStatusCode() !== 200) {
            throw new ActionFailed((string) ($body['message'] ?? 'The release could not be started.'));
        }
        self::$lastResponse = $response;

        AccessAudit::log((int) $request->organization_id, $submitter, 'approval_funds_released', 'approval_request', $request->id, $request->label, [
            'milestone_id' => ['old' => null, 'new' => (int) $milestone->id],
            'amount' => ['old' => null, 'new' => $amount],
            'currency' => ['old' => null, 'new' => 'KES'],
            'type' => ['old' => null, 'new' => $type],
            'reference' => ['old' => null, 'new' => $body['reference'] ?? null],
        ]);
    }

    public function rejected(ApprovalRequest $request): void
    {
        // Nothing moved: the milestone stays ready for release
    }

    public function returned(ApprovalRequest $request): void
    {
        // Nothing moved: the submitter fixes the milestone and releases again (which resubmits)
    }

    public function label(Model $subject): string
    {
        /** @var ProgramMilestone $subject */
        $application = $subject->application;
        $who = $application?->startup_name ?: ($application?->contact_person_name ?: 'application #'.$subject->app_id);

        return 'Release of KES '.number_format((float) $subject->amount, 0).' for milestone '.($subject->sequence_order ?: $subject->id).' of '.$who;
    }

    /** The amount, the route and who is paid (their payment details only as a hash) */
    public function snapshot(Model $subject): array
    {
        /** @var ProgramMilestone $subject */
        $supplier = $subject->suppliers()->with('supplierDirectory')->first();
        $route = $supplier?->payment_route ?? 'direct_to_applicant';
        $directory = $supplier?->supplierDirectory;
        $payee = $route === 'direct_to_supplier' && $directory
            ? [$directory->id, $directory->payment_method, $directory->lipr_wallet, $directory->lipr_mobile_number, $directory->mpesa_paybill_number,
                $directory->mpesa_paybill_account, $directory->mpesa_till_number, $directory->bank_account_number]
            : [$subject->application?->sme?->lipr_wallet];

        return [
            'milestone_id' => (int) $subject->id,
            'application_id' => (int) $subject->app_id,
            'amount' => (int) round((float) $subject->amount),
            'currency' => 'KES',
            'route' => $route,
            'supplier_id' => $supplier?->supplier_id ? (int) $supplier->supplier_id : null,
            'payee' => hash('sha256', (string) json_encode($payee)),
        ];
    }

    public function context(Model $subject): array
    {
        /** @var ProgramMilestone $subject */
        return ['amount' => (int) round((float) $subject->amount), 'currency' => 'KES'];
    }

    /** The release exactly as the submitter would run it: their account, the same controller and checks */
    private static function runAs(User $submitter, ProgramMilestone $milestone, string $type, int $requestId): JsonResponse
    {
        $http = Request::create('/api/v1/programs/milestones/'.$milestone->id.'/release-funds', 'POST', ['type' => $type]);
        $http->headers->set('Accept', 'application/json');
        $http->setUserResolver(fn () => $submitter);
        $previousRequest = app()->bound('request') ? app('request') : null;
        $guard = auth()->guard();
        $previousUser = $guard->hasUser() ? $guard->user() : null;

        self::$running = $requestId;
        try {
            app()->instance('request', $http);
            $guard->setUser($submitter);
            $response = app(ProgramDisbursementController::class)->releaseFunds($http, $milestone->fresh());
        } finally {
            self::$running = null;
            if ($previousRequest) {
                app()->instance('request', $previousRequest);
            }
            if ($previousUser) {
                $guard->setUser($previousUser);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }

        return $response instanceof JsonResponse ? $response : response()->json(['message' => 'The release could not be started.'], 500);
    }
}
