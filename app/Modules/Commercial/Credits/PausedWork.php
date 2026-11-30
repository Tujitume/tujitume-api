<?php

namespace App\Modules\Commercial\Credits;

use App\Jobs\RunApplicationAiReviewJob;
use App\Models\Programs\Ai\ApplicationAiReview;
use App\Models\Programs\Program;
use Illuminate\Support\Facades\DB;

/**
 * AI work paused for credits never fails: reviews wait in `paused_credits` and resume automatically (rate-governed:
 * staggered dispatch; the existing RateGovernor still limits each provider) when credits arrive or a continuation is
 * approved. The hourly AI sweep also resumes them (seam S6).
 */
class PausedWork
{
    public const STATUS = 'paused_credits';

    public static function programIdsFor(int $organizationId)
    {
        return Program::query()->where(function ($q) use ($organizationId) {
            $q->where('organization_id', $organizationId)
                ->orWhereIn('user_id', DB::table('users')->where('organization_id', $organizationId)->select('id'));
        })->pluck('id');
    }

    public function pausedCount(int $organizationId): int
    {
        return ApplicationAiReview::whereIn('program_id', self::programIdsFor($organizationId))->where('status', self::STATUS)->count();
    }

    /** Re-queue paused reviews of an organization when the gate now allows them. Returns how many were queued. */
    public function resume(int $organizationId, int $limit = 500): int
    {
        $state = app(CreditGate::class)->pauseState($organizationId);
        if ($state['paused']) return 0;
        $n = 0;
        ApplicationAiReview::whereIn('program_id', self::programIdsFor($organizationId))->where('status', self::STATUS)
            ->orderBy('updated_at')->limit($limit)->get()->each(function (ApplicationAiReview $review) use (&$n) {
                $review->update(['status' => ApplicationAiReview::STATUS_QUEUED, 'error' => null]);
                RunApplicationAiReviewJob::dispatch($review->id)->delay(now()->addSeconds(min(600, $n * 2)));
                $n++;
            });

        return $n;
    }
}
