<?php

/*
| The permission of every mentorship route (MODULE_CONVENTIONS.md section 3). The staff routes name the mentorship
| permission (the controller checks it again on the record); the applicant's and the coach's routes are their own
| records (@personal / @assignee): the controller checks the person.
*/

return [
    'GET api/v1/mentorship/programs/{program}/coaches' => 'mentorship.view',
    'GET api/v1/mentorship/milestones/{milestone}' => 'mentorship.view',
    'PATCH api/v1/mentorship/applications/{application}/award-option' => 'mentorship.edit',
    'POST api/v1/mentorship/milestones/{milestone}/approve' => 'mentorship.approve',
    'POST api/v1/mentorship/milestones/{milestone}/send-back' => 'mentorship.reject',
    'POST api/v1/mentorship/milestones/{milestone}/change' => 'mentorship.edit',
    'POST api/v1/mentorship/milestones/{milestone}/coach-payment' => 'mentorship.approve',

    'POST api/v1/my/mentorship/applications/{application}/award-choice' => '@personal',
    'GET api/v1/my/mentorship/milestones/{milestone}' => '@personal',
    'GET api/v1/my/mentorship/milestones/{milestone}/slots' => '@personal',
    'POST api/v1/my/mentorship/milestones/{milestone}/sessions' => '@personal',
    'POST api/v1/my/mentorship/milestones/{milestone}/completion' => '@personal',
    'GET api/v1/my/mentorship/coaching' => '@assignee',
    'GET api/v1/my/mentorship/coaching/{milestone}' => '@assignee',
    'POST api/v1/my/mentorship/coaching/{milestone}/sessions/{meeting}/attendance' => '@assignee',
];
