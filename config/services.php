<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],
    'admin_url' => [
        'key' => env('ADMIN_URL', 'https://admin.indiekonnect.com/'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        'reservation_minutes' => max(1, (int) env('RAZORPAY_RESERVATION_MINUTES', 15)),
    ],

    'hdfc' => [
        'reservation_minutes' => (int) env('HDFC_RESERVATION_MINUTES', 15),
        'reconcile_enabled' => env('HDFC_RECONCILE_ENABLED', false),
        'customer_frontend_url' => env('CUSTOMER_FRONTEND_URL', 'https://indiekonnect.com/'),
        'distributor_frontend_url' => env('DISTRIBUTOR_FRONTEND_URL', 'https://indiekonnect.com/'),
        // Common frontend result URL
        'frontend_result_url' => env('HDFC_FRONTEND_RESULT_URL'),

        // Local payment-link TTL (minutes)
        'local_link_ttl_minutes' => (int) env('HDFC_LOCAL_LINK_TTL_MINUTES', 15),

        // Indiekonnect Enterprises (SG)
        'sg' => [
            'base_url' => env(
                'HDFC_BASE_URL',
                'https://smartgateway.hdfc.bank.in'
            ),
            'api_key' => env('HDFC_API_KEY'),
            'merchant_id' => env('HDFC_MERCHANT_ID'),
            'reseller_id' => env('HDFC_RESELLER_ID', ''),
            'payment_page_client_id' => env(
                'HDFC_PAYMENT_PAGE_CLIENT_ID',
                env('HDFC_MERCHANT_ID')
            ),
            'response_key' => env('HDFC_RESPONSE_KEY'),
            'card_encoding_key' => env('HDFC_CARD_ENCODING_KEY'),
            'environment' => env('HDFC_ENVIRONMENT', 'live'),
            'enable_logging' => env('HDFC_ENABLE_LOGGING', false),

            'return_url' => env('HDFC_SG_RETURN_URL'),
            'frontend_result_url' => env('HDFC_FRONTEND_RESULT_URL'),

            // --- merged ---
            'session_path' => env('HDFC_SESSION_PATH', '/session'),
            'cancel_enabled' => env('HDFC_SG_CANCEL_ENABLED', false),
            'new_after_closed_enabled' => env('HDFC_SG_NEW_AFTER_CLOSED_ENABLED', false),
            'webhook_username' => env('HDFC_SG_WEBHOOK_USERNAME'),
            'webhook_password' => env('HDFC_SG_WEBHOOK_PASSWORD'),
        ],

        // Indiekonnect Enterprises Pvt Ltd (IE)
        'ie' => [
            'base_url' => env(
                'HDFC_IE_BASE_URL',
                'https://smartgateway.hdfc.bank.in'
            ),
            'api_key' => env('HDFC_IE_API_KEY'),
            'merchant_id' => env('HDFC_IE_MERCHANT_ID'),
            'reseller_id' => env('HDFC_IE_RESELLER_ID', ''),
            'payment_page_client_id' => env(
                'HDFC_IE_PAYMENT_PAGE_CLIENT_ID',
                env('HDFC_IE_MERCHANT_ID')
            ),
            'response_key' => env('HDFC_IE_RESPONSE_KEY'),
            'card_encoding_key' => env('HDFC_IE_CARD_ENCODING_KEY'),
            'environment' => env('HDFC_IE_ENVIRONMENT', 'live'),
            'enable_logging' => env('HDFC_IE_ENABLE_LOGGING', false),

            'return_url' => env('HDFC_IE_RETURN_URL'),
            'frontend_result_url' => env('HDFC_FRONTEND_RESULT_URL', ""),

            // --- merged ---
            'session_path' => env('HDFC_IE_SESSION_PATH', '/session'),
            'cancel_enabled' => env('HDFC_IE_CANCEL_ENABLED', false),
            'new_after_closed_enabled' => env('HDFC_IE_NEW_AFTER_CLOSED_ENABLED', false),
            'webhook_username' => env('HDFC_IE_WEBHOOK_USERNAME'),
            'webhook_password' => env('HDFC_IE_WEBHOOK_PASSWORD'),
        ],
    ],

    'indiapost_node' => [
        'enabled' => env('INDIAPOST_NODE_ENABLED', false),
        'url' => env(
            'INDIAPOST_NODE_URL',
            'https://www.markupdesigns.net/bvc-api'
        ),
        'api_key' => env('INDIAPOST_NODE_API_KEY'),
    ],


    'axispg' => [
        'reservation_minutes' => max(1, (int) env('AXISPG_RESERVATION_MINUTES', 15)),
        'status_path' => env('AXISPG_STATUS_PATH', '/payment/v7/txn/status'),
        'reconcile_enabled' => (bool) env('AXISPG_RECONCILE_ENABLED', false),
        'client_id'              => env('AXISPG_CLIENT_ID'),
        'merchant_id'           => env('AXISPG_MERCHANT_ID'),
        'merchant_key'          => env('AXISPG_MERCHANT_KEY'),
        'base_url'              => env('AXISPG_BASE_URL'),
        'callback_url'          => env('AXISPG_CALLBACK_URL'),
        'freecharge_public_key' => env('AXIS_PG_FREECHARGE_PUBLIC_KEY'),
        'merchant_private_key'  => env('AXIS_PG_MERCHANT_PRIVATE_KEY'),
    ],

    'kyc' => [
        'base_url'    => env('KYC_BASE_URL', 'https://test-api.sandbox.co.in'),
        'api_key'     => env('KYC_API_KEY'),
        'api_secret'  => env('KYC_API_SECRET'),
        'api_version' => env('KYC_API_VERSION', '1.0.0'),
        'environment' => env('KYC_ENV', 'sandbox'),
        'digilocker_redirect_url' => env('KYC_DIGILOCKER_REDIRECT_URL'),
    ],

    // Company details for GSTIN and invoice generation
    'company' => [
        'gstin'          => env('COMPANY_GSTIN'),
        'name'           => env('COMPANY_NAME'),
        'address_line_1' => env('COMPANY_ADDRESS_LINE_1'),
        'address_line_2' => env('COMPANY_ADDRESS_LINE_2'),
        'city'           => env('COMPANY_CITY'),
        'pincode'        => env('COMPANY_PINCODE'),
        'state_code'     => env('COMPANY_STATE_CODE'),
    ],

    'twilio' => [
        'sid'   => env('TWILIO_ACCOUNT_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'from'  => env('TWILIO_5R'),
    ],

    'ignite' => [
        'base_url'          => env('IGNITE_BASE_URL', 'https://demo-ignite.techtegyit.com/partner/v1'),
        'api_key'           => env('IGNITE_API_KEY'),
        'timezone'          => env('IGNITE_TIMEZONE', 'Asia/Shanghai'),
        'local_currency'    => env('IGNITE_LOCAL_CURRENCY', 'INR'),
        'usd_to_inr_rate'   => env('IGNITE_USD_TO_INR_RATE', 83),
        'cv_split_ratio'    => env('IGNITE_CV_SPLIT_RATIO', 0.5),
        'node_suffix_002'   => env('IGNITE_NODE_SUFFIX_002', '-002'),
        'node_suffix_003'   => env('IGNITE_NODE_SUFFIX_003', '-003'),
    ],

    'eway_bill' => [
        'username' => env('EWB_USERNAME'),
        'password' => env('EWB_PASSWORD'),
        'gstin'    => env('EWB_GSTIN'),
    ],

    'india_post' => [
        'transporter_id' => env('INDIA_POST_TRANSFORMER_ID'),
    ],

    'airtel_sms' => [
        'base_url' => env('AIRTEL_SMS_BASE_URL', 'https://iqsms.airtel.in'),
        'customer_id' => env('AIRTEL_SMS_CUSTOMER_ID'),
        'username' => env('AIRTEL_SMS_USERNAME'),
        'password' => env('AIRTEL_SMS_PASSWORD'),
        'auth_scheme' => env('AIRTEL_SMS_AUTH_SCHEME', 'basic'),
        'auth_token' => env('AIRTEL_SMS_AUTH_TOKEN'),
        'source_address' => env('AIRTEL_SMS_SOURCE_ADDRESS'),
        'entity_id' => env('AIRTEL_SMS_ENTITY_ID'),
        'otp_template_id' => env('AIRTEL_SMS_OTP_TEMPLATE_ID'),
        'welcome_template_id' => env('AIRTEL_SMS_WELCOME_TEMPLATE_ID'),
        'message_type' => env('AIRTEL_SMS_MESSAGE_TYPE', 'TEXT'),
        'test_mode' => env('AIRTEL_SMS_TEST_MODE', false),
    ],

    'mailgun' => [
    'domain' => env('MAILGUN_DOMAIN'),
    'secret' => env('MAILGUN_SECRET'),
    'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    'scheme' => env('MAILGUN_SCHEME', 'https'),
    ],

];
