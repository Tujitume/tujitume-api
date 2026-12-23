<?php

namespace App\Modules\Groups\Models;

use Illuminate\Database\Eloquent\Model;

/** An organization's group settings: retention (Q-06), automatic channels, file size and types. */
class MessageGroupSettings extends Model
{
    protected $table = 'message_group_settings';

    protected $guarded = ['id'];

    protected $casts = [
        'retention_months' => 'integer',
        'auto_channels' => 'boolean',
        'max_file_mb' => 'integer',
    ];

    /** The organization's settings, or the defaults (not saved until changed) */
    public static function for(int $organizationId): self
    {
        return self::where('organization_id', $organizationId)->first() ?? new self([
            'organization_id' => $organizationId,
            'retention_months' => (int) config('groups_module.retention.default', 24),
            'auto_channels' => true,
            'max_file_mb' => min((int) config('groups_module.default_file_mb', 25), (int) config('groups_module.max_file_mb', 50)),
            'allowed_kinds' => implode(',', array_keys((array) config('groups_module.kinds'))),
        ]);
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_values(array_intersect(array_keys((array) config('groups_module.kinds')), array_filter(explode(',', (string) $this->allowed_kinds))));
    }

    public function fileLimitMb(): int
    {
        return max(1, min((int) $this->max_file_mb, (int) config('groups_module.max_file_mb', 50)));
    }
}
