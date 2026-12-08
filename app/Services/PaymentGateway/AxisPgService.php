<?php

namespace App\Services\PaymentGateway;

use App\Models\Order;
use RuntimeException;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Encryption\Algorithm\ContentEncryption\A256GCM;
use Jose\Component\Encryption\Algorithm\KeyEncryption\RSAOAEP256;
use Jose\Component\Encryption\JWEBuilder;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\Encryption\Serializer\CompactSerializer as JWECompactSerializer;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer as JWSCompactSerializer;

class AxisPgService
{
    protected string $clientId;
    protected string $merchantId;
    protected string $merchantKey;
    protected string $baseUrl;
    protected string $callbackUrl;

    protected string $freechargePublicKey;
    protected string $merchantPrivateKey;

    public function __construct(array $config)
    {
        $this->clientId = (string) ($config['client_id'] ?? $config['merchant_id'] ?? '');
        $this->merchantId  = $config['merchant_id'];
        $this->merchantKey = $config['merchant_key'];
        $this->baseUrl     = rtrim($config['base_url'], '/');
        $this->callbackUrl = $config['callback_url'] ?? '';

        $this->freechargePublicKey = trim(str_replace(
            '\n',
            "\n",
            $config['freecharge_public_key'] ?? ''
        ));

        $this->merchantPrivateKey = trim(str_replace(
            '\n',
            "\n",
            $config['merchant_private_key'] ?? ''
        ));

        if (
            empty($this->freechargePublicKey) ||
            empty($this->merchantPrivateKey)
        ) {
            throw new RuntimeException(
                'Axis PG encryption keys are missing.'
            );
        }
    }

    /**
     * Process refund via Axis PG.
     *
     * @param  string $merchantTxnId  Order reference used at checkout
     * @param  float  $amount         Refund amount (in INR, not paise)
     * @param  string $reason         Refund reason / notes
     * @return array{success:bool,refund_id:string,status:string,amount:float,raw:array}
     */


