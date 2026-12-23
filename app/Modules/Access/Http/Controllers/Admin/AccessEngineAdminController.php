<?php

namespace App\Modules\Access\Http\Controllers\Admin;

use App\Models\Organizations\Organization;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Access\Models\OrganizationFeature;
use App\Modules\Access\Revocation;
use App\Modules\Access\Services\SystemRoleSync;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin › Access engine (Q-19): switch the new roles and permissions on for one program organization at a time. While
 * an organization is off, its team keeps today's access exactly. Switching is audited in the organization's log and
 * every member's open browser reloads its permissions.
 */
class AccessEngineAdminController extends Controller
{
    public function index(Request $request)
    {
        $ready = Schema::hasTable('organization_features') && Schema::hasTable('access_roles');
        $search = trim((string) $request->query('search', ''));
        $only = $request->query('only') === 'on' ? 'on' : 'all';

        $rows = null;
        if ($ready) {
            $on = OrganizationFeature::where('feature', Features::ACCESS)->pluck('created_at', 'organization_id');
            $rows = Organization::query()
                ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$search.'%')->orWhere('display_name', 'like', '%'.$search.'%')->orWhere('id', ctype_digit($search) ? (int) $search : 0)))
                ->when($only === 'on', fn ($q) => $q->whereIn('id', $on->keys()))
                ->withCount(['userRoles as members_count' => fn ($q) => $q->whereNotIn('status', ['revoked', 'declined'])])
                ->orderBy('name')->paginate(25)->withQueryString();
            $moduleRows = OrganizationFeature::whereIn('organization_id', $rows->getCollection()->pluck('id'))->whereIn('feature', Modules::ALL)
                ->get(['organization_id', 'feature'])->groupBy('organization_id');
            $rows->getCollection()->transform(function ($org) use ($on, $moduleRows) {
                $org->access_on_since = $on[$org->id] ?? null;
                $org->modules_on = ($moduleRows[$org->id] ?? collect())->pluck('feature')->all();

                return $org;
            });
        }

        return view('admin.access_engine.index', [
            'ready' => $ready,
            'platformOn' => Features::platformOn(),
            'allOrganizations' => (bool) config('access.all_organizations'),
            'rows' => $rows,
            'modules' => collect(Modules::ALL)->mapWithKeys(fn ($m) => [$m => Modules::platformOn($m)])->all(),
            'search' => $search,
            'only' => $only,
        ]);
    }

    public function switch(Request $request, $organization)
    {
        $data = $request->validate(['enabled' => ['required', 'in:0,1']]);
        $organization = Organization::find($organization);
        if (! $organization) {
            return back()->withErrors(['enabled' => 'Organization not found.']);
        }
        if (! Schema::hasTable('organization_features')) {
            return back()->withErrors(['enabled' => 'Run the access engine migrations first (php artisan migrate).']);
        }
        $on = $data['enabled'] === '1';
        $was = Features::on((int) $organization->id) || OrganizationFeature::where('organization_id', $organization->id)->where('feature', Features::ACCESS)->exists();
        $admin = Auth::guard('admin')->user();

        if ($on) {
            SystemRoleSync::run(); // the locked system roles are there and current before anyone relies on them
        }
        Features::switch((int) $organization->id, $on, null);
        AccessAudit::log((int) $organization->id, null, 'feature_switched', 'organization', (int) $organization->id, $organization->name, [
            'access_engine' => ['old' => $was ? 'on' : 'off', 'new' => $on ? 'on' : 'off'],
            'by' => ['old' => null, 'new' => 'Tujitume admin '.($admin->name ?? $admin->email ?? '')],
        ]);

        // Everyone on the team reloads their permissions (the version is part of every cached copy)
        $members = DB::table('organization_user_roles')->where('organization_id', $organization->id)->pluck('user_id')
            ->push($organization->owner_user_id)->filter()->unique()->all();
        Revocation::refresh($members);

        $message = $on
            ? "The access engine is on for {$organization->name}."
            : "The access engine is off for {$organization->name}: its team has today's access again.";
        if ($on && ! Features::platformOn()) {
            $message .= ' It takes effect once ACCESS_ENGINE_ENABLED=true is set on this server.';
        }

        return back()->with('success', $message);
    }

    /** Switch one program expansion module for an organization whose access engine is on (audited; browsers reload) */
    public function switchModule(Request $request, $organization, string $module)
    {
        $data = $request->validate(['enabled' => ['required', 'in:0,1']]);
        $organization = Organization::find($organization);
        if (! $organization || ! Modules::exists($module)) {
            return back()->withErrors(['enabled' => 'Organization or module not found.']);
        }
        if (! OrganizationFeature::where('organization_id', $organization->id)->where('feature', Features::ACCESS)->exists()) {
            return back()->withErrors(['enabled' => 'Switch the access engine on for this organization first: the modules use its permissions.']);
        }
        $on = $data['enabled'] === '1';
        $was = OrganizationFeature::where('organization_id', $organization->id)->where('feature', $module)->exists();
        $admin = Auth::guard('admin')->user();
        Modules::switch((int) $organization->id, $module, $on, null);
        AccessAudit::log((int) $organization->id, null, 'feature_switched', 'organization', (int) $organization->id, $organization->name, [
            $module => ['old' => $was ? 'on' : 'off', 'new' => $on ? 'on' : 'off'],
            'by' => ['old' => null, 'new' => 'Tujitume admin '.($admin->name ?? $admin->email ?? '')],
        ]);
        $members = DB::table('organization_user_roles')->where('organization_id', $organization->id)->pluck('user_id')
            ->push($organization->owner_user_id)->filter()->unique()->all();
        Revocation::refresh($members);

        $message = ucfirst($module).($on ? ' is on' : ' is off')." for {$organization->name}.";
        if ($on && ! Modules::platformOn($module)) {
            $message .= ' It takes effect once its server switch is on (config/program_modules.php).';
        }

        return back()->with('success', $message);
    }
}
