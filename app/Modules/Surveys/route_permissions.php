<?php

/*
| The permission of every surveys route (RouteMap::extend). Staff routes need a surveys permission; the controller
| checks it again on the survey. "My surveys" routes are the person's own participations (@personal): the controller
| shows only theirs.
*/

return [
    'GET api/v1/surveys' => 'surveys.view',
    'GET api/v1/surveys/options' => 'surveys.view',
    'GET api/v1/surveys/audience/people' => 'surveys.edit',
    'GET api/v1/surveys/bank' => 'surveys.view',
    'GET api/v1/surveys/{survey}' => 'surveys.view',
    'GET api/v1/surveys/{survey}/participants' => 'surveys.view',
    'GET api/v1/surveys/{survey}/results' => 'surveys.view',
    'GET api/v1/surveys/{survey}/outcomes' => 'surveys.view',
    'GET api/v1/surveys/{survey}/responses' => 'surveys.view',
    'GET api/v1/surveys/{survey}/export' => 'surveys.export',

    'POST api/v1/surveys' => 'surveys.create',
    'PATCH api/v1/surveys/{survey}' => 'surveys.edit',
    'DELETE api/v1/surveys/{survey}' => 'surveys.delete',
    'PUT api/v1/surveys/{survey}/questions' => 'surveys.edit',
    'PUT api/v1/surveys/{survey}/targets' => 'surveys.edit',
    'POST api/v1/surveys/{survey}/duplicate' => 'surveys.duplicate', // Phase 10A (was surveys.create)
    'POST api/v1/surveys/{survey}/publish' => 'surveys.publish',
    'POST api/v1/surveys/{survey}/close' => 'surveys.publish',
    'POST api/v1/surveys/{survey}/reopen' => 'surveys.publish',
    'POST api/v1/surveys/{survey}/archive' => 'surveys.publish',
    'POST api/v1/surveys/{survey}/remind' => 'surveys.publish',

    'POST api/v1/surveys/bank' => 'surveys.create',
    'PATCH api/v1/surveys/bank/{question}' => 'surveys.edit',
    'DELETE api/v1/surveys/bank/{question}' => 'surveys.delete',

    'GET api/v1/my/surveys' => '@personal',
    'GET api/v1/my/surveys/{participation}' => '@personal',
    'PUT api/v1/my/surveys/{participation}/draft' => '@personal',
    'POST api/v1/my/surveys/{participation}/submit' => '@personal',
];
