<?php

// API v1 for the other applications (full-api, docs/KONTRAK-API-FULL-API.md)
return [
    // webhooks are sent only when on, and only to these hosts (comma separated), so a stored URL cannot reach another server
    'webhooks' => env('HRIS_WEBHOOKS', 'off') === 'on',
    'webhook_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('HRIS_WEBHOOK_HOSTS', ''))))),
    'webhook_timeout' => 10,
    // minutes before the next try after a failure; after the last one the delivery is Failed
    'webhook_retry_minutes' => [1, 5, 30, 120, 720],
];
