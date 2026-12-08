<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Service\Account\ActionAcknowledgement;
use App\Service\Account\RegisterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RegisterController extends Controller
{
    public function __construct(
        private RegisterService $registerService
    ) {}

    public function register(Request $request)
    {
        $request->validate([
            'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
            'accept_terms' => ['required', 'accepted'],
            'consent_locale' => ['nullable', 'in:en,sw'],
        ]);

        return DB::transaction(function () use ($request) {
            $response = match ((int) $request->user_type_id) {
                1 => $this->registerService->registerBusinessOwner($request),
                2 => $this->registerService->registerInvestor($request),
                3 => $this->registerService->registerServiceProvider($request),
                4 => $this->registerService->registerOrganization($request),
                5 => $this->registerService->registerCapital($request),
                default => response()->json(['error' => 'Invalid user type'], 422),
            };
            if ($response->getStatusCode() === 201) {
                $userId = data_get($response->getData(true), 'user.id');
                if (! $userId) {
                    throw new \LogicException('Registration did not return the created user ID.');
                }
                ActionAcknowledgement::record((int) $userId, 'account_creation', $request->input('consent_locale') === 'sw' ? ActionAcknowledgement::ACCOUNT_STATEMENT_SW : ActionAcknowledgement::ACCOUNT_STATEMENT, [
                        'terms' => ['url' => 'https://tujitume.com/terms', 'version' => ActionAcknowledgement::TUJITUME_POLICY_VERSION],
                        'privacy' => ['url' => 'https://tujitume.com/privacy-policy', 'version' => ActionAcknowledgement::TUJITUME_POLICY_VERSION],
                    ], 'user', (int) $userId);
            }

            return $response;
        });
    }

    public function registerExternalReviewer(Request $request)
    {
        $request->validate([
            'user_type_id' => ['required', 'integer', 'in:6'],
            'organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'email' => ['required', 'email'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
        ]);

        return $this->registerService->registerExternalReviewer($request);
    }

    public function switchExternalReviewerToServiceProvider(Request $request)
    {
        return $this->registerService->switchExternalReviewerToServiceProvider($request);
    }

    public function registerOrgTeamMember(Request $request)
    {
        $request->validate([
            'user_type_id' => ['required', 'integer', 'in:4,6'],
            'organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'role_id' => ['required_if:user_type_id,4', 'integer', 'exists:roles,id'],
            'email' => ['required', 'email'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
        ]);

        return $this->registerService->registerOrgRoleUser($request);
    }
}
