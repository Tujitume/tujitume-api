<?php

namespace App\Modules\Governance\Support;

/** Thrown when code tries to change or delete an audit entry (only the retention purge removes them). */
class AuditProtected extends \RuntimeException
{
}
