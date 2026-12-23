<?php

/*
 * The permission of each delegation route (RouteMap::extend). "@personal": the person's own delegations; the
 * controller checks they are one of its two people (or hold delegation.view / delegation.delete).
 */
return [
    'GET api/v1/delegation/mine' => '@personal',
    'GET api/v1/delegation/options' => 'delegation.create',
    'GET api/v1/delegation' => 'delegation.view',
    'POST api/v1/delegation' => 'delegation.create',
    'GET api/v1/delegation/{delegation}' => '@personal',
    'POST api/v1/delegation/{delegation}/accept' => '@personal',
    'POST api/v1/delegation/{delegation}/reject' => '@personal',
    'POST api/v1/delegation/{delegation}/reclaim' => '@personal',
];
