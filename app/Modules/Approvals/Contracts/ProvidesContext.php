<?php

namespace App\Modules\Approvals\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Optional, for handlers whose conditions read values of the subject (the funding release's amount): on resubmission
 * the context is read again from the changed record, so the steps that apply follow the change.
 */
interface ProvidesContext
{
    public function context(Model $subject): array;
}
