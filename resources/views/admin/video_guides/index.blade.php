@extends('admin.layout.mainlayout_admin')

@php
    $topicMap = collect($topics)->keyBy('value');
    $portalMap = collect($portals)->keyBy('value');
    $link = fn (array $change) => route('admin.video_guides.index', array_filter(array_merge($filters, $change), fn ($v) => $v !== null && $v !== ''));
    $portalsOf = fn ($topic) => collect($topicMap[$topic]['meta']['portals'] ?? [])->map(fn ($p) => $portalMap[$p]['en'] ?? $p)->implode(', ');
    $length = fn ($s) => $s ? sprintf($s >= 3600 ? '%d:%02d:%02d' : '%2$d:%3$02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : '—';
@endphp

@section('content')
    <div class="page-wrapper">
        <div class="content container-fluid">
            <div class="page-header">
                <div class="row align-items-center">
                    <div class="col">
                        <h3 class="page-title">Video guides</h3>
                        <ul class="breadcrumb">
                            <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Dashboard</a></li>
                            <li class="breadcrumb-item active">Video guides</li>
                        </ul>
                    </div>
                    <div class="col-auto">
                        <a href="{{ route('admin.video_guides.create', array_filter(['topic' => $filters['topic']])) }}" class="btn btn-primary" data-qa="video-guides-add">Add video</a>
                    </div>
                </div>
            </div>

            @if(session('success'))
                <div class="alert alert-success">{{ session('success') }}</div>
            @endif

            <p class="text-muted">
                Each portal has a <strong>Video guides</strong> page listing its sections below. Screens link straight to their section, and Amari offers
                “Watch a video” when someone asks how to do something in a section that has a published video. Drafts are never shown.
                Sections are set in <code>config/options.php</code> (<code>video_guide_topics</code>).
            </p>

            @unless($ready)
                <div class="alert alert-warning">Run the migrations first (php artisan migrate).</div>
            @else
                {{-- Sections per portal, with how many published videos each has --}}
                <div class="row">
                    @foreach($portals as $p)
                        <div class="col-xl-3 col-md-6">
                            <div class="card">
                                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                                    <h6 class="card-title mb-0">{{ $p['en'] }}</h6>
                                    <a href="{{ $link(['portal' => $p['value'], 'topic' => null, 'page' => null]) }}" class="small">Show</a>
                                </div>
                                <ul class="list-group list-group-flush small">
                                    @foreach($topics as $t)
                                        @continue(! in_array($p['value'], $t['meta']['portals'] ?? [], true))
                                        <li class="list-group-item d-flex justify-content-between align-items-center py-1 {{ $filters['topic'] === $t['value'] ? 'bg-light' : '' }}">
                                            <a href="{{ $link(['topic' => $t['value'], 'portal' => null, 'page' => null]) }}">{{ $t['en'] }}</a>
                                            @php($n = $counts[$t['value']] ?? 0)
                                            <span class="badge {{ $n ? 'badge-success' : 'badge-light' }}" title="Published videos">{{ $n }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="card">
                    <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                        <h5 class="card-title mb-0">
                            Videos
                            @if($filters['topic']) · {{ $topicMap[$filters['topic']]['en'] ?? $filters['topic'] }} @endif
                            @if($filters['portal']) · {{ $portalMap[$filters['portal']]['en'] ?? $filters['portal'] }} @endif
                        </h5>
                        <div>
                            @foreach(['' => 'All', 'published' => 'Published', 'draft' => 'Drafts'] as $key => $label)
                                <a href="{{ $link(['status' => $key, 'page' => null]) }}" class="btn btn-sm {{ ($filters['status'] ?? '') === $key ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $label }}</a>
                            @endforeach
                            @if($filters['topic'] || $filters['portal'])
                                <a href="{{ route('admin.video_guides.index') }}" class="btn btn-sm btn-link">Clear filters</a>
                            @endif
                        </div>
                    </div>
                    <div class="card-body">
                        @if($videos->isEmpty())
                            <p class="text-muted mb-0">No videos here yet. <a href="{{ route('admin.video_guides.create', array_filter(['topic' => $filters['topic']])) }}">Add the first one</a>.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-center mb-0" data-qa="video-guides-table">
                                    <thead><tr><th>Video</th><th>Section</th><th>Portals</th><th>Language</th><th>Length</th><th>Order</th><th>Status</th><th class="text-right">Actions</th></tr></thead>
                                    <tbody>
                                    @foreach($videos as $v)
                                        <tr>
                                            <td style="max-width: 360px">
                                                <div class="d-flex align-items-center">
                                                    @if($v->thumbnail())<img src="{{ $v->thumbnail() }}" alt="" style="width: 80px; height: 45px; object-fit: cover; border-radius: 4px" class="mr-2">@endif
                                                    <div style="min-width: 0">
                                                        <strong class="d-block text-truncate">{{ $v->title }}</strong>
                                                        <a href="{{ $v->video_url }}" target="_blank" rel="noopener" class="small text-muted text-truncate d-block">{{ \App\Models\Guides\VideoGuide::providerOf($v->video_url) ?? 'link' }} · open</a>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>{{ $topicMap[$v->topic]['en'] ?? $v->topic }}<br><code class="small">{{ $v->topic }}</code></td>
                                            <td class="small">{{ $portalsOf($v->topic) }}</td>
                                            <td>{{ \App\Models\Guides\VideoGuide::LANGUAGES[$v->language] ?? $v->language }}</td>
                                            <td>{{ $length($v->duration_seconds) }}</td>
                                            <td>{{ $v->sort_order }}</td>
                                            <td>
                                                @if($v->is_published)<span class="badge badge-success">Published</span>@else<span class="badge badge-secondary">Draft</span>@endif
                                            </td>
                                            <td class="text-right text-nowrap">
                                                <a href="{{ route('admin.video_guides.edit', $v) }}" class="btn btn-sm btn-outline-primary">Edit</a>
                                                <form method="POST" action="{{ route('admin.video_guides.publish', $v) }}" class="d-inline">@csrf
                                                    <button type="submit" class="btn btn-sm {{ $v->is_published ? 'btn-outline-secondary' : 'btn-outline-success' }}">{{ $v->is_published ? 'Unpublish' : 'Publish' }}</button>
                                                </form>
                                                <form method="POST" action="{{ route('admin.video_guides.delete', $v) }}" class="d-inline" onsubmit="return confirm('Delete this video?')">@csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                                </form>
                                            </td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <div class="mt-3">{{ $videos->links() }}</div>
                        @endif
                    </div>
                </div>
            @endunless
        </div>
    </div>
@endsection
