<?php

namespace App\Modules\Access\Http\Controllers;

use App\Modules\Access\BrowserAccess;
use App\Modules\Access\Catalog;
use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Access\Models\OrganizationUnit;
use Illuminate\Http\Request;

class CatalogController extends AccessController
{
    /** GET access/catalog: modules, actions, scopes and what each permission needs (labels are translated in the app) */
    public function catalog(Request $request)
    {
        $this->organizationId($request);
        $this->need($request, 'roles.view', 'team.assign');

        return $this->ok('Access catalog.', Catalog::describe() + ['unit_kinds' => OrganizationUnit::KINDS]);
    }

    /** GET access/me: the person's own access, to refresh after "your access changed" */
    public function me(Request $request)
    {
        return $this->ok('Your access.', BrowserAccess::for($request->user()));
    }

    /**
     * GET program-modules/me (anyone signed in): which program expansion modules are switched on. `platform`: on
     * somewhere (a participant's or coach's Library, Surveys and Groups pages show what organizations shared with them);
     * `organization`: on for the person's own organization (its staff pages).
     */
    public function modules(Request $request)
    {
        return $this->ok('Modules.', [
            'platform' => Modules::platformEnabled(),
            'organization' => Modules::enabledFor(Features::organizationOf($request->user())),
        ]);
    }
}
