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

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.kyc.base_url'), '/');
        $this->apiKey = (string) config('services.kyc.api_key');
        $this->apiSecret = (string) config('services.kyc.api_secret');
        $this->environment = (string) config('services.kyc.environment', 'sandbox');
    }

    public function isLive(): bool
    {
        return $this->environment === 'live' && $this->baseUrl === 'https://api.sandbox.co.in';
    }

    protected function tokenKey(): string
    {
        return 'kyc_access_token_v2_' . hash('sha256', $this->baseUrl . '|' . $this->apiKey);
    }

    public function getAccessToken(): ?string
    {
        if (!in_array($this->baseUrl, ['https://api.sandbox.co.in', 'https://test-api.sandbox.co.in'], true) || !$this->apiKey || !$this->apiSecret) { return null; }
        try {
            return Cache::remember($this->tokenKey(), now()->addHours(23), function () {
                $response = Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(8)->timeout(20)->withHeaders([
                    'x-api-key' => $this->apiKey, 'x-api-secret' => $this->apiSecret, 'x-api-version' => '1.0.0',
                ])->post($this->baseUrl . '/authenticate');
                $token = $response->json('data.access_token') ?? $response->json('access_token');
                if (!$response->successful() || (int) $response->json('code') !== 200 || !is_string($token) || $token === '') {
                    Log::warning('[KYC] Authentication failed', ['http_status' => $response->status()]);
                    return null;
                }
                return $token;
            });
        } catch (\Throwable $e) {
            Log::warning('[KYC] Authentication unavailable', ['exception_type' => get_class($e)]);
            return null;
        }
    }

    protected function call(string $method, string $path, array $payload = [], string $version = '1.0.0'): array
    {
        try {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $token = $this->getAccessToken();
                if (!$token) { return $this->errorResponse('KYC authentication unavailable.', 503); }
                $client = Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(8)->timeout(25)->withHeaders([
                    'Authorization' => $token, 'x-api-key' => $this->apiKey, 'x-api-version' => $version,
                ]);
                $response = $method === 'GET' ? $client->get($this->baseUrl . $path) : $client->post($this->baseUrl . $path, $payload);
                if ($response->status() === 401 && $attempt === 0) { Cache::forget($this->tokenKey()); continue; }
                $body = $response->json();
                $ok = $response->successful() && is_array($body) && (int) ($body['code'] ?? 0) === 200 && is_array($body['data'] ?? null);
                if (!$ok) { Log::warning('[KYC] Provider request failed', ['http_status' => $response->status()]); }
                return ['success' => $ok, 'status' => $response->status(), 'data' => $ok ? $body : null, 'environment' => $this->environment];
            }
        } catch (\Throwable $e) {
            Log::warning('[KYC] Provider unavailable', ['exception_type' => get_class($e)]);
        }
        return $this->errorResponse('KYC service temporarily unavailable.', 503);
    }

    protected function errorResponse(string $message, int $status = 500): array
    {
        return ['success' => false, 'status' => $status, 'message' => $message, 'data' => null, 'environment' => $this->environment];
    }

    public function initiateDigiLockerSession(string $flow = 'signin'): array
    {
        $redirect = (string) config('services.kyc.digilocker_redirect_url');
        if (!in_array($flow, ['signin', 'signup'], true) || !filter_var($redirect, FILTER_VALIDATE_URL) || parse_url($redirect, PHP_URL_SCHEME) !== 'https') {
            return $this->errorResponse('DigiLocker configuration invalid.', 503);
        }
        return $this->call('POST', '/kyc/digilocker/sessions/init', [
            '@entity' => 'in.co.sandbox.kyc.digilocker.session.request',
            'flow' => $flow, 'redirect_url' => $redirect, 'doc_types' => ['aadhaar'],
            'purpose' => 'Distributor identity verification',
            'options' => ['verification_method' => ['aadhaar']],
        ]);
    }

    public function getDigiLockerSessionStatus(string $sessionId): array
    {
        return $this->call('GET', '/kyc/digilocker/sessions/' . rawurlencode($sessionId) . '/status');
    }

    public function getDigiLockerUserProfile(string $sessionId): array
    {
        return $this->call('GET', '/kyc/digilocker/sessions/' . rawurlencode($sessionId) . '/user/profile');
    }

    public function downloadDigiLockerAadhaar(string $sessionId): array
    {
        $result = $this->call('GET', '/kyc/digilocker/sessions/' . rawurlencode($sessionId) . '/documents/aadhaar');
        if (!$result['success']) { return $this->errorResponse('Unable to retrieve Aadhaar document.', 503); }
        $files = data_get($result, 'data.data.files', []);
        if (!is_array($files)) { return $this->errorResponse('Invalid Aadhaar document response.', 502); }
        foreach ($files as $file) {
            if (!is_array($file) || data_get($file, 'metadata.issuer_id') !== 'in.gov.uidai' || data_get($file, 'metadata.ContentType') !== 'application/xml') { continue; }
            $url = $file['url'] ?? '';
            if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) { continue; }
            $parts = parse_url($url);
            $host = (string) config('services.kyc.digilocker_storage_host', 'in-co-sandbox-kyc-digilocker-storage.s3.ap-south-1.amazonaws.com');
            if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $host || (isset($parts['user']) || isset($parts['pass'])) || isset($parts['port']) || !str_contains(rawurldecode($parts['path'] ?? ''), '/sessions/' . $sessionId . '/documents/')) { continue; }
            try {
                // No API credentials on the presigned S3 request; no redirects.
                $response = Http::withoutRedirecting()->connectTimeout(8)->timeout(20)->get($url);
                if (!$response->successful()) { return $this->errorResponse('Unable to download Aadhaar document.', 503); }
                $xml = $response->body();
                if (strlen($xml) > 2 * 1024 * 1024 || preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml)) { return $this->errorResponse('Unsupported Aadhaar XML.', 422); }
                $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                if ($doc === false) { return $this->errorResponse('Invalid Aadhaar XML.', 422); }
                $uid = $doc->xpath('//*[local-name()="UidData"]');
                $poi = $doc->xpath('//*[local-name()="UidData"]/*[local-name()="Poi"]');
                if (count($uid ?: []) !== 1 || count($poi ?: []) !== 1) { return $this->errorResponse('Unsupported Aadhaar XML structure.', 422); }
                return ['success' => true, 'status' => 200, 'data' => ['aadhaar' => (string) $uid[0]['uid'], 'name' => (string) $poi[0]['name'], 'dob' => (string) $poi[0]['dob']]];
            } catch (\Throwable $e) {
                Log::warning('[KYC] Aadhaar retrieval failed', ['exception_type' => get_class($e)]);
                return $this->errorResponse('Aadhaar document retrieval unavailable.', 503);
            }
        }
        return $this->errorResponse('UIDAI Aadhaar XML unavailable.', 422);
    }

    // Existing public methods preserved for callers outside this registration flow.
    public function sendAadhaarOtp(string $aadhaarNumber): array
    {
        return $this->call('POST', '/kyc/aadhaar/okyc/otp', ['@entity' => 'in.co.sandbox.kyc.aadhaar.okyc.otp.request', 'aadhaar_number' => $aadhaarNumber, 'consent' => 'y', 'reason' => 'For KYC']);
    }

    public function verifyAadhaarOtp(string $referenceId, string $otp): array
    {
        return $this->call('POST', '/kyc/aadhaar/okyc/otp/verify', ['@entity' => 'in.co.sandbox.kyc.aadhaar.okyc.request', 'reference_id' => $referenceId, 'otp' => $otp]);
    }

    public function verifyPan(string $pan, string $nameAsPerPan, string $dateOfBirth): array
    {
        return $this->call('POST', '/kyc/pan/verify', ['@entity' => 'in.co.sandbox.kyc.pan_verification.request', 'pan' => strtoupper($pan), 'name_as_per_pan' => $nameAsPerPan, 'date_of_birth' => $dateOfBirth, 'consent' => 'Y', 'reason' => 'For onboarding distributors']);
    }

    public function checkPanAadhaarLink(string $pan, string $aadhaarNumber): array
    {
        return $this->call('POST', '/kyc/pan-aadhaar/status', ['@entity' => 'in.co.sandbox.kyc.pan_aadhaar.status', 'pan' => strtoupper($pan), 'aadhaar_number' => $aadhaarNumber, 'consent' => 'y', 'reason' => 'For onboarding distributors']);
    }

    public function verifyBankAccountPennyLess(string $ifsc, string $accountNumber): array
    {
        return $this->call('GET', '/bank/' . rawurlencode(strtoupper($ifsc)) . '/accounts/' . rawurlencode($accountNumber) . '/penniless-verify', [], '1.0');
    }
}
