<?php

/*
|--------------------------------------------------------------------------
| Program surveys (program expansion, Phase 8)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Surveys\SurveysServiceProvider. Every route answers 404 unless the surveys module is on
| (program.module); access.gate checks each route's permission (app/Modules/Surveys/route_permissions.php) and every
| controller checks it again on the survey itself. Changes are rate limited (surveys-changes).
|
|   /api/v1/surveys...       the organization's staff: surveys, templates, question bank, results, export
|   /api/v1/my/surveys...    anyone a survey was sent to: list, answer, save and resume
*/

use App\Modules\Surveys\Http\Controllers\MySurveyController;
use App\Modules\Surveys\Http\Controllers\QuestionBankController;
use App\Modules\Surveys\Http\Controllers\SurveyController;
use App\Modules\Surveys\Http\Controllers\SurveyResultsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:surveys', 'access.gate'])
    ->prefix('api/v1/surveys')->group(function () {
        Route::get('/', [SurveyController::class, 'index']);
        Route::get('options', [SurveyController::class, 'options']);
        Route::get('audience/people', [SurveyController::class, 'people']);
        Route::get('bank', [QuestionBankController::class, 'index']);
        Route::get('{survey}', [SurveyController::class, 'show'])->whereNumber('survey');
        Route::get('{survey}/participants', [SurveyResultsController::class, 'participants'])->whereNumber('survey');
        Route::get('{survey}/results', [SurveyResultsController::class, 'results'])->whereNumber('survey');
        Route::get('{survey}/outcomes', [SurveyResultsController::class, 'outcomes'])->whereNumber('survey');
        Route::get('{survey}/responses', [SurveyResultsController::class, 'responses'])->whereNumber('survey');
        Route::get('{survey}/export', [SurveyResultsController::class, 'export'])->whereNumber('survey');

        Route::middleware('throttle:surveys-changes')->group(function () {
            Route::post('/', [SurveyController::class, 'store']);
            Route::patch('{survey}', [SurveyController::class, 'update'])->whereNumber('survey');
            Route::delete('{survey}', [SurveyController::class, 'destroy'])->whereNumber('survey');
            Route::put('{survey}/questions', [SurveyController::class, 'questions'])->whereNumber('survey');
            Route::put('{survey}/targets', [SurveyController::class, 'targets'])->whereNumber('survey');
            Route::post('{survey}/duplicate', [SurveyController::class, 'duplicate'])->whereNumber('survey');
            Route::post('{survey}/publish', [SurveyController::class, 'publish'])->whereNumber('survey');
            Route::post('{survey}/close', [SurveyController::class, 'close'])->whereNumber('survey');
            Route::post('{survey}/reopen', [SurveyController::class, 'reopen'])->whereNumber('survey');
            Route::post('{survey}/archive', [SurveyController::class, 'archive'])->whereNumber('survey');
            Route::post('{survey}/remind', [SurveyController::class, 'remind'])->whereNumber('survey');

            Route::post('bank', [QuestionBankController::class, 'store']);
            Route::patch('bank/{question}', [QuestionBankController::class, 'update'])->whereNumber('question');
            Route::delete('bank/{question}', [QuestionBankController::class, 'destroy'])->whereNumber('question');
        });
    });

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:surveys,audience', 'access.gate'])
    ->prefix('api/v1/my/surveys')->group(function () {
        Route::get('/', [MySurveyController::class, 'index']);
        Route::get('{participation}', [MySurveyController::class, 'show'])->whereNumber('participation');
        Route::middleware('throttle:surveys-answers')->group(function () {
            Route::put('{participation}/draft', [MySurveyController::class, 'draft'])->whereNumber('participation');
            Route::post('{participation}/submit', [MySurveyController::class, 'submit'])->whereNumber('participation');
        });
    });
