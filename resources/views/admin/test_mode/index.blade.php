@extends('admin.layout.mainlayout_admin')

@php
    use App\Http\Controllers\Admin\TestModeAdminController as TM;
    $usd = fn ($v) => '$'.number_format((float) $v, 4);
    $num = fn ($v) => number_format((float) $v);
    $link = fn (array $change) => route('admin.test_mode.index', array_filter(array_merge(['period' => $period, 'only' => $only], $change), fn ($v) => $v !== null && $v !== ''));
@endphp

@section('content')
    <div class="page-wrapper">
        <div class="content container-fluid">
            <div class="page-header">
                <div class="row">
                    <div class="col-sm-8 col-auto">
                        <h3 class="page-title">Test Mode</h3>
                        <ul class="breadcrumb">
                            <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Dashboard</a></li>
                            <li class="breadcrumb-item active">Test Mode</li>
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

            <div class="row">
                {{-- Switch --}}
                <div class="col-lg-6">
                    <div class="card" data-qa="test-mode-switch-card">
                        <div class="card-header"><h5 class="card-title mb-0">Test Mode is {{ $settings['enabled'] ? 'ON' : 'OFF' }}</h5></div>
                        <div class="card-body">
                            <p class="mb-2">While it is on:</p>
                            <ul class="mb-3">
                                <li>every form of the program flow opens filled with sample data; testers change anything and press save themselves (decisions such as approve, reject and pay are never pressed for them);</li>
                                <li>a program's team can generate complete applications on a round (real accounts on the tester's mailbox, real files, real AI review).</li>
                            </ul>
                            <p class="text-muted small mb-3">Everything else is real: this database, emails, AI cost and payments. Switch it off and wipe the test data before real customers use this server.</p>
                            @unless($settings['allowed'])
                                <div class="alert alert-warning mb-3" data-qa="test-mode-not-allowed">This server does not allow Test Mode. Add <code>TEST_MODE_ALLOWED=true</code> to its <code>.env</code>, then run <code>php artisan config:cache</code>.</div>
                            @endunless
                            <form method="POST" action="{{ route('admin.test_mode.switch') }}" class="d-inline">
                                @csrf
                                <input type="hidden" name="enabled" value="{{ $settings['switched_on'] ? '0' : '1' }}">
                                <button type="submit" class="btn {{ $settings['switched_on'] ? 'btn-danger' : 'btn-primary' }}" data-qa="test-mode-toggle" @if(! $settings['allowed'] && ! $settings['switched_on']) disabled @endif>
                                    {{ $settings['switched_on'] ? 'Switch Test Mode off' : 'Switch Test Mode on' }}
                                </button>
                            </form>
                            @if($settings['changed_at'])
                                <span class="text-muted small ml-2">Last changed {{ \Illuminate\Support\Carbon::parse($settings['changed_at'])->diffForHumans() }} by {{ $settings['changed_by'] }}.</span>
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Settings --}}
                <div class="col-lg-6">
                    <div class="card">
                        <div class="card-header"><h5 class="card-title mb-0">Generated applicants</h5></div>
                        <div class="card-body">
                            <form method="POST" action="{{ route('admin.test_mode.settings') }}" data-qa="test-mode-settings-form">
                                @csrf
                                <div class="form-group">
                                    <label for="test-mode-email">Default mailbox</label>
                                    <input id="test-mode-email" type="email" name="email" class="form-control" value="{{ old('email', $settings['email']) }}" placeholder="qa@yourcompany.com" maxlength="120">
                                    <small class="form-text text-muted">Generated applicants get real accounts on this mailbox: qa+01@yourcompany.com, qa+02@… (every email arrives in qa@yourcompany.com). A tester can enter another mailbox when generating; without one, the tester's own email is used.</small>
                                </div>
                                <button type="submit" class="btn btn-primary" data-qa="test-mode-settings-save">Save</button>
                            </form>
                            <p class="text-muted small mt-3 mb-0">{{ $num($generated) }} applications generated so far.</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- AI cost by size --}}
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="card-title mb-0">AI review cost by application size · {{ TM::PERIODS[$period] }}</h5>
                    <div>
                        @foreach(TM::PERIODS as $key => $label)
                            <a href="{{ $link(['period' => $key, 'page' => null]) }}" class="btn btn-sm {{ $period === $key ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $label }}</a>
                        @endforeach
                    </div>
                </div>
                <div class="card-body">
                    @if(! $ready)
                        <p class="text-muted mb-0">Run the migrations first (php artisan migrate).</p>
                    @elseif($bySize->isEmpty())
                        <p class="text-muted mb-0">No generated application has had an AI review in this period yet. Generate applications on an AI-assisted or AI-only round.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table table-center mb-0" data-qa="test-mode-cost-by-size">
                                <thead><tr><th>Size</th><th>Applications</th><th>Files</th><th>Pages</th><th>Text (chars)</th><th>AI calls</th><th>Input tokens</th><th>Output tokens</th><th>Average cost</th><th>Lowest</th><th>Highest</th></tr></thead>
                                <tbody>
                                @foreach($bySize as $s)
                                    <tr>
                                        <td class="text-capitalize"><strong>{{ $s->profile }}</strong></td>
                                        <td>{{ $num($s->applications) }}</td>
                                        <td>{{ number_format((float) $s->files, 1) }}</td>
                                        <td>{{ number_format((float) $s->pages, 1) }}</td>
                                        <td>{{ $num($s->chars) }}</td>
                                        <td>{{ number_format((float) $s->runs, 1) }}</td>
                                        <td>{{ $num($s->input_tokens) }}</td>
                                        <td>{{ $num($s->output_tokens) }}</td>
                                        <td><strong>{{ $usd($s->cost) }}</strong></td>
                                        <td>{{ $usd($s->min_cost) }}</td>
                                        <td>{{ $usd($s->max_cost) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="text-muted small mt-2 mb-0">Averages per application, all AI calls of its review (retries included). Costs are the AI provider's, in USD.</p>
                    @endif
                </div>
            </div>

            {{-- Per application --}}
            @if($ready && $rows)
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0">AI cost per application</h5>
                        <div>
                            <a href="{{ $link(['only' => 'all', 'page' => null]) }}" class="btn btn-sm {{ $only === 'all' ? 'btn-primary' : 'btn-outline-secondary' }}">All</a>
                            <a href="{{ $link(['only' => 'generated', 'page' => null]) }}" class="btn btn-sm {{ $only === 'generated' ? 'btn-primary' : 'btn-outline-secondary' }}">Generated only</a>
                            <a href="{{ $link(['export' => 'csv', 'page' => null]) }}" class="btn btn-sm btn-outline-secondary" data-qa="test-mode-cost-export">Export CSV</a>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover table-center mb-0" data-qa="test-mode-cost-table">
                                <thead><tr><th>Application</th><th>Program</th><th>Size</th><th>Files</th><th>Pages</th><th>AI calls</th><th>Input tokens</th><th>Output tokens</th><th>Cost</th><th>Last call</th></tr></thead>
                                <tbody>
                                @forelse($rows as $r)
                                    <tr>
                                        <td>#{{ $r->id }} {{ $r->startup_name }}</td>
                                        <td>{{ $r->program_title }}</td>
                                        <td class="text-capitalize">{{ $r->profile ?? 'by hand' }}</td>
                                        <td>{{ $num($r->files_count ?? $r->files_found) }}</td>
                                        <td>{{ $r->pages_count !== null ? $num($r->pages_count) : '—' }}</td>
                                        <td>{{ $num($r->runs) }}@if($r->failed > 0) <span class="badge badge-warning" title="Calls that failed">{{ $r->failed }} failed</span>@endif</td>
                                        <td>{{ $num($r->input_tokens) }}</td>
                                        <td>{{ $num($r->output_tokens) }}</td>
                                        <td><strong>{{ $usd($r->cost) }}</strong></td>
                                        <td class="text-nowrap">{{ $r->last_at }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="10" class="text-muted">No AI review in this period.</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div class="mt-3">{{ $rows->links() }}</div>
                    </div>
                </div>
            @endif
        </div>
    </div>
@endsection
