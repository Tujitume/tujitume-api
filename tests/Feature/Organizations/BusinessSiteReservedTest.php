<?php

use App\Models\Organizations\Organization;
use App\Models\Organizations\Workspace;
use App\Service\Organization\WorkspaceDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

// business.tujitume.com is the business site (businesses, investors, services): no organisation may own that address
it('never treats business.tujitume.com as a workspace', function () {
    expect(WorkspaceDirectory::RESERVED_SLUGS)->toContain('business');

    // Even a row that slipped in before the name was reserved is not served as a workspace
    Workspace::factory()->create(['organization_id' => Organization::factory()->create()->id, 'slug' => 'business', 'subdomain' => 'business']);

    expect(WorkspaceDirectory::find('business'))->toBeNull()
        ->and(WorkspaceDirectory::find('Business'))->toBeNull();
});
