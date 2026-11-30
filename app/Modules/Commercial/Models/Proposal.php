<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Proposal extends Model
{
    public const EDITABLE = ['draft', 'changes_requested', 'rejected'];

    /** After approval, only these columns may change (workflow fields); terms are frozen. */
    public const WORKFLOW_FIELDS = ['fx_rate', 'fx_rate_id', 'status', 'sent_at', 'accepted_at', 'acceptance_meta', 'share_token', 'pdf_path', 'organization_id', 'updated_at'];

    protected $table = 'commercial_proposals';

    protected $guarded = [];

    protected $casts = [
        'fx_rate' => 'decimal:8', 'credit_terms' => 'array', 'commitment' => 'array', 'content' => 'array', 'calculator_snapshot' => 'array',
        'margin_snapshot' => 'array', 'violations' => 'array', 'acceptance_meta' => 'array',
        'valid_until' => 'date', 'pilot_start' => 'date', 'pilot_end' => 'date', 'discount_expiry_date' => 'date',
        'approved_at' => 'datetime', 'sent_at' => 'datetime', 'accepted_at' => 'datetime', 'monthly_cap_minor' => 'integer',
    ];

    protected static function booted(): void
    {
        // Immutability after approval: an approved/sent/accepted proposal's terms never change (edit → new version).
        static::updating(function (Proposal $p) {
            $original = $p->getOriginal('status');
            if (in_array($original, self::EDITABLE, true) || $original === 'pending_approval') return;
            $changed = array_diff(array_keys($p->getDirty()), self::WORKFLOW_FIELDS);
            if ($changed) throw new LogicException('An approved proposal is immutable; create a new version. Changed: '.implode(', ', $changed));
        });
    }

    public function lead(): BelongsTo { return $this->belongsTo(Lead::class, 'lead_id'); }
    public function lines(): HasMany { return $this->hasMany(ProposalLine::class, 'proposal_id')->orderBy('position')->orderBy('id'); }
    public function bundleOptions(): HasMany { return $this->hasMany(BundleOption::class, 'proposal_id'); }
    public function concessions(): HasMany { return $this->hasMany(Concession::class, 'subject_id')->where('subject_type', 'proposal'); }
    public function approvals(): HasMany { return $this->hasMany(Approval::class, 'subject_id')->where('subject_type', 'proposal')->orderByDesc('id'); }

    public function isEditable(): bool { return in_array($this->status, self::EDITABLE, true); }
}
