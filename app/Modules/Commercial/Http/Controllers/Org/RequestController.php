<?php

namespace App\Modules\Commercial\Http\Controllers\Org;

use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Intake\CustomerRequests;
use App\Modules\Commercial\Intake\RequestForm;
use App\Modules\Commercial\Support\OrgAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** The private "Start a Pilot" / "Request a Proposal" form: show (form, starting answers, state), draft, send. */
class RequestController extends Controller
{
    use Responds;

    public function __construct(private CustomerRequests $requests)
    {
    }

    public function index(Request $request)
    {
        return $this->ok('Requests.', ['items' => $this->requests->summary($request->user(), $this->org($request)), 'can_manage' => OrgAccess::isAccountAdmin($request->user())]);
    }

    public function show(Request $request, string $type)
    {
        return $this->ok('Request.', $this->requests->show($type, $request->user(), $this->org($request)) + ['can_manage' => OrgAccess::isAccountAdmin($request->user())]);
    }

    public function saveDraft(Request $request, string $type)
    {
        $data = $request->validate(['answers' => 'present|array', 'step' => 'nullable|integer|min:0|max:20']);
        try {
            $lead = $this->requests->saveDraft($type, $request->user(), $this->org($request), $data['answers'], (int) ($data['step'] ?? 0));
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok('Draft saved.', ['draft_saved_at' => $lead->draft_saved_at?->toIso8601String(), 'reference' => $lead->reference]);
    }

    public function clearDraft(Request $request, string $type)
    {
        $this->requests->clearDraft($type, $request->user(), $this->org($request));

        return $this->ok('Draft cleared.', $this->requests->show($type, $request->user(), $this->org($request)) + ['can_manage' => true]);
    }

    public function submit(Request $request, string $type)
    {
        $request->validate(['answers' => 'required|array', 'consent_locale' => 'nullable|in:en,sw']);
        if (! filter_var($request->input('acknowledged'), FILTER_VALIDATE_BOOLEAN)) {
            return $this->fail('acknowledgement_required', 'Please confirm that you have checked your answers.', 422);
        }
        [$answers, $errors] = RequestForm::validate($type, (array) $request->input('answers'));
        if ($errors) return $this->fail('validation_failed', 'Please check the form.', 422, ['fields' => $errors]);
        try {
            $this->requests->submit($type, $request->user(), $this->org($request), $answers, $request->input('consent_locale', 'en'));
        } catch (\DomainException $e) {
            return $this->domain($e);
        }

        return $this->ok('Thank you. Your request was sent.', $this->requests->show($type, $request->user(), $this->org($request)) + ['can_manage' => true], 201);
    }

    private function org(Request $request): int
    {
        return (int) $request->attributes->get('commercial_organization_id');
    }
}
