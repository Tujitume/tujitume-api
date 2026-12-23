<?php

/*
|--------------------------------------------------------------------------
| Mentorship milestones (program expansion, Phase 10C)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Mentorship\MentorshipServiceProvider. Milestones themselves are created, edited, deleted
| and activated through today's milestone template routes (milestone_type = mentorship); these routes are the rest.
|
| Program organization (module on for the person's organization):
|   GET    /api/v1/mentorship/programs/{program}/coaches                 the coaches a mentorship milestone can name
|   GET    /api/v1/mentorship/milestones/{milestone}                     one milestone with sessions, answers and payment
|   PATCH  /api/v1/mentorship/applications/{application}/award-option    all milestones in order, or the awardee chooses
|   POST   /api/v1/mentorship/milestones/{milestone}/approve             approve the completion answers
|   POST   /api/v1/mentorship/milestones/{milestone}/send-back           send them back with a reason
|   POST   /api/v1/mentorship/milestones/{milestone}/change              new coach or number of sessions after activation
|   POST   /api/v1/mentorship/milestones/{milestone}/coach-payment       retry the coach's payment
|
| The applicant and the coach (platform switch on; records of organizations with the module on):
|   POST   /api/v1/my/mentorship/applications/{application}/award-choice
|   GET    /api/v1/my/mentorship/milestones/{milestone}
|   GET    /api/v1/my/mentorship/milestones/{milestone}/slots
|   POST   /api/v1/my/mentorship/milestones/{milestone}/sessions
|   POST   /api/v1/my/mentorship/milestones/{milestone}/completion
|   GET    /api/v1/my/mentorship/coaching
|   GET    /api/v1/my/mentorship/coaching/{milestone}
|   POST   /api/v1/my/mentorship/coaching/{milestone}/sessions/{meeting}/attendance
*/

use App\Modules\Mentorship\Http\Controllers\ApplicantMentorshipController;
use App\Modules\Mentorship\Http\Controllers\CoachMentorshipController;
use App\Modules\Mentorship\Http\Controllers\OwnerMentorshipController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:mentorship', 'access.gate'])
    ->prefix('api/v1/mentorship')->group(function () {
        Route::get('programs/{program}/coaches', [OwnerMentorshipController::class, 'coaches'])->whereNumber('program');
        Route::get('milestones/{milestone}', [OwnerMentorshipController::class, 'show'])->whereNumber('milestone');

        Route::middleware('throttle:mentorship-changes')->group(function () {
            Route::patch('applications/{application}/award-option', [OwnerMentorshipController::class, 'awardOption'])->whereNumber('application');
            Route::post('milestones/{milestone}/approve', [OwnerMentorshipController::class, 'approve'])->whereNumber('milestone');
            Route::post('milestones/{milestone}/send-back', [OwnerMentorshipController::class, 'sendBack'])->whereNumber('milestone');
            Route::post('milestones/{milestone}/change', [OwnerMentorshipController::class, 'change'])->whereNumber('milestone');
            Route::post('milestones/{milestone}/coach-payment', [OwnerMentorshipController::class, 'coachPayment'])->whereNumber('milestone');
        });
    });

Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:mentorship,audience', 'access.gate'])
    ->prefix('api/v1/my/mentorship')->group(function () {
        Route::get('milestones/{milestone}', [ApplicantMentorshipController::class, 'show'])->whereNumber('milestone');
        Route::get('milestones/{milestone}/slots', [ApplicantMentorshipController::class, 'slots'])->whereNumber('milestone');
        Route::get('coaching', [CoachMentorshipController::class, 'index']);
        Route::get('coaching/{milestone}', [CoachMentorshipController::class, 'show'])->whereNumber('milestone');

        Route::middleware('throttle:mentorship-changes')->group(function () {
            Route::post('applications/{application}/award-choice', [ApplicantMentorshipController::class, 'choose'])->whereNumber('application');
            Route::post('milestones/{milestone}/sessions', [ApplicantMentorshipController::class, 'book'])->whereNumber('milestone');
            Route::post('milestones/{milestone}/completion', [ApplicantMentorshipController::class, 'complete'])->whereNumber('milestone');
            Route::post('coaching/{milestone}/sessions/{meeting}/attendance', [CoachMentorshipController::class, 'attendance'])->whereNumber('milestone')->whereNumber('meeting');
        });
    });
