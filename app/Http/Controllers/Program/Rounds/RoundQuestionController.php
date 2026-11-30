<?php

namespace App\Http\Controllers\Program\Rounds;

use App\Http\Controllers\Controller;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ApplicationRoundResponse;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Service\Program\KnockoutEvaluator;
use App\Service\Program\RoundMatchScore;
use App\Service\Misc\ErrorLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoundQuestionController extends Controller
{
    //added by owen
    /**
     * List questions for a round
     * GET /api/v1/program/rounds/{round}/questions
     */
    public function index(ProgramRound $round)
    {
        if (! \App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $questions = RoundCustomQuestion::where('round_id', $round->id)
            ->orderBy('display_order')
            ->get();

        return response()->json(['data' => $questions], 200);
    }

    //added by owen
    /**
     * Update an existing question
     * PATCH /api/v1/program/questions/{question}
     */
    public function update(Request $request, RoundCustomQuestion $question)
    {
        $userId = auth()->id();

        if (!\App\Service\Program\ProgramAccess::owns($question->round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'question_text'  => 'sometimes|required|string|max:500',
                'question_type'  => 'sometimes|required|in:knockout,short_answer,long_text,long_answer,paragraph,multiple_choice,checkbox,checkboxes,dropdown,yes_no,true_false,rating,rating_scale,linear_scale,number,email,phone,phone_number,url,url_website,video_link,date,time,datetime,date_time,file_upload,address,currency,currency_money,percentage,matrix,matrix_grid,ranking,signature,budget_breakdown,knockout_yes_no,location',
                'options'        => 'nullable|array',
                'file_category'  => 'nullable',
                'file_category.*' => 'string',
                'is_required'    => 'nullable|boolean',
                'display_order'  => 'sometimes|required|integer|min:1',
                'knockout_fail_value' => 'nullable|string|max:45',
                'use_in_match_score' => 'sometimes|boolean',
                'match_points' => 'nullable|integer|min:1|max:100',
                'match_answers' => 'nullable|array',
            ]);

            $validated = app(RoundMatchScore::class)->prepareQuestionForSave($question->round, $validated, $question);
            $question->update($validated);
            app(RoundMatchScore::class)->recalculateRound($question->round);

            DB::commit();
            return response()->json([
                'message' => 'Question updated successfully',
                'data'    => $question->fresh(),
            ], 200);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Validation failed.',
                'errors'  => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong.'], 500);
        }
    }

    /**
     * Add custom question to round
     * POST /api/v1/program/rounds/{round}/questions
     */
    public function store(Request $request, ProgramRound $round)
    {
        $userId = auth()->id();

        if (!\App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'question_text' => 'required|string|max:500',
                'question_type' => 'required|in:knockout,short_answer,long_text,long_answer,paragraph,multiple_choice,checkbox,checkboxes,dropdown,yes_no,true_false,rating,rating_scale,linear_scale,number,email,phone,phone_number,url,url_website,video_link,date,time,datetime,date_time,file_upload,address,currency,currency_money,percentage,matrix,matrix_grid,ranking,signature,budget_breakdown,knockout_yes_no,location',
                'options' => 'nullable|array', // For multiple choice
                'file_category' => 'nullable', // file upload: a category or a list of them
                'file_category.*' => 'string',
                'is_required' => 'nullable|boolean',
                'display_order' => 'required|integer|min:1',
                'knockout_fail_value' => 'nullable|string|max:45',
                'use_in_match_score' => 'sometimes|boolean',
                'match_points' => 'nullable|integer|min:1|max:100',
                'match_answers' => 'nullable|array',
            ]);

            $validated['round_id'] = $round->id;
            $validated['is_required'] = $validated['is_required'] ?? false;
            $validated = app(RoundMatchScore::class)->prepareQuestionForSave($round, $validated);

            $question = RoundCustomQuestion::create($validated);

            DB::commit();
            return response()->json([
                'message' => 'Question added successfully',
                'data' => $question,
            ], 201);

        } catch (ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong.'], 500);
        }
    }

    /**
     * Delete question
     * DELETE /api/v1/program/questions/{question}
     */
    public function destroy(RoundCustomQuestion $question)
    {
        $userId = auth()->id();

        if (!\App\Service\Program\ProgramAccess::owns($question->round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $round = $question->round;
        $question->delete();
        app(RoundMatchScore::class)->recalculateRound($round);

        return response()->json(['message' => 'Question deleted successfully']);
    }


    /**
     * Delete several questions of a round at once (bulk delete and "replace all" in the question editor)
     * DELETE /api/v1/programs/rounds/{round}/questions   body: { "ids": [1, 2, 3] }
     */
    public function destroyMany(Request $request, ProgramRound $round)
    {
        if (!\App\Service\Program\ProgramAccess::owns($round->program)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer',
        ]);

        // Only this round's own questions can be removed, whatever ids were sent
        $deleted = DB::transaction(fn () => RoundCustomQuestion::where('round_id', $round->id)
            ->whereIn('id', $data['ids'])
            ->get()
            ->each->delete()
            ->count());

        app(RoundMatchScore::class)->recalculateRound($round);

        return response()->json(['message' => 'Questions deleted successfully', 'deleted' => $deleted]);
    }

    /**
     * Submit answer to a question
     * POST /program/applications/{application_id}/rounds/{round_id}/answer
     */
    public function submitAnswer(Request $request, $applicationId, $roundId)
    {
        $userId = auth()->id();
        $knockoutService = new KnockoutEvaluator();

        DB::beginTransaction();
        try {
            $application = ProgramApplication::findOrFail($applicationId);

            // Authorization: Only applicant can submit answers
            if ($application->user_id !== $userId) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            // Verify application is in correct round
            if ($application->current_round_id != $roundId) {
                return response()->json([
                    'error' => 'Application is not in this round'
                ], 400);
            }

            // A round that has not opened can only be read
            if ($reason = $application->currentRound?->notOpenReason()) {
                return response()->json(['message' => $reason, 'error' => $reason], 422);
            }
            // ...and a closed one takes no more answers
            if ($reason = $application->currentRound?->closedReason()) {
                return response()->json(['message' => $reason, 'error' => $reason, 'code' => 'round_closed'], 422);
            }

            $validated = $request->validate([
                'question_id' => 'required|exists:round_custom_questions,id',
                'response' => 'required_without:file|nullable|string',
                'file' => 'nullable|file|max:10240', // 10MB max
                'files' => 'nullable|array|max:'.RoundMatchScore::MAX_FILES_PER_QUESTION,
                'files.*' => 'file|max:10240',
            ]);

            // Verify question belongs to this round
            $question = RoundCustomQuestion::where('id', $validated['question_id'])
                ->where('round_id', $roundId)
                ->firstOrFail();

            // Handle file upload for file_upload question type: one file (`file`) or several (`files[]`) that replace the earlier ones
            $existing = ApplicationRoundResponse::where('application_id', $applicationId)
                ->where('round_id', $roundId)
                ->where('question_id', $question->id)
                ->first();
            $filePath = $existing?->file_path;
            $filePaths = $existing?->allFilePaths() ?? [];
            $incoming = array_values(array_filter([$request->file('file'), ...(array) $request->file('files')]));
            if ($incoming) {
                if ($question->question_type !== 'file_upload') {
                    throw ValidationException::withMessages([
                        'file' => ['Files may only be submitted for file upload questions.'],
                    ]);
                }
                app(RoundMatchScore::class)->validateFileSet($incoming, $question, 'file');
                $path = "RoundAnswers/{$roundId}";
                $filePaths = array_map(fn ($file) => $this->fileUpload->saveFile($file, $path), $incoming);
                $filePath = $filePaths[0];
            }

            $answer = app(RoundMatchScore::class)->saveAnswer(
                $application,
                $application->currentRound,
                $question,
                $validated['response'] ?? null,
                $filePath,
                $filePaths
            );

            $knockoutService->evaluate($application);

            DB::commit();

            // An answer changed after submission: the earlier AI review is stale, queue a new one
            \App\Service\AiReview\AiReviewDispatcher::safely($application, true, $request->user()?->id);

            return response()->json([
                'message' => 'Answer submitted successfully',
                'data' => $answer
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Get applicant's answers for a round
     * GET /program/applications/{application_id}/rounds/{round_id}/answers
     */
    public function getAnswers($applicationId, $roundId)
    {
        $userId = auth()->id();

        try {
            $application = ProgramApplication::with('program')->findOrFail($applicationId);

            // Authorization: Applicant or program owner can view
            $isApplicant = (int) $application->user_id === (int) $userId;
            // the owner and their organization's program team
            $isProgramOwner = \App\Service\Program\ProgramAccess::owns($application->program);

            if (!$isApplicant && !$isProgramOwner) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            $answers = ApplicationRoundResponse::with('question')
                ->where('application_id', $applicationId)
                ->where('round_id', $roundId)
                ->get();

            // The applicant sees their questions as the apply form shows them: never the scoring key (points per
            // answer, match answers, the knockout answer that fails)
            if (!$isProgramOwner) {
                $answers = $answers->map(function ($answer) {
                    $row = $answer->toArray();
                    if ($answer->question) $row['question'] = $answer->question->applicantView();
                    return $row;
                });
            }

            return response()->json([
                'data' => $answers,
                'meta' => [
                    'total_answers' => $answers->count(),
                    'application_id' => $applicationId,
                    'round_id' => $roundId
                ]
            ], 200);

        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Delete an answer
     * DELETE /program/applications/{application_id}/rounds/{round_id}/answers/{question_id}
     */
    public function deleteAnswer($applicationId, $roundId, $questionId)
    {
        $userId = auth()->id();

        DB::beginTransaction();
        try {
            $application = ProgramApplication::findOrFail($applicationId);

            // Authorization: Only applicant can delete their answer
            if ($application->user_id !== $userId) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            $answer = ApplicationRoundResponse::where('application_id', $applicationId)
                ->where('round_id', $roundId)
                ->where('question_id', $questionId)
                ->firstOrFail();
            $round = ProgramRound::findOrFail($roundId);

            // Delete file if exists
            foreach ($answer->allFilePaths() as $storedFile) {
                if ($storedFile && file_exists($storedFile)) {
                    unlink($storedFile);
                }
            }

            $answer->delete();
            if ((int) $round->round_number === 1) {
                app(RoundMatchScore::class)->recalculateApplication($application);
            }

            DB::commit();

            return response()->json([
                'message' => 'Answer deleted successfully'
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

}
