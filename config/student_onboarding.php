<?php

return [
    'public_registration_enabled' => env('PUBLIC_REGISTRATION_ENABLED', false),
    'import_enabled' => env('STUDENT_IMPORT_ENABLED', false),
    'activation_mailer' => env('SPS_DEMO_MODE', false) ? 'array' : env('STUDENT_ACTIVATION_MAILER'),
];
