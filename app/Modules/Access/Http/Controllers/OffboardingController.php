<?php

namespace App\Modules\Access\Http\Controllers;

use App\Models\Auth\User;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Services\OffboardingService;
use Illuminate\Http\Request;

/** Offboarding a member (Q-12): see what moves, then end their membership and move their open work. */
class OffboardingController extends AccessController
{
    public function __construct(private OffboardingService $offboarding)
    {
    }

    /** GET access/members/{user}/offboarding */
    public function preview(Request $request, $user)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.delete');
        $member = $this->member($organizationId, $user);

        return $this->ok('What moves when this person is offboarded.', $this->offboarding->preview($organizationId, $member));
    }

    /** POST access/members/{user}/offboard */
    public function offboard(Request $request, $user)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'team.delete');
        $member = $this->member($organizationId, $user);
        $data = $request->validate([
            'receiver_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:500'],
            'confirm' => ['accepted'],
        ]);
        $receiver = null;
        if (! empty($data['receiver_id'])) {
            $receiver = User::find((int) $data['receiver_id']);
            if (! $receiver) {
                throw new AccessRefused('The person taking over must be an active member of your organization.', 'invalid', 422, ['errors' => ['receiver_id' => ['Choose an active member of your organization.']]]);
            }
        }

        $moved = $this->offboarding->offboard($request->user(), $organizationId, $member, $receiver, $data['reason'] ?? null);

        return $this->ok('Offboarded. Their sign-ins have ended.', ['moved' => $moved]);
    }
}
