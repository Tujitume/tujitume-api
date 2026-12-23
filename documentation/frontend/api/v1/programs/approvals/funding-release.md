## Funding release and ApprovalGate

### The funding release adapter (Q-04)

`POST /api/v1/programs/milestones/{milestone}/release-funds` (`funding.pay`) keeps every check it always had: the program's creator (or the owner, a Super Admin or an Admin), escrow funding, the milestone ready and in order, the applicant's or supplier's account, the organization wallet, the program wallet balance with the fee.

After those checks, if an active `funding.pay` template has a step that applies to `{amount: <milestone amount in KES>, currency: "KES"}`:

```json
HTTP/1.1 202 Accepted
{
  "success": true,
  "message": "Sent for approval. The funds are released after the last approval.",
  "data": { "approval_request_id": 7, "status": "pending_approval" }
}
```

- No money moves and the milestone stays "ready for release".
- Releasing again while it waits answers the same `202`. After a "return for changes", the same person releasing again resubmits it; anyone else gets `409 approval_returned`.
- After the last approval, the same release runs **once**, as the person who asked for it, with every check above run again. The audit log gets `approval_funds_released` (amount, type, reference).
- If the milestone's amount, payee or route changed in between, the approval is void (`subject_changed`) and no money moves.
- If the release fails then (the wallet is short, say), the request keeps its approvals with `action_status: failed`; the submitter retries after fixing it.
- A submitter holding a bypass role releases at once (`200`, as today), recorded as `approval_bypassed`.
- With the module off, no template, or no step that applies, the release answers exactly as before (`200` with the reference).

The card paths (`POST /programs/program-milestone`, `POST /programs/program-milestone-release-bulk`) charge a single-use card token immediately, so they cannot wait. While a template covers the release they answer `409` with `errors.code: approval_required`; otherwise they work as before. The app does not use them.

### ApprovalGate (for other modules)

```php
use App\Modules\Approvals\ApprovalGate;

// In the module's service provider: who acts when it is approved
ApprovalGate::handler('library.publish', LibraryPublishHandler::class); // implements Contracts\ApprovalHandler

// Where the action happens
if (ApprovalGate::requires($organizationId, 'library.publish', $programId, ['type' => 'video'])) {
    $request = ApprovalGate::submit($user, 'library.publish', $item, ['type' => 'video'], ['publish_at' => '2027-01-10']);
    return 202; // the handler's approved() publishes it after the last approval
}
```

| Method | Does |
|---|---|
| `requires(int $organizationId, string $permission, ?int $programId = null, array $context = []): bool` | An active template with a step that applies. False while the module is off |
| `submit(User $submitter, string $permission, Model $subject, array $context = [], array $payload = []): ApprovalRequest` | Starts a request (`already_open` 409 if one is open for the record; `no_approvers` 422). A bypass is approved and acted on at once |
| `handler(string $permission, string $handlerClass): void` | Registers the adapter |
| `openFor(Model $subject): ?ApprovalRequest` | The pending or returned request of a record |
| `pendingTasksOf(int $userId, int $organizationId): Collection` | The inbox items (as `GET /approvals/inbox`) |
| `reassign(int $organizationId, int $fromUserId, int $toUserId, ?array $requestIds = null, ?User $by = null): int` | Moves open decisions; returns how many moved |
| `resolveDelegatesWith(callable $resolver): void` | `fn (int $approverId, int $organizationId, string $permission, ?int $programId): ?int`; the delegate decides "on behalf of" |
| `subjectChanged(Model $subject): int` | Voids at once the open approvals of a record whose material fields changed |

`Contracts\ApprovalHandler`: `approved()` (do the action; throw `ActionFailed` to say it could not), `rejected()`, `returned()`, `label()`, `snapshot()` (the material fields). Optional: `Contracts\EditableSubject` (`editableFields()`, `applyEdits()`) and `Contracts\ProvidesContext` (`context()`, read again on resubmission).
