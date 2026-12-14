<?php

return [
    // Public key of a separately trusted verification issuer. No development default.
    'issuer' => env('MANUAL_VERIFICATION_ISSUER'),
    'audience' => env('MANUAL_VERIFICATION_AUDIENCE'),
    'public_key' => env('MANUAL_VERIFICATION_PUBLIC_KEY'),
];
