<?php

/*
| The permission of every meetings route (MODULE_CONVENTIONS.md section 3). All are the person's own meetings
| (@personal): the controller checks the participants, the linked record's viewers and, for an organization's meeting,
| the team access levels (meetings.create / meetings.edit).
*/

return [
    'GET api/v1/meetings/{meeting}' => '@personal',
    'PATCH api/v1/meetings/{meeting}' => '@personal',
    'POST api/v1/meetings/{meeting}/attendance' => '@personal',
    'GET api/v1/meetings/{meeting}/ics' => '@personal',
    'POST api/v1/meetings/{meeting}/share' => '@personal',
    'GET api/v1/meetings/linked/{type}/{id}' => '@personal',
];
