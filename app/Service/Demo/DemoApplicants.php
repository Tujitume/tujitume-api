<?php

namespace App\Service\Demo;

use App\Models\ApplicationRoundHistory;
use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Programs\Ai\ApplicationAiFinding;
use App\Models\Programs\Ai\ApplicationAiReview;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ApplicationRoundResponse;
use App\Models\Programs\Rounds\ApplicationScore;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Service\AiReview\AiSystemUser;
use App\Service\Program\KnockoutEvaluator;
use App\Service\Program\RubricCalculator;
use App\Service\Program\ScoreAverager;
use Illuminate\Support\Str;

/**
 * The sample applicants of a demo's live program (owner, 2026-12-08: "I should see them in demo so I see how they are
 * scored and those not scored"). Made-up business owners (@demo.invalid: they cannot sign in and are never emailed)
 * apply to Round 1, which is reviewed by AI only. Most are already scored, with the AI's reasons per criterion and its
 * findings, as a real AI-only review leaves them; some have not been scored yet. The AI never runs in a demo
 * (DemoWorld::isDemoRound), so these scores are written here and no tokens are spent. Deleted with the demo: the
 * people belong to the demo organization and their applications to its program.
 */
class DemoApplicants
{
    private const APPLICANT_TYPE = 1; // business owner

    /**
     * [first, last, business, sector, location, years, employees, amount, scores per criterion (null: not scored yet),
     *  what the business does]
     */
    private const PEOPLE = [
        ['Wanjiku', 'Mwangi', 'Mavuno Fresh Produce', 'Agriculture', 'Kiambu, Kenya', '4 years', 12, 450000, [9, 8, 8],
            'We buy vegetables from 60 smallholder farmers and supply 14 schools and two hotels in Kiambu every week.'],
        ['Brian', 'Ochieng', 'Lake Solar Kiosks', 'Renewable Energy', 'Kisumu, Kenya', '3 years', 8, 500000, [8, 7, 8],
            'We rent solar lamps and phone charging to fishing families on the lake shore who have no grid power.'],
        ['Fatuma', 'Ali', 'Pwani Tailoring Collective', 'Fashion', 'Mombasa, Kenya', '5 years', 15, 350000, [7, 6, 8],
            'Fifteen women tailors make school uniforms for 9 schools in Mombasa county.'],
        ['Kevin', 'Mutua', 'Ukambani Agro-Dealers', 'Agriculture', 'Machakos, Kenya', '2 years', 4, 400000, [6, 5, 5],
            'We sell certified seed and fertiliser in small packs to farmers who cannot buy full bags.'],
        ['Joyce', 'Chebet', 'Kerio Dairy Hub', 'Food', 'Eldoret, Kenya', '1 year', 3, 500000, [4, 3, 4],
            'We collect milk from nearby farmers and want to start chilling and selling it to shops in town.'],
        ['Samuel', 'Kiprono', 'Rift Boda Repairs', 'Auto', 'Nakuru, Kenya', '3 years', 5, 250000, null,
            'A motorbike repair garage training young mechanics; we want a spare-parts store next to it.'],
        ['Halima', 'Abdi', 'Garissa Clean Water', 'Healthcare', 'Garissa, Kenya', '2 years', 6, 480000, null,
            'We treat and deliver drinking water by tuk-tuk to households in Garissa town.'],
        ['Esther', 'Njeri', 'Thika Beauty Studio', 'Retail', 'Thika, Kenya', '6 years', 7, 300000, null,
            'A salon and beauty shop that trains school leavers as stylists.'],
    ];

    /** Applicants on Round 1 of the demo's live program. @return int how many */
    public static function create(Program $program, ProgramRound $round): int
    {
        $averager = app(ScoreAverager::class);
        $rubric = app(RubricCalculator::class);
        $questions = RoundCustomQuestion::where('round_id', $round->id)->orderBy('display_order')->get();
        $criteria = $round->scoring_criteria ?? [];

        foreach (self::PEOPLE as $i => [$first, $last, $business, $sector, $location, $years, $employees, $amount, $scores, $about]) {
            $submittedAt = now()->subDays(6 - min($i, 5))->subHours($i * 3);
            $user = User::create([
                'first_name' => $first,
                'last_name' => $last,
                'email' => Str::lower($first.'.'.$last.'.'.$program->organization_id).'@demo.invalid',
                'password' => null,
                'user_type_id' => self::APPLICANT_TYPE,
                'organization_id' => $program->organization_id, // deleted with the demo
                'completed_onboarding' => 1,
            ]);
            UserSetting::create(['user_id' => $user->id]);

            $application = ProgramApplication::create([
                'program_id' => $program->id,
                'program_owner_id' => $program->user_id,
                'user_id' => $user->id,
                'email' => $user->email,
                'contact_person_email' => $user->email,
                'contact_person_name' => $first.' '.$last,
                'startup_name' => $business,
                'sector' => $sector,
                'headquarters_location' => $location,
                'total_amount_requested' => $amount,
                'status' => 'pending',
                'round_status' => 'submitted',
                'knockout_status' => 'pending',
                'current_round_id' => $round->id,
                'created_at' => $submittedAt,
                'updated_at' => $submittedAt,
            ]);
            ApplicationRoundHistory::create([
                'application_id' => $application->id, 'round_id' => $round->id, 'round_number' => $round->round_number,
                'entered_at' => $submittedAt, 'submitted_at' => $submittedAt, 'outcome' => 'in_progress',
            ]);
            foreach ($questions as $q => $question) {
                $answer = [$about, $years, (string) $employees][$q] ?? null;
                if ($answer === null) continue;
                ApplicationRoundResponse::create(['application_id' => $application->id, 'round_id' => $round->id, 'question_id' => $question->id, 'response' => $answer]);
            }
            app(KnockoutEvaluator::class)->evaluate($application->fresh());

            if ($scores !== null) {
                self::aiScore($application->fresh(), $round, $criteria, $scores, $business, $rubric, $submittedAt);
                $averager->apply($application->fresh(), $round);
            }
        }

        return count(self::PEOPLE);
    }

