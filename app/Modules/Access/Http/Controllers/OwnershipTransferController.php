<?php

namespace App\Modules\Access\Http\Controllers;

use App\Models\Auth\User;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Models\OwnershipTransfer;
use App\Modules\Access\Services\OwnershipTransferService;
use Illuminate\Http\Request;

/**
 * Ownership transfer (Q-13). Only the owner starts and confirms it; only the receiver accepts; either cancels. The
 * service checks who the person is on every step.
 */
class OwnershipTransferController extends AccessController
{
    public function __construct(private OwnershipTransferService $transfers)
    {
    }

    /** GET access/ownership-transfer: the open transfer, if any (for the owner, the receiver and Super Admins) */
    public function current(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $transfer = $this->transfers->current($request->user(), $organizationId);

        return $this->ok($transfer ? 'Open transfer.' : 'No open transfer.', $transfer ? $this->payload($transfer, $request->user()) : null);
    }

    /** POST access/ownership-transfer { to_user_id, password } */
    public function start(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $data = $request->validate([
            'to_user_id' => ['required', 'integer'],
            'password' => ['required', 'string', 'max:200'],
        ]);
        $receiver = User::find((int) $data['to_user_id']);
        if (! $receiver) {
            throw new AccessRefused('Ownership can only go to an active Super Admin of your organization.', 'invalid', 422, ['errors' => ['to_user_id' => ['Choose an active Super Admin.']]]);
        }

        $transfer = $this->transfers->start($request->user(), $organizationId, $receiver, $data['password']);

        return $this->ok('We emailed you a code. Enter it to confirm the transfer.', $this->payload($transfer, $request->user()), 201);
    }

    /** POST access/ownership-transfer/{transfer}/confirm { code } */
    public function confirm(Request $request, $transfer)
    {
        $organizationId = $this->organizationId($request);
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);
        $transfer = $this->transfers->confirm($request->user(), $this->find($organizationId, $transfer), $data['code']);

        return $this->ok('Confirmed. The new owner has 7 days to accept.', $this->payload($transfer, $request->user()));
    }

    /** POST access/ownership-transfer/{transfer}/accept */
    public function accept(Request $request, $transfer)
    {
        $organizationId = $this->organizationId($request);
        $transfer = $this->transfers->accept($request->user(), $this->find($organizationId, $transfer));

        return $this->ok('You are now the owner of the organization.', $this->payload($transfer, $request->user()));
    }

    /** DELETE access/ownership-transfer/{transfer}: the owner cancels, or the receiver declines */
    public function cancel(Request $request, $transfer)
    {
        $organizationId = $this->organizationId($request);
        $transfer = $this->transfers->cancel($request->user(), $this->find($organizationId, $transfer));

        return $this->ok('The transfer was cancelled.', $this->payload($transfer, $request->user()));
    }

    private function find(int $organizationId, $id): OwnershipTransfer
    {
        $transfer = is_numeric($id) ? OwnershipTransfer::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $transfer) {
            throw new AccessRefused('Transfer not found.', 'not_found', 404);
        }

        return $transfer;
    }

    private function payload(OwnershipTransfer $t, User $viewer): array
    {
        $from = User::find($t->from_user_id);
        $to = User::find($t->to_user_id);
        $isOwner = (int) $viewer->id === (int) $t->from_user_id;
        $isReceiver = (int) $viewer->id === (int) $t->to_user_id;
        $open = $t->isOpen();

        return [
            'id' => (int) $t->id,
            'status' => $t->status,
            'from_user' => $from ? ['id' => (int) $from->id, 'name' => self::personName($from)] : null,
            'to_user' => $to ? ['id' => (int) $to->id, 'name' => self::personName($to)] : null,
            'code_expires_at' => $t->status === OwnershipTransfer::AWAITING_CODE ? $t->code_expires_at?->toISOString() : null,
            'confirmed_at' => $t->confirmed_at?->toISOString(),
            'expires_at' => $t->expires_at?->toISOString(),
            'decided_at' => $t->decided_at?->toISOString(),
            'created_at' => $t->created_at?->toISOString(),
            'can_confirm' => $open && $isOwner && $t->status === OwnershipTransfer::AWAITING_CODE,
            'can_accept' => $open && $isReceiver && $t->status === OwnershipTransfer::AWAITING_ACCEPTANCE,
            'can_cancel' => $open && ($isOwner || $isReceiver),
        ];
    }
}
