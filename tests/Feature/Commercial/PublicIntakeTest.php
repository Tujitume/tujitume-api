<?php

use App\Models\DemoRequest;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Notifications\CommercialNotifier;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

function cmLeadPayload(array $o = []): array
{
    return array_replace_recursive([
        'source' => 'start_pilot',
        'organization' => ['name' => 'Green Fund', 'country' => 'Kenya', 'sector' => 'Agriculture', 'contact_name' => 'Amina', 'contact_email' => 'amina@greenfund.org', 'contact_role' => 'Director'],
        'program' => ['type' => 'accelerator', 'objectives' => 'Scale 50 agri SMEs', 'expected_start_date' => '2027-01-15', 'duration_months' => 6, 'active_programs' => 1],
        'volume' => ['applications' => 800, 'reviewers' => 6, 'users' => 10, 'documents' => 2400, 'milestones' => 150],
        'workflow' => ['eligibility_screening' => true, 'scoring' => true, 'review_rounds' => 2, 'disbursement' => true],
        'technology' => ['integrations' => 'M-Pesa', 'sso' => false], 'ai' => ['ai_reviews' => true, 'ocr' => true, 'expected_volume' => 'about 800 applications'],
        'support' => ['training' => true, 'response_expectation' => 'next business day'], 'consent' => true,
    ], $o);
}

beforeEach(fn () => RateLimiter::clear('commercial'));

it('exposes the website message and sources without any price', function () {
    $res = $this->getJson('/api/v1/public/commercial/intake-config')->assertOk();
    expect($res->json('data.website_message'))->toStartWith('Request a tailored proposal.')
        ->and(json_encode($res->json()))->not->toMatch('/USD|KES|\$\d/');
});

it('creates a lead with the seven qualification areas, sends the auto-reply and notifies staff, never returning a price', function () {
    $this->staff(['manage'], 'sales@tujitume.test');
    $res = $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload())->assertCreated();

    $lead = Lead::first();
    expect($res->json('data.reference'))->toBe($lead->reference)->and($res->json('data.auto_reply'))->toStartWith('Thank you for your interest in Tujitume.')
        ->and(array_keys($lead->qualification))->toBe(['organization', 'program', 'volume', 'workflow', 'technology', 'ai', 'support'])
        ->and($lead->consent_at)->not->toBeNull()
        ->and(json_encode($res->json()))->not->toMatch('/(USD|KES)\s?\d|\$\s?\d|amount_minor|price_minor/i');
    $events = collect(CommercialNotifier::$sent)->pluck('event');
    expect($events)->toContain('commercial.lead_received')->and($events)->toContain('commercial.new_lead');
});

it('detects duplicates (same email + organization while open)', function () {
    $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload())->assertCreated();
    $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload())->assertOk()->assertJsonPath('data.duplicate', true);
    expect(Lead::count())->toBe(1);
});

it('validates, requires consent, rejects disposable email and silently drops honeypot submissions', function () {
    $this->postJson('/api/v1/public/commercial/leads', ['source' => 'start_pilot'])->assertStatus(422)->assertJsonPath('errors.code', 'validation_failed');
    $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload(['consent' => false]))->assertStatus(422)->assertJsonPath('errors.code', 'consent_required');
    $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload(['organization' => ['contact_email' => 'x@mailinator.com']]))->assertStatus(422)->assertJsonPath('errors.code', 'disposable_email');
    $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload(['website' => 'http://spam']))->assertCreated();
    expect(Lead::count())->toBe(0);
});

it('requires a captcha token when a captcha provider is configured', function () {
    config(['commercial.intake.captcha.provider' => 'turnstile', 'commercial.intake.captcha.secret' => 'x']);
    \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['success' => false])]);
    $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload())->assertStatus(422)->assertJsonPath('errors.code', 'captcha_failed');
});

it('rate limits the public endpoint', function () {
    for ($i = 0; $i < 6; $i++) $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload(['organization' => ['contact_email' => "a{$i}@greenfund.org"]]));
    $this->postJson('/api/v1/public/commercial/leads', cmLeadPayload(['organization' => ['contact_email' => 'z@greenfund.org']]))->assertStatus(429);
});

it('turns pilot and proposal requests from the existing landing form into leads (seam), not demos', function () {
    app(\App\Service\DemoRequests\DemoRequestService::class)->submit(['name' => 'Ben', 'org' => 'Ben Org', 'email' => 'ben@ben.org', 'request_type' => DemoRequest::TYPE_PILOT, 'type' => 'impact']);
    app(\App\Service\DemoRequests\DemoRequestService::class)->submit(['name' => 'Cy', 'org' => 'Cy Org', 'email' => 'cy@cy.org', 'request_type' => DemoRequest::TYPE_DEMO, 'type' => 'impact']);

    expect(Lead::count())->toBe(1)->and(Lead::first()->source)->toBe('start_pilot')->and(Lead::first()->demo_request_id)->not->toBeNull();
});
