<?php

/*
| The permission of every calendar route (MODULE_CONVENTIONS.md section 3). Staff routes name a catalog permission
| (checked by access.gate, then again on the record in the controller); audience routes are @personal (the person's own
| sessions and check-in) or @assignee (the facilitator's sessions); the guest check-in link is @public.
*/

return [
    // Staff: the organization's calendar
    'GET api/v1/calendar/options' => 'calendar.view',
    'GET api/v1/calendar/facilitators' => 'calendar.view',
    'GET api/v1/calendar/sessions' => 'calendar.view',
    'GET api/v1/calendar/upcoming' => 'calendar.view',
    'POST api/v1/calendar/sessions/conflicts' => 'calendar.view',
    'POST api/v1/calendar/sessions' => 'calendar.create',
    'GET api/v1/calendar/sessions/{session}' => 'calendar.view',
    'PATCH api/v1/calendar/sessions/{session}' => 'calendar.edit',
    'DELETE api/v1/calendar/sessions/{session}' => 'calendar.delete',
    'POST api/v1/calendar/sessions/{session}/publish' => 'calendar.publish',
    'POST api/v1/calendar/sessions/{session}/reschedule' => 'calendar.edit',
    'POST api/v1/calendar/sessions/{session}/cancel' => 'calendar.edit',
    'POST api/v1/calendar/sessions/{session}/complete' => 'calendar.edit',
    'PUT api/v1/calendar/sessions/{session}/participants' => 'calendar.assign',
    'POST api/v1/calendar/sessions/{session}/invitations' => 'calendar.invite',
    'GET api/v1/calendar/sessions/{session}/ics' => 'calendar.view',
    'GET api/v1/calendar/sessions/{session}/checkin-code' => 'calendar.edit',
    'POST api/v1/calendar/sessions/{session}/checkin-code/rotate' => 'calendar.edit',
    'GET api/v1/calendar/sessions/{session}/attendance' => 'calendar.view',
    'PATCH api/v1/calendar/sessions/{session}/attendance' => 'calendar.edit',
    'GET api/v1/calendar/reports/attendance' => 'calendar.view',
    'GET api/v1/calendar/reports/attendance/export' => 'calendar.export',
    'GET api/v1/calendar/cohorts/{cohort}/completion' => 'calendar.view',
    'GET api/v1/calendar/requirements' => 'calendar.view',
    'PUT api/v1/calendar/requirements' => 'calendar.edit',
    // A round's activity type
    'GET api/v1/calendar/rounds/{round}/activity' => 'rounds.view',
    'PUT api/v1/calendar/rounds/{round}/activity' => 'rounds.configure', // Phase 10A (was rounds.edit)

    // Audience: participants and facilitators
    'GET api/v1/my/calendar/sessions' => '@personal',
    'GET api/v1/my/calendar/sessions/{session}' => '@personal',
    'GET api/v1/my/calendar/sessions/{session}/ics' => '@personal',
    'POST api/v1/my/calendar/check-in' => '@personal',
    'GET api/v1/my/calendar/sessions/{session}/attendance' => '@assignee',
    'PATCH api/v1/my/calendar/sessions/{session}/attendance' => '@assignee',
    'GET api/v1/my/calendar/sessions/{session}/checkin-code' => '@assignee',
    'POST api/v1/my/calendar/sessions/{session}/complete' => '@assignee',

    // The guest link (Q-03): check-in only
    'GET api/v1/calendar/guest-check-in/{token}' => '@public',
    'POST api/v1/calendar/guest-check-in/{token}' => '@public',
];
