<?php

// Save as config/exotel.php
return [
    'sid'            => env('EXOTEL_SID'),
    'api_key'        => env('EXOTEL_API_KEY'),
    'api_token'      => env('EXOTEL_API_TOKEN'),
    'subdomain'      => env('EXOTEL_SUBDOMAIN', 'api.exotel.com'),
    'sync_coworkers' => env('EXOTEL_SYNC_COWORKERS', true),
    'caller_id'      => env('EXOTEL_CALLER_ID'),
    'webhook_secret' => env('EXOTEL_WEBHOOK_SECRET'),
];
