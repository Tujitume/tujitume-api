<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Guides\VideoGuide;
use App\Support\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Admin › Video guides: add the how-to videos each portal shows on its Video guides page (and that screens and Amari
 * link to). A video belongs to one section (video_guide_topics in config/options.php); drafts stay hidden.
 */
class VideoGuideAdminController extends Controller
{
    public function index(Request $request)
    {
        $ready = Schema::hasTable('video_guides');
        $portal = $request->query('portal');
        $topic = $request->query('topic');
        $status = in_array($request->query('status'), ['published', 'draft'], true) ? $request->query('status') : null;

        $videos = $ready
            ? VideoGuide::query()
                ->when($portal && Options::isKnown('video_guide_portals', $portal), fn ($q) => $q->whereIn('topic', VideoGuide::topicsFor($portal)))
                ->when($topic, fn ($q) => $q->where('topic', $topic))
                ->when($status, fn ($q) => $q->where('is_published', $status === 'published'))
                ->orderBy('topic')->ordered()
                ->paginate(30)->withQueryString()
            : null;
        $counts = $ready ? VideoGuide::published()->selectRaw('topic, count(*) as n')->groupBy('topic')->pluck('n', 'topic') : collect();

        return view('admin.video_guides.index', [
            'ready' => $ready,
            'videos' => $videos,
            'counts' => $counts,
            'portals' => Options::list('video_guide_portals'),
            'topics' => Options::list('video_guide_topics'),
            'filters' => compact('portal', 'topic', 'status'),
        ]);
    }

    public function create(Request $request)
    {
        $video = new VideoGuide(['topic' => $request->query('topic'), 'language' => 'en', 'sort_order' => 0]);

        return view('admin.video_guides.form', $this->formData($video));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['created_by_admin_id'] = Auth::guard('admin')->id();
        $video = VideoGuide::create($this->withPublishDate($data, null));

        return redirect()->route('admin.video_guides.index', ['topic' => $video->topic])
            ->with('success', $video->is_published ? 'Video published.' : 'Video saved as a draft.');
    }

    public function edit(VideoGuide $video)
    {
        return view('admin.video_guides.form', $this->formData($video));
    }

    public function update(Request $request, VideoGuide $video)
    {
        $video->update($this->withPublishDate($this->validated($request), $video));

        return redirect()->route('admin.video_guides.index', ['topic' => $video->topic])->with('success', 'Video saved.');
    }

    public function togglePublish(VideoGuide $video)
    {
        $video->update($this->withPublishDate(['is_published' => ! $video->is_published], $video));

        return back()->with('success', $video->is_published ? 'Video published.' : 'Video hidden (draft).');
    }

    public function destroy(VideoGuide $video)
    {
        $video->delete();

        return back()->with('success', 'Video deleted.');
    }

    private function formData(VideoGuide $video): array
    {
        return [
            'video' => $video,
            'portals' => collect(Options::list('video_guide_portals'))->keyBy('value'),
            'topics' => Options::list('video_guide_topics'),
            'languages' => VideoGuide::LANGUAGES,
        ];
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'topic' => ['required', 'string', Options::in('video_guide_topics')],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'video_url' => ['required', 'url', 'max:500', function ($attribute, $value, $fail) {
                if (! VideoGuide::providerOf($value)) $fail('Use a YouTube, Vimeo or Loom link, or a direct link to an .mp4 or .webm file.');
            }],
            'thumbnail_url' => ['nullable', 'url', 'max:500'],
            'duration' => ['nullable', 'regex:/^\d{1,3}(:[0-5]\d){0,2}$/'],
            'language' => ['required', Rule::in(array_keys(VideoGuide::LANGUAGES))],
            'sort_order' => ['nullable', 'integer', 'between:-1000,1000'],
            'is_published' => ['nullable', 'boolean'],
        ], ['duration.regex' => 'Write the length as minutes:seconds, e.g. 3:45.']);

        $data['duration_seconds'] = self::seconds($data['duration'] ?? null);
        unset($data['duration']);
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);
        $data['is_published'] = (bool) ($data['is_published'] ?? false);

        return $data;
    }

    /** "3:45" → 225, "1:02:00" → 3720, "90" → 90 (seconds). */
    public static function seconds(?string $value): ?int
    {
        if ($value === null || $value === '') return null;

        return array_reduce(explode(':', $value), fn ($total, $part) => $total * 60 + (int) $part, 0) ?: null;
    }

    private function withPublishDate(array $data, ?VideoGuide $video): array
    {
        if (($data['is_published'] ?? false) && ! $video?->published_at) $data['published_at'] = now();

        return $data;
    }
}
