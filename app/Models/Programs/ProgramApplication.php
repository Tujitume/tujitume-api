<?php

namespace App\Models\Programs;

use App\Models\AMAP\AmapFlag;
use App\Models\AMAP\AmapTrigger;
use App\Models\Auth\User;
use App\Models\Business\Listing;
use App\Models\Programs\Rounds\ApplicationRoundResponse;
use App\Models\Programs\Rounds\ReviewerApplicationAssignment;
use App\Models\Programs\Rounds\ApplicationScore;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundRequiredDocument;
use App\Traits\HasS3Files;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProgramApplication extends Model
{
    use HasFactory, \App\Models\Concerns\NormalizesOptions;

    // The business stage and impact areas an applicant gives are saved in the shared lists' form (config/options.php)
    protected array $optionFields = ['stage' => 'business_stages', 'social_impact_areas' => 'impact_areas'];

    protected static function newFactory() { return \Database\Factories\ProgramApplicationFactory::new(); }

    use HasS3Files;

    protected function privateFileFields(): array
    {
        return [
            'business_plan_file',
            'pitch_deck_file',
        ];
    }

    protected $guarded = [];

    // Every application gets a short reference (UID) the applicant can quote and track
    protected static function booted(): void
    {
        static::creating(function (self $application) {
            if (!$application->uid) {
                do {
                    $uid = 'APP-' . strtoupper(\Illuminate\Support\Str::random(8));
                } while (static::where('uid', $uid)->exists());
                $application->uid = $uid;
            }
        });

        // Phase 10C (mentorship): the award option shows only once it is in use, so every other application answers
        // exactly as before
        static::retrieved(function (self $application) {
            $attributes = $application->getAttributes();
            if (array_key_exists('award_option', $attributes) && ($attributes['award_option'] ?? 'all') === 'all' && empty($attributes['award_choice'])) {
                $application->makeHidden(['award_option', 'award_choice']);
            }
        });
    }

    /**
     * A guest application is named after the email (the part before the @) because no name was asked.
     * Once it belongs to an account, use the account holder's real name instead.
     */
    public function adoptApplicantName($user): void
    {
        $guess = strtolower(explode('@', (string) $this->email)[0]);
        $name = trim(implode(' ', array_filter([$user->first_name ?? null, $user->last_name ?? null], fn ($v) => $v && $v !== 'null')));
        if ($name === '') {
            return;
        }
        $changes = [];
        foreach (['startup_name', 'contact_person_name'] as $field) {
            if (strtolower((string) $this->{$field}) === $guess) {
                $changes[$field] = $name;
            }
        }
        if ($changes) {
            $this->forceFill($changes)->save();
        }
    }

    /**
     * Who the applicant is, for lists and headers: the account holder's real name and photo once the application belongs
     * to an account (and is not a business's). A guest application keeps the name given when applying.
     */
    public function applicantProfile(): array
    {
        $user = $this->business_id ? null : $this->user;
        $name = $user ? trim(implode(' ', array_filter([$user->first_name, $user->last_name], fn ($v) => $v && $v !== 'null'))) : '';

        return [
            'applicant_name' => $name !== '' ? $name : $this->startup_name,
            'applicant_image' => $user?->image,
        ];
    }

    // ideal | strong | needs_revision for the match score (MatchTier), null without one
    protected $appends = ['match_tier'];

    public function getMatchTierAttribute(): ?string
    {
        return \App\Support\MatchTier::of($this->attributes['match_score'] ?? null);
    }

    protected $casts = [
        'completed_at' => 'datetime',
	'social_impact_areas' => 'array',
	'score_breakdown' => 'array',
        'revision_checklist' => 'array',
        'match_score' => 'float',
    ];

    protected $hidden = [
        'reviewer_notes',
        'revision_requested_by',
        'revision_notes',
        'revision_checklist',
        'revision_requested_at',
        //'rejection_reason',
        'score_breakdown',
    ];

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id', 'id');
    }

    public function business()
    {
        return $this->belongsTo(Listing::class,'business_id','id');
    }

    public function sme()
    {
        return $this->belongsTo(User::class,'user_id','id');
    }

    /**
     * Where an application is when the applicant has submitted this round and nobody has decided it yet: waiting, given to a Business Coach
     * (assigned, under review) or scored. These are the ones the AI reviews and counts. Drafts (not submitted) and decided ones are not.
     */
    public const AI_REVIEWABLE_STATUSES = ['submitted', 'assigned', 'under_review', 'scored'];

    /** Leaves out applications made by the test-data generator (no real person: no emails, no AI). */
    public function scopeNotAutomated($query)
    {
        // Unless the AI is being tried out with generated applications (see AutomatedAccounts::$reviewWithAi)
        if (\App\Service\Misc\AutomatedAccounts::$reviewWithAi) {
            return $query;
        }

        return $query->whereNotIn('user_id', \App\Models\Auth\User::where('email', 'like', \App\Service\Misc\AutomatedAccounts::EMAIL_LIKE)->select('id'));
    }

    public function user()
    {
        return $this->belongsTo(User::class,'user_id','id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'assigned_reviewer_id')
            ->select(['id', 'first_name', 'last_name', 'email', 'image']);
    }

    public function program_milestones()
    {
        return $this->hasMany(ProgramMilestone::class,'app_id','id')
            ->orderBy('sequence_order');
    }

    public function wallet()
    {
        return $this->hasOne(ProgramWallet::class, 'application_id');
    }

    // AMAP relationships
    public function amapTriggers()
    {
        return $this->morphMany(AmapTrigger::class, 'triggerable');
    }

    public function amapFlags()
    {
        return $this->morphMany(AmapFlag::class, 'flaggable');
    }

    public function currentRound()
    {
        return $this->belongsTo(ProgramRound::class, 'current_round_id');
    }

    public function scores()
    {
        return $this->hasMany(ApplicationScore::class, 'application_id');
    }

    public function roundAnswers()
    {
        return $this->hasMany(ApplicationRoundResponse::class, 'application_id');
    }

    /**
     * Get all required documents uploaded for this application
     */
    public function roundDocuments()
    {
        return $this->hasMany(RoundRequiredDocument::class, 'application_id');
    }

    /**
     * Get documents for a specific round
     */
    public function documentsForRound($roundId)
    {
        //return $this->roundDocuments()->where('round_id', $roundId)->get();
        return $this->roundDocuments()->where('round_id', $roundId);
    }

//    public function currentRoundDocuments()
//    {
//        return $this->hasMany(RoundRequiredDocument::class, 'application_id')
//            ->whereColumn('round_id', 'current_round_id');
//    }

    /**
     * Check if all required documents are uploaded for current round
     */
    public function hasAllRequiredDocuments()
    {
        if (!$this->current_round_id) {
            return true;
        }

        $round = $this->currentRound;
        $requiredDocs = $round->required_documents ?? [];

        if (empty($requiredDocs)) {
            return true;
        }

        $uploadedDocs = $this->roundDocuments()
            ->where('round_id', $this->current_round_id)
            ->pluck('document_type')
            ->toArray();

        return count(array_diff($requiredDocs, $uploadedDocs)) === 0;
    }

    /**
     * Check if all required documents are verified for current round
     */
    public function hasAllDocumentsVerified()
    {
        if (!$this->current_round_id) {
            return true;
        }

        $round = $this->currentRound;
        $requiredDocs = $round->required_documents ?? [];

        if (empty($requiredDocs)) {
            return true;
        }

        $verifiedCount = $this->roundDocuments()
            ->where('round_id', $this->current_round_id)
            ->where('verification_status', 'verified')
            ->count();

        return $verifiedCount === count($requiredDocs);
    }

    // Funding Setup

    public function templateMilestones()
    {
        return $this->hasMany(ProgramMilestone::class, 'app_id')
            ->where('is_template', true)
            ->orderBy('sequence_order');
    }

    /**
     * Get active (non-template) milestones
     */
    public function activeMilestones()
    {
        return $this->hasMany(ProgramMilestone::class, 'app_id')
            ->where('is_template', false)
            ->orderBy('sequence_order');
    }

    /**
     * Check if funding setup is complete
     */
    public function isFundingSetupComplete(): bool
    {
        return $this->funding_setup_status === 'completed';
    }

    /**
     * Check if all template milestones sum to approved amount
     */
    public function hasValidMilestoneAllocation(): bool
    {
        $totalAllocated = $this->templateMilestones()->sum('amount');
        $approvedAmount = $this->total_amount_requested;

        return abs($totalAllocated - $approvedAmount) < 0.01; // Account for floating point
    }

    // In ProgramApplication.php
    public function reviewerAssignment()
    {
        return $this->hasOne(ReviewerApplicationAssignment::class, 'application_id');
    }

}
