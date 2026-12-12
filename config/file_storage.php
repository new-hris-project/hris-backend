<?php

// Upload folders (App\Support\FileStorage). Set them in .env; empty root = storage/ of this app.
return [
    // this API's uploads: Business Trip booking / ticket files, Medical claims entered in HRIS, IDP files
    'root' => env('FILE_STORAGE_PATH'),
    // api-employee-self-service's upload folder (its FILE_STORAGE_PATH), read only: files sent from the mobile app
    'other_root' => env('ESS_STORAGE_PATH'),
];
