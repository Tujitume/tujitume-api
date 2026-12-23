<?php

namespace App\Modules\Trainers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A training material: a link, a Library reference (library_item) or a secure file */
class TrainerMaterial extends Model
{
    public const KINDS = ['link', 'library_item', 'file'];

    protected $guarded = ['id'];

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Trainer::class);
    }
}
