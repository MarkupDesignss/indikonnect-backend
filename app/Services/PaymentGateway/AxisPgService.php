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
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer as JWSCompactSerializer;

class AxisPgService
{
    protected string $merchantId;
    protected string $merchantKey;
    protected string $baseUrl;
    protected string $callbackUrl;

    protected string $freechargePublicKey;
    protected string $merchantPrivateKey;

    public function __construct(array $config)
    {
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

    /**
     * Validate and decrypt encrypted response.
     */
    public function decryptResponse(array $response): array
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

        // Validate mandatory SHA-256 response signature.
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
