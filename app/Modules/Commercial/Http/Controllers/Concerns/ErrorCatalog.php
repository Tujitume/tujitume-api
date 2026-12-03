<?php

namespace App\Modules\Commercial\Http\Controllers\Concerns;

/** HTTP status and default message per errors.code (kept out of the Responds trait: traits cannot hold constants before PHP 8.2). */
final class ErrorCatalog
{
    public const STATUS = [
        'not_account_admin' => 403, 'four_eyes' => 403, 'no_contract' => 404, 'mpesa_unavailable' => 502, 'fx_unavailable' => 503,
        'cap_required' => 422, 'auto_recharge_unavailable' => 422, 'invalid_control' => 422, 'approved_up_to_required' => 422, 'amount_invalid' => 422,
    ];

    public const MESSAGES = [
        'proposal_blocked' => 'Fix the points below before sending the proposal.',
        'concession_required' => 'Some items are below the standard price and need a reason and an end date.',
        'policy_values_missing' => 'Fill in Pricing settings first, then send the proposal.',
        'four_eyes' => 'Someone other than the preparer must decide this.',
        'proposal_not_editable' => 'Only a draft or returned proposal can be changed or submitted.',
        'proposal_not_pending' => 'This proposal is not awaiting approval.',
        'proposal_not_approved' => 'Only an approved proposal can be sent.',
        'proposal_not_acceptable' => 'This proposal can no longer be accepted.',
        'proposal_superseded' => 'There is a newer version of this proposal. Change that one instead.',
        'proposal_accepted' => 'An accepted proposal cannot be changed; create a renewal or a new proposal.',
        'proposal_pending_approval' => 'Wait for the approval decision before editing.',
        'proposal_not_accepted' => 'Create a contract only from an accepted proposal.',
        'contract_exists' => 'A contract already exists for this proposal.',
        'organization_locked' => 'The organization cannot be changed after the contract is launched.',
        'organization_not_linked' => 'Link the organization to the contract first.',
        'end_before_start' => 'The end date must be after the start date.',
        'contract_not_pending' => 'Only a pending contract can be launched.',
        'launch_checklist_incomplete' => 'Complete the launch checklist first.',
        'invalid_transition' => 'That status change is not allowed.',
        'invalid_status' => 'That status does not exist.',
        'lost_reason_required' => 'Say why the request is closed.',
        'request_not_open' => 'This request is no longer open.',
        'request_locked' => 'We are already working on this request, so it can no longer be changed. Reply to our email if something needs to change.',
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
        'policy_values_missing_for_activation' => 'Fill in every value of the pricing settings first.',
        'reference_costs_missing' => 'Fill in what each AI action costs first (Pricing settings).',
    ];
}
