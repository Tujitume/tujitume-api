<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Http\Resources\ApiResponseResource;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Services\SurveyResponder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/**
 * "My surveys" for anyone a survey was sent to (participants, coaches, service providers, staff): the list (open,
 * due soon, completed), the form in their language, save and resume, and the one submission. Only the person's own
 * participations, in organizations where surveys are on; anything else is "not found".
 */
class MySurveyController extends Controller
{
    public function __construct(private SurveyResponder $responder)
    {
    }

    /** GET my/surveys?status=open|due|completed|missed */
    public function index(Request $request)
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['open', 'due', 'completed', 'missed'])]]);
        $all = collect($this->responder->participations($request->user()))
            ->map(fn (SurveyParticipant $p) => $this->responder->summary($p));
        $counts = [
            'open' => $all->where('state', 'open')->count(),
            'due' => $all->where('state', 'open')->where('due_soon', true)->count(),
            'completed' => $all->where('state', 'completed')->count(),
            'missed' => $all->where('state', 'missed')->count(),
        ];
        $status = $data['status'] ?? null;
        $items = $all->filter(fn ($s) => match ($status) {
            'open' => $s['state'] === 'open',
            'due' => $s['state'] === 'open' && $s['due_soon'],
            'completed' => $s['state'] === 'completed',
            'missed' => $s['state'] === 'missed',
            default => true,
        })->values()->all();

        return ApiResponseResource::success('My surveys.', ['items' => $items, 'counts' => $counts]);
    }

    /** GET my/surveys/{participation}?lang=sw */
    public function show(Request $request, $participation)
    {
        $p = $this->responder->find($request->user(), $participation);
        $data = $request->validate(['lang' => ['nullable', 'string', 'max:5']]);

        return ApiResponseResource::success('Survey.', $this->responder->form($p, $data['lang'] ?? null));
    }

    /** PUT my/surveys/{participation}/draft { answers: { questionId: value }, language?, consent? } */
    public function draft(Request $request, $participation)
    {
        $p = $this->responder->find($request->user(), $participation);
        $data = $request->validate([
            'answers' => ['present', 'array'],
            'language' => ['nullable', 'string', 'max:5'],
            'consent' => ['nullable', 'boolean'],
        ]);
        $p = $this->responder->saveDraft($p, $data['answers'], $data['language'] ?? null, (bool) ($data['consent'] ?? false));

        return ApiResponseResource::success('Saved. You can finish later.', $this->responder->form($p->fresh(['survey']), $data['language'] ?? null));
    }

    /** POST my/surveys/{participation}/submit { answers, language?, consent? } */
    public function submit(Request $request, $participation)
    {
        $p = $this->responder->find($request->user(), $participation);
        $data = $request->validate([
            'answers' => ['present', 'array'],
            'language' => ['nullable', 'string', 'max:5'],
            'consent' => ['nullable', 'boolean'],
        ]);
        if ($p->status === 'completed') {
            throw new \App\Modules\Access\AccessRefused('You have already answered this survey.', 'already_submitted', 409);
        }
        $p = $this->responder->submit($request->user(), $p, $data['answers'], $data['language'] ?? null, (bool) ($data['consent'] ?? false));

        return ApiResponseResource::success('Thank you. Your answers were sent.', $this->responder->summary($p));
    }
}
