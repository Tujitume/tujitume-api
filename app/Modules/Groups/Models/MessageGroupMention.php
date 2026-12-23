<?php

namespace App\Modules\Groups\Models;

use Illuminate\Database\Eloquent\Model;

/** A person a message mentions */
class MessageGroupMention extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'message_group_mentions';

    protected $guarded = ['id'];
}
