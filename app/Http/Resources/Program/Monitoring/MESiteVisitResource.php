<?php

namespace App\Http\Resources\Program\Monitoring;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MESiteVisitResource extends JsonResource
{
    /** The reviewer's service per request (a WeakMap, gone with the request), so a list of one officer's visits asks once, not per row. */
    private static ?\WeakMap $services = null;

    private static function serviceOf(int $reviewerId, Request $request)
    {
        self::$services ??= new \WeakMap();
        $byReviewer = self::$services[$request] ?? [];
        if (! array_key_exists($reviewerId, $byReviewer)) {
            $byReviewer[$reviewerId] = \App\Models\Services\Services::where('user_id', $reviewerId)
                ->whereIn('category', ['project_management', 'business_coaching'])
                ->orderByRaw('CASE WHEN lat IS NOT NULL AND lng IS NOT NULL THEN 0 ELSE 1 END')
                ->first();
            self::$services[$request] = $byReviewer;
        }

        return $byReviewer[$reviewerId];
    }

    /**
     * Transform a site visit into its monitoring API representation.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $reviewer = $this->reviewer;
        $service = $reviewer ? self::serviceOf($reviewer->id, $request) : null;
        $row = [
            'id' => $this->id,
            'inspector' => $this->inspector,
            'start_date' => $this->start_date?->toDateString(),
            'location' => $this->location,
            'gps_lat' => $this->gps_lat,
            'gps_lng' => $this->gps_lng,
            'confirm_location' => (bool) $this->confirm_location,
            'objective' => $this->objective,
            'kpi_targets' => $this->kpi_targets,
            'data_collection_fields' => $this->data_collection_fields,
            'objectives_assessment' => $this->objectives_assessment,
            'observed_actions' => $this->observed_actions,
            'evidence_found' => $this->evidence_found,
            'risk_notes' => $this->risk_notes,
            'recommendation_notes' => $this->recommendation_notes,
            'visit_comments' => $this->visit_comments,
            'status' => $this->status,
            'assign_type' => $this->assign_type,
            'email' => $this->email,
            'reviewer' => $reviewer ? array_merge($reviewer->only(['id', 'first_name', 'last_name', 'email','image']), [
                'lat' => $service?->lat, 'lng' => $service?->lng, 'service_location' => $service?->location,
                'price' => $service?->price, 'service_name' => $service?->name,
            ]) : null,
            'checkpoint' => $this->whenLoaded('checkpoint', fn () => $this->checkpoint->only([
                'id', 'checkpoint_name', 'type', 'due_date', 'requirement', 'require_site_visit', 'status',
            ])),
            'files' => MESiteVisitFileResource::collection($this->whenLoaded('files')),
            'order' => $this->whenLoaded('reviewerOrder', fn () => $this->reviewerOrder ? [
                'id' => $this->reviewerOrder->id,
                'work_status' => $this->reviewerOrder->work_status,
                'acceptance_status' => $this->reviewerOrder->acceptance_status,
                'payment_status' => $this->reviewerOrder->payment_status,
                'fee_amount' => $this->reviewerOrder->fee_amount,
                'currency' => $this->reviewerOrder->currency,
                'fee_status' => $this->reviewerOrder->fee_status,
                'proposed_fee' => $this->reviewerOrder->proposed_fee,
                'modification_note' => $this->reviewerOrder->modification_note,
                'flagged_items' => $this->reviewerOrder->flagged_items,
                'delivered_at' => $this->reviewerOrder->delivered_at?->toISOString(),
                'approved_at' => $this->reviewerOrder->approved_at?->toISOString(),
            ] : null),
        ];

        // Phase 10D: in person or online, its time and the meeting booked for it, only while the meetings module is on
        // for the program's organization (off, the answer is the same as before)
        if ($this->resource instanceof \App\Models\Programs\Monitoring\MESiteVisit && $this->resource->exists
            && \App\Service\Program\SiteVisitMeetings::on($this->resource)) {
            $row += app(\App\Service\Program\SiteVisitMeetings::class)->present($this->resource, $request);
        }

        return $row;
    }
}
