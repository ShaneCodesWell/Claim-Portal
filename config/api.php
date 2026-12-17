<?php

return [
    'customer_token_minutes' => (int) env('API_CUSTOMER_TOKEN_MINUTES', 60),
    'staff_token_minutes'    => (int) env('API_STAFF_TOKEN_MINUTES', 480),

    // 0 disables the limit
    'report_window_days' => (int) env('CLAIM_REPORT_WINDOW_DAYS', 90),
    'handler_roles'      => ['admin', 'claim_head', 'staff', 'claims_adjuster'],

    // Mirrors the web staffLogin() list. One place for the API.
    'staff_roles' => App\Enums\UserRole::staffRoles(),

    'sandbox_otp'    => env('API_SANDBOX_OTP'),
    'sandbox_phones' => array_values(array_filter(array_map('trim', explode(',', (string) env('API_SANDBOX_PHONES', ''))))),

    'partner_token_minutes' => (int) env('API_PARTNER_TOKEN_MINUTES', 60),

    // Feature groups. Turn a group off per environment in .env
    'features' => [
        'surveyor'        => (bool) env('API_FEATURE_SURVEYOR', true),
        'liability_guide' => (bool) env('API_FEATURE_LIABILITY_GUIDE', true),
        'committee'       => (bool) env('API_FEATURE_COMMITTEE', false),
        'intermediary'    => (bool) env('API_FEATURE_INTERMEDIARY', true),
        'staff_filing'    => (bool) env('API_FEATURE_STAFF_FILING', true),
    ],
];
