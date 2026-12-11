<?php

use App\Http\Controllers\Misc\MarketplaceController;
use App\Models\Auth\User;
use App\Models\Business\Listing;
use App\Models\Services\Services;
use App\Models\Shared\Like;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

// The business site's lists, a page at a time on the server (owner, 2026-12-11)

beforeEach(function () {
    $this->owner = User::factory()->create(['user_type_id' => 2]);
    $this->business = fn (array $extra = []) => Listing::create($extra + [
        'user_id' => $this->owner->id, 'name' => 'Kiosk', 'category' => 'Renewable Energy', 'location' => 'Nairobi',
        'details' => 'Water kiosks', 'investment_needed' => 10000, 'share' => 10, 'y_turnover' => '10000-20000', 'active' => 1,
        'pin' => 'P051234567X', 'id_no' => '12345678', 'tax_pin' => 'A00TAX', 'identification' => 'files/id.png',
        'document' => 'files/doc.pdf', 'proof_of_address' => 'files/poa.pdf', 'business_registration_certificate' => 'files/brc.pdf',
        'yeary_fin_statement' => 'files/fin.pdf', 'contact' => '0700000000', 'contact_mail' => 'owner@example.com',
    ]);
});

it('pages businesses, newest first, with only the public fields', function () {
    foreach (range(1, 5) as $i) {
        ($this->business)(['name' => "Biz {$i}", 'created_at' => now()->subDays(10 - $i)]);
    }
    ($this->business)(['name' => 'Hidden', 'active' => 0]);

    $res = $this->getJson('/api/v1/marketplace/businesses?page=1&per_page=2')->assertOk();

    expect($res->json('data.pagination.total'))->toBe(5)
        ->and($res->json('data.pagination.last_page'))->toBe(3)
        ->and(collect($res->json('data.items'))->pluck('name')->all())->toBe(['Biz 5', 'Biz 4']);
    $body = $res->getContent();
    foreach (['P051234567X', '12345678', 'A00TAX', 'files/id.png', 'files/doc.pdf', 'files/poa.pdf', 'files/brc.pdf', 'files/fin.pdf', '0700000000', 'owner@example.com', 'user_id'] as $secret) {
        expect($body)->not->toContain($secret);
    }
});

it('always sends a page, never the whole table', function () {
    ($this->business)();
    expect($this->getJson('/api/v1/marketplace/businesses')->assertOk()->json('data.pagination.current_page'))->toBe(1);
    expect($this->getJson('/api/v1/marketplace/businesses?export=1')->json('data.pagination'))->not->toBeNull();
});

it('filters businesses by category slug, search, ids and number ranges', function () {
    $a = ($this->business)(['name' => 'Solar mill', 'category' => 'Renewable Energy/Solar', 'investment_needed' => 5000, 'y_turnover' => '0-10,000']);
    $b = ($this->business)(['name' => 'Fish farm', 'category' => 'Agriculture', 'investment_needed' => 50000, 'y_turnover' => '50000-100000']);
    ($this->business)(['name' => 'Old PM', 'category' => '0']);

    $names = fn (string $q) => collect($this->getJson('/api/v1/marketplace/businesses?page=1&'.$q)->assertOk()->json('data.items'))->pluck('name')->sort()->values()->all();

    expect($names('category=renewable-energy-solar'))->toBe(['Solar mill'])
        ->and($names('category=project-management'))->toBe(['Old PM'])
        ->and($names('category=no-such-thing'))->toBe([])
        ->and($names('search=fish'))->toBe(['Fish farm'])
        ->and($names("ids={$a->id},{$b->id}"))->toBe(['Fish farm', 'Solar mill'])
        ->and($names('filters[investment]=10000~'))->toBe(['Fish farm', 'Old PM'])
        ->and($names('filters[investment]=~6000'))->toBe(['Solar mill'])
        ->and($names('filters[turnover]=~10000'))->toBe(['Solar mill'])
        ->and($names('filters[turnover]=60000~'))->toBe(['Fish farm']);

    $schema = collect($this->getJson('/api/v1/marketplace/businesses?page=1')->json('data.filter_schema'))->keyBy('key');
    expect($schema['investment']['max'])->toEqual(50000)
        ->and($schema['turnover']['max'])->toEqual(100000);
});

it('finds businesses near a point, nearest first, with every match as a map pin', function () {
    ($this->business)(['name' => 'Nairobi', 'lat' => -1.2921, 'lng' => 36.8219]);
    ($this->business)(['name' => 'Thika', 'lat' => -1.0333, 'lng' => 37.0693]);
    ($this->business)(['name' => 'Mombasa', 'lat' => -4.0435, 'lng' => 39.6682]);

    $res = $this->getJson('/api/v1/marketplace/businesses?page=1&per_page=1&pins=1&near=-1.03,37.07')->assertOk();

    expect(collect($res->json('data.items'))->pluck('name')->all())->toBe(['Thika'])
        ->and($res->json('data.pagination.total'))->toBe(2)
        ->and(collect($res->json('data.pins'))->pluck('name')->sort()->values()->all())->toBe(['Nairobi', 'Thika']);
});

