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

    public function store(Proposal $proposal): string
    {
        $path = Pdf::put("commercial/proposals/{$proposal->number}-v{$proposal->version}.pdf", $this->bytes($proposal));
        $proposal->update(['pdf_path' => $path]);

        return $path;
    }
}
