<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class RegistrationLogger
{
    private const ACTIONS = [
        'sendOtp' => 'CUSTOMER_SEND_OTP',
        'verifyOtp' => 'CUSTOMER_VERIFY_OTP',
        'completeCustomerRegistration' => 'CUSTOMER_REGISTRATION',

        'checkUserStatus' => 'CHECK_USER_STATUS',
        'getStepData' => 'GET_STEP_DATA',
        'sendVerificationOtp' => 'SEND_VERIFICATION_OTP',
        'resendOtp' => 'RESEND_OTP',
        'verifyPhoneOtp' => 'VERIFY_PHONE_OTP',
        'verifyEmailOtp' => 'VERIFY_EMAIL_OTP',

        'distributorStep1Personal' => 'STEP_1_PERSONAL',
        'checkDistributorAndGenerateSponsor' => 'GENERATE_SPONSOR',
        'verifySponsor' => 'VERIFY_SPONSOR',
        'verifyPlacementDistributor' => 'VERIFY_PLACEMENT',
        'distributorStep2Sponsor' => 'STEP_2_SPONSOR',
        'distributorStep3Aadhaar' => 'STEP_3_AADHAAR',
        'distributorStep4Pan' => 'STEP_4_PAN',
        'distributorStep5Bank' => 'STEP_5_BANK',
        'distributorStep6Location' => 'STEP_6_LOCATION',
        'distributorStep7Submit' => 'STEP_7_SUBMIT',
        'getDistributorProgress' => 'REGISTRATION_PROGRESS',
    ];

    /**
     * Safely write registration logs.
     */
    private function writeLog(
        string $level,
        string $event,
        array $context = []
    ): void {
        try {
            Log::channel('registration')->log(
                $level,
                $event,
                $context
            );
        } catch (\Throwable $e) {
            error_log(
                '[RegistrationLogger] Logging failed: ' .
                get_class($e)
            );
        }
    }

    /**
     * Hash personal identifiers securely.
     */
    private function hashIdentifier(?string $value): ?string
    {
        $key = config('app.key');

        if (empty($value) || empty($key)) {
            return null;
        }

        return hash_hmac('sha256', $value, $key);
    }

    public function handle(
        Request $request,
        Closure $next
    ): Response {

        $route = $request->route();

        $action = $route?->getActionMethod();

        /*
        |--------------------------------------------------------------------------
        | Only Registration APIs
        |--------------------------------------------------------------------------
        */

        if (
            $route?->getControllerClass() !==
                \App\Http\Controllers\API\AuthController::class ||
            !isset(self::ACTIONS[$action])
        ) {
            return $next($request);
        }

        $startedAt = microtime(true);

        $requestId = (string) Str::uuid();

        $request->attributes->set(
            'registration_request_id',
            $requestId
        );

        $step = self::ACTIONS[$action];

        /*
        |--------------------------------------------------------------------------
        | Secure User Identification
        |--------------------------------------------------------------------------
        */

        $phone = $request->input(
            'phone',
            $request->route('identifier')
        );

        $email = $request->input('email');

        // Some registration APIs accept email in the phone field.
        if (
            is_string($phone) &&
            filter_var($phone, FILTER_VALIDATE_EMAIL)
        ) {
            $email = $email ?: $phone;
            $phone = null;
        }

        $phone = is_string($phone)
            ? preg_replace('/\D/', '', $phone)
            : null;

        $email = is_string($email)
            ? strtolower(trim($email))
            : null;

        $context = [
            'request_id' => $requestId,
            'step' => $step,
            'action' => $action,
            'method' => $request->method(),
            'route' => $route->uri(),

            'phone_ref' => $this->hashIdentifier($phone),
            'email_ref' => $this->hashIdentifier($email),
        ];

        /*
        |--------------------------------------------------------------------------
        | Registration Request Started
        |--------------------------------------------------------------------------
        */

        $this->writeLog(
            'info',
            '[REGISTRATION][STARTED]',
            $context
        );

        try {

            $response = $next($request);

        } catch (\Throwable $e) {

            /*
            |--------------------------------------------------------------------------
            | Registration Exception
            |--------------------------------------------------------------------------
            */

            $this->writeLog(
                'error',
                '[REGISTRATION][EXCEPTION]',
                array_merge($context, [
                    'exception_type' => get_class($e),

                    'duration_ms' => round(
                        (microtime(true) - $startedAt) * 1000,
                        2
                    ),
                ])
            );

            throw $e;
        }

        /*
        |--------------------------------------------------------------------------
        | Process Registration Response
        |--------------------------------------------------------------------------
        */

        try {

            $httpStatus = $response->getStatusCode();

            $data = $response instanceof JsonResponse
                ? json_decode($response->getContent(), true)
                : [];

            $data = is_array($data) ? $data : [];

            $success = $httpStatus >= 200
                && $httpStatus < 300
                && !in_array(
                    $data['status'] ?? true,
                    [false, 0, '0', 'false'],
                    true
                );

            $context['http_status'] = $httpStatus;

            $context['success'] = $success;

            $context['duration_ms'] = round(
                (microtime(true) - $startedAt) * 1000,
                2
            );

            $context['user_id'] =
                data_get($data, 'user.id')
                ?? data_get($data, 'data.user_id')
                ?? data_get($data, 'user_id');

            $context['ba_id'] =
                data_get($data, 'user.distributor_id')
                ?? data_get($data, 'data.ba_id')
                ?? data_get($data, 'distributor_id');

            $context['registration_step'] =
                data_get($data, 'user.registration_step')
                ?? data_get($data, 'registration_step')
                ?? data_get($data, 'current_step');

            $context['registration_status'] =
                $data['registration_status'] ?? null;

            $context['is_registered'] =
                data_get($data, 'user.is_registered')
                ?? data_get($data, 'is_registered');

            $code = $data['code'] ?? null;

            $context['response_code'] =
                is_numeric($code) ? $code : null;

            /*
            |--------------------------------------------------------------------------
            | Validation Errors (Field Names Only)
            |--------------------------------------------------------------------------
            */

            if (
                isset($data['errors']) &&
                is_array($data['errors'])
            ) {
                $context['validation_fields'] =
                    array_keys($data['errors']);
            }

            /*
            |--------------------------------------------------------------------------
            | Registration Result
            |--------------------------------------------------------------------------
            */

            $context['result'] = $success
                ? 'SUCCESS'
                : 'FAILED';

            if ($success) {

                $this->writeLog(
                    'info',
                    '[REGISTRATION][SUCCESS]',
                    $context
                );

            } elseif ($httpStatus >= 500) {

                $this->writeLog(
                    'error',
                    '[REGISTRATION][FAILED]',
                    $context
                );

            } else {

                $this->writeLog(
                    'warning',
                    '[REGISTRATION][FAILED]',
                    $context
                );
            }

        } catch (\Throwable $e) {

            // Logging must not interrupt the API response.
            error_log(
                '[RegistrationLogger] Response logging failed: ' .
                get_class($e)
            );
        }

        $response->headers->set(
            'X-Request-ID',
            $requestId
        );

        return $response;
    }
}