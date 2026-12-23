<?php

namespace App\Modules\Approvals\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An organization's approval template: what is approved (a catalog permission), where (the whole organization or one
 * program), and its versions. The definition of each version is immutable; requests keep the version they started on.
 */
class ApprovalTemplate extends Model
{
    use SoftDeletes;

    public const ACTIVE = 'active';
    public const INACTIVE = 'inactive';

    protected $table = 'approval_templates';

    protected $guarded = ['id'];

    protected $casts = ['organization_id' => 'integer', 'program_id' => 'integer', 'current_version' => 'integer'];

    public function versions(): HasMany
    {
        return $this->hasMany(ApprovalTemplateVersion::class, 'approval_template_id');
    }

    public function currentVersion(): ?ApprovalTemplateVersion
    {
        return $this->versions()->where('version', $this->current_version)->first();
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
