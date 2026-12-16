@extends('admin.layout.mainlayout_admin')

@php
    $editing = $video->exists;
    $s = (int) $video->duration_seconds;
    $duration = old('duration', $s ? ($s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60)) : '');
    $selectedTopic = old('topic', $video->topic);
@endphp

@section('content')
    <div class="page-wrapper">
        <div class="content container-fluid">
            <div class="page-header">
                <h3 class="page-title">{{ $editing ? 'Edit video' : 'Add video' }}</h3>
                <ul class="breadcrumb">
                    <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Dashboard</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('admin.video_guides.index') }}">Video guides</a></li>
                    <li class="breadcrumb-item active">{{ $editing ? $video->title : 'Add video' }}</li>
                </ul>
            </div>

            @if($errors->any())
                <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
            @endif

            <div class="card" style="max-width: 820px">
                <div class="card-body">
                    <form method="POST" action="{{ $editing ? route('admin.video_guides.update', $video) : route('admin.video_guides.store') }}" data-qa="video-guide-form">
                        @csrf

                        <div class="form-group">
                            <label for="vg-topic">Section <span class="text-danger">*</span></label>
                            <select id="vg-topic" name="topic" class="form-control" required>
                                <option value="">Choose the part of the app this video explains</option>
                                @foreach($portals as $portal)
                                    <optgroup label="{{ $portal['en'] }}">
                                        @foreach($topics as $t)
                                            @continue(($t['meta']['portals'][0] ?? null) !== $portal['value'])
                                            <option value="{{ $t['value'] }}" @selected($selectedTopic === $t['value'])>{{ $t['en'] }}{{ isset($t['description']['en']) ? ' — '.$t['description']['en'] : '' }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">The portal's Video guides page lists it under this section; screens and Amari link to it.</small>
                        </div>

                        <div class="form-group">
                            <label for="vg-title">Title <span class="text-danger">*</span></label>
                            <input id="vg-title" type="text" name="title" class="form-control" maxlength="160" required value="{{ old('title', $video->title) }}" placeholder="How to set up funding for a business">
                        </div>

                        <div class="form-group">
                            <label for="vg-description">What it shows</label>
                            <textarea id="vg-description" name="description" class="form-control" rows="3" maxlength="2000" placeholder="One or two sentences.">{{ old('description', $video->description) }}</textarea>
                        </div>

                        <div class="form-group">
                            <label for="vg-url">Video link <span class="text-danger">*</span></label>
                            <input id="vg-url" type="url" name="video_url" class="form-control" maxlength="500" required value="{{ old('video_url', $video->video_url) }}" placeholder="https://www.youtube.com/watch?v=…">
                            <small class="form-text text-muted">YouTube (an unlisted video works), Vimeo or Loom link, or a direct link to an .mp4 / .webm file. It plays inside the app.</small>
                        </div>

                        <div class="form-row">
                            <div class="form-group col-md-4">
                                <label for="vg-duration">Length</label>
                                <input id="vg-duration" type="text" name="duration" class="form-control" value="{{ $duration }}" placeholder="3:45">
                            </div>
                            <div class="form-group col-md-4">
                                <label for="vg-language">Spoken language</label>
                                <select id="vg-language" name="language" class="form-control">
                                    @foreach($languages as $code => $label)
                                        <option value="{{ $code }}" @selected(old('language', $video->language) === $code)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group col-md-4">
                                <label for="vg-order">Order in its section</label>
                                <input id="vg-order" type="number" name="sort_order" class="form-control" value="{{ old('sort_order', $video->sort_order ?? 0) }}" min="-1000" max="1000">
                                <small class="form-text text-muted">Lower comes first.</small>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="vg-thumb">Picture (optional)</label>
                            <input id="vg-thumb" type="url" name="thumbnail_url" class="form-control" maxlength="500" value="{{ old('thumbnail_url', $video->thumbnail_url) }}" placeholder="https://…/cover.jpg">
                            <small class="form-text text-muted">YouTube videos use their own picture when this is empty.</small>
                        </div>

                        <div class="form-group form-check">
                            <input type="hidden" name="is_published" value="0">
                            <input id="vg-published" type="checkbox" name="is_published" value="1" class="form-check-input" @checked(old('is_published', $video->is_published))>
                            <label for="vg-published" class="form-check-label">Published (people can see it)</label>
                        </div>

                        <button type="submit" class="btn btn-primary" data-qa="video-guide-save">Save</button>
                        <a href="{{ route('admin.video_guides.index') }}" class="btn btn-link">Cancel</a>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
