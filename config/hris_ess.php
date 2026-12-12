<?php

// The ESS of the other team (the user, 04-12-2026): HRIS takes the requests approved in ESS. Off unless HRIS_ESS=on.
// full-api (12-12-2026): ESS is read through its API (hris/pull_final, hris/pull_gone; HRIS_ESS_API_URL + HRIS_ESS_SERVICE_KEY of
// config/hris_bridge.php), no longer through a connection to the ESS databases.
return [
    'enabled' => env('HRIS_ESS', 'off') === 'on',
    // the HRIS user whose rights are used; the transactions show this user as the one who made them
    'user' => env('HRIS_ESS_USER'),
    // the oldest date taken, so the months already paid are not touched
    'from' => env('HRIS_ESS_FROM', '2026-12-01'),
];
