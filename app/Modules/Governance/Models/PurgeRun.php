<?php

namespace App\Modules\Governance\Models;

use Illuminate\Database\Eloquent\Model;

/** One run of the audit retention purge for one organization (at most one a day). */
class PurgeRun extends Model
{
    protected $table = 'governance_purge_runs';

    protected $guarded = ['id'];

    protected $casts = ['run_on' => 'date', 'cutoff' => 'datetime', 'finished_at' => 'datetime', 'deleted' => 'integer', 'retention_years' => 'integer'];
}
