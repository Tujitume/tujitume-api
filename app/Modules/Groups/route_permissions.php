<?php

/*
| The permission of every group messaging route (RouteMap::extend). Staff routes need a messaging permission (the
| controller checks it again on the group, with its scope). The my/groups routes are every member's own groups
| (@personal): the controller checks live membership.
*/

return [
    'GET api/v1/groups' => 'messaging.view',
    'GET api/v1/groups/people' => 'messaging.view',
    'GET api/v1/groups/settings' => 'messaging.view',
    'PATCH api/v1/groups/settings' => 'messaging.delete',
    'POST api/v1/groups/channels/sync' => 'messaging.create',
    'POST api/v1/groups' => 'messaging.create',
    'GET api/v1/groups/{group}' => 'messaging.view',
    'PATCH api/v1/groups/{group}' => 'messaging.edit',
    'POST api/v1/groups/{group}/archive' => 'messaging.edit',
    'POST api/v1/groups/{group}/restore' => 'messaging.edit',
    'DELETE api/v1/groups/{group}' => 'messaging.delete',
    'GET api/v1/groups/{group}/members' => 'messaging.view',
    'POST api/v1/groups/{group}/members' => '@team',
    'PATCH api/v1/groups/{group}/members/{member}' => '@team',
    'DELETE api/v1/groups/{group}/members/{member}' => '@team',

    'GET api/v1/my/groups' => '@personal',
    'GET api/v1/my/groups/search' => '@personal',
    'GET api/v1/my/groups/{group}' => '@personal',
    'GET api/v1/my/groups/{group}/messages' => '@personal',
    'GET api/v1/my/groups/{group}/messages/{message}/thread' => '@personal',
    'GET api/v1/my/groups/{group}/messages/{message}/reads' => '@personal',
    'GET api/v1/my/groups/{group}/files' => '@personal',
    'GET api/v1/my/groups/{group}/attachments/{attachment}' => '@personal',
    'POST api/v1/my/groups/{group}/read' => '@personal',
    'POST api/v1/my/groups/{group}/typing' => '@personal',
    'PATCH api/v1/my/groups/{group}/membership' => '@personal',
    'POST api/v1/my/groups/{group}/leave' => '@personal',
    'POST api/v1/my/groups/{group}/messages' => '@personal',
    'PATCH api/v1/my/groups/{group}/messages/{message}' => '@personal',
    'DELETE api/v1/my/groups/{group}/messages/{message}' => '@personal',
    'POST api/v1/my/groups/{group}/messages/{message}/pin' => '@personal',
    'DELETE api/v1/my/groups/{group}/messages/{message}/pin' => '@personal',
    'POST api/v1/my/groups/{group}/attachments' => '@personal',
];
