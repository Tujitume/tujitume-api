<?php

namespace App\Modules\Commercial\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lead extends Model
{
    public const STATUSES = ['new', 'contacted', 'discovery', 'scoping', 'costing', 'proposal_draft', 'pending_approval', 'proposal_sent',
        'accepted', 'contracted', 'launched', 'pilot_review', 'renewal', 'lost'];

    public const OPEN_STATUSES = ['new', 'contacted', 'discovery', 'scoping', 'costing', 'proposal_draft', 'pending_approval', 'proposal_sent'];

    protected $table = 'commercial_leads';

    protected $guarded = [];

    protected $casts = ['qualification' => 'array', 'utm' => 'array', 'spam_flags' => 'array', 'integration_tags' => 'array', 'consent_at' => 'datetime',
        'draft' => 'array', 'draft_saved_at' => 'datetime', 'form_submitted_at' => 'datetime', 'access_sent_at' => 'datetime'];

    public function scopes(): HasMany { return $this->hasMany(Scope::class, 'lead_id')->orderByDesc('version'); }
    public function proposals(): HasMany { return $this->hasMany(Proposal::class, 'lead_id')->orderByDesc('id'); }
    public function timeEntries(): HasMany { return $this->hasMany(TimeEntry::class, 'lead_id'); }
    public function latestScope(): ?Scope { return $this->scopes()->first(); }
}
