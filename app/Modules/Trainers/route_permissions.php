<?php

/*
| The permission of every trainers module route (RouteMap::extend). Staff routes use the catalog module `providers`;
| the trainer's own side is @personal (their own records) or @assignee (deliverables given to them by name), and the
| controller checks the person. See docs/program-expansion/PHASE5_DESIGN.md section 3.
*/

return [
    // Staff
    'GET api/v1/trainers' => 'providers.view',
    'GET api/v1/trainers/export' => 'providers.export',
    'GET api/v1/trainers/candidates' => 'providers.create',
    'GET api/v1/trainers/{trainer}' => 'providers.view',
    'GET api/v1/trainers/{trainer}/sessions' => 'providers.view',
    'GET api/v1/trainers/{trainer}/materials' => 'providers.view',
    'GET api/v1/trainers/{trainer}/materials/{material}/download' => 'providers.view',
    'GET api/v1/trainers/{trainer}/deliverables' => 'providers.view',
    'GET api/v1/trainers/{trainer}/deliverables/{deliverable}/download' => 'providers.view',
    'GET api/v1/trainers/{trainer}/contracts' => 'providers.edit',
    'GET api/v1/trainers/{trainer}/contracts/{contract}/download' => 'providers.edit',
    'GET api/v1/trainers/{trainer}/ratings' => 'providers.view',
    'GET api/v1/trainers/{trainer}/performance' => 'providers.view',
    'POST api/v1/trainers' => 'providers.create',
    'POST api/v1/trainers/invite' => 'providers.invite',
    'POST api/v1/trainers/{trainer}/resend-invite' => 'providers.invite',
    'PATCH api/v1/trainers/{trainer}' => 'providers.edit',
    'DELETE api/v1/trainers/{trainer}' => 'providers.delete',
    'POST api/v1/trainers/{trainer}/assignments' => 'providers.assign',
    'DELETE api/v1/trainers/{trainer}/assignments/{assignment}' => 'providers.assign',
    'PUT api/v1/trainers/{trainer}/availability' => 'providers.edit',
    'POST api/v1/trainers/{trainer}/materials' => 'providers.edit',
    'DELETE api/v1/trainers/{trainer}/materials/{material}' => 'providers.edit',
    'POST api/v1/trainers/{trainer}/deliverables' => 'providers.edit',
    'PATCH api/v1/trainers/{trainer}/deliverables/{deliverable}' => 'providers.edit',
    'POST api/v1/trainers/{trainer}/deliverables/{deliverable}/review' => 'providers.edit',
    'DELETE api/v1/trainers/{trainer}/deliverables/{deliverable}' => 'providers.delete',
    'POST api/v1/trainers/{trainer}/contracts' => 'providers.edit',
    'PATCH api/v1/trainers/{trainer}/contracts/{contract}' => 'providers.edit',
    'DELETE api/v1/trainers/{trainer}/contracts/{contract}' => 'providers.delete',

    // The trainer's own side and participants' ratings
    'GET api/v1/my/trainer' => '@personal',
    'POST api/v1/my/trainer/invitations/accept' => '@personal',
    'POST api/v1/my/trainer/invitations/{trainer}/decline' => '@personal',
    'GET api/v1/my/trainer/{trainer}' => '@personal',
    'PATCH api/v1/my/trainer/{trainer}' => '@personal',
    'PUT api/v1/my/trainer/{trainer}/availability' => '@personal',
    'GET api/v1/my/trainer/{trainer}/deliverables' => '@assignee',
    'POST api/v1/my/trainer/{trainer}/deliverables/{deliverable}/submit' => '@assignee',
    'GET api/v1/my/trainer/{trainer}/deliverables/{deliverable}/download' => '@assignee',
    'GET api/v1/my/trainer/{trainer}/contracts' => '@personal',
    'GET api/v1/my/trainer/{trainer}/contracts/{contract}/download' => '@personal',
    'GET api/v1/my/trainer/{trainer}/materials/{material}/download' => '@personal',
    'GET api/v1/my/trainer-ratings' => '@personal',
    'POST api/v1/my/trainer-ratings' => '@personal',
];
