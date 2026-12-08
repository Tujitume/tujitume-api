<?php

namespace App\Modules\Commercial\Documents;

use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Pricing\ProposalBuilder;

/** Customer-facing proposal PDF: the seven sections only (no internal data). */
class ProposalPdf
{
    public function bytes(Proposal $proposal): string
    {
        return Pdf::render('commercial.pdf.proposal', [
            'proposal' => $proposal, 'organization' => $proposal->lead?->org_name, 'sections' => app(ProposalBuilder::class)->sections($proposal),
        ]);
    }

    /** Bumped when the PDF's look changes, so files made in an older look are made again (2: report look + stamp). */
    public const LAYOUT = 3;

    /** The stored file of this proposal in the current look and state (an accepted proposal's file carries the stamp). */
    public function ensure(Proposal $proposal): string
    {
        $path = $proposal->pdf_path;
        if ($path && $path === $this->pathFor($proposal) && Pdf::disk()->exists($path)) return $path;

        return $this->store($proposal);
    }

    public function store(Proposal $proposal): string
    {
        $path = Pdf::put($this->pathFor($proposal), $this->bytes($proposal));
        $proposal->update(['pdf_path' => $path]);

        return $path;
    }

    private function pathFor(Proposal $proposal): string
    {
        $state = $proposal->status === 'accepted' ? '-accepted' : '';

        return "commercial/proposals/{$proposal->number}-v{$proposal->version}{$state}-l".self::LAYOUT.'.pdf';
    }
}
