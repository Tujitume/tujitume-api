<?php

namespace App\Modules\Commercial\Http\Controllers\Concerns;

use App\Http\Resources\ApiResponseResource;
use App\Modules\Commercial\Pricing\ProposalBlocked;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/** Common envelope (ApiResponseResource) with machine-readable reasons in errors.code (D-007). */
trait Responds
{
    protected function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return ApiResponseResource::success($message, $data, $status);
    }

    protected function fail(string $code, string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return ApiResponseResource::error($message, ['code' => $code] + $extra, $status);
    }

    /** Domain exceptions carry a code (optionally "code:message"). */
    protected function domain(\DomainException $e, int $status = 409): JsonResponse
    {
        if ($e instanceof ProposalBlocked) {
            return $this->fail($e->getMessage(), self::MESSAGES[$e->getMessage()] ?? 'This action is blocked by pricing guardrails.', 422, ['violations' => $e->violations]);
        }
        [$code, $message] = array_pad(explode(':', $e->getMessage(), 2), 2, null);

        return $this->fail($code, $message ?: (self::MESSAGES[$code] ?? 'This action is not allowed now.'), self::STATUS[$code] ?? $status);
    }

    protected function paginated(LengthAwarePaginator $p, callable $map): array
    {
        return ['items' => collect($p->items())->map($map)->values()->all(),
            'pagination' => ['current_page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage()]];
    }

    protected function perPage(): int
    {
        return max(1, min(100, (int) request('per_page', 15)));
    }

    private const STATUS = [
        'not_account_admin' => 403, 'four_eyes' => 403, 'no_contract' => 404, 'mpesa_unavailable' => 502, 'fx_unavailable' => 503,
        'cap_required' => 422, 'auto_recharge_unavailable' => 422, 'invalid_control' => 422, 'approved_up_to_required' => 422, 'amount_invalid' => 422,
    ];

    private const MESSAGES = [
        'proposal_blocked' => 'The proposal breaks a pricing guardrail. Fix the blocking items first.',
        'concession_required' => 'Some items need a recorded concession (reason and expiry date) before approval.',
        'policy_values_missing' => 'The pricing policy is missing approved values, so no proposal can be approved yet.',
        'four_eyes' => 'Someone other than the preparer must decide this.',
        'proposal_not_editable' => 'Only a draft or returned proposal can be changed or submitted.',
        'proposal_not_pending' => 'This proposal is not awaiting approval.',
        'proposal_not_approved' => 'Only an approved proposal can be sent.',
        'proposal_not_acceptable' => 'This proposal can no longer be accepted.',
        'proposal_accepted' => 'An accepted proposal cannot be changed; create a renewal or a new proposal.',
        'proposal_pending_approval' => 'Wait for the approval decision before editing.',
        'proposal_not_accepted' => 'Create a contract only from an accepted proposal.',
        'contract_exists' => 'A contract already exists for this proposal.',
        'contract_not_pending' => 'Only a pending contract can be launched.',
        'launch_checklist_incomplete' => 'Complete the launch checklist first.',
        'invalid_transition' => 'That status change is not allowed.',
        'request_not_open' => 'This request is no longer open.',
        'approved_up_to_required' => 'Set the maximum pay-as-you-go amount to approve.',
        'invoice_not_payable' => 'This invoice has nothing to pay.',
        'mpesa_unavailable' => 'M-Pesa is not available right now. Please try again shortly.',
        'fx_unavailable' => 'The exchange rate is not available right now.',
        'cap_required' => 'Capped pay-as-you-go needs a monthly spending cap.',
        'auto_recharge_unavailable' => 'Auto-recharge is not available yet.',
        'invalid_control' => 'Choose hard stop, administrator approval or capped pay-as-you-go.',
        'not_account_admin' => 'Only your organization\'s account administrator can do this.',
        'no_contract' => 'Your organization has no commercial contract.',
        'record_not_editable' => 'Only a draft can be changed.',
        'record_not_pending' => 'This record is not awaiting approval.',
        'policy_values_missing_for_activation' => 'Set every required policy value before requesting approval.',
        'reference_costs_missing' => 'Set reference costs for the billable action types first.',
    ];
}
