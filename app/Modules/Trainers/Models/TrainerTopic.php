<?php

namespace App\Modules\Trainers\Models;

use Illuminate\Database\Eloquent\Model;

/** One expertise area or topic of a trainer (type: expertise | topic) */
class TrainerTopic extends Model
{
    public const TYPES = ['expertise', 'topic'];

    protected $guarded = ['id'];
}
