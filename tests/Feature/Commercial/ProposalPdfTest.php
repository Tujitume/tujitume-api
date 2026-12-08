<?php

use App\Modules\Commercial\Documents\Pdf;
use App\Modules\Commercial\Documents\ProposalPdf;
use App\Modules\Commercial\Models\Lead;
use App\Modules\Commercial\Models\Proposal;
use Tests\Feature\Commercial\CommercialTestCase;

uses(CommercialTestCase::class);

// The proposal PDF in the app's report look; an accepted proposal carries the round Accepted stamp, and a file made in
// an older look or before the acceptance is made again (owner, 2026-12-08).
beforeEach(function () {
    $lead = Lead::create(['reference' => 'LEAD-PDF-1', 'source' => 'start_pilot', 'org_name' => 'Stamp Org', 'contact_name' => 'Jo', 'contact_email' => 'jo@stamp.org', 'status' => 'proposal_sent']);
    $this->proposal = Proposal::create(['lead_id' => $lead->id, 'number' => 'PRP-PDF-1', 'version' => 1, 'status' => 'sent', 'currency' => 'USD', 'billing_period' => 'monthly', 'valid_until' => '2026-12-31', 'sent_at' => now()]);
});

it('stamps an accepted proposal and leaves a sent one unstamped', function () {
    $pdf = app(ProposalPdf::class);
    $html = fn () => view('commercial.pdf.proposal', ['proposal' => $this->proposal->fresh(), 'organization' => 'Stamp Org', 'sections' => []])->render();

    expect($html())->not->toContain('class="stamp"')->toContain('data:image/png;base64,');

    $this->proposal->update(['status' => 'accepted', 'accepted_at' => now(), 'acceptance_meta' => ['name' => 'Jo']]);
    expect($html())->toContain('class="stamp"')->toContain('ACCEPTED')->toContain('PROPOSAL');
    expect($pdf->bytes($this->proposal->fresh()))->toStartWith('%PDF');
})->skip(fn () => ! file_exists(resource_path('images/pdf-logo.png')), 'logo missing');

it('makes the file again when it is in an older look or was made before the acceptance', function () {
    $pdf = app(ProposalPdf::class);
    Pdf::disk()->put('commercial/proposals/old.pdf', '%PDF old');
    $this->proposal->update(['pdf_path' => 'commercial/proposals/old.pdf']);

    $sent = $pdf->ensure($this->proposal->fresh());
    expect($sent)->toEndWith('-l'.ProposalPdf::LAYOUT.'.pdf')->not->toContain('accepted');
    expect($pdf->ensure($this->proposal->fresh()))->toBe($sent); // kept while current

    $this->proposal->update(['status' => 'accepted', 'accepted_at' => now()]);
    expect($pdf->ensure($this->proposal->fresh()))->toContain('-accepted-l'.ProposalPdf::LAYOUT);
});