    /** As an AI-only review leaves an application: a finished review with reasons and findings, and the AI's score. */
    private static function aiScore(ProgramApplication $application, ProgramRound $round, array $criteria, array $scores, string $business, RubricCalculator $rubric, \DateTimeInterface $submittedAt): void
    {
        $suggested = [];
        foreach ($criteria as $c => $criterion) {
            $score = (float) ($scores[$c] ?? 0);
            $suggested[] = ['criterion' => $criterion['name'], 'score' => $score, 'rationale' => self::reason($criterion['name'], $score, $business)];
        }
        $total = $rubric->calculate(array_map(fn ($s) => ['criterion' => $s['criterion'], 'score' => $s['score']], $suggested), $criteria, $round->rubric_mode ?? 'weighted');
        $reviewedAt = \Carbon\Carbon::instance($submittedAt)->addHours(2);

        $review = ApplicationAiReview::create([
            'application_id' => $application->id, 'round_id' => $round->id, 'program_id' => $round->program_id,
            'mode' => 'ai_only', 'status' => ApplicationAiReview::STATUS_READY, 'input_hash' => hash('sha256', 'demo-'.$application->id),
            'provider' => 'demo', 'model' => 'sample', 'prompt_version' => config('ai_review.prompt_version'),
            'summary' => $total >= ($round->score_threshold ?? 60)
                ? "{$business} shows a working business with paying customers and a clear plan for the money. It meets the bar to move on."
                : "{$business} is promising but early: the plan for the money and the evidence of sales are thin. It is below the bar to move on.",
            'suggested_scores' => $suggested, 'suggested_total' => $total, 'missing_items' => [],
            'started_at' => $reviewedAt, 'completed_at' => $reviewedAt, 'created_at' => $reviewedAt, 'updated_at' => $reviewedAt,
        ]);
        $strong = $total >= ($round->score_threshold ?? 60);
        ApplicationAiFinding::create([
            'review_id' => $review->id, 'author_type' => 'ai', 'dimension' => 'business_viability', 'polarity' => $strong ? 'strength' : 'gap',
            'title' => $strong ? 'Steady paying customers' : 'Little evidence of sales yet',
            'body' => $strong ? 'The answers name regular customers and how often they buy.' : 'The answers describe the idea but give no sales figures.',
            'confidence' => 'medium', 'source_type' => 'answer',
        ]);
        ApplicationAiFinding::create([
            'review_id' => $review->id, 'author_type' => 'ai', 'dimension' => 'operational_readiness', 'polarity' => 'risk',
            'title' => 'Check the team can run a bigger operation',
            'body' => 'The plan relies on the owner for most of the work; a Business Coach may want to ask who else runs it.',
            'confidence' => 'low', 'source_type' => 'answer',
        ]);

        ApplicationScore::create([
            'application_id' => $application->id, 'round_id' => $round->id, 'reviewer_id' => AiSystemUser::get()->id,
            'source' => 'ai', 'ai_review_id' => $review->id,
            'criterion_scores' => array_map(fn ($s) => ['criterion' => $s['criterion'], 'score' => $s['score'], 'comment' => $s['rationale']], $suggested),
            'total_score' => $total, 'overall_comment' => $review->summary, 'scored_at' => $reviewedAt,
        ]);
    }

    private static function reason(string $criterion, float $score, string $business): string
    {
        $level = $score >= 8 ? 'strong' : ($score >= 6 ? 'fair' : 'weak');

        return match ($criterion) {
            'Business viability' => ['strong' => "{$business} already sells every week to named customers.", 'fair' => 'There are customers, but sales are small and irregular.', 'weak' => 'Sales are not shown yet; the market is assumed rather than proven.'][$level],
            'Use of funds' => ['strong' => 'The money is split into clear costs with prices.', 'fair' => 'The main costs are named but not priced.', 'weak' => 'The answers do not say what the money would buy.'][$level],
            default => ['strong' => 'Creates jobs and income for people around the business.', 'fair' => 'Some local jobs; the wider benefit is not measured.', 'weak' => 'The benefit to the community is not described.'][$level],
        };
    }
}
