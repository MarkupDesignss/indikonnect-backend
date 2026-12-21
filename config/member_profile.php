<?php

return [
    // Portal switch. Set MEMBER_PROFILE_ENABLED=false to close the whole module.
    // false = only for testing: lets BAs with a pending registration/KYC review use the portal
    'block_pending_review' => env('MEMBER_PROFILE_BLOCK_PENDING_REVIEW', true),
    'enabled' => env('MEMBER_PROFILE_ENABLED', true),

    // Aadhaar + PAN numbers and both documents present at submit => kyc_status "verified"
    // (the team verifies documents manually; see README). Set false to leave kyc_status as is.
    'verify_on_upload' => env('MEMBER_PROFILE_VERIFY_ON_UPLOAD', true),

    'session_minutes' => 45,   // login-by-OTP session
    'otp_minutes'     => 10,
    'otp_attempts'    => 5,
    'starts_per_hour' => 5,    // OTP requests per BA ID per hour
    'doc_disk'        => env('MEMBER_PROFILE_DOC_DISK', 'local'),
    'doc_max_kb'      => 5120,

    // Unreadable stored Aadhaar/PAN/bank values make a duplicate check impossible.
    // true = refuse (503) instead of risking a duplicate.
    'strict_unreadable' => true,
];
