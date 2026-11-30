<?php

namespace App\Modules\Commercial\Metering;

use App\Modules\Commercial\Support\OrgAccess;

/**
 * Usage classes (Section 6). Only successful `customer` usage consumes credits by default (Q-RETRY):
 *   system         platform operations (provider probes, health checks)
 *   internal_test  organizations flagged internal / demo trials, generated test data, staff test mode
 *   failure        the action did not succeed
 *   retry          attempt > 1 of a result the customer already received (same reference and input)
 *   customer       everything else
 */
class UsageClassifier
{
    public static function classify(array $e): string
    {
        if (! empty($e['system'])) return 'system';
        if (! empty($e['is_test']) || OrgAccess::isInternal($e['organization_id'] ?? null)) return 'internal_test';
        if (($e['status'] ?? 'success') !== 'success') return 'failure';
        if (! empty($e['already_delivered']) || ((int) ($e['attempt'] ?? 1) > 1 && ! empty($e['retry_of']))) return 'retry';

        return 'customer';
    }
}