    public function refundPayment(
        string $merchantTxnId,
        float $amount,
        string $reason = ''
    ): array {
        try {
            // Validate refund amount
            if ($amount < 1) {
                throw new \RuntimeException(
                    'Axis PG refund amount must be at least INR 1.'
                );
            }

            if (empty($merchantTxnId)) {
                throw new \RuntimeException(
                    'Original Axis PG transaction reference ID is required.'
                );
            }

            if (empty($this->clientId)) {
                throw new \RuntimeException(
                    'Axis PG client ID is missing.'
                );
            }

            if (empty($this->merchantId)) {
                throw new \RuntimeException(
                    'Axis PG merchant ID is missing.'
                );
            }

            if (!str_starts_with($this->baseUrl, 'https://')) {
                throw new \RuntimeException(
                    'Axis PG base URL must use HTTPS.'
                );
            }

            // Generate unique refund transaction ID
            $merchantRefundTxnId = $merchantTxnId
                . '-R-'
                . now()->format('YmdHisv')
                . '-'
                . bin2hex(random_bytes(3));

            // Refund payload
            $payload = [
                'merchantId'          => $this->merchantId,
                'merchantRefundTxnId' => $merchantRefundTxnId,
                'txnReferenceId'      => $merchantTxnId,
                'refundType'          => 'OFFLINE',
                'refundAmount'        => (float) $amount,
                'currency'            => 'INR',
            ];

            // Generate signature using existing shared logic
            $payload['signature'] = $this->generateSignature($payload);

            if (empty($payload['signature'])) {
                throw new \RuntimeException(
                    'Axis PG refund signature generation failed.'
                );
            }

            // Encrypt refund payload
            $encryptedRequest = $this->createEncryptedRequest($payload);

            /*
         * Expected outer request:
         *
         * {
         *     "clientId": "...",
         *     "encData": "..."
         * }
         */

            if (is_string($encryptedRequest)) {
                $encryptedRequest = [
                    'clientId' => $this->clientId,
                    'encData'  => $encryptedRequest,
                ];
            } elseif (is_array($encryptedRequest)) {
                $encryptedRequest['clientId'] = $this->clientId;
            }

            if (
                !is_array($encryptedRequest) ||
                empty($encryptedRequest['clientId']) ||
                empty($encryptedRequest['encData'])
            ) {
                throw new \RuntimeException(
                    'Invalid Axis PG encrypted refund request.'
                );
            }

            // Refund API endpoint
            $url = rtrim($this->baseUrl, '/')
                . '/payment/v3/refund';

            if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
                throw new \RuntimeException(
                    'Axis PG refund endpoint must use HTTPS.'
                );
            }

            Log::info('Axis PG refund request initiated', [
                'merchant_txn_id'        => $merchantTxnId,
                'merchant_refund_txn_id' => $merchantRefundTxnId,
                'amount'                 => $amount,
                'endpoint'               => $url,
                'client_id_present'      => true,
                'encrypted_data_present' => true,
                'signature_present'     => true,
            ]);

            // Send refund request
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ])
                ->timeout(30)
                ->post($url, $encryptedRequest);

            // Log HTTP response information
            Log::info('Axis PG refund HTTP response', [
                'merchant_txn_id' => $merchantTxnId,
                'status'          => $response->status(),
                'content_type'    => $response->header('Content-Type'),
                'server'          => $response->header('Server'),
                'successful'      => $response->successful(),
            ]);

            // Handle HTTP errors
            if (!$response->successful()) {

                $responseBody = $response->body();

                Log::error('Axis PG refund HTTP error', [
                    'merchant_txn_id'        => $merchantTxnId,
                    'merchant_refund_txn_id' => $merchantRefundTxnId,
                    'status'                 => $response->status(),
                    'content_type'           => $response->header('Content-Type'),
                    'server'                 => $response->header('Server'),
                    'reference'              => $response->header('Reference'),
                    'body'                   => substr($responseBody, 0, 3000),
                ]);

                if ($response->status() === 403) {
                    throw new \RuntimeException(
                        'Axis PG refund API returned HTTP 403 Access Denied. '
                            . 'Please verify refund API activation, merchant permissions '
                            . 'and server IP whitelisting with Freecharge.'
                    );
                }

                throw new \RuntimeException(
                    'Axis PG refund HTTP error: '
                        . $response->status()
                        . ' - '
                        . substr($responseBody, 0, 1000)
                );
            }

            // Decode gateway response
            $responseData = $response->json();

            if (
                !is_array($responseData) ||
                empty($responseData['encData'])
            ) {
                Log::error('Axis PG invalid refund response', [
                    'merchant_txn_id' => $merchantTxnId,
                    'status'          => $response->status(),
                    'body'            => substr($response->body(), 0, 2000),
                ]);

                throw new \RuntimeException(
                    'Invalid Axis PG encrypted refund response.'
                );
            }

            // Decrypt and verify gateway response
            $decrypted = $this->decryptResponse($responseData);

            if (!is_array($decrypted)) {
                throw new \RuntimeException(
                    'Unable to decrypt Axis PG refund response.'
                );
            }

            $statusCode = $decrypted['statusCode'] ?? null;

            $statusMessage = strtoupper(
                trim((string) ($decrypted['statusMessage'] ?? ''))
            );

            $data = $decrypted['data'] ?? [];

            if (!is_array($data)) {
                $data = [];
            }

            // Normalize gateway response status
            $normalizedStatus = match ($statusMessage) {
                'SUCCESS',
                'SUCCESSFUL',
                'PROCESSED',
                'COMPLETED' => 'processed',

                'PENDING',
                'PROCESSING',
                'INITIATED' => 'processing',

                'FAILED',
                'FAILURE',
                'DECLINED',
                'REJECTED' => 'failed',

                default => 'processing',
            };

            // Refund transaction reference
            $refundId = $data['txnReferenceId'] ?? null;

            Log::info('Axis PG refund response received', [
                'merchant_txn_id'        => $merchantTxnId,
                'merchant_refund_txn_id' => $merchantRefundTxnId,
                'refund_id'              => $refundId,
                'status_code'            => $statusCode,
                'status_message'         => $statusMessage,
                'normalized_status'      => $normalizedStatus,
            ]);

            if ($normalizedStatus === 'failed') {
                throw new \RuntimeException(
                    'Axis PG refund failed: '
                        . $statusMessage
                );
            }

            if (empty($refundId)) {
                Log::warning('Axis PG refund reference missing', [
                    'merchant_txn_id'        => $merchantTxnId,
                    'merchant_refund_txn_id' => $merchantRefundTxnId,
                    'status_code'            => $statusCode,
                    'status_message'         => $statusMessage,
                ]);

                throw new \RuntimeException(
                    'Axis PG refund response does not contain refund transaction reference.'
                );
            }

            return [
                'success'                => true,
                'refund_id'              => (string) $refundId,
                'merchant_refund_txn_id' => $merchantRefundTxnId,
                'payment_id'             => $merchantTxnId,
                'status'                 => $normalizedStatus,
                'amount'                 => (float) (
                    $data['refundAmount'] ?? $amount
                ),
                'raw'                    => $decrypted,
            ];
        } catch (\Throwable $e) {

            Log::error('Axis PG refund processing failed', [
                'merchant_txn_id' => $merchantTxnId,
                'amount'          => $amount,
                'error'           => $e->getMessage(),
            ]);

            throw new \RuntimeException(
                'Axis PG refund failed: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }



    /**
     * Generate SHA-256 signature.
     */
    public function generateSignature(array $payload): string
    {
        unset($payload['signature']);

        ksort($payload);

        $concatenated = '';

        foreach ($payload as $value) {

            if ($value === null || $value === '') {
                continue;
            }

            if (is_array($value)) {

                $value = json_encode(
                    $value,
                    JSON_UNESCAPED_SLASHES |
                        JSON_UNESCAPED_UNICODE |
                        JSON_THROW_ON_ERROR
                );
            } elseif (is_bool($value)) {

                $value = $value ? 'true' : 'false';
            } elseif (is_float($value)) {

                $value = json_encode(
                    $value,
                    JSON_PRESERVE_ZERO_FRACTION |
                        JSON_THROW_ON_ERROR
                );
            }

            $concatenated .= (string) $value;
        }

        $concatenated .= $this->merchantKey;

        return hash('sha256', $concatenated);
    }

    /**
     * Encrypt payload using JWE and sign using JWS.
     *
     * JWT Framework: 4.2.8
     * JWE: RSA-OAEP-256 + A256GCM
     * JWS: RS256
     */
    public function encryptPayload(array $payload): string
    {
        $jsonPayload = json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES |
                JSON_UNESCAPED_UNICODE |
                JSON_PRESERVE_ZERO_FRACTION |
                JSON_THROW_ON_ERROR
        );

        $publicKey = JWKFactory::createFromKey(
            $this->freechargePublicKey
        );

        $privateKey = JWKFactory::createFromKey(
            $this->merchantPrivateKey
        );

        // JWT Framework 4.2.8 requires a single
        // AlgorithmManager containing both algorithms.
        $algorithmManager = new AlgorithmManager([
            new RSAOAEP256(),
            new A256GCM(),
        ]);

        $jweBuilder = new JWEBuilder($algorithmManager);

        // Step 1: Encrypt JSON using Freecharge public key.
        $jwe = $jweBuilder
            ->create()
            ->withPayload($jsonPayload)
            ->withSharedProtectedHeader([
                'alg' => 'RSA-OAEP-256',
                'enc' => 'A256GCM',
                'cty' => 'JWT',
            ])
            ->addRecipient($publicKey)
            ->build();

        // Step 2: Serialize JWE.
        $jweToken = (new JWECompactSerializer())
            ->serialize($jwe, 0);

        // Step 3: Sign JWE using merchant private key.
        $jwsBuilder = new JWSBuilder(
            new AlgorithmManager([
                new RS256(),
            ])
        );

        $jws = $jwsBuilder
            ->create()
            ->withPayload($jweToken)
            ->addSignature($privateKey, [
                'alg' => 'RS256',
            ])
            ->build();

        // Step 4: Return compact JWS token.
        return (new JWSCompactSerializer())
            ->serialize($jws, 0);
    }

    /**
     * Verify JWS and decrypt JWE response.
     */
    public function decryptPayload(string $encData): array
    {
        $publicKey = JWKFactory::createFromKey(
            $this->freechargePublicKey
        );

        $privateKey = JWKFactory::createFromKey(
            $this->merchantPrivateKey
        );

        // Step 1: Deserialize JWS.
        $jws = (new JWSCompactSerializer())
            ->unserialize($encData);

        // Step 2: Verify Freecharge signature.
        $jwsVerifier = new JWSVerifier(
            new AlgorithmManager([
                new RS256(),
            ])
        );

        if (!$jwsVerifier->verifyWithKey(
            $jws,
            $publicKey,
            0
        )) {
            throw new RuntimeException(
                'Invalid Axis PG JWS signature.'
            );
        }

        // Step 3: Extract encrypted JWE.
        $jweToken = $jws->getPayload();

        if (empty($jweToken)) {
            throw new RuntimeException(
                'Axis PG JWE payload is missing.'
            );
        }

        $jwe = (new JWECompactSerializer())
            ->unserialize($jweToken);

        // JWT Framework 4.2.8 requires a single manager.
        $algorithmManager = new AlgorithmManager([
            new RSAOAEP256(),
            new A256GCM(),
        ]);

        $jweDecrypter = new JWEDecrypter($algorithmManager);

        // Step 4: Decrypt using merchant private key.
        if (!$jweDecrypter->decryptUsingKey(
            $jwe,
            $privateKey,
            0
        )) {
            throw new RuntimeException(
                'Axis PG response decryption failed.'
            );
        }

        $decryptedPayload = $jwe->getPayload();

        if ($decryptedPayload === null) {
            throw new RuntimeException(
                'Axis PG decrypted payload is empty.'
            );
        }

        // Step 5: Convert decrypted JSON to array.
        $payload = json_decode(
            $decryptedPayload,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($payload)) {
            throw new RuntimeException(
                'Invalid Axis PG response payload.'
            );
        }

        return $payload;
    }

    /**
     * Generate encrypted request.
     *
     * Common method for checkout, status and refund.
     */
    public function createEncryptedRequest(array $payload): array
    {
        $payload['signature'] = $this->generateSignature($payload);

        return [
            'clientId' => $this->merchantId,
            'encData'  => $this->encryptPayload($payload),
        ];
    }

    /**
     * Create dynamic encrypted checkout payload.
     */
    public function createCheckoutPayload(Order $order): array
    {
        $payload = [
            'merchantId'        => $this->merchantId,
            'callbackUrl'       => $this->callbackUrl,
            'merchantTxnId'     => $order->order_reference,
            'merchantTxnAmount' => (float) $order->total_payable,
            'currency'          => 'INR',
            'timestamp'         => now()->getTimestampMs(),
            'customerId'        => (string) $order->user_id,
            'customerName'      => $order->user->full_name ?? 'Unknown',
            'customerEmailId'   => $order->user->email ?? '',
            'customerMobileNo'  => preg_replace(
                '/^\+91/',
                '',
                $order->user->phone ?? ''
            ),
            'merchantOrderId'   => (string) $order->id,
        ];

        return $this->createEncryptedRequest($payload);
    }

    /** Read-only transaction status; never initiates a payment or a refund. */
    public function fetchTransactionStatus(string $reference): array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,30}$/D', $reference)) {
            throw new RuntimeException('Invalid Axis merchant transaction reference.');
        }
        $path = (string) config('services.axispg.status_path', '/payment/v7/txn/status');
        if (!preg_match('~^/payment/v[0-9]+/txn/status$~D', $path)
            || parse_url($this->baseUrl, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Invalid Axis status endpoint.');
        }
        $response = Http::acceptJson()->asJson()->connectTimeout(5)->timeout(12)
            ->withOptions(['allow_redirects' => false])
            ->post($this->baseUrl . $path, $this->createEncryptedRequest([
                'merchantId' => $this->merchantId,
                'merchantTxnId' => $reference,
            ]));
        if (!$response->successful() || !is_array($response->json())) {
            throw new RuntimeException('Axis status HTTP ' . $response->status());
        }
        return $this->decryptResponse($response->json(), false);
    }

    /**
     * Validate and decrypt encrypted response.
     */
    public function decryptResponse(array $response, bool $requireChecksum = true): array
    {
        if (($response['clientId'] ?? '') !== $this->merchantId) {
            throw new RuntimeException(
                'Invalid Axis PG client ID.'
            );
        }

        if (
            empty($response['encData']) ||
            !is_string($response['encData'])
        ) {
            throw new RuntimeException(
                'Axis PG encrypted response is missing.'
            );
        }

        $payload = $this->decryptPayload(
            $response['encData']
        );

        // The documented status response may omit an inner checksum.
        // JWS verification above remains mandatory; if a checksum is supplied, verify it.
        if (!$requireChecksum && !array_key_exists('signature', $payload)) {
            return $payload;
        }

        // Validate SHA-256 response signature.
        if (
            !isset($payload['signature']) ||
            !is_string($payload['signature']) ||  
            $payload['signature'] === ''
        ) {
            throw new RuntimeException(
                'Axis PG response signature is missing.'
            );
        }

        if (!hash_equals(
            $this->generateSignature($payload),
            $payload['signature']
        )) {
            throw new RuntimeException(
                'Invalid Axis PG response signature.'
            );
        }

        return $payload;
    }
}