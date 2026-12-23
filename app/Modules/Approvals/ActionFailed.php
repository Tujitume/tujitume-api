<?php

namespace App\Modules\Approvals;

/** Thrown by a handler's approved() when the approved action could not be done (the reason is shown to the submitter) */
class ActionFailed extends \RuntimeException
{
}
