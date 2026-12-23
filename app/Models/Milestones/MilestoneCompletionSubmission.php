<?php

namespace App\Models\Milestones;

use App\Models\Auth\User;
use App\Models\Programs\DealRoomDocument;
use App\Models\Programs\ProgramMilestone;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MilestoneCompletionSubmission extends Model
{
    use HasFactory;

    protected $fillable = [
        'milestone_id',
        'submitted_by',
        'attempt_number',
        'completion_report',
        'delivery_notes',
        'proof_files',
        'decision',
        'decided_by',
        'decided_at',
        'decision_notes',
        'answers',
    ];

    // Phase 10C: a mentorship milestone's completion answers; read by PHP only and shown only by the mentorship routes
    protected $hidden = ['answers'];

    protected $casts = [
        'proof_files' => 'array',
        'decided_at' => 'datetime',
        'answers' => 'array',
    ];

    // ─────────────────────────────────────────────────────────
    // RELATIONSHIPS
    // ─────────────────────────────────────────────────────────

    public function milestone()
    {
        return $this->belongsTo(ProgramMilestone::class, 'milestone_id');
    }

    /**
     * Phase 10C: the program the submission belongs to, so the access engine and the approval engine can place it (a
     * mentorship completion is the subject of its approval request). Not part of the JSON.
     */
    public function getProgramIdAttribute(): ?int
    {
        $programId = \Illuminate\Support\Facades\DB::table('program_milestones as m')->join('program_applications as a', 'a.id', '=', 'm.app_id')
            ->where('m.id', $this->milestone_id)->value('a.program_id');

        return $programId ? (int) $programId : null;
    }

    public function submittedBy()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    // Helper to get actual DealRoomDocument instances from proof_files array
    public function proofDocuments()
    {
        if (!$this->proof_files) {
            return collect();
        }

        return DealRoomDocument::whereIn('id', $this->proof_files)->get();
    }
}
