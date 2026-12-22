<?php

/*
 * The ZanjeerGram desktop client.
 *
 * updates_path: where the panel keeps the update packages uploaded on
 * Driver Check > ZanjeerGram > Updates and the state of the feed the client
 * reads (feed.json). Not under public/: the feed and the packages are served
 * by ZanjeergramFeedController, so the folder only has to be writable the way
 * storage/ always is.
 */
return [
    'updates_path' => env('ZANJEERGRAM_UPDATES_PATH', storage_path('app/zanjeergram/updates')),
];
