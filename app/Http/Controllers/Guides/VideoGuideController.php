<?php

namespace App\Http\Controllers\Guides;

use App\Http\Controllers\Controller;
use App\Models\Guides\VideoGuide;
use App\Support\Options;
use Illuminate\Http\Request;

/**
 * GET /api/v1/video-guides?portal=program_team: the published how-to videos of one portal (signed-in people). The
 * sections and their names come from GET /options (video_guide_topics); a portal's page filters them by ?topic.
 */
class VideoGuideController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['portal' => ['required', 'string', Options::in('video_guide_portals')]]);
        $topics = VideoGuide::topicsFor($data['portal']);
        $order = array_flip($topics);

        $videos = VideoGuide::published()->whereIn('topic', $topics)->ordered()->get()
            ->sortBy(fn ($video) => $order[$video->topic] ?? PHP_INT_MAX)
            ->values()
            ->map->toClient();

        return response()->json(['data' => $videos, 'meta' => ['portal' => $data['portal'], 'topics' => $topics]]);
    }
}
