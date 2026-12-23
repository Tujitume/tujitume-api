<?php

/*
| The permission of every Program Library route (RouteMap::extend). Staff routes need a library permission; the
| person's own library is @personal (the controller shows only what is shared with them).
*/

return [
    'GET api/v1/library/meta' => 'library.view',
    'GET api/v1/library/items' => 'library.view',
    'GET api/v1/library/items/{item}' => 'library.view',
    'GET api/v1/library/items/{item}/versions' => 'library.view',
    'GET api/v1/library/items/{item}/audiences' => 'library.view',
    'GET api/v1/library/items/{item}/analytics' => 'library.view',
    'GET api/v1/library/items/{item}/analytics/export' => 'library.export',
    'GET api/v1/library/audience-options' => 'library.assign',
    'GET api/v1/library/folders' => 'library.view',
    'GET api/v1/library/categories' => 'library.view',
    'POST api/v1/library/items/{item}/preview' => 'library.view',

    'POST api/v1/library/items' => 'library.create',
    'POST api/v1/library/items/share' => 'library.assign',
    'PATCH api/v1/library/items/{item}' => 'library.edit',
    'DELETE api/v1/library/items/{item}' => 'library.delete',
    'POST api/v1/library/items/{item}/publish' => 'library.publish',
    'POST api/v1/library/items/{item}/unpublish' => 'library.publish',
    'POST api/v1/library/items/{item}/archive' => 'library.publish',
    'POST api/v1/library/items/{item}/versions' => 'library.edit',
    'POST api/v1/library/items/{item}/versions/{version}/restore' => 'library.edit',
    'DELETE api/v1/library/items/{item}/change' => 'library.edit',
    'POST api/v1/library/items/{item}/audiences' => 'library.assign',
    'DELETE api/v1/library/items/{item}/audiences/{audience}' => 'library.assign',
    'POST api/v1/library/items/{item}/revoke' => 'library.assign',

    'POST api/v1/library/folders' => 'library.create',
    'PATCH api/v1/library/folders/{folder}' => 'library.edit',
    'DELETE api/v1/library/folders/{folder}' => 'library.delete',
    'POST api/v1/library/categories' => 'library.create',
    'PATCH api/v1/library/categories/{category}' => 'library.edit',
    'DELETE api/v1/library/categories/{category}' => 'library.delete',

    'GET api/v1/my/library' => '@personal',
    'GET api/v1/my/library/{item}' => '@personal',
    'POST api/v1/my/library/{item}/open' => '@personal',
    'POST api/v1/my/library/{item}/acknowledge' => '@personal',
];
