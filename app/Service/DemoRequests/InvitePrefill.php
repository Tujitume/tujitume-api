<?php

namespace App\Service\DemoRequests;

use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\ProgramRegistrationInvite;
use App\Modules\Commercial\Intake\RequestBrief;
use App\Modules\Commercial\Models\Lead;
use App\Support\Options;

/**
 * What the full-account sign-up form can start with, from what Tujitume already knows about the person: their demo
 * account and its organization, and their proposal / pilot request (owner, 2026-12-08: "details we have for the user we
 * populate so they take over from where they left"). Keys are the sign-up form's field names; unknown values are left out.
 */
final class InvitePrefill
{
    public function for(ProgramRegistrationInvite $invite, ?User $demoUser): array
    {
        $email = strtolower(trim((string) $invite->email));
        $r = $invite->demoRequest;
        $org = $demoUser?->organization_id ? Organization::find($demoUser->organization_id) : null;
        if ($org && ! $org->is_trial) $org = null;
        $lead = Lead::query()
            ->where(function ($q) use ($r, $email, $demoUser) {
                $q->whereRaw('LOWER(contact_email) = ?', [$email]);
                if ($r) $q->orWhere('demo_request_id', $r->id);
                if ($demoUser) $q->orWhere('account_user_id', $demoUser->id);
            })
            ->orderByRaw("CASE WHEN status = 'launched' THEN 0 ELSE 1 END")->latest('id')->first();
        $a = $lead ? RequestBrief::of($lead)->answers : [];
        $types = array_column(Options::list('organization_types'), 'value');
        $orgType = collect([$org?->organization_type, $a['orgType'] ?? null])->first(fn ($t) => $t && $t !== 'other' && in_array($t, $types, true));
        $orgName = $org?->display_name ?: ($org?->name ?: ($lead?->org_name ?: $r?->org));
        $phone = $demoUser?->phone ?: ($lead?->contact_phone ?: ($a['phone'] ?? null));
        $countries = array_values(array_filter((array) ($org?->operating_countries ?? []), 'is_string'));
        $country = $org?->country ?: ($lead?->country ?: ($a['country'] ?? null));

        $values = [
            'organizationName' => $orgName,
            'organizationDisplayName' => $org?->display_name ?: $orgName,
            'organizationLegalName' => $org?->legal_name ?: $orgName,
            'organizationType' => $orgType,
            // a free workspace address from the name (the form only makes one while the name is typed)
            'workspaceSlug' => $this->freeSlug((string) $orgName),
            'programIndustryId' => $org?->program_industry_id ?: $r?->program_industry_id,
            'yearEstablished' => $org?->year_established ? (string) $org->year_established : null,
            'orgEmail' => $org?->email && strcasecmp($org->email, $email) !== 0 ? $org->email : null,
            'orgPhone' => $org?->phone ?: $phone,
            'website' => $org?->website,
            // an ISO code from the demo, or a country name from the request (the page matches it to its list)
            'country' => $country,
            'region' => $org?->region,
            'city' => $org?->city,
            'financialYearStartMonth' => $org?->financial_year_start_month ? (string) $org->financial_year_start_month : null,
            'missionStatement' => $org?->description,
            'focusSectors' => array_values(array_filter((array) ($org?->focus_sectors ?? []), 'is_string')),
            'targetRegions' => array_values(array_filter((array) ($org?->target_regions ?? []), 'is_string')),
            'operatingCountries' => $countries ?: (is_string($lead?->country ?? null) && $lead->country !== '' ? [$lead->country] : []),
        ];

        return array_filter($values, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** "sitijewelry", or "sitijewelry-2", "-3", ... when it is taken or reserved */
    private function freeSlug(string $name): ?string
    {
        $base = substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-'), 0, 90);
        if ($base === '') return null;
        $taken = fn (string $slug) => in_array($slug, \App\Service\Organization\WorkspaceDirectory::RESERVED_SLUGS, true)
            || \Illuminate\Support\Facades\DB::table('workspaces')->where('slug', $slug)->exists();
        for ($n = 1; $n <= 50; $n++) {
            $slug = $n === 1 ? $base : $base.'-'.$n;
            if (! $taken($slug)) return $slug;
        }

        return null;
    }
}
