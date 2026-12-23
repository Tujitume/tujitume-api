<?php

namespace App\Models\Programs;

use App\Models\AMAP\AmapFlag;
use App\Models\AMAP\AmapTrigger;
use App\Models\Milestones\MilestoneCompletionSubmission;
use App\Traits\HasS3Files;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProgramMilestone extends Model
{
    use HasFactory;

    protected static function newFactory() { return \Database\Factories\ProgramMilestoneFactory::new(); }

    use HasS3Files;

    protected function privateFileFields(): array
    {
        return [
            'document',
        ];
    }

    protected $guarded = [];

    // ISSUE-30: the earlier milestone number this one waits for (null when open), so the applicant's tabs can say so
    protected $appends = ['waiting_for_milestone'];

    protected $casts = [
        'is_template' => 'boolean',
        'allowed_edits' => 'array',
        'verification_questions' => 'array',
        // Phase 10C (mentorship milestones): read by PHP only, never queried
        'completion_questions' => 'array',
    ];

    public const TYPE_FUNDING = 'funding';
    public const TYPE_MENTORSHIP = 'mentorship';

    /**
     * Phase 10C: the columns only a mentorship milestone uses. A funding milestone never shows them (nor its type), so
     * every funding milestone answers exactly as before; the start date of a funding period is the one new field shown.
     */
    public const MENTORSHIP_COLUMNS = [
        'milestone_type', 'coach_user_id', 'sessions_required', 'session_minutes', 'session_format', 'session_place',
        'session_address', 'topics', 'completion_questions', 'coach_fee_per_session', 'coach_order_id', 'late_notified_at',
        'not_chosen_at',
    ];

    protected static function booted(): void
    {
        // Phase 10C: with award option "choice", the milestones of the kind the awardee did not pick are set aside
        // (not_chosen_at): kept for the record, left out of everything (lists, sums, sequencing, payments)
        static::addGlobalScope('chosen', fn ($query) => $query->whereNull('program_milestones.not_chosen_at'));

        static::retrieved(function (self $milestone) {
            if (array_key_exists('milestone_type', $milestone->getAttributes()) && ! $milestone->isMentorship()) {
                $milestone->makeHidden(self::MENTORSHIP_COLUMNS);
            }
        });
    }

    /** Phase 10C: a mentorship milestone (sessions with a coach) moves no money: amount 0, its release stays locked */
    public function isMentorship(): bool
    {
        return ($this->getAttributes()['milestone_type'] ?? self::TYPE_FUNDING) === self::TYPE_MENTORSHIP;
    }

    public function coach()
    {
        return $this->belongsTo(\App\Models\Auth\User::class, 'coach_user_id');
    }

    public function application()
    {
        return $this->belongsTo(ProgramApplication::class, 'app_id');
    }

    public function suppliers()
    {
        return $this->hasMany(MilestoneSupplier::class, 'milestone_id');
    }

    public function budgetItems()
    {
        return $this->hasMany(MilestoneBudgetItem::class, 'milestone_id');
    }

    public function verifications()
    {
        return $this->hasMany(MilestoneVerification::class, 'milestone_id');
    }

    public function latestVerification()
    {
        return $this->hasOne(MilestoneVerification::class, 'milestone_id')->latestOfMany();
    }

    /**
     * True when every earlier active milestone has been completed and approved: an earlier funding milestone has its
     * funds released, an earlier mentorship milestone has its completion approved (Phase 10C, decision 3).
     */
    public function canReleaseInSequence(): bool
    {
        return !static::where('app_id', $this->app_id)
            ->where('is_template', false)
            ->where('sequence_order', '<', $this->sequence_order)
            ->where(function ($query) {
                $query->where(fn ($funding) => $funding->where('milestone_type', '!=', self::TYPE_MENTORSHIP)->where('fund_release_status', '!=', 'released'))
                    ->orWhere(fn ($mentorship) => $mentorship->where('milestone_type', self::TYPE_MENTORSHIP)->where('status', '!=', 'completion_approved'));
            })
            ->exists();
    }

    /**
     * The one rule for "this milestone is finished" (used by the deal room progress, the next-milestone lock and the
     * application's completion): its funds are released and, when it has a final approval step, that is approved (as a
     * check, or as a completion report).
     */
    public function isFinished(): bool
    {
        // A status may be decorated for the API ({value, color}); read the plain value
        $plain = fn ($v) => is_object($v) ? (string) ($v->value ?? '') : (is_array($v) ? (string) ($v['value'] ?? '') : (string) $v);
        // Phase 10C: a mentorship milestone moves no money; it is finished when its completion is approved
        if ($this->isMentorship()) return $plain($this->status) === 'completion_approved';
        if ($plain($this->fund_release_status) !== 'released') return false;
        if (! $this->final_approval_required) return true;

        return $plain($this->status) === 'completion_approved'
            || MilestoneVerification::where('milestone_id', $this->id)->where('verification_type', 'final_approval')->where('decision', 'approved')->exists();
    }

    /**
     * ISSUE-30: the earlier milestone this one waits for, or null when it is open. A milestone takes its checks (MPRV,
     * mid-milestone, final approval) only once every earlier milestone is finished: its funds released and, when it has
     * a final approval step, that approved (as a check or as a completion report). This mirrors ISSUE-21's unlock.
     */
    public function waitingFor(): ?self
    {
        $earlier = static::where('app_id', $this->app_id)->where('is_template', false)
            ->where('sequence_order', '<', $this->sequence_order)->orderBy('sequence_order')->get();

        foreach ($earlier as $m) {
            if (! $m->isFinished()) return $m;
        }

        return null;
    }

    /**
     * A milestone with no final approval step is finished as soon as its money lands: open the next one then (the
     * final approval / completion approval opens it otherwise). Locked → approved unless it still needs its MPRV.
     */
    public function unlockNextWhenFinished(?int $userId = null): ?self
    {
        if ($this->final_approval_required || ! $this->fresh()?->isFinished()) return null;

        $next = static::where('app_id', $this->app_id)->where('is_template', false)
            ->where('sequence_order', '>', $this->sequence_order)->orderBy('sequence_order')->first();
        // Phase 10C: a mentorship milestone has no funds to unlock; it opens for booking (its module is told)
        if ($next && $next->isMentorship()) {
            self::mentorshipOpened($next);

            return null;
        }
        if (! $next || $next->fund_release_status !== 'locked' || ($next->mprv_required && ! $next->mprv_ready)) return null;

        $next->update([
            'fund_release_status' => 'approved',
            'status' => 'approved',
            'approved_by' => $userId,
            'approved_at' => now(),
            'verification_notes' => $next->verification_notes ?: 'Unlocked: Previous milestone completed',
        ]);

        return $next;
    }

    /**
     * Phase 10C: the milestone after this one opens, once this one is finished. A funding milestone's funds become
     * releasable (unless it still needs its MPRV); a mentorship milestone opens for booking. Returns the next milestone.
     */
    public function openNext(?int $userId = null): ?self
    {
        $next = static::where('app_id', $this->app_id)->where('is_template', false)
            ->where('sequence_order', '>', $this->sequence_order)->orderBy('sequence_order')->first();
        if (! $next) return null;
        if ($next->isMentorship()) {
            self::mentorshipOpened($next);

            return $next;
        }
        if ($next->fund_release_status === 'locked' && (! $next->mprv_required || $next->mprv_ready)) {
            $next->update([
                'fund_release_status' => 'approved',
                'status' => 'approved',
                'approved_by' => $userId,
                'approved_at' => now(),
                'verification_notes' => $next->verification_notes ?: 'Unlocked: Previous milestone completed',
            ]);
        }

        return $next;
    }

    /** Tells the mentorship module (when it is installed) that a mentorship milestone became the current one */
    public static function mentorshipOpened(self $milestone): void
    {
        try {
            event('mentorship.milestone_opened', [$milestone]);
        } catch (\Throwable $e) {
            \App\Service\Misc\ErrorLogService::report($e, ['mentorship_opened' => $milestone->id]);
        }
    }

    /** Query filter for money paths that take "the first milestone not released yet": an approved mentorship milestone
     *  is finished (it never releases money), so it is left out; an unfinished one stays in and holds the order. */
    public static function withoutFinishedMentorship($query)
    {
        return $query->where('program_milestones.milestone_type', '!=', self::TYPE_MENTORSHIP)
            ->orWhere('program_milestones.status', '!=', 'completion_approved');
    }

    public function getWaitingForMilestoneAttribute(): ?int
    {
        if ($this->is_template || ! $this->app_id || ! $this->exists) return null;

        return $this->waitingFor()?->sequence_order;
    }

    public function disbursements()
    {
        return $this->hasMany(Disbursement::class, 'milestone_id');
    }

    public function dealRoomDocuments()
    {
        return $this->hasMany(DealRoomDocument::class, 'milestone_id');
    }

    public function completionSubmissions()
    {
        return $this->hasMany(MilestoneCompletionSubmission::class, 'milestone_id');
    }

    public function latestCompletionSubmission()
    {
        return $this->hasOne(MilestoneCompletionSubmission::class, 'milestone_id')->latestOfMany();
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

    // Funding Setup
    public function scopeTemplates($query)
    {
        return $query->where('is_template', true);
    }

    /**
     * Scope to get only active milestones
     */
    public function scopeActive($query)
    {
        return $query->where('is_template', false);
    }


    public function preAgreements()
    {
        return $this->hasMany(MilestonePreAgreement::class, 'milestone_id');
    }

    /**
     * Check if milestone is editable by applicant
     */
    public function isEditableByApplicant(): bool
    {
        return $this->is_template
            && $this->application?->planning_mode === 'hybrid'
            && !empty($this->allowed_edits);
    }

    /**
     * Check if specific field is editable by applicant
     */
    public function canApplicantEdit(string $field): bool
    {
        if (!$this->isEditableByApplicant()) {
            return false;
        }

        return in_array($field, $this->allowed_edits ?? []);
    }

    /**
     * Activate template (convert to active milestone)
     */
    public function activate(): void
    {
        $this->update(['is_template' => false]);
    }

}
