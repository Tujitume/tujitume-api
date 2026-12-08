<?php

namespace App\Models\TestMode;

use App\Models\Programs\ProgramApplication;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An application the Test Mode generator made, with its size (see TestApplicationGenerator). */
class TestModeApplication extends Model
{
    protected $guarded = [];

    public function application(): BelongsTo
    {
        return $this->belongsTo(ProgramApplication::class);
    }
}
