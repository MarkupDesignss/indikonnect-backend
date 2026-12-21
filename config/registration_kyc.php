<?php

return [

    'mode' => env('REGISTRATION_KYC_MODE', 'digilocker'),

    'allow_pending_ignite_member' => env(
        'REGISTRATION_ALLOW_PENDING_IGNITE_MEMBER',
        false
    ),

    'restricted_login_enabled' => env(
        'RESTRICTED_DISTRIBUTOR_LOGIN_ENABLED',
        false
    ),

    'pending_dashboard_enabled' => env(
        'REGISTRATION_PENDING_DASHBOARD_ENABLED',
        false
    ),

];