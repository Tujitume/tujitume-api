<?php

namespace App\Modules\Surveys\Models;

use Illuminate\Database\Eloquent\Model;

/** One answer of a response (value: JSON). Keyed by response and question: no running number to order them by. */
class SurveyAnswer extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $guarded = [];

    public function decoded(): mixed
    {
        return $this->value === null ? null : json_decode((string) $this->value, true);
    }
}
