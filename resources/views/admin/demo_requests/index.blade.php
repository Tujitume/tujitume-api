@extends('admin.layout.mainlayout_admin')

@section('content')
    <div class="page-wrapper">
        <div class="content container-fluid">
            @include('admin.demo_requests._tabs', ['pageTitle' => 'Demo Requests'])

            {{-- Book a Demo only: Start a Pilot and Request a Proposal are leads in Commercial; general inquiries via ?type=info --}}
            @if($type === 'info')
                <p class="text-muted">General inquiries from the website form. <a href="{{ route('admin.demo_requests.index') }}">Back to demo requests</a></p>
            @else
                <p class="text-muted">Book a Demo requests and their 7-day demo accounts. Pilots and proposals are handled in <a href="{{ url('/admin/commercial') }}">Commercial</a>.</p>
            @endif

            @php($tabLabels = $type === 'info'
                ? ['pending' => 'Pending', 'closed' => 'Closed', 'all' => 'All']
                : ['pending' => 'Pending', 'trials' => 'Demo accounts', 'converted' => 'Full access', 'closed' => 'Closed', 'all' => 'All'])
            <ul class="nav nav-tabs mb-3">
                @foreach($tabLabels as $key => $label)
                    <li class="nav-item">
                        <a class="nav-link {{ $status === $key ? 'active' : '' }}" href="{{ route('admin.demo_requests.index', array_filter(['status' => $key, 'type' => $type === 'info' ? 'info' : null, 'q' => $search])) }}">
                            {{ $label }} <span class="badge {{ $key === 'pending' ? 'badge-warning' : 'badge-light' }}">{{ $counts[$key] ?? 0 }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>

            <form method="GET" class="form-inline mb-3">
                <input type="hidden" name="status" value="{{ $status }}">
                <input type="search" name="q" value="{{ $search }}" class="form-control form-control-sm mr-2" placeholder="Search name, organization, email" style="min-width:260px">
                @if($type === 'info')<input type="hidden" name="type" value="info">@endif
                <button class="btn btn-sm btn-outline-primary">Filter</button>
            </form>

            <div class="card">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover table-center mb-0">
                            <thead>
                                <tr>
                                    <th>Requester</th>
                                    <th>Program type</th>
                                    <th>Received (UTC)</th>
                                    <th>Status</th>
                                    <th>Demo ends (UTC)</th>
                                    <th class="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($demoRequests as $r)
                                    <tr>
                                        <td>
                                            <strong>{{ $r->name }}</strong> · {{ $r->org }}
                                            <div class="text-muted small">{{ $r->email }}</div>
                                        </td>
                                        <td>{{ $r->programIndustry?->name ?? '—' }}</td>
                                        <td>{{ $r->created_at?->utc()->format('Y-m-d H:i') }}</td>
                                        <td>
                                            @include('admin.demo_requests._status', ['r' => $r])
                                            @isset($handled[$r->id])<div class="text-muted small mt-1">{{ $handled[$r->id]['step'] }}</div>@endisset
                                        </td>
                                        <td>
                                            @if($r->trial_expires_at)
                                                {{ $r->trial_expires_at->utc()->format('Y-m-d H:i') }}
                                                @if($r->demoHasEnded())<div class="text-muted small">Closed</div>@endif
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="text-right">
                                            @isset($handled[$r->id])
                                                <a class="btn btn-sm btn-primary" href="{{ $handled[$r->id]['url'] }}">Open in Commercial</a>
                                            @endisset
                                            <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.demo_requests.show', $r) }}">{{ isset($handled[$r->id]) ? 'Details' : 'Open' }}</a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="text-center text-muted">No requests here.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if($demoRequests->hasPages())
                        <div class="mt-3">{{ $demoRequests->links() }}</div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
