<?php

return [
    /*
    | Your Firstlight Chat server: the app backend running
    | firstlightui/chat-server, and the route prefix it uses.
    */
    'server' => [
        'url' => env('CHAT_SERVER_URL'),
        'prefix' => 'api/chat',
        'timeout' => 15,
    ],

    /*
    | The signed-in user's API token, sent as a Bearer token. Usually set at
    | runtime from secure storage with Chat::authenticateUsing(fn () => ...).
    */
    'token' => null,

    /*
    | Database connection for the on-device cache. null uses the default.
    */
    'connection' => null,

    /*
    | Queue for sending the outbox. On device, NativePHP's queue worker runs
    | it in the background; with the sync driver it runs at once.
    */
    'queue' => null,

    /*
    | Messages loaded when a conversation is opened, and per "load older".
    */
    'page_size' => 200,

    /*
    | Count the outbox in Firstlight's connectivity status line and drain it
    | when the device comes back online.
    */
    'connectivity' => true,

    /*
    | Where downloaded attachments are kept on the device.
    */
    'attachments' => [
        'disk' => 'local',
        'directory' => 'chat-attachments',
    ],
];
