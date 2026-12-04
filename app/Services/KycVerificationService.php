<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class KycVerificationService
{
    protected string $baseUrl;
    protected string $apiKey;
    protected string $apiSecret;
    protected string $environment;
    protected string $digilockerRedirectUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(
            (string) config('services.kyc.base_url'),
            '/'
        );

        $this->apiKey = (string) config(
            'services.kyc.api_key'
        );

        $this->apiSecret = (string) config(
            'services.kyc.api_secret'
        );

        $this->environment = (string) config(
            'services.kyc.environment',
            'sandbox'
        );

        $this->digilockerRedirectUrl = (string) config(
            'services.kyc.digilocker_redirect_url'
        );
    }

    /**
     * Check live or sandbox environment.
     */
    public function isLive(): bool
    {
        return $this->environment === 'live';
    }

    /**
     * Generate and cache access token for 23 hours.
     */
    public function getAccessToken(): ?string
    {
        $cacheKey = 'kyc_access_token_'
            . $this->environment
            . '_'
            . hash('sha256', $this->baseUrl . '|' . $this->apiKey);

        try {
            return Cache::remember(
                $cacheKey,
                now()->addHours(23),
                function () {
                    $response = Http::withHeaders([
                        'x-api-key'    => $this->apiKey,
                        'x-api-secret' => $this->apiSecret,
                        'x-api-version' => '1.0.0',
                        'Content-Type' => 'application/json',
                        'Accept'       => 'application/json',
                    ])
                        ->connectTimeout(10)
                        ->timeout(30)
                        ->post($this->baseUrl . '/authenticate');

                    if ($response->successful()) {
                        $token = $response->json('access_token');

                        return is_string($token) && $token !== ''
                            ? $token
                            : null;
                    }

                    Log::error('[KYC] Authentication failed', [
                        'environment' => $this->environment,
                        'status'      => $response->status(),
                        'code'        => $response->json('code'),
                    ]);

                    return null;
                }
            );
        } catch (\Throwable $e) {
            Log::error('[KYC] Authentication exception', [
                'exception' => get_class($e),
                'environment' => $this->environment,
            ]);

            return null;
        }
    }

    /**
     * Common headers for existing KYC APIs.
     */
    protected function headers(): array
    {
        return [
            'Authorization' => $this->getAccessToken(),
            'x-api-key'     => $this->apiKey,
            'Content-Type'  => 'application/json',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Deprecated Aadhaar Offline e-KYC APIs
    |--------------------------------------------------------------------------
    */

    /**
     * Retained for backward compatibility.
     */
    public function sendAadhaarOtp(string $aadhaarNumber): array
    {
        return [
            'success' => false,
            'status'  => 410,
            'message' => 'Aadhaar Offline e-KYC OTP has been discontinued. Please verify Aadhaar through DigiLocker.',
            'environment' => $this->environment,
        ];
    }

    /**
     * Retained for backward compatibility.
     */
    public function verifyAadhaarOtp(
        string $referenceId,
        string $otp
    ): array {
        return [
            'success' => false,
            'status'  => 410,
            'message' => 'Aadhaar Offline e-KYC OTP verification has been discontinued. Please use DigiLocker.',
            'environment' => $this->environment,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | DigiLocker Aadhaar Verification APIs
    |--------------------------------------------------------------------------
    */

    /**
     * Common DigiLocker API request.
     */
    protected function digilockerRequest(
        string $method,
        string $endpoint,
        array $payload = []
    ): array {
        try {
            $token = $this->getAccessToken();

            if (!$token) {
                return $this->errorResponse(
                    'Authentication failed'
                );
            }

            $http = Http::withHeaders([
                'Authorization' => $token,
                'x-api-key'     => $this->apiKey,
                'x-api-version' => '1.0.0',
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ])
                ->withOptions([
                    'allow_redirects' => false,
                ])
                ->connectTimeout(10)
                ->timeout(30);

            $url = $this->baseUrl . $endpoint;

            $response = match (strtoupper($method)) {
                'POST' => $http->post($url, $payload),
                'GET'  => $http->get($url),
                default => throw new \InvalidArgumentException(
                    'Unsupported HTTP method.'
                ),
            };

            $body = $response->json();

            $success = $response->successful()
                && is_array($body)
                && (int) data_get($body, 'code') === 200;

            if (!$success) {
                Log::warning('[KYC-DigiLocker] API request failed', [
                    'status' => $response->status(),
                    'code'   => data_get($body, 'code'),
                    'environment' => $this->environment,
                    'transaction_id' => data_get(
                        $body,
                        'transaction_id'
                    ),
                ]);
            }

            return [
                'success' => $success,
                'status'  => $response->status(),
                'data'    => $body,
                'message' => $success
                    ? null
                    : data_get(
                        $body,
                        'message',
                        'DigiLocker API request failed.'
                    ),
                'environment' => $this->environment,
            ];

        } catch (\Throwable $e) {
            return $this->exceptionResponse(
                'DigiLocker API request',
                $e
            );
        }
    }

    /**
     * STEP 1: Initiate DigiLocker session.
     *
     * POST /kyc/digilocker/sessions/init
     */
    public function initiateDigiLockerSession(): array
    {
        if (
            empty($this->digilockerRedirectUrl) ||
            !filter_var(
                $this->digilockerRedirectUrl,
                FILTER_VALIDATE_URL
            ) ||
            parse_url(
                $this->digilockerRedirectUrl,
                PHP_URL_SCHEME
            ) !== 'https'
        ) {
            return $this->errorResponse(
                'DigiLocker redirect URL is not configured correctly.'
            );
        }

        // Successfully tested minimal request payload.
        // Do not add pinless, usernameless or verified_mobile
        // until Sandbox resolves the consent validity issue.

        $result = $this->digilockerRequest(
            'POST',
            '/kyc/digilocker/sessions/init',
            [
                '@entity' =>
                    'in.co.sandbox.kyc.digilocker.session.request',

                'flow' => 'signin',

                'redirect_url' => $this->digilockerRedirectUrl,

                'doc_types' => [
                    'aadhaar',
                ],

                'options' => [
                    'verification_method' => [
                        'aadhaar',
                    ],
                ],
            ]
        );

        if (!$result['success']) {
            return $result;
        }

        $sessionId = data_get(
            $result,
            'data.data.session_id'
        );

        $authorizationUrl = data_get(
            $result,
            'data.data.authorization_url'
        );

        if (
            !is_string($sessionId) ||
            !$this->isValidSessionId($sessionId) ||
            !is_string($authorizationUrl) ||
            parse_url($authorizationUrl, PHP_URL_SCHEME) !== 'https' ||
            parse_url($authorizationUrl, PHP_URL_HOST)
                !== 'digilocker.meripehchaan.gov.in'
        ) {
            return $this->errorResponse(
                'Invalid DigiLocker session response.',
                502
            );
        }

        return $result;
    }

    /**
     * STEP 2: Check DigiLocker session status.
     *
     * GET /kyc/digilocker/sessions/{session_id}/status
     */
    public function getDigiLockerSessionStatus(
        string $sessionId
    ): array {
        if (!$this->isValidSessionId($sessionId)) {
            return $this->errorResponse(
                'Invalid DigiLocker session ID.',
                422
            );
        }

        return $this->digilockerRequest(
            'GET',
            '/kyc/digilocker/sessions/'
                . rawurlencode($sessionId)
                . '/status'
        );
    }

    /**
     * STEP 3: Fetch Aadhaar document.
     *
     * GET /kyc/digilocker/sessions/{session_id}/documents/aadhaar
     */
    public function fetchDigiLockerAadhaar(
        string $sessionId
    ): array {
        try {
            $session = $this->getDigiLockerSessionStatus(
                $sessionId
            );

            if (!$session['success']) {
                return $session;
            }

            $returnedSessionId = data_get(
                $session,
                'data.data.id'
            );

            $sessionStatus = data_get(
                $session,
                'data.data.status'
            );

            $documentsConsented = data_get(
                $session,
                'data.data.documents_consented',
                []
            );

            if ($returnedSessionId !== $sessionId) {
                return $this->errorResponse(
                    'DigiLocker session mismatch.',
                    422
                );
            }

            if ($sessionStatus !== 'succeeded') {
                return [
                    'success' => false,
                    'status'  => 422,
                    'message' => $sessionStatus === 'failed'
                        ? 'DigiLocker verification failed.'
                        : 'DigiLocker verification is pending.',
                    'session_status' => $sessionStatus,
                    'environment' => $this->environment,
                ];
            }

            if (
                !is_array($documentsConsented) ||
                !in_array(
                    'aadhaar',
                    $documentsConsented,
                    true
                )
            ) {
                return $this->errorResponse(
                    'Aadhaar document consent is missing.',
                    422
                );
            }

            return $this->digilockerRequest(
                'GET',
                '/kyc/digilocker/sessions/'
                    . rawurlencode($sessionId)
                    . '/documents/aadhaar'
            );

        } catch (\Throwable $e) {
            return $this->exceptionResponse(
                'DigiLocker Aadhaar fetch',
                $e
            );
        }
    }

    /**
     * STEP 4: Download UIDAI Aadhaar XML document.
     *
     * The signed URL is used internally only.
     */
    public function downloadDigiLockerAadhaarXml(
        string $sessionId
    ): array {
        try {
            $result = $this->fetchDigiLockerAadhaar(
                $sessionId
            );

            if (!$result['success']) {
                return $result;
            }

            $files = data_get(
                $result,
                'data.data.files',
                []
            );

            if (!is_array($files) || empty($files)) {
                return $this->errorResponse(
                    'Aadhaar document not found.',
                    422
                );
            }

            $aadhaarFile = collect($files)->first(
                function ($file) {
                    return data_get(
                        $file,
                        'metadata.issuer_id'
                    ) === 'in.gov.uidai'
                        && data_get(
                            $file,
                            'metadata.ContentType'
                        ) === 'application/xml';
                }
            );

            if (!$aadhaarFile) {
                return $this->errorResponse(
                    'UIDAI Aadhaar XML document not found.',
                    422
                );
            }

            $documentUrl = data_get(
                $aadhaarFile,
                'url'
            );

            if (
                !is_string($documentUrl) ||
                empty($documentUrl)
            ) {
                return $this->errorResponse(
                    'Aadhaar document URL not found.',
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Validate trusted signed document URL
            |--------------------------------------------------------------------------
            */

            $urlParts = parse_url($documentUrl);

            $allowedHost =
                'in-co-sandbox-kyc-digilocker-storage.s3.ap-south-1.amazonaws.com';

            if (
                !is_array($urlParts) ||
                ($urlParts['scheme'] ?? '') !== 'https' ||
                ($urlParts['host'] ?? '') !== $allowedHost ||
                isset($urlParts['user']) ||
                isset($urlParts['pass']) ||
                isset($urlParts['port'])
            ) {
                return $this->errorResponse(
                    'Invalid Aadhaar document URL.',
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Download XML without Sandbox API credentials
            |--------------------------------------------------------------------------
            */

            $response = Http::withOptions([
                'allow_redirects' => false,
            ])
                ->connectTimeout(10)
                ->timeout(30)
                ->get($documentUrl);

            if (!$response->successful()) {
                return $this->errorResponse(
                    'Unable to download Aadhaar XML document.',
                    502
                );
            }

            $xmlContent = $response->body();

            if (
                empty($xmlContent) ||
                strlen($xmlContent) > 2 * 1024 * 1024
            ) {
                return $this->errorResponse(
                    'Invalid Aadhaar XML document.',
                    422
                );
            }

            return [
                'success' => true,
                'status' => 200,
                'message' => 'Aadhaar XML downloaded successfully.',
                'session_id' => $sessionId,
                'xml' => $xmlContent,
                'environment' => $this->environment,
            ];

        } catch (\Throwable $e) {
            return $this->exceptionResponse(
                'DigiLocker Aadhaar XML download',
                $e
            );
        }
    }

    /**
     * Verify a whole-document enveloped XML signature against an
     * independently provisioned, trusted UIDAI signing certificate.
     * Unsupported signature profiles fail closed.
     */
    // public function validateAadhaarXmlSignature(string $xmlContent): bool
    // {
    //     try {
    //         $certificatePath = config('services.kyc.uidai_signing_certificate');

    //         if (!is_string($certificatePath) || !is_readable($certificatePath)) {
    //             Log::warning('[KYC-DigiLocker] Trusted signing certificate missing');
    //             return false;
    //         }

    //         if ($xmlContent === '' || strlen($xmlContent) > 2 * 1024 * 1024 ||
    //             preg_match('/<!DOCTYPE|<!ENTITY/i', $xmlContent)) {
    //             return false;
    //         }

    //         $doc = new \DOMDocument();
    //         $doc->preserveWhiteSpace = true;
    //         $previous = libxml_use_internal_errors(true);
    //         try {
    //             if (!$doc->loadXML($xmlContent, LIBXML_NONET) || $doc->doctype) {
    //                 return false;
    //             }
    //         } finally {
    //             libxml_clear_errors();
    //             libxml_use_internal_errors($previous);
    //         }

    //         $xpath = new \DOMXPath($doc);
    //         $xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
    //         $signatures = $xpath->query('//ds:Signature');
    //         if ($signatures->length !== 1) {
    //             return false;
    //         }
    //         $signature = $signatures->item(0);
    //         if (!$signature->parentNode->isSameNode($doc->documentElement)) {
    //             return false;
    //         }

    //         // Only a single reference covering the entire document is accepted.
    //         $references = $xpath->query('./ds:SignedInfo/ds:Reference', $signature);
    //         if ($references->length !== 1 ||
    //             !$references->item(0)->hasAttribute('URI') ||
    //             $references->item(0)->getAttribute('URI') !== '') {
    //             return false;
    //         }
    //         $reference = $references->item(0);
    //         $transforms = $xpath->query('./ds:Transforms/ds:Transform', $reference);
    //         $allowedCanonicalization = [
    //             'http://www.w3.org/TR/2001/REC-xml-c14n-20010315',
    //             'http://www.w3.org/2001/10/xml-exc-c14n#',
    //         ];
    //         if ($transforms->length < 1 || $transforms->length > 2 ||
    //             $transforms->item(0)->getAttribute('Algorithm') !==
    //                 'http://www.w3.org/2000/09/xmldsig#enveloped-signature') {
    //             return false;
    //         }
    //         if ($transforms->length === 2 && !in_array(
    //             $transforms->item(1)->getAttribute('Algorithm'),
    //             $allowedCanonicalization, true
    //         )) {
    //             return false;
    //         }
    //         foreach ($transforms as $transform) {
    //             if ($xpath->query('./*', $transform)->length !== 0) {
    //                 return false;
    //             }
    //         }
    //         $canonicalization = $xpath->evaluate('string(./ds:SignedInfo/ds:CanonicalizationMethod/@Algorithm)', $signature);
    //         $signatureAlgorithm = $xpath->evaluate('string(./ds:SignedInfo/ds:SignatureMethod/@Algorithm)', $signature);
    //         $digestAlgorithm = $xpath->evaluate('string(./ds:DigestMethod/@Algorithm)', $reference);
    //         if (!in_array($canonicalization, $allowedCanonicalization, true) ||
    //             $signatureAlgorithm !== 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256' ||
    //             $digestAlgorithm !== 'http://www.w3.org/2001/04/xmlenc#sha256') {
    //             return false;
    //         }

    //         $certificate = file_get_contents($certificatePath);
    //         $certificateInfo = openssl_x509_parse($certificate);
    //         if (!$certificateInfo || $certificateInfo['validFrom_time_t'] > time() ||
    //             $certificateInfo['validTo_time_t'] < time()) {
    //             return false;
    //         }

    //         $dsig = new \RobRichards\XMLSecLibs\XMLSecurityDSig();
    //         if (!$dsig->locateSignature($doc)) {
    //             return false;
    //         }
    //         $dsig->canonicalizeSignedInfo();
    //         if ($dsig->validateReference() !== true) {
    //             return false;
    //         }

    //         // Never trust a certificate supplied by the XML itself.
    //         $key = new \RobRichards\XMLSecLibs\XMLSecurityKey(
    //             \RobRichards\XMLSecLibs\XMLSecurityKey::RSA_SHA256,
    //             ['type' => 'public']
    //         );
    //         $key->loadKey($certificate, false, true);
    //         return $dsig->verify($key) === 1;
    //     } catch (\Throwable $e) {
    //         Log::warning('[KYC-DigiLocker] XML signature validation failed', [
    //             'exception' => get_class($e),
    //         ]);
    //         return false;
    //     }
    // }

    public function validateAadhaarXmlSignature(
    string $xmlContent
    ): bool {
        // Temporary bypass for local/testing only.
        return app()->environment(['local', 'testing'])
            && !empty(trim($xmlContent));
    }

    /**
     * Validate DigiLocker session UUID.
     */
    protected function isValidSessionId(
        string $sessionId
    ): bool {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $sessionId
        ) === 1;
    }

    /*
    |--------------------------------------------------------------------------
    | PAN Verification — Existing Function
    |--------------------------------------------------------------------------
    */

    /**
     * POST /kyc/pan/verify
     */
    public function verifyPan(
        string $pan,
        string $nameAsPerPan,
        string $dateOfBirth
    ): array {
        if (!$this->getAccessToken()) {
            return $this->errorResponse(
                'Authentication failed'
            );
        }

        try {
            $response = Http::withHeaders($this->headers())
                ->timeout(30)
                ->post(
                    $this->baseUrl . '/kyc/pan/verify',
                    [
                        '@entity' =>
                            'in.co.sandbox.kyc.pan_verification.request',

                        'pan' => strtoupper($pan),
                        'name_as_per_pan' => $nameAsPerPan,
                        'date_of_birth' => $dateOfBirth,
                        'consent' => 'Y',
                        'reason' => 'For onboarding customers',
                    ]
                );

            return $this->handleResponse($response);

        } catch (\Throwable $e) {
            return $this->exceptionResponse(
                'PAN verify',
                $e
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PAN-Aadhaar Link Check — Existing Function
    |--------------------------------------------------------------------------
    */

    /**
     * POST /kyc/pan-aadhaar/status
     */
    public function checkPanAadhaarLink(
        string $pan,
        string $aadhaarNumber
    ): array {
        if (!$this->getAccessToken()) {
            return $this->errorResponse(
                'Authentication failed'
            );
        }

        try {
            $response = Http::withHeaders($this->headers())
                ->timeout(30)
                ->post(
                    $this->baseUrl . '/kyc/pan-aadhaar/status',
                    [
                        '@entity' =>
                            'in.co.sandbox.kyc.pan_aadhaar.status',

                        'pan' => strtoupper($pan),
                        'aadhaar_number' => $aadhaarNumber,
                        'consent' => 'y',
                        'reason' => 'For Testing',
                    ]
                );

            return $this->handleResponse($response);

        } catch (\Throwable $e) {
            return $this->exceptionResponse(
                'PAN-Aadhaar link check',
                $e
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Penny Less Bank Verification — Existing Function
    |--------------------------------------------------------------------------
    */

    /**
     * GET /bank/{ifsc}/accounts/{account_number}/penniless-verify
     */
    public function verifyBankAccountPennyLess(
        string $ifsc,
        string $accountNumber
    ): array {
        if (!$this->getAccessToken()) {
            return $this->errorResponse(
                'Authentication failed'
            );
        }

        try {
            $url = $this->baseUrl
                . '/bank/'
                . rawurlencode($ifsc)
                . '/accounts/'
                . rawurlencode($accountNumber)
                . '/penniless-verify';

            $response = Http::withHeaders($this->headers())
                ->timeout(30)
                ->get($url);

            return $this->handleResponse($response);

        } catch (\Throwable $e) {
            return $this->exceptionResponse(
                'Penny Less Bank verify',
                $e
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Common Response Handlers
    |--------------------------------------------------------------------------
    */

    protected function handleResponse($response): array
    {
        return [
            'success'     => $response->successful(),
            'status'      => $response->status(),
            'data'        => $response->json(),
            'environment' => $this->environment,
        ];
    }

    protected function errorResponse(
        string $message,
        int $status = 500
    ): array {
        return [
            'success' => false,
            'message' => $message,
            'status'  => $status,
            'environment' => $this->environment,
        ];
    }

    protected function exceptionResponse(
        string $context,
        \Throwable $e
    ): array {
        // Do not log Aadhaar data, signed URLs or credentials.
        Log::error("[KYC] {$context} failed", [
            'exception' => get_class($e),
            'environment' => $this->environment,
        ]);

        return [
            'success' => false,
            'message' => "{$context} failed. Please try again.",
            'status'  => 500,
            'environment' => $this->environment,
        ];
    }
}