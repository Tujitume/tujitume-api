<?php

namespace Tests\Feature\Access;

use App\Modules\Access\Modules;
use App\Modules\Access\RouteMap;
use Illuminate\Support\Facades\Route;

/**
 * The program expansion modules' switch (MODULE_CONVENTIONS.md): platform switch + access engine + the organization's
 * switch; program.module answers 404 while off and refuses unmapped routes; the browser learns which modules are on.
 */
class ModulesTest extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['api', 'auth:sanctum', 'program.module:library', 'access.gate'])->group(function () {
            Route::get('api/v1/modules-test/mapped', fn () => response()->json(['ok' => true]));
            Route::get('api/v1/modules-test/unmapped', fn () => response()->json(['ok' => true]));
        });
        Route::middleware(['api', 'auth:sanctum', 'program.module:library,audience'])->get('api/v1/modules-test/shared', fn () => response()->json(['ok' => true]));
        RouteMap::extend(['GET api/v1/modules-test/mapped' => 'library.view', 'GET api/v1/modules-test/shared' => '@personal']);
    }

    public function test_a_module_is_on_only_with_its_platform_switch_the_engine_and_the_organization_switch(): void
    {
        $org = (int) $this->organization->id;
        $this->assertFalse(Modules::on('library', $org));

        config(['program_modules.modules.library' => true]);
        $this->assertFalse(Modules::on('library', $org), 'not switched on for the organization');

        Modules::switch($org, 'library', true, null);
        $this->assertTrue(Modules::on('library', $org));
        $this->assertTrue(Modules::onFor($this->orgUser, 'library'));
        $this->assertSame(['library'], Modules::enabledFor($org));

        $this->engineOff();
        $this->assertFalse(Modules::on('library', $org), 'the access engine is off');

        config(['access.enabled' => true, 'program_modules.all_organizations' => true]);
        \App\Modules\Access\Features::forget();
        $this->assertTrue(Modules::on('surveys', $org) === false, 'platform switch of surveys is off');
        config(['program_modules.modules.surveys' => true]);
        $this->assertTrue(Modules::on('surveys', $org));

        $this->expectException(\InvalidArgumentException::class);
        Modules::switch($org, 'nonsense', true, null);
    }

    public function test_team_routes_answer_404_while_off_and_refuse_unmapped_routes(): void
    {
        $this->actingAs($this->orgUser)->getJson('/api/v1/modules-test/mapped')->assertNotFound()->assertJsonPath('errors.code', 'module_off');

        $this->moduleOn('library');
        $this->actingAs($this->orgUser)->getJson('/api/v1/modules-test/mapped')->assertOk();
        $this->actingAs($this->orgUser)->getJson('/api/v1/modules-test/unmapped')->assertForbidden()->assertJsonPath('errors.code', 'unmapped');

        // A viewer holds library.view; a coach does not (Q-16: no staff permissions in the new modules)
        $this->actingAs($this->member('viewer'))->getJson('/api/v1/modules-test/mapped')->assertOk();
        $this->actingAs($this->member('internal_reviewer'))->getJson('/api/v1/modules-test/mapped')->assertForbidden();

        // Another organization, module off there
        [$other] = $this->otherOrganization();
        $this->actingAs($other)->getJson('/api/v1/modules-test/mapped')->assertNotFound();

        // People outside a program organization never reach team routes
        $this->actingAs($this->applicantUser)->getJson('/api/v1/modules-test/mapped')->assertNotFound();
    }

    public function test_audience_routes_need_only_the_platform_switch(): void
    {
        $this->actingAs($this->applicantUser)->getJson('/api/v1/modules-test/shared')->assertNotFound();
        config(['program_modules.modules.library' => true]);
        $this->actingAs($this->applicantUser)->getJson('/api/v1/modules-test/shared')->assertOk();
    }

    public function test_the_browser_learns_which_modules_are_on(): void
    {
        $this->getJson('/api/v1/program-modules/me')->assertUnauthorized();
        $this->moduleOn('library');
        config(['program_modules.modules.surveys' => true]);

        $this->actingAs($this->orgUser)->getJson('/api/v1/program-modules/me')->assertOk()
            ->assertJsonPath('data.platform', ['library', 'surveys'])
            ->assertJsonPath('data.organization', ['library']);
        $this->actingAs($this->applicantUser)->getJson('/api/v1/program-modules/me')->assertOk()
            ->assertJsonPath('data.organization', []);
        $this->actingAs($this->orgUser)->getJson('/api/v1/access/me')->assertOk()->assertJsonPath('data.modules', ['library']);
    }
}
