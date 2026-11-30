<?php

namespace App\Modules\Commercial\Http\Controllers\Public;

use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Pricing\LeadService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

/** Public "Start a Pilot" / "Request a Proposal" intake. Never calculates or returns a price. */
class IntakeController extends Controller
{
    use Responds;

    public function config()
    {
        $c = config('commercial.intake');

        return $this->ok('Intake configuration.', [
            'website_message' => $c['website_message'],
            'sources' => [
                ['value' => 'start_pilot', 'label' => 'Start a Pilot', 'description' => 'You are ready to test a defined program.'],
                ['value' => 'request_proposal', 'label' => 'Request a Proposal', 'description' => 'You want scope and pricing first.'],
            ],
            'captcha' => ['provider' => $c['captcha']['provider'] ?? 'none', 'site_key' => $c['captcha']['site_key'] ?? null],
            'honeypot_field' => 'website',
        ]);
    }

    public function store(Request $request, LeadService $leads)
    {
        $bool = 'nullable|boolean';
        $int = 'nullable|integer|min:0|max:10000000';
        $v = Validator::make($request->all(), [
            'source' => 'required|in:start_pilot,request_proposal',
            'organization' => 'required|array',
            'organization.name' => 'required|string|max:190', 'organization.country' => 'required|string|max:80', 'organization.sector' => 'nullable|string|max:120',
            'organization.contact_name' => 'required|string|max:120', 'organization.contact_email' => 'required|email:rfc|max:190',
            'organization.contact_phone' => 'nullable|string|max:40', 'organization.contact_role' => 'nullable|string|max:120',
            'program' => 'nullable|array', 'program.type' => 'nullable|string|max:60', 'program.objectives' => 'nullable|string|max:2000',
            'program.expected_start_date' => 'nullable|date', 'program.duration_months' => 'nullable|integer|min:1|max:120', 'program.active_programs' => 'nullable|integer|min:0|max:1000',
            'volume' => 'nullable|array', 'volume.applications' => $int, 'volume.beneficiaries' => $int, 'volume.reviewers' => $int, 'volume.users' => $int, 'volume.documents' => $int, 'volume.milestones' => $int,
            'workflow' => 'nullable|array', 'workflow.eligibility_screening' => $bool, 'workflow.scoring' => $bool, 'workflow.review_rounds' => 'nullable|integer|min:0|max:20',
            'workflow.disbursement' => $bool, 'workflow.supplier_payment' => $bool, 'workflow.verification' => $bool, 'workflow.reporting' => $bool,
            'technology' => 'nullable|array', 'technology.integrations' => 'nullable|string|max:1000', 'technology.data_migration' => $bool, 'technology.identity_checks' => $bool,
            'technology.payment_rails' => $bool, 'technology.sso' => $bool, 'technology.reporting_exports' => $bool,
            'ai' => 'nullable|array', 'ai.ai_reviews' => $bool, 'ai.document_analysis' => $bool, 'ai.ocr' => $bool, 'ai.summaries' => $bool, 'ai.expected_volume' => 'nullable|string|max:500',
            'support' => 'nullable|array', 'support.training' => $bool, 'support.implementation_support' => $bool, 'support.response_expectation' => 'nullable|string|max:200',
            'support.dedicated_account_management' => $bool,
            'notes' => 'nullable|string|max:5000', 'consent' => 'required', 'website' => 'nullable|string|max:200', 'captcha_token' => 'nullable|string|max:4000',
            'utm' => 'nullable|array',
        ]);
        if ($v->fails()) return $this->fail('validation_failed', 'Please check the form.', 422, ['fields' => $v->errors()->toArray()]);
        $data = $v->validated();
        if (! filter_var($request->input('consent'), FILTER_VALIDATE_BOOLEAN)) return $this->fail('consent_required', 'Please agree to be contacted about your request.', 422);
        if (trim((string) ($data['website'] ?? '')) === '') {
            if (LeadService::isDisposable($data['organization']['contact_email'])) return $this->fail('disposable_email', 'Please use your work email address.', 422);
            if (! $leads->verifyCaptcha($data['captcha_token'] ?? null, $request->ip())) return $this->fail('captcha_failed', 'Please complete the verification and try again.', 422);
        }

        $result = $leads->intake($data, $request->ip());
        $reply = (string) config('commercial.intake.auto_reply');
        if ($result['spam']) {
            // Honeypot: answer like a success, store nothing
            return $this->ok('Thank you for your interest in Tujitume.', ['reference' => null, 'source' => $data['source'], 'duplicate' => false, 'auto_reply' => $reply], 201);
        }

        return $this->ok('Thank you for your interest in Tujitume.', [
            'reference' => $result['lead']->reference, 'source' => $result['lead']->source, 'duplicate' => $result['duplicate'], 'auto_reply' => $reply,
        ], $result['duplicate'] ? 200 : 201);
    }
}
