@extends('admin.layout.mainlayout_admin')

@section('content')
    <div class="page-wrapper">
        <div class="content container-fluid">
            <div class="page-header">
                <div class="row">
                    <div class="col-sm-8 col-auto">
                        <h3 class="page-title">Access engine</h3>
                        <ul class="breadcrumb">
                            <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Dashboard</a></li>
                            <li class="breadcrumb-item active">Access engine</li>
                        </ul>
                    </div>
                </div>
            </div>

            @if(session('success'))
                <div class="alert alert-success">{{ session('success') }}</div>
            @endif
            @if($errors->any())
                <div class="alert alert-danger">{{ $errors->first() }}</div>
            @endif

            <div class="card" data-qa="access-engine-about">
                <div class="card-body">
                    <p class="mb-2">The access engine gives a program organization custom roles, permissions with a scope
                        (the whole organization, some programs, work assigned by name, own records), departments, divisions and
                        offices, offboarding with work transfer and ownership transfer.</p>
                    <p class="mb-2">Switch it on for one organization at a time. While an organization is off, its team keeps
                        exactly today's access. Every switch is recorded in the organization's audit log.</p>
                    <ul class="mb-0">
                        <li>Server switch (<code>ACCESS_ENGINE_ENABLED</code>): <strong>{{ $platformOn ? 'ON' : 'OFF' }}</strong>{{ $platformOn ? '' : ' (organizations switched on here take effect once it is on)' }}</li>
                        <li>Every organization at once (<code>ACCESS_ENGINE_ALL_ORGANIZATIONS</code>): <strong>{{ $allOrganizations ? 'ON' : 'OFF' }}</strong></li>
                    </ul>
                </div>
            </div>

            @if(! $ready)
                <div class="alert alert-warning" data-qa="access-engine-not-ready">The access engine tables are not there yet. Run <code>php artisan migrate</code> on this server first.</div>
            @else
                <div class="card" data-qa="access-engine-list">
                    <div class="card-header">
                        <form method="GET" action="{{ route('admin.access_engine.index') }}" class="form-inline">
                            <input type="text" name="search" value="{{ $search }}" class="form-control mr-2" placeholder="Organization name or id" data-qa="access-engine-search">
                            <select name="only" class="form-control mr-2" data-qa="access-engine-only">
                                <option value="all" @selected($only === 'all')>All organizations</option>
                                <option value="on" @selected($only === 'on')>Switched on</option>
                            </select>
                            <button class="btn btn-primary" type="submit">Search</button>
                        </form>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                <tr><th>Organization</th><th>Team members</th><th>Access engine</th><th>Modules</th><th></th></tr>
                                </thead>
                                <tbody>
                                @forelse($rows as $org)
                                    <tr data-qa="access-engine-row-{{ $org->id }}">
                                        <td>{{ $org->name ?: $org->display_name }} <span class="text-muted">#{{ $org->id }}</span></td>
                                        <td>{{ $org->members_count }}</td>
                                        <td>
                                            @if($org->access_on_since)
                                                <span class="badge badge-success">ON</span> <small class="text-muted">since {{ \Illuminate\Support\Carbon::parse($org->access_on_since)->toFormattedDateString() }}</small>
                                            @else
                                                <span class="badge badge-secondary">OFF</span>
                                            @endif
                                        </td>
                                        <td>
                                            {{-- Program expansion modules: each needs its server switch and the access engine on --}}
                                            @foreach($modules as $module => $platformModuleOn)
                                                @php($moduleOn = in_array($module, $org->modules_on ?? [], true))
                                                <form method="POST" action="{{ route('admin.access_engine.module', [$org->id, $module]) }}" class="d-inline-block mb-1">
                                                    @csrf
                                                    <input type="hidden" name="enabled" value="{{ $moduleOn ? 0 : 1 }}">
                                                    <button type="submit" class="btn btn-xs btn-sm {{ $moduleOn ? 'btn-success' : 'btn-outline-secondary' }}"
                                                            title="{{ $platformModuleOn ? '' : 'Server switch off: takes effect once it is on' }}"
                                                            data-qa="module-switch-{{ $org->id }}-{{ $module }}" @disabled(! $org->access_on_since)>
                                                        {{ ucfirst($module) }}{{ $moduleOn ? ' ✓' : '' }}
                                                    </button>
                                                </form>
                                            @endforeach
                                        </td>
                                        <td class="text-right">
                                            <form method="POST" action="{{ route('admin.access_engine.switch', $org->id) }}"
                                                  onsubmit="return confirm('{{ $org->access_on_since ? 'Switch the access engine off? The team gets today\'s access back; custom roles stay saved but stop applying.' : 'Switch the access engine on? The team\'s base roles keep their access; custom roles start to apply.' }}');">
                                                @csrf
                                                <input type="hidden" name="enabled" value="{{ $org->access_on_since ? 0 : 1 }}">
                                                <button type="submit" class="btn btn-sm {{ $org->access_on_since ? 'btn-outline-danger' : 'btn-outline-success' }}" data-qa="access-engine-switch-{{ $org->id }}">
                                                    {{ $org->access_on_since ? 'Switch off' : 'Switch on' }}
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-center text-muted">No organizations found.</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="card-footer">{{ $rows->links() }}</div>
                </div>
            @endif
        </div>
    </div>
@endsection
