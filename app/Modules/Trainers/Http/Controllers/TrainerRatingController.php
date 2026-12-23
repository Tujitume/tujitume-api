<?php

namespace App\Modules\Trainers\Http\Controllers;

use App\Modules\Access\AccessRefused;
use App\Modules\Access\Modules;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerRating;
use App\Modules\Trainers\Services\TrainerWorkService;
use App\Modules\Trainers\Support\TrainerSessions;
use Illuminate\Http\Request;

/**
 * Participants rate the trainers of sessions they attended (audience routes, my/trainer-ratings): 1 to 5 and an
 * optional comment, once per session and trainer (rating again changes it). Staff never see who rated.
 */
class TrainerRatingController extends TrainersBaseController
{
    public function __construct(private TrainerWorkService $work, private TrainerSessions $sessions)
    {
    }

    /** GET my/trainer-ratings: my ratings. GET my/trainer-ratings?session_id=: the session's trainers I can rate */
    public function index(Request $request)
    {
        $user = $request->user();
        $sessionId = $request->validate(['session_id' => ['nullable', 'integer']])['session_id'] ?? null;

        if (! $sessionId) {
            $ratings = TrainerRating::where('rater_user_id', $user->id)->orderByDesc('id')->limit(200)->get();
            $trainers = Trainer::withTrashed()->whereIn('id', $ratings->pluck('trainer_id')->unique())->with('user')->get()->keyBy('id');

            return $this->ok('Your ratings.', ['items' => $ratings->filter(fn ($r) => Modules::on('trainers', (int) $r->organization_id))->map(fn ($r) => [
                'id' => (int) $r->id,
                'session_id' => (int) $r->session_id,
                'trainer' => ['id' => (int) $r->trainer_id, 'name' => isset($trainers[$r->trainer_id]) ? $trainers[$r->trainer_id]->displayName() : null],
                'rating' => (int) $r->rating,
                'comment' => $r->comment,
                'updated_at' => $r->updated_at?->toISOString(),
            ])->values()->all()]);
        }

        $session = $this->sessions->session((int) $sessionId);
        if (! $session || ! Modules::on('trainers', $session['organization_id'])) {
            throw new AccessRefused('Session not found.', 'not_found', 404);
        }
        if (! $this->sessions->attended((int) $sessionId, (int) $user->id)) {
            throw new AccessRefused('Only participants who attended the session can rate it.', 'not_attended', 403);
        }
        $trainers = $session['facilitator_user_id']
            ? Trainer::where('organization_id', $session['organization_id'])->where('user_id', $session['facilitator_user_id'])
                ->whereIn('status', ['active', 'inactive'])->where('user_id', '!=', $user->id)->with('user')->get()
            : collect();
        $mine = TrainerRating::where('session_id', $sessionId)->where('rater_user_id', $user->id)->get()->keyBy('trainer_id');

        return $this->ok('Session trainers.', [
            'session' => ['id' => $session['id'], 'title' => $session['title'], 'starts_at' => $session['starts_at'], 'ends_at' => $session['ends_at']],
            'trainers' => $trainers->map(fn (Trainer $t) => [
                'id' => (int) $t->id,
                'name' => $t->displayName(),
                'headline' => $t->headline,
                'image' => $t->user?->image,
                'my_rating' => isset($mine[$t->id]) ? ['rating' => (int) $mine[$t->id]->rating, 'comment' => $mine[$t->id]->comment] : null,
            ])->values()->all(),
        ]);
    }

    /** POST my/trainer-ratings { session_id, trainer_id, rating 1-5, comment } */
    public function store(Request $request)
    {
        $data = $request->validate([
            'session_id' => ['required', 'integer'],
            'trainer_id' => ['required', 'integer'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $trainer = Trainer::whereIn('status', ['active', 'inactive'])->find((int) $data['trainer_id']);
        if (! $trainer || ! Modules::on('trainers', (int) $trainer->organization_id)) {
            throw new AccessRefused('Trainer not found.', 'not_found', 404);
        }
        $rating = $this->work->rate($request->user(), $trainer, (int) $data['session_id'], (int) $data['rating'], $data['comment'] ?? null);

        return $this->ok('Thank you for your rating.', [
            'id' => (int) $rating->id, 'session_id' => (int) $rating->session_id, 'trainer_id' => (int) $rating->trainer_id,
            'rating' => (int) $rating->rating, 'comment' => $rating->comment,
        ], $rating->wasRecentlyCreated ? 201 : 200);
    }
}
