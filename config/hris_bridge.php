<?php

// The bridge to the apps of the other team: the recruitment portal (api-portal-recruitment) and, later, ESS
// (api-employee-self-service). They keep their own code; HRIS answers the calls they made to the old api-hris.
// (the user, 04-12-2026). Off unless HRIS_BRIDGE=on.
return [
    'enabled' => env('HRIS_BRIDGE', 'off') === 'on',

    // the login of those apps is api-users-new: a token "id|encrypted token", made with its APP_KEY, kept in its
    // personal_access_token table. The database connection of api-users-new and its key (base64:...) are set here.
    'users_connection' => env('HRIS_BRIDGE_USERS_CONNECTION', 'hris_users'),
    'users_key' => env('HRIS_BRIDGE_USERS_KEY'),
    // its token table: personal_access_token (singular) in hr_master_2026
    'users_table' => env('HRIS_BRIDGE_USERS_TABLE', 'personal_access_token'),
    // the direct superiors of ESS (nik_superior_01 / _02), read through the same connection (the user, 05-12-2026)
    'superiors_table' => env('HRIS_BRIDGE_SUPERIORS_TABLE', 'mst_biodata'),
    // the app name HR signs in with in api-users-new
    'hr_app' => 'hris_web',
    // the app name an employee signs in with in api-users-new (ESS mobile); its NIK must be an employee of HRIS
    'ess_app' => 'ess_mobile',
    // server to server: api-employee-self-service asks who holds a role (GET hris-ess/role-holders) with this secret in
    // X-Service-Key, also from an email link or a cron where nobody is logged in. Same value as HRIS_ESS_SERVICE_KEY of
    // api-employee-self-service. Empty = refused (the user, 10-12-2026)
    'service_key' => env('HRIS_ESS_SERVICE_KEY', ''),
    // the name of the app that holds the service key, written with a profile change from ESS (the user, 11-12-2026)
    'service_app' => env('HRIS_ESS_SERVICE_APP', 'api-employee-self-service'),
    // the other way: HRIS asks ESS on behalf of an employee (Leave Administration > Request Leave, routes hris/* of
    // api-employee-self-service) with the same secret. The base of its API, e.g. http://127.0.0.1:8201/api (the user, 10-12-2026)
    'ess_api_url' => env('HRIS_ESS_API_URL', ''),
];
