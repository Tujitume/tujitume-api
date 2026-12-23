<?php

/*
| Cohort Management routes => the permission each needs (access.gate), or its category. The controllers check the
| permission again on the cohort (AccessEngine::can). See docs/program-expansion/PHASE3_DESIGN.md section 4.
*/

return [
    'GET api/v1/cohorts/programs' => 'cohorts.view',
    'GET api/v1/cohorts' => 'cohorts.view',
    'POST api/v1/cohorts' => 'cohorts.create',
    'GET api/v1/cohorts/{cohort}' => 'cohorts.view',
    'PATCH api/v1/cohorts/{cohort}' => 'cohorts.edit',
    'POST api/v1/cohorts/{cohort}/archive' => 'cohorts.edit',
    'DELETE api/v1/cohorts/{cohort}' => 'cohorts.delete',

    'GET api/v1/cohorts/{cohort}/members' => 'cohorts.view',
    'GET api/v1/cohorts/{cohort}/export' => 'cohorts.export',
    'GET api/v1/cohorts/{cohort}/candidates' => 'cohorts.edit',
    'POST api/v1/cohorts/{cohort}/members' => 'cohorts.edit',
    'POST api/v1/cohorts/{cohort}/members/{member}/remove' => 'cohorts.edit',
    'POST api/v1/cohorts/{cohort}/members/{member}/move' => 'cohorts.edit',

    'GET api/v1/cohorts/{cohort}/staff' => 'cohorts.view',
    'GET api/v1/cohorts/{cohort}/staff/options' => 'cohorts.assign',
    'POST api/v1/cohorts/{cohort}/staff' => 'cohorts.assign',
    'DELETE api/v1/cohorts/{cohort}/staff/{assignment}' => 'cohorts.assign',

    // Participants: their own cohorts (the controller lists only the person's memberships)
    'GET api/v1/my/cohorts' => '@personal',
];
