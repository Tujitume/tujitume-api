<?php

namespace App\Modules\Commercial\Http\Controllers\Public;

use App\Modules\Commercial\Documents\Pdf;
use App\Modules\Commercial\Documents\ProposalPdf;
use App\Modules\Commercial\Http\Controllers\Concerns\Responds;
use App\Modules\Commercial\Models\Invoice;
use App\Modules\Commercial\Models\Proposal;
use App\Modules\Commercial\Money\Credits;
use App\Modules\Commercial\Money\Dec;
use App\Modules\Commercial\Pricing\ProposalBuilder;
use App\Modules\Commercial\Pricing\ProposalService;
use App\Modules\Commercial\Support\MoneyView;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Shareable proposal web view, click-to-accept, and signed temporary PDF downloads. */
class PublicProposalController extends Controller
{
    use Responds;

    public static function view(Proposal $p): array
    {
        return [
            'number' => $p->number, 'version' => $p->version,
            'status' => $p->status === 'superseded' ? ['value' => 'superseded', 'label' => 'Being updated', 'color' => 'neutral'] : MoneyView::status('proposal', $p->status),
            'organization_name' => $p->lead?->org_name, 'currency' => $p->currency, 'valid_until' => $p->valid_until?->toDateString(),
            'can_accept' => $p->status === 'sent' && (! $p->valid_until || $p->valid_until->gte(now()->startOfDay())),
            'accepted_at' => $p->accepted_at?->toIso8601String(), 'accepted_by' => $p->acceptance_meta['name'] ?? null,
            // How to start, chosen when accepting: a trial with part of the credits until the first invoice is paid, or pay it first
            'first_payment' => $p->status === 'accepted' ? ($p->acceptance_meta['first_payment'] ?? 'trial') : null,
            'start_options' => self::startOptions($p),
            'sections' => app(ProposalBuilder::class)->sections($p),
            'pdf_url' => Pdf::signedUrl('proposal', $p->id),
            'fx' => MoneyView::fx($p->fx_rate !== null ? (string) $p->fx_rate : null, $p->sent_at),
        ];
    }

    private static function startOptions(Proposal $p): array
    {
        $credits = Credits::of($p->credit_terms['included_credits_per_period'] ?? '0');
        $share = (int) config('commercial.starter.share_pct', 25);

        return [
            'trial' => ['days' => (int) config('commercial.starter.days', 7), 'share_pct' => $share, 'credits' => $credits->multiply(Dec::div($share, 100))->display()],
            'pay_now' => ['credits' => $credits->display()],
        ];
    }

    public function show(string $token)
    {
        $p = $this->newest($this->find($token));

        return $p ? $this->ok('Proposal.', self::view($p)) : $this->fail('not_found', 'Proposal not found.', 404);
    }

    public function accept(Request $request, string $token, ProposalService $proposals)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'title' => 'nullable|string|max:120', 'email' => 'required|email|max:190', 'agree' => 'accepted', 'version' => 'nullable|integer',
            'first_payment' => 'nullable|in:trial,pay_now']);
        $linked = $this->find($token);
        if (! $linked) return $this->fail('not_found', 'Proposal not found.', 404);
        $p = $this->newest($linked);
        // Only the version the customer read can be accepted
        if ((int) $p->version !== (int) ($data['version'] ?? $linked->version)) return $this->fail('proposal_replaced', 'A newer version of this proposal was sent. Please read it before accepting.', 409);
        try {
            $p = $proposals->accept($p, $data, $request->ip());
        } catch (\DomainException $e) {
            return $this->domain($e, 409);
        }

        return $this->ok('Thank you. Your acceptance is recorded.', self::view($p->fresh('lead')));
    }

    /** GET /api/v1/public/commercial/files/{type}/{id} (temporary signed URL only) */
    public function download(Request $request, string $type, int $id)
    {
        if (! $request->hasValidSignature()) abort(403);
        if ($type === 'proposal') {
            $p = Proposal::findOrFail($id);
            if (! $p->pdf_path || ! Pdf::disk()->exists($p->pdf_path)) app(ProposalPdf::class)->store($p);
            $path = $p->fresh()->pdf_path;
            $name = "{$p->number}-v{$p->version}.pdf";
        } elseif ($type === 'invoice') {
            $i = Invoice::findOrFail($id);
            $path = app(\App\Modules\Commercial\Documents\InvoicePdf::class)->ensure($i);
            $name = ($i->number ?: 'invoice').'.pdf';
        } else {
            abort(404);
        }

        return response(Pdf::disk()->get($path), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$name.'"', 'Cache-Control' => 'private, no-store']);
    }

    private function find(string $token): ?Proposal
    {
        if (strlen($token) < 32) return null;

        return Proposal::with('lead', 'lines')->where('share_token', $token)->whereIn('status', ['sent', 'accepted', 'expired', 'superseded'])->first();
    }

    /** The link of an earlier version opens the version sent after it (or that earlier one, closed, while it is being updated). */
    private function newest(?Proposal $p): ?Proposal
    {
        if ($p?->status !== 'superseded') return $p;

        return Proposal::with('lead', 'lines')->where('number', $p->number)->where('version', '>', $p->version)->whereNotNull('share_token')
            ->whereIn('status', ['sent', 'accepted', 'expired'])->orderByDesc('version')->first() ?? $p;
    }
}
