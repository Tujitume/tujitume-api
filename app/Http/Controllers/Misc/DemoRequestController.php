<?php

namespace App\Http\Controllers\Misc;

use App\Http\Controllers\Controller;
use App\Models\DemoRequest;
use App\Models\ProgramRegistrationInvite;
use App\Service\DemoRequests\DemoAccountHandoff;
use App\Service\DemoRequests\DemoRequestService;
use App\Service\Account\MarketingSubscription;
use App\Service\Misc\ErrorLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Public side of the landing-page request form, the one-time sign-up link, and the trial account's
 * "Get full access" button. The admin side is Admin\DemoRequestAdminController.
 */
class DemoRequestController extends Controller
{
    public function __construct(private DemoRequestService $requests)
    {
        parent::__construct();
    }

    /** POST contact/request-demo (public, throttled) */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'org' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:191'],
            'request_type' => ['required', 'string', Rule::in([...DemoRequest::REQUEST_TYPES, ...array_keys(DemoRequest::LEGACY_REQUEST_TYPES)])],
            'program_industry_id' => ['nullable', 'integer', 'exists:program_industries,id'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'timezone' => ['nullable', 'string', 'max:64', Rule::in(timezone_identifiers_list())],
            // Spam controls: a field people never see, and the captcha when one is configured
            'website' => ['nullable', 'string', 'max:200'],
            'captcha_token' => ['nullable', 'string', 'max:4000'],
            'consent_locale' => ['nullable', 'in:en,sw'],
            'marketing_opt_in' => ['nullable', 'boolean'],
        ]);
        $data['request_type'] = DemoRequest::normalizeRequestType($data['request_type']);
        $data['email'] = strtolower(trim($data['email']));

        if (trim((string) ($data['website'] ?? '')) !== '') {
            // Filled in by a bot: answered like a success, nothing is stored
            return response()->json(['message' => 'Thank you. Your request was sent. We have emailed you a confirmation and will reply soon.'], 201);
        }

        $consentLocale = $data['consent_locale'] ?? 'en';
        $marketingOptIn = (bool) ($data['marketing_opt_in'] ?? false);

        // Commercial module seam: pilot and proposal requests (their accounts, one open request each)
        $gate = app()->bound('commercial.request_gate') ? app('commercial.request_gate')($data, $request->ip()) : null;
        if (isset($gate['body'])) {
            if ($marketingOptIn && ($gate['status'] ?? 500) >= 200 && ($gate['status'] ?? 500) < 300) {
                $marketing = app(MarketingSubscription::class);
                $token = $marketing->recordOptIn($data['email'], $consentLocale, auth('sanctum')->id());
                $marketing->sendConfirmation($data['email'], $token);
            }

            return response()->json($gate['body'], $gate['status']);
        }
        unset($data['website'], $data['captcha_token'], $data['consent_locale'], $data['marketing_opt_in']);

        if (! $gate && ($duplicate = $this->requests->openDuplicate($data['email'], $data['request_type']))) {
            return response()->json([
                'message' => $this->requests->duplicateMessage($duplicate),
                'code' => 'request_already_open',
                'status' => $duplicate->status,
            ], 409);
        }

        try {
            $this->requests->submit($data, $consentLocale, $marketingOptIn, auth('sanctum')->id());

            return response()->json([
                'message' => $this->requests->submittedMessage ?? ($data['request_type'] === DemoRequest::TYPE_DEMO
                    ? 'Thank you. Your demo request was sent. We have emailed you a confirmation and will email you again once it is reviewed.'
                    : 'Thank you. Your request was sent. We have emailed you a confirmation and will reply soon.'),
                // true: the email holds the link to the customer's account and the full form
                'link_sent' => $this->requests->submittedMessage !== null,
            ], 201);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /** GET program-invites/{token} (public): who the sign-up link is for, so the page can fill in and lock the email */
    public function invite(string $token): JsonResponse
    {
        $invite = ProgramRegistrationInvite::findUsable($token);
        if (! $invite) {
            return response()->json([
                'message' => 'This invitation link is invalid, has expired or has already been used.',
                'code' => 'invite_invalid',
            ], 404);
        }

        $r = $invite->demoRequest;
        [$first, $last] = array_pad(preg_split('/\s+/', trim((string) ($invite->name ?? $r?->name)), 2) ?: [], 2, '');
        // What they already gave in their demo account (its owner set a phone and display name on the way in)
        $demoUser = $r?->trial_user_id && $r->hasTrial() ? \App\Models\Auth\User::find($r->trial_user_id, ['id', 'first_name', 'last_name', 'phone', 'password', 'organization_id']) : null;
        $prefill = app(\App\Service\DemoRequests\InvitePrefill::class)->for($invite, $demoUser);

        return response()->json(['data' => [
            'email' => $invite->email,
            'first_name' => $demoUser?->first_name ?: $first,
            'last_name' => $demoUser?->last_name ?: $last,
            'phone' => $demoUser?->phone ?: null,
            // true: the full account keeps the demo's password, so the page does not ask for one
            'password_set' => (bool) ($demoUser?->getAttributes()['password'] ?? null),
            'org_name' => $prefill['organizationName'] ?? $r?->org,
            'program_industry_id' => $r?->program_industry_id,
            'expires_at' => $invite->expires_at->toIso8601String(),
            // the rest of the form, keyed by its field names: what their demo and their request already say
            'prefill' => (object) $prefill,
        ]]);
    }

    /** GET trial/status (signed in): is this a 7-day demo account, and until when */
    public function trialStatus(): JsonResponse
    {
        $r = $this->requests->forTrialUser(Auth::user());

        return response()->json(['data' => $r ? [
            'is_trial' => true,
            'expires_at' => $r->trial_expires_at?->toIso8601String(),
            'full_access_requested_at' => $r->full_access_requested_at?->toIso8601String(),
            'email' => $r->email,
            // Signed in from Admin › Demo Requests › Open demo account, not by the requester
            'admin_view' => self::isAdminView(),
        ] : ['is_trial' => false]]);
    }

    /** POST auth/admin-view (public, throttled): trades the one-time code from the admin page for a sign-in */
    public function adminView(Request $request, DemoAccountHandoff $handoff): JsonResponse
    {
        $token = $handoff->redeem($request->input('code'));
        if (! $token) {
            return response()->json(['message' => 'This link has expired or was already used. Open the demo account again from the admin page.'], 403);
        }

        return response()->json(['auth' => true, 'token' => $token]);
    }

    private static function isAdminView(): bool
    {
        $token = Auth::user()?->currentAccessToken();

        return is_object($token) && str_starts_with((string) ($token->name ?? ''), DemoAccountHandoff::TOKEN_PREFIX);
    }

    /**
     * POST trial/request-full-access (signed in, demo account). Full access goes through a proposal or a pilot (owner,
     * 2026-12-08), never a sign-up straight from the demo: this only says where to ask (Billing › request). The
     * one-time sign-up link is sent once the proposal or pilot is accepted and paid.
     */
    public function requestFullAccess(): JsonResponse
    {
        $r = $this->requests->forTrialUser(Auth::user());
        if (! $r) {
            return response()->json(['message' => 'This is not a demo account.'], 403);
        }
        if (self::isAdminView()) {
            return response()->json(['message' => 'You are viewing this demo as an admin. Use "Give full access" on the admin page instead.'], 403);
        }

        return response()->json([
            'message' => 'Request a proposal or start a pilot to get your full account.',
            'data' => ['proposal' => '/request/proposal', 'pilot' => '/request/pilot'],
        ]);
    }
}
