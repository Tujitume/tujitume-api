<?php

namespace App\Modules\Governance\Models;

use Illuminate\Database\Eloquent\Model;

/** An organization's governance settings: how many years audit entries are kept (Q-06: 7 by default). */
class GovernanceSetting extends Model
{
    protected $table = 'governance_settings';

    protected $guarded = ['id'];

    protected $casts = ['audit_retention_years' => 'integer'];
}
