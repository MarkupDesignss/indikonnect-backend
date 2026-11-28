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

        foreach ($payload as $key => $value) {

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

        // Generate JWE using Freecharge public key.
        $jweBuilder = new JWEBuilder(
            new AlgorithmManager([
                new RSAOAEP256(),
            ]),
            new AlgorithmManager([
                new A256GCM(),
            ])
        );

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

        $jweToken = (new JWECompactSerializer())
            ->serialize($jwe, 0);

        // Generate JWS using merchant private key.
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

        // Verify Freecharge JWS signature.
        $jws = (new JWSCompactSerializer())
            ->unserialize($encData);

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

        $jweToken = $jws->getPayload();

        if (empty($jweToken)) {
            throw new RuntimeException(
                'Axis PG JWE payload is missing.'
            );
        }

        // Decrypt JWE using merchant private key.
        $jwe = (new JWECompactSerializer())
            ->unserialize($jweToken);

        $jweDecrypter = new JWEDecrypter(
            new AlgorithmManager([
                new RSAOAEP256(),
            ]),
            new AlgorithmManager([
                new A256GCM(),
            ])
        );

        if (!$jweDecrypter->decryptUsingKey(
            $jwe,
            $privateKey,
            0
        )) {
            throw new RuntimeException(
                'Axis PG response decryption failed.'
            );
        }

        $payload = json_decode(
            $jwe->getPayload(),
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

        if (array_key_exists('signature', $payload)) {

            if (!hash_equals(
                $this->generateSignature($payload),
                (string) $payload['signature']
            )) {
                throw new RuntimeException(
                    'Invalid Axis PG response signature.'
                );
            }
        }

        return $payload;
    }
}
