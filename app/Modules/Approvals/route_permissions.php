<?php

/*
| The permission of every approvals route (RouteMap::extend). Templates are managed with approvals.* (Q-16: only
| Super Admin and Admin hold them). Requests are seen by the people they concern (@personal: the controller shows
| everything to approvals.view, otherwise the person's own requests and the ones they are asked to decide); decisions
| are work given to the person by name (@assignee: the engine checks the seat, the role and the access at decision time).
*/

return [
    'GET api/v1/approvals/options' => 'approvals.view',
    'GET api/v1/approvals/templates' => 'approvals.view',
    'POST api/v1/approvals/templates' => 'approvals.create',
    'GET api/v1/approvals/templates/{template}' => 'approvals.view',
    'PATCH api/v1/approvals/templates/{template}' => 'approvals.edit',
    'DELETE api/v1/approvals/templates/{template}' => 'approvals.delete',
    'GET api/v1/approvals/templates/{template}/versions' => 'approvals.view',
    'POST api/v1/approvals/templates/{template}/activate' => 'approvals.edit',
    'POST api/v1/approvals/templates/{template}/deactivate' => 'approvals.edit',
    'POST api/v1/approvals/reassign' => 'approvals.edit',

    'GET api/v1/approvals/inbox' => '@assignee',
    'GET api/v1/approvals/requests' => '@personal',
    'GET api/v1/approvals/requests/{approvalRequest}' => '@personal',
    'GET api/v1/approvals/requests/{approvalRequest}/history' => '@personal',
    'POST api/v1/approvals/requests/{approvalRequest}/decide' => '@assignee',
    'POST api/v1/approvals/requests/{approvalRequest}/resubmit' => '@personal',
    'POST api/v1/approvals/requests/{approvalRequest}/cancel' => '@personal',
    'POST api/v1/approvals/requests/{approvalRequest}/retry' => '@personal',
];