it('marks what the signed-in visitor liked', function () {
    $liked = ($this->business)(['name' => 'Liked']);
    ($this->business)(['name' => 'Not liked']);
    $visitor = User::factory()->create(['user_type_id' => 3]);
    Like::create(['user_id' => $visitor->id, 'listing_id' => $liked->id, 'type' => 'listing']);

    $items = fn () => collect($this->getJson('/api/v1/marketplace/businesses?page=1')->json('data.items'))->keyBy('name');

    expect($items()['Liked']['liked'])->toBeFalse()->and($items()['Liked']['liked_count'])->toBe(1);

    $token = $visitor->createToken('main')->plainTextToken;
    $this->withHeaders(['Authorization' => "Bearer {$token}"]);
    expect($items()['Liked']['liked'])->toBeTrue()->and($items()['Not liked']['liked'])->toBeFalse();
});

it('lists active services with the provider name, never their documents', function () {
    $provider = User::factory()->create(['user_type_id' => 3, 'first_name' => 'Amina', 'last_name' => 'Otieno']);
    $base = ['user_id' => $provider->id, 'category' => 'Legal', 'details' => 'Contracts', 'active' => 1,
        'pin' => 'P05SECRET', 'tax_pin' => 'TAXSECRET', 'identification' => 'files/sid.png', 'document' => 'files/sdoc.pdf',
        'registration_number' => 'REGSECRET', 'physical_address' => 'ADDRSECRET', 'professional_licence' => 'files/lic.pdf'];
    Services::create(['name' => 'Cheap', 'price' => 1000] + $base);
    Services::create(['name' => 'Dear', 'price' => 9000] + $base);
    Services::create(['name' => 'Off', 'price' => 10, 'active' => 0] + $base);

    $res = $this->getJson('/api/v1/marketplace/services?page=1&category=legal&filters[price]=5000~')->assertOk();

    expect(collect($res->json('data.items'))->pluck('name')->all())->toBe(['Dear'])
        ->and($res->json('data.items.0.provider_name'))->toBe('Amina Otieno');
    foreach (['P05SECRET', 'TAXSECRET', 'files/sid.png', 'files/sdoc.pdf', 'REGSECRET', 'ADDRSECRET', 'files/lic.pdf', $provider->email] as $secret) {
        expect($res->getContent())->not->toContain($secret);
    }
    $price = collect($res->json('data.filter_schema'))->firstWhere('key', 'price');
    expect($price['min'])->toEqual(1000)->and($price['max'])->toEqual(9000);
});

it('matches a typed place against the location', function () {
    ($this->business)(['name' => 'Coast', 'location' => 'Nyali, Mombasa, Kenya']);
    ($this->business)(['name' => 'Capital', 'location' => 'Westlands, Nairobi, Kenya']);

    $names = collect($this->getJson('/api/v1/marketplace/businesses?page=1&place=mombasa kenya')->json('data.items'))->pluck('name')->all();

    expect($names)->toBe(['Coast']);
});

it('no longer leaks private papers from the older public lists', function () {
    $live = ($this->business)(['name' => 'Live', 'category' => 'Agriculture']);
    $off = ($this->business)(['name' => 'Off', 'category' => 'Agriculture', 'active' => 0]);
    $provider = User::factory()->create(['user_type_id' => 3]);
    $service = Services::create(['user_id' => $provider->id, 'name' => 'Audit', 'category' => 'Agriculture', 'price' => 10, 'active' => 1,
        'pin' => 'P05SECRET', 'identification' => 'files/sid.png', 'document' => 'files/sdoc.pdf']);
    Services::create(['user_id' => $provider->id, 'name' => 'Hidden service', 'category' => 'Agriculture', 'price' => 10, 'active' => 0]);

    $secrets = ['P051234567X', '12345678', 'A00TAX', 'files/id.png', 'files/doc.pdf', 'files/poa.pdf', 'files/brc.pdf', 'files/fin.pdf',
        '0700000000', 'owner@example.com', 'P05SECRET', 'files/sid.png', 'files/sdoc.pdf'];
    $responses = [
        $this->getJson("/api/v1/searchResults/{$live->id},{$off->id}"),
        $this->getJson('/api/v1/categoryResults/Agriculture'),
        $this->getJson("/api/v1/ServiceResults/{$service->id}"),
        $this->getJson("/api/v1/priceFilter/0/99999999/{$live->id},{$off->id}"),
        $this->getJson("/api/v1/priceFilter_amount/0/99999999/{$live->id},{$off->id}"),
        $this->getJson("/api/v1/priceFilterS/0/99999999/{$service->id}"),
        $this->postJson('/api/v1/search', ['category' => 'Agriculture']),
        $this->postJson('/api/v1/searchService', []),
        $this->getJson('/api/v1/latBusiness'),
    ];
    foreach ($responses as $res) {
        $res->assertOk();
        foreach ($secrets as $secret) {
            expect($res->getContent())->not->toContain($secret);
        }
        expect($res->getContent())->not->toContain('"Off"')->not->toContain('Hidden service');
    }
});

it('makes a category slug the way the site does', function () {
    expect(MarketplaceController::categorySlug('Renewable Energy/Solar'))->toBe('renewable-energy-solar')
        ->and(MarketplaceController::categorySlug(' Health & Care '))->toBe('health-care')
        ->and(MarketplaceController::rangeTop('10,000-20,000'))->toBe(20000.0)
        ->and(MarketplaceController::rangeTop('Above 1000000'))->toBe(1000000.0)
        ->and(MarketplaceController::rangeTop(null))->toBeNull();
});
