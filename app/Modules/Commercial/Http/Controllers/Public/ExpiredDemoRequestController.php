<?php

namespace App\Modules\Commercial\Http\Controllers\Public;

use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Intake\CustomerRequests;
use App\Modules\Commercial\Intake\ExpiredDemoAccess;
use App\Modules\Commercial\Intake\RequestForm;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Proposal/pilot form access for an ended demo. The scoped token grants no account or dashboard session. */
class ExpiredDemoRequestController extends Controller
{
    use Responds;

    public function __construct(private CustomerRequests $requests) {}

    public function show(Request $request, string $type)
    {
        $user = $this->user($request);
        $orgId = (int) $user->organization_id;
        $data = $this->requests->show($type, $user, $orgId);
        // Opening the handoff starts a real attributed draft. The demo sweeper can then retain the locked identity
        // needed for this request while still deleting demos that never asked to continue.
        if ($data['state'] === 'new' && $data['reference'] === null) {
            $this->requests->saveDraft($type, $user, $orgId, (array) $data['answers'], 0);
            $data = $this->requests->show($type, $user, $orgId);
        }

        return $this->ok('Request.', $data + ['can_manage' => true, 'expired_demo' => true]);
    }

    public function saveDraft(Request $request, string $type)
    {
        $user = $this->user($request);
        $data = $request->validate(['answers' => 'present|array', 'step' => 'nullable|integer|min:0|max:20']);
        try {
            $lead = $this->requests->saveDraft($type, $user, (int) $user->organization_id, $data['answers'], (int) ($data['step'] ?? 0));
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok('Draft saved.', ['draft_saved_at' => $lead->draft_saved_at?->toIso8601String(), 'reference' => $lead->reference]);
    }

    public function clearDraft(Request $request, string $type)
    {
        $user = $this->user($request);
        $this->requests->clearDraft($type, $user, (int) $user->organization_id);

        return $this->ok('Draft cleared.', $this->requests->show($type, $user, (int) $user->organization_id) + ['can_manage' => true, 'expired_demo' => true]);
    }

    public function submit(Request $request, string $type)
    {
        $user = $this->user($request);
        $request->validate(['answers' => 'required|array', 'consent_locale' => 'nullable|in:en,sw']);
        if (! filter_var($request->input('acknowledged'), FILTER_VALIDATE_BOOLEAN)) {
            return $this->fail('acknowledgement_required', 'Please confirm that you have checked your answers.', 422);
        }
        [$answers, $errors] = RequestForm::validate($type, (array) $request->input('answers'));
        if ($errors) {
            return $this->fail('validation_failed', 'Please check the form.', 422, ['fields' => $errors]);
        }
        try {
            $this->requests->submit($type, $user, (int) $user->organization_id, $answers, $request->input('consent_locale', 'en'));
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok('Thank you. Your request was sent.', $this->requests->show($type, $user, (int) $user->organization_id) + ['can_manage' => true, 'expired_demo' => true], 201);
    }

    private function user(Request $request)
    {
        $user = ExpiredDemoAccess::user($request->bearerToken());
        abort_unless($user, 401, 'This proposal access link has expired. Sign in with the ended demo account to get a new one.');

        return $user;
    }
}
