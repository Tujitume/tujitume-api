<?php

namespace App\Modules\Approvals\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One saved definition of a template (flow, no self-approval, bypass roles, steps). Never changed once written. */
class ApprovalTemplateVersion extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'approval_template_versions';

    protected $guarded = ['id'];

    protected $casts = ['definition' => 'array', 'version' => 'integer', 'approval_template_id' => 'integer'];

    public function template(): BelongsTo
    {
        return $this->belongsTo(ApprovalTemplate::class, 'approval_template_id')->withTrashed();
    }
}
