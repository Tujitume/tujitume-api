<?php

/* The permission of each governance route (RouteMap::extend). The audit report itself is the audit log's own route. */
return [
    'GET api/v1/governance/settings' => 'audit.view',
    'PATCH api/v1/governance/settings' => 'settings.edit',
    'GET api/v1/governance/coverage' => 'audit.view',
    'GET api/v1/governance/purge-runs' => 'audit.view',
];
