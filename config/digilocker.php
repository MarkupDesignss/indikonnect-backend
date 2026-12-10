<?php
return [
    // Both must be explicitly enabled after provider acceptance and historical reconciliation.
    'contract_verified' => env('DIGILOCKER_CONTRACT_VERIFIED', false),
    'subject_stability_confirmed' => env('DIGILOCKER_SUBJECT_STABILITY_CONFIRMED', false),
    'legacy_reconciled' => env('DIGILOCKER_LEGACY_RECONCILED', false),
    'fingerprint_key' => env('DIGILOCKER_FINGERPRINT_KEY'),
    'redirect_url' => env('KYC_DIGILOCKER_REDIRECT_URL'),
    // Sandbox support confirmed the hosted terminal status.
    'success_status' => 'succeeded',
    'pan_issuer' => env('DIGILOCKER_PAN_ISSUER'),
    'approval_permission' => env('DIGILOCKER_APPROVAL_PERMISSION', 'kyc.approve'),
    'ttl_minutes' => 20,
];
