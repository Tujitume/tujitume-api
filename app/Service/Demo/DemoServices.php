<?php

namespace App\Service\Demo;

use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Organizations\Organization;
use App\Models\Services\Services;
use App\Models\Services\Smilestones;
use Database\Seeders\VerifiedProviderServicesSeeder;
use Illuminate\Support\Facades\DB;

/**
 * The sample services of a 7-day demo (owner, 2026-12-07: "they can see demo services ... related to their industry").
 * A made-up provider in the demo organization (@demo.invalid, cannot sign in, nothing ever sent) offers six live
 * services picked for the demo's industry, from the same catalogue as VerifiedProviderServicesSeeder. Only the demo
 * sees them (Services scope, DemoWorld), so booking and paying for them with test money never reaches a real provider.
 * Deleted with the demo (forget()).
 */
class DemoServices
{
    /** Which catalogue services each kind of industry sees (program_industries.url). */
    private const BY_INDUSTRY = [
        'construction' => ['Project Management for Funded Projects', 'Contracts & Supplier Agreements', 'Company Registration & Compliance',
            'Audit-Ready Financial Statements', 'Monitoring & Evaluation Framework', 'KRA Tax Compliance & Filing'],
        'finance' => ['Investor-Ready Business Plan', 'Grant Proposal Writing', 'Bookkeeping & Monthly Accounts',
            'Audit-Ready Financial Statements', 'KRA Tax Compliance & Filing', 'One-on-One Business Coaching'],
        'accelerator' => ['Investor-Ready Business Plan', 'One-on-One Business Coaching', 'Brand Identity Package',
            'Digital Marketing Campaign', 'Website Design & Build', 'M-Pesa & Card Payments Integration'],
        'development' => ['Monitoring & Evaluation Framework', 'Project Management for Funded Projects', 'Grant Proposal Writing',
            'Market Research & Customer Survey', 'Media & Press Launch', 'Audit-Ready Financial Statements'],
        'other' => ['Investor-Ready Business Plan', 'Bookkeeping & Monthly Accounts', 'One-on-One Business Coaching',
            'Website Design & Build', 'Brand Identity Package', 'Monitoring & Evaluation Framework'],
    ];

    private const INDUSTRY_KIND = [
        'diaspora-construction' => 'construction', 'construction-project-delivery' => 'construction',
        'housing-real-estate' => 'construction', 'sacco-housing' => 'construction',
        'sme-finance' => 'finance', 'impact-investment' => 'finance', 'grants' => 'finance', 'cooperative-programs' => 'finance',
        'accelerator-incubator-programs' => 'accelerator',
        'development-programs' => 'development', 'government-public-programs' => 'development',
        'community-development' => 'development', 'corporate-csr-esg-programs' => 'development',
    ];

    /** @return string[] the names of the services a demo in this industry gets */
    public static function namesFor(?string $industryUrl): array
    {
        return self::BY_INDUSTRY[self::INDUSTRY_KIND[$industryUrl] ?? 'other'];
    }

    public static function create(Organization $organization, ?string $industryUrl, string $emailDomain): User
    {
        if (! $organization->is_trial) {
            throw new DemoMoneyRefused('Sample services are only for demo organizations.');
        }

        $provider = User::create([
            'first_name' => 'Wambui',
            'last_name' => 'Njoroge',
            'display_name' => 'Jabali Business Services',
            'email' => 'services.'.$organization->id.'@'.$emailDomain,
            'password' => null,
            'user_type_id' => 3, // service provider
            'organization_id' => $organization->id,
        ]);
        UserSetting::create(['user_id' => $provider->id]);
        // Paid for its milestones in test money, like any provider: a demo wallet, never a real one
        DemoMoney::openForUser($provider);

        $wanted = self::namesFor($industryUrl);
        $catalogue = collect(VerifiedProviderServicesSeeder::SERVICES)->keyBy(0);
        foreach ($wanted as $i => $name) {
            [, $category, $price, $sectors, $impact, $details, $milestones] = $catalogue[$name];
            [$location, $lat, $lng] = VerifiedProviderServicesSeeder::PLACES[$i % count(VerifiedProviderServicesSeeder::PLACES)];
            $service = Services::create([
                'user_id' => $provider->id,
                'name' => $name,
                'image' => 'https://picsum.photos/seed/tujitume-service-'.($catalogue->keys()->search($name) + 1).'/600/400',
                'price' => $price,
                'category' => $category,
                'business_sector_focus' => $sectors,
                'social_impact_areas' => $impact,
                'details' => $details,
                'location' => $location,
                'lat' => $lat,
                'lng' => $lng,
                'rating' => round(4.1 + ($i % 8) / 10, 1),
                'rating_count' => 6 + $i * 3,
            ]);
            $left = $price;
            foreach ($milestones as $n => [$title, $share, $days]) {
                $amount = $n === count($milestones) - 1 ? $left : (int) round($price * $share / 100);
                $left -= $amount;
                Smilestones::create(['listing_id' => $service->id, 'user_id' => $provider->id, 'title' => $title, 'amount' => $amount, 'n_o_days' => $days]);
            }
            $service->update(['active' => 1]);
        }

        return $provider;
    }

    /** Deletes the services of a demo's people with their milestones and bookings (outside the demo scope). */
    public static function forget(array $userIds): void
    {
        if (! $userIds) return;
        $serviceIds = DB::table('services')->whereIn('user_id', $userIds)->pluck('id');
        $bookingIds = DB::table('service_bookings')->whereIn('service_id', $serviceIds)
            ->orWhereIn('booker_id', $userIds)->orWhereIn('service_owner_id', $userIds)->pluck('id');
        DB::table('service_booking_milestones')->whereIn('booking_id', $bookingIds)->delete();
        DB::table('service_bookings')->whereIn('id', $bookingIds)->delete();
        DB::table('smilestones')->whereIn('listing_id', $serviceIds)->delete();
        DB::table('services')->whereIn('id', $serviceIds)->delete();
    }
}
