<?php

namespace App\Modules\Surveys\Http\Controllers;

use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Surveys\Models\SurveyBankQuestion;
use App\Modules\Surveys\Support\SurveyPayload;
use App\Modules\Surveys\Support\SurveyQuestionTypes;
use Illuminate\Http\Request;

/** The organization's question bank: reusable questions any survey can copy. */
class QuestionBankController extends SurveysBaseController
{
    /** GET surveys/bank?q=&category=&type= */
    public function index(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'surveys.view');
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', 'string', 'max:40'],
        ]);
        $items = SurveyBankQuestion::where('organization_id', $organizationId)
            ->when($data['q'] ?? null, fn ($q, $t) => $q->where('question_text', 'like', '%'.addcslashes($t, '%_\\').'%'))
            ->when($data['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('question_type', SurveyQuestionTypes::canonical($t) ?? $t))
            ->orderBy('category')->orderBy('question_text')->limit(500)->get();
        $categories = SurveyBankQuestion::where('organization_id', $organizationId)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category');

        return $this->ok('Question bank.', [
            'items' => $items->map(fn ($q) => SurveyPayload::question($q))->values()->all(),
            'categories' => $categories->values()->all(),
        ]);
    }

    /** POST surveys/bank */
    public function store(Request $request)
    {
        $organizationId = $this->organizationId($request);
        $this->need($request, 'surveys.create');
        $data = $request->validate(['category' => ['nullable', 'string', 'max:80']]);
        $clean = SurveyQuestionTypes::prepareQuestion($request->only(['question_type', 'question_text', 'help_text', 'options', 'translations', 'is_required']), 'question');
        $question = SurveyBankQuestion::create($clean + [
            'organization_id' => $organizationId,
            'category' => isset($data['category']) ? (trim($data['category']) ?: null) : null,
            'created_by' => $request->user()->id,
        ]);
        AccessAudit::log($organizationId, $request->user(), 'survey_created', 'survey_bank_question', (int) $question->id, $question->question_text, [
            'question_type' => ['old' => null, 'new' => $question->question_type],
            'category' => ['old' => null, 'new' => $question->category],
        ]);

        return $this->ok('Saved.', SurveyPayload::question($question), 201);
    }

    /** PATCH surveys/bank/{question} */
    public function update(Request $request, $question)
    {
        $question = $this->bankQuestion($request, $question, 'surveys.edit');
        $data = $request->validate(['category' => ['sometimes', 'nullable', 'string', 'max:80']]);
        $merged = array_merge($question->only(['question_type', 'question_text', 'help_text', 'options', 'translations', 'is_required']),
            $request->only(['question_type', 'question_text', 'help_text', 'options', 'translations', 'is_required']));
        $clean = SurveyQuestionTypes::prepareQuestion($merged, 'question');
        $old = $question->only(['question_type', 'question_text', 'is_required', 'category']);
        $question->fill($clean + (array_key_exists('category', $data) ? ['category' => trim((string) $data['category']) ?: null] : []))->save();
        $changes = AccessAudit::diff($old, $question->only(['question_type', 'question_text', 'is_required', 'category']));
        if ($changes) {
            AccessAudit::log((int) $question->organization_id, $request->user(), 'survey_updated', 'survey_bank_question', (int) $question->id, $question->question_text, $changes);
        }

        return $this->ok('Saved.', SurveyPayload::question($question->fresh()));
    }

    /** DELETE surveys/bank/{question}: surveys that copied it keep their copy */
    public function destroy(Request $request, $question)
    {
        $question = $this->bankQuestion($request, $question, 'surveys.delete');
        $question->delete();
        AccessAudit::log((int) $question->organization_id, $request->user(), 'survey_deleted', 'survey_bank_question', (int) $question->id, $question->question_text, [
            'question_type' => ['old' => $question->question_type, 'new' => null],
        ]);

        return $this->ok('Deleted.', ['id' => (int) $question->id]);
    }

    private function bankQuestion(Request $request, $id, string $permission): SurveyBankQuestion
    {
        $organizationId = $this->organizationId($request);
        $question = is_numeric($id) ? SurveyBankQuestion::where('organization_id', $organizationId)->find((int) $id) : null;
        if (! $question) {
            throw new AccessRefused('Question not found.', 'not_found', 404);
        }
        if (! AccessEngine::can($request->user(), $permission, $question)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }

        return $question;
    }
}
