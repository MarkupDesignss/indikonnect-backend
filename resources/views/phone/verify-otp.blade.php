
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="#141414">

    <title>Verify OTP | IndieKonnect</title>

    <style>

        /* ========================================
           INDIEKONNECT DESIGN SYSTEM
        ======================================== */

        :root {
            --primary: #141414;
            --primary-hover: #303030;
            --brand-yellow: #FFC928;
            --yellow-light: #FFF8E5;
            --yellow-border: #F0DFAB;

            --white: #FFFFFF;
            --background: #F5F5F5;
            --surface: #F8F8F8;

            --text-primary: #171717;
            --text-secondary: #666666;
            --text-muted: #757575;

            --border: #E5E5E5;
            --border-dark: #D4D4D4;

            --danger: #B91C1C;
            --danger-light: #FEF2F2;

            --radius-sm: 8px;
            --radius-md: 12px;
            --radius-lg: 20px;

            --shadow: 0 12px 45px rgba(0, 0, 0, 0.06);
        }

        * {
            box-sizing: border-box;
        }

        html {
            color-scheme: light;
        }

        body {
            margin: 0;
            min-height: 100vh;
            min-height: 100dvh;

            background: var(--background);
            color: var(--text-primary);

            font-family: Arial, Helvetica, sans-serif;
            font-size: 14px;
            line-height: 1.6;

            display: flex;
            flex-direction: column;

            -webkit-font-smoothing: antialiased;
        }

        button,
        input {
            font: inherit;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        a,
        button,
        input {
            -webkit-tap-highlight-color: transparent;
        }

        a:focus-visible,
        button:focus-visible {
            outline: 3px solid #BD9200;
            outline-offset: 4px;
        }

        [hidden] {
            display: none !important;
        }

        .icon {
            width: 20px;
            height: 20px;
            flex-shrink: 0;

            fill: none;
            stroke: currentColor;
            stroke-width: 1.7;
            stroke-linecap: round;
            stroke-linejoin: round;
        }


        /* ========================================
           WEBSITE HEADER
        ======================================== */

        .site-header {
            background: var(--white);
            border-bottom: 1px solid var(--border);
        }

        .header-container {
            max-width: 1200px;
            min-height: 82px;
            margin: 0 auto;
            padding: 12px 32px;

            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 18px;
        }

        .brand-logo {
            display: block;
            width: 58px;
            max-height: 62px;
            object-fit: contain;
        }

        .brand-tagline {
            padding-left: 18px;
            border-left: 1px solid var(--border-dark);

            color: var(--text-secondary);
            font-size: 9px;
            line-height: 16px;
            letter-spacing: 2.4px;
            text-transform: uppercase;
        }

        .secure-portal {
            display: flex;
            align-items: center;
            gap: 8px;

            color: var(--text-secondary);
            font-size: 12px;
            font-weight: 600;
        }

        .secure-portal .icon {
            width: 17px;
            height: 17px;
        }


        /* ========================================
           PAGE LAYOUT
        ======================================== */

        .page-container {
            width: 100%;
            max-width: 620px;
            margin: 0 auto;
            padding: 44px 20px 24px;
            flex: 1;
        }

        .page-context {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 8px;

            margin-bottom: 20px;

            font-size: 12px;
            color: var(--text-secondary);
        }

        .page-context strong {
            color: var(--text-primary);
        }

        .card {
            overflow: hidden;

            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow);

            animation: card-enter 0.4s ease-out;
        }

        @keyframes card-enter {
            from {
                opacity: 0;
                transform: translateY(12px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .brand-accent {
            height: 5px;
            background: var(--brand-yellow);
        }


        /* ========================================
           PREMIUM HERO SECTION
        ======================================== */

        .hero {
            position: relative;
            overflow: hidden;

            padding: 32px;

            background: var(--primary);
            color: var(--white);
        }

        .hero::before {
            content: "";
            position: absolute;

            width: 260px;
            height: 260px;

            top: -135px;
            right: -140px;

            border: 35px solid rgba(255, 201, 40, 0.06);
            border-radius: 50%;

            pointer-events: none;
        }

        .hero-top {
            position: relative;

            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;

            margin-bottom: 24px;
        }

        .hero-icon {
            display: flex;
            align-items: center;
            justify-content: center;

            width: 54px;
            height: 54px;

            background: var(--brand-yellow);
            color: var(--primary);
            border-radius: var(--radius-md);
        }

        .hero-icon .icon {
            width: 29px;
            height: 29px;
        }

        .step-badge {
            padding: 8px 12px;

            background: rgba(255, 201, 40, 0.09);
            border: 1px solid rgba(255, 201, 40, 0.25);
            border-radius: 6px;

            color: var(--brand-yellow);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.8px;
        }

        .eyebrow {
            position: relative;

            margin: 0 0 10px;

            color: var(--brand-yellow);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 2.2px;
            text-transform: uppercase;
        }

        .hero h1 {
            position: relative;

            margin: 0;

            font-size: 34px;
            line-height: 1.25;
            font-weight: 700;
            letter-spacing: -1px;
        }

        .hero-description {
            position: relative;

            max-width: 440px;
            margin: 14px 0 0;

            color: #C5C5C5;
            font-size: 14px;
            line-height: 1.7;
        }


        /* ========================================
           VERIFICATION PROGRESS
        ======================================== */

        .progress-container {
            position: relative;
            margin-top: 28px;
        }

        .progress-track {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 7px;
        }

        .progress-segment {
            height: 4px;
            border-radius: 10px;
            background: var(--brand-yellow);
        }

        .progress-labels {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;

            margin-top: 10px;

            color: var(--brand-yellow);
            font-size: 11px;
        }

        .completed-step {
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .completed-step .icon {
            width: 14px;
            height: 14px;
        }

        .active-step {
            font-weight: 700;
        }


        /* ========================================
           MAIN CONTENT
        ======================================== */

        .card-body {
            padding: 32px;
        }

        .section-heading {
            margin-bottom: 24px;
        }

        .section-heading h2 {
            margin: 0 0 8px;

            color: var(--text-primary);
            font-size: 23px;
            font-weight: 700;
            letter-spacing: -0.5px;
        }

        .section-heading p {
            margin: 0;

            color: var(--text-secondary);
            font-size: 13px;
            line-height: 1.8;
        }


        /* ========================================
           PHONE NUMBER INFORMATION
        ======================================== */

        .phone-card {
            display: flex;
            align-items: center;
            gap: 13px;

            padding: 16px;
            margin-bottom: 28px;

            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
        }

        .phone-card-icon {
            display: flex;
            align-items: center;
            justify-content: center;

            width: 44px;
            height: 44px;
            flex-shrink: 0;

            background: #EEEEEE;
            color: var(--primary);
            border-radius: 10px;
        }

        .phone-information {
            flex: 1;
            min-width: 0;
        }

        .phone-information span {
            display: block;

            margin-bottom: 3px;

            color: var(--text-secondary);
            font-size: 11px;
        }

        .phone-information strong {
            display: block;

            color: var(--text-primary);
            font-size: 16px;
            font-weight: 700;

            overflow-wrap: anywhere;
        }

        .change-number {
            flex-shrink: 0;

            color: var(--primary);
            font-size: 12px;
            font-weight: 700;

            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .change-number:hover {
            color: #806000;
        }


        /* ========================================
           SERVER VALIDATION ERRORS
        ======================================== */

        .error-box {
            display: flex;
            align-items: flex-start;
            gap: 11px;

            margin-bottom: 24px;
            padding: 15px;

            background: var(--danger-light);
            border: 1px solid #FECACA;
            border-radius: var(--radius-sm);

            color: var(--danger);
        }

        .error-box strong {
            display: block;
            margin-bottom: 4px;
            font-size: 13px;
        }

        .error-box p {
            margin: 0;
            font-size: 12px;
            overflow-wrap: anywhere;
        }


        /* ========================================
           OTP INPUT
        ======================================== */

        .form-label {
            display: block;
            margin-bottom: 12px;

            color: var(--text-primary);
            font-size: 13px;
            font-weight: 700;
        }

        .required {
            color: var(--danger);
        }

        /*
         * Single accessible OTP input.
         * Six visual boxes are synchronized
         * with the actual input using JavaScript.
         */

        .otp-control {
            position: relative;
        }

        .otp-input {
            display: block;

            width: 100%;
            height: 62px;

            padding: 12px 16px;

            border: 1px solid var(--border-dark);
            border-radius: var(--radius-sm);
            background: var(--white);
            color: var(--primary);

            font-size: 25px;
            font-weight: 700;
            letter-spacing: 12px;
            text-align: center;

            outline: none;
        }

        .otp-input:focus {
            border-color: #BD9200;
            box-shadow: 0 0 0 4px rgba(255, 201, 40, 0.2);
        }

        /*
         * Enhanced six-box interface is enabled
         * only when JavaScript is available.
         */

        .otp-boxes {
            display: none;
        }

        .otp-control.enhanced .otp-boxes {
            display: grid;
            grid-template-columns: repeat(6, minmax(0, 1fr));
            gap: 10px;

            pointer-events: none;
        }

        .otp-control.enhanced .otp-input {
            position: absolute;
            inset: 0;
            z-index: 2;

            width: 100%;
            height: 100%;

            opacity: 0;
            cursor: text;
        }

        .otp-box {
            position: relative;

            display: flex;
            align-items: center;
            justify-content: center;

            min-width: 0;
            height: 62px;

            background: var(--white);
            border: 1px solid var(--border-dark);
            border-radius: 10px;

            color: var(--primary);
            font-size: 27px;
            font-weight: 700;

            transition:
                background 0.2s ease,
                border-color 0.2s ease,
                box-shadow 0.2s ease;
        }

        .otp-box:empty::before {
            content: "";
            width: 12px;
            height: 2px;
            background: #C5C5C5;
            border-radius: 3px;
        }

        .otp-box.filled {
            background: #FFFCF0;
            border-color: #E0BB45;
        }

        .otp-control:focus-within .otp-box.active {
            border: 2px solid #BD9200;
            background: #FFFDF5;

            box-shadow:
                0 0 0 3px rgba(255, 201, 40, 0.15);
        }

        .otp-control:focus-within .otp-box.active:empty::before {
            width: 2px;
            height: 25px;

            background: var(--primary);

            animation: caret-blink 1s step-end infinite;
        }

        @keyframes caret-blink {
            50% {
                opacity: 0;
            }
        }

        .otp-control.is-invalid .otp-input,
        .otp-control.is-invalid .otp-box {
            border-color: var(--danger);
        }

        .otp-control.is-invalid .otp-box {
            background: #FFF8F8;
        }

        .field-helper {
            margin: 12px 0 0;

            color: var(--text-muted);
            font-size: 12px;
            line-height: 1.7;
        }

        .field-error {
            margin: 10px 0 0;

            color: var(--danger);
            font-size: 12px;
            font-weight: 600;
        }


        /* ========================================
           OTP COMPLETION INDICATOR
        ======================================== */

        .otp-completion {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;

            margin-top: 12px;
        }

        .digit-count {
            color: var(--text-muted);
            font-size: 11px;
        }

        .complete-message {
            display: flex;
            align-items: center;
            gap: 5px;

            color: #16803C;
            font-size: 11px;
            font-weight: 700;
        }

        .complete-message .icon {
            width: 14px;
            height: 14px;
        }


        /* ========================================
           PRIMARY BUTTON
        ======================================== */

        .button-primary {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;

            width: 100%;
            min-height: 55px;

            margin-top: 28px;
            padding: 15px 18px;

            background: var(--primary);
            border: 1px solid var(--primary);
            border-radius: var(--radius-sm);

            color: var(--white);
            font-size: 14px;
            font-weight: 700;
            line-height: 1.5;

            cursor: pointer;

            transition:
                background 0.2s ease,
                box-shadow 0.2s ease,
                transform 0.2s ease;
        }

        .button-primary:hover:not(:disabled) {
            background: var(--primary-hover);

            box-shadow:
                0 6px 18px rgba(0, 0, 0, 0.12);
        }

        .button-primary:active:not(:disabled) {
            transform: translateY(1px);
        }

        .button-primary:disabled {
            background: #666666;
            border-color: #666666;
            cursor: not-allowed;
        }

        .button-primary .icon {
            color: var(--brand-yellow);
        }

        .button-arrow {
            transition: transform 0.2s ease;
        }

        .button-primary:hover:not(:disabled) .button-arrow {
            transform: translateX(4px);
        }


        /* ========================================
           LOADING SPINNER
        ======================================== */

        .spinner {
            display: inline-block;

            width: 18px;
            height: 18px;

            border: 2px solid rgba(255, 255, 255, 0.3);
            border-top-color: var(--brand-yellow);
            border-radius: 50%;

            animation: spin 0.7s linear infinite;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }


        /* ========================================
           BACK NAVIGATION
        ======================================== */

        .back-navigation {
            margin-top: 20px;
            text-align: center;
        }

        .back-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;

            color: var(--text-secondary);
            font-size: 13px;
            font-weight: 600;
        }

        .back-link .icon {
            width: 17px;
            height: 17px;

            transition: transform 0.2s ease;
        }

        .back-link:hover {
            color: var(--primary);
            text-decoration: underline;
        }

        .back-link:hover .icon {
            transform: translateX(-3px);
        }


        /* ========================================
           SECURITY NOTICE
        ======================================== */

        .security-section {
            margin-top: 28px;
            padding-top: 26px;

            border-top: 1px solid var(--border);
        }

        .security-notice {
            display: flex;
            align-items: flex-start;
            gap: 12px;

            padding: 17px;

            background: var(--yellow-light);
            border: 1px solid var(--yellow-border);
            border-radius: var(--radius-md);
        }

        .security-icon {
            display: flex;
            align-items: center;
            justify-content: center;

            width: 38px;
            height: 38px;
            flex-shrink: 0;

            background: #FFE7A0;
            color: #765600;
            border-radius: var(--radius-sm);
        }

        .security-content strong {
            display: block;
            margin-bottom: 5px;

            color: #594409;
            font-size: 13px;
        }

        .security-content p {
            margin: 0;

            color: #786838;
            font-size: 12px;
            line-height: 1.75;
        }

        .privacy-caption {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 7px;

            margin: 22px 0 0;

            color: var(--text-secondary);
            font-size: 11px;
            text-align: center;
        }

        .privacy-caption .icon {
            width: 14px;
            height: 14px;
        }


        /* ========================================
           FOOTER
        ======================================== */

        .card-footer {
            padding: 22px 24px;

            background: var(--surface);
            border-top: 1px solid var(--border);

            text-align: center;
        }

        .footer-tagline {
            margin: 0 0 9px;

            color: var(--text-primary);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.8px;
        }

        .footer-link {
            color: var(--text-secondary);
            font-size: 12px;
        }

        .footer-link:hover {
            color: var(--primary);
            text-decoration: underline;
        }

        .site-footer {
            padding: 24px 16px;
            text-align: center;
        }

        .copyright {
            margin: 0;

            color: var(--text-muted);
            font-size: 11px;
        }


        /* ========================================
           MOBILE RESPONSIVE
        ======================================== */

        @media (max-width: 600px) {

            .header-container {
                min-height: 72px;
                padding: 12px 18px;
            }

            .brand {
                gap: 12px;
            }

            .brand-logo {
                width: 48px;
                max-height: 52px;
            }

            .brand-tagline {
                padding-left: 12px;

                font-size: 8px;
                line-height: 13px;
                letter-spacing: 1.5px;
            }

            .secure-portal {
                font-size: 10px;
                gap: 5px;
            }

            .page-container {
                padding: 28px 14px 16px;
            }

            .card {
                border-radius: 16px;
            }

            .hero {
                padding: 24px 22px;
            }

            .hero h1 {
                font-size: 28px;
                letter-spacing: -0.7px;
            }

            .hero-description {
                font-size: 13px;
            }

            .hero-icon {
                width: 46px;
                height: 46px;
            }

            .hero-icon .icon {
                width: 24px;
                height: 24px;
            }

            .progress-labels {
                font-size: 10px;
            }

            .card-body {
                padding: 24px 20px;
            }

            .section-heading h2 {
                font-size: 21px;
            }

            .phone-card {
                padding: 13px;
                gap: 10px;
            }

            .phone-card-icon {
                width: 38px;
                height: 38px;
            }

            .phone-information strong {
                font-size: 14px;
            }

            .phone-information span {
                font-size: 10px;
            }

            .otp-control.enhanced .otp-boxes {
                gap: 7px;
            }

            .otp-box {
                height: 54px;
                font-size: 23px;
                border-radius: 8px;
            }

            .otp-input {
                font-size: 23px;
                letter-spacing: 8px;
            }

            .button-primary {
                padding: 15px 12px;
                font-size: 13px;
            }

            .security-notice {
                padding: 14px;
                gap: 10px;
            }

        }

        @media (max-width: 360px) {

            .secure-portal span {
                display: none;
            }

            .hero h1 {
                font-size: 25px;
            }

            .card-body {
                padding: 20px 16px;
            }

            .otp-control.enhanced .otp-boxes {
                gap: 5px;
            }

            .otp-box {
                height: 48px;
                font-size: 20px;
            }

            .phone-card {
                flex-wrap: wrap;
            }

            .button-primary {
                font-size: 12px;
                gap: 7px;
            }

        }

        @media (prefers-reduced-motion: reduce) {

            *,
            *::before,
            *::after {
                animation: none !important;
                transition: none !important;
            }

        }

        @media (forced-colors: active) {

            .otp-control.enhanced .otp-input {
                position: static;
                opacity: 1;
            }

            .otp-control.enhanced .otp-boxes {
                display: none;
            }

        }

    </style>

</head>

<body>

    @php

        $frontendUrl = config('app.frontend_url')
            ?: 'https://www.indiekonnect.com';

        $logoUrl = rtrim(config('app.url'), '/')
            . '/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png';

        /*
         * Mask the phone number for privacy.
         * Original $phone remains unchanged.
         */

        $phoneValue = (string) $phone;

        $phoneLength = strlen($phoneValue);

        $maskedPhone = $phoneLength > 4
            ? str_repeat('•', $phoneLength - 4)
                . substr($phoneValue, -4)
            : str_repeat('•', $phoneLength);

    @endphp


    <!-- ========================================
         WEBSITE HEADER
    ======================================== -->

    <header class="site-header">

        <div class="header-container">

            <a href="{{ $frontendUrl }}"
                class="brand"
                aria-label="IndieKonnect homepage">

                <img
                    src="{{ $logoUrl }}"
                    class="brand-logo"
                    alt="IndieKonnect">

                <span class="brand-tagline">

                    Connect<br>
                    Beyond<br>
                    Boundaries

                </span>

            </a>


            <div class="secure-portal">

                <svg class="icon"
                    viewBox="0 0 24 24"
                    aria-hidden="true">

                    <rect x="4" y="11"
                        width="16" height="10" rx="2"/>

                    <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
                    <path d="M12 15v2"/>

                </svg>

                <span>Secure Portal</span>

            </div>

        </div>

    </header>


    <!-- ========================================
         MAIN PAGE
    ======================================== -->

    <main class="page-container">

        <div class="page-context">

            <span>Account</span>
            <span aria-hidden="true">/</span>
            <span>Security</span>
            <span aria-hidden="true">/</span>

            <strong>Verify OTP</strong>

        </div>


        <article class="card">

            <div class="brand-accent"></div>


            <!-- =================================
                 PREMIUM HERO SECTION
            ================================= -->

            <section class="hero">

                <div class="hero-top">

                    <div class="hero-icon">

                        <svg class="icon"
                            viewBox="0 0 24 24"
                            aria-hidden="true">

                            <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>

                            <path d="m9 12 2 2 4-4"/>

                        </svg>

                    </div>


                    <span class="step-badge">

                        STEP 02 / 02

                    </span>

                </div>


                <p class="eyebrow">

                    Account Security

                </p>


                <h1>

                    Verify your<br>
                    phone number.

                </h1>


                <p class="hero-description">

                    One final step to securely update
                    your contact information.

                </p>


                <!-- Verification progress -->

                <div class="progress-container"
                    aria-label="Step 2 of 2: Verify OTP">

                    <div class="progress-track"
                        aria-hidden="true">

                        <span class="progress-segment"></span>
                        <span class="progress-segment"></span>

                    </div>


                    <div class="progress-labels"
                        aria-hidden="true">

                        <span class="completed-step">

                            <svg class="icon"
                                viewBox="0 0 24 24">

                                <path d="m5 12 4 4L19 6"/>

                            </svg>

                            Phone number entered

                        </span>


                        <span class="active-step">

                            Verify OTP

                        </span>

                    </div>

                </div>

            </section>


            <!-- =================================
                 MAIN FORM CONTENT
            ================================= -->

            <div class="card-body">


                <div class="section-heading">

                    <h2>Enter verification code</h2>

                    <p>

                        We've sent a 6-digit verification
                        code via SMS to your new phone number.

                    </p>

                </div>


                <!-- =================================
                     PHONE NUMBER INFORMATION
                ================================= -->

                <div class="phone-card">

                    <div class="phone-card-icon">

                        <svg class="icon"
                            viewBox="0 0 24 24"
                            aria-hidden="true">

                            <rect
                                x="6"
                                y="2"
                                width="12"
                                height="20"
                                rx="3"/>

                            <path d="M10 5h4M11 19h2"/>

                        </svg>

                    </div>


                    <div class="phone-information">

                        <span>

                            Verification code sent to

                        </span>

                        <strong>

                            {{ $maskedPhone }}

                        </strong>

                    </div>


                    <a href="{{ route('phone.form', ['token' => $token]) }}"
                        class="change-number">

                        Change

                    </a>

                </div>


                <!-- =================================
                     SERVER VALIDATION ERRORS
                ================================= -->

                @if ($errors->any())

                    <div class="error-box" role="alert">

                        <svg class="icon"
                            viewBox="0 0 24 24"
                            aria-hidden="true">

                            <circle cx="12" cy="12" r="10"/>

                            <path d="M12 8v4M12 16h.01"/>

                        </svg>

                        <div>

                            <strong>

                                Verification unsuccessful

                            </strong>

                            <p>

                                {{ $errors->first() }}

                            </p>

                        </div>

                    </div>

                @endif


                <!-- =================================
                     OTP VERIFICATION FORM
                ================================= -->

                <form
                    method="POST"
                    action="{{ route('phone.verify-otp', ['token' => $token]) }}"
                    id="otpForm">

                    @csrf


                    <label for="otp" class="form-label">

                        Verification code

                        <span class="required">*</span>

                    </label>


                    <!-- Actual OTP input -->

                    <div
                        class="otp-control @error('otp') is-invalid @enderror"
                        id="otpControl">

                        <input
                            type="text"
                            id="otp"
                            name="otp"
                            class="otp-input"
                            inputmode="numeric"
                            pattern="[0-9]{6}"
                            minlength="6"
                            maxlength="6"
                            placeholder="000000"
                            autocomplete="one-time-code"
                            autocapitalize="off"
                            spellcheck="false"
                            aria-describedby="otpHelper otpError"
                            @error('otp')
                                aria-invalid="true"
                            @enderror
                            required>


                        <!-- Six visual OTP boxes -->

                        <div
                            class="otp-boxes"
                            id="otpBoxes"
                            aria-hidden="true">

                            <span class="otp-box"></span>
                            <span class="otp-box"></span>
                            <span class="otp-box"></span>
                            <span class="otp-box"></span>
                            <span class="otp-box"></span>
                            <span class="otp-box"></span>

                        </div>

                    </div>


                    <!-- Inline validation error -->

                    <p
                        class="field-error"
                        id="otpError"
                        role="alert"
                        hidden>
                    </p>


                    <p class="field-helper" id="otpHelper">

                        Enter the 6-digit code received
                        on your phone.

                    </p>


                    <!-- Digit completion indicator -->

                    <div
                        class="otp-completion"
                        id="otpCompletion"
                        hidden>

                        <span class="digit-count" id="digitCount">

                            0 of 6 digits entered

                        </span>


                        <span
                            class="complete-message"
                            id="completeMessage"
                            hidden>

                            <svg class="icon"
                                viewBox="0 0 24 24"
                                aria-hidden="true">

                                <circle cx="12" cy="12" r="10"/>

                                <path d="m8 12 3 3 5-6"/>

                            </svg>

                            Ready to verify

                        </span>

                    </div>


                    <!-- =================================
                         VERIFY OTP BUTTON
                    ================================= -->

                    <button
                        type="submit"
                        id="submitBtn"
                        class="button-primary">

                        <span
                            class="spinner"
                            id="submitSpinner"
                            aria-hidden="true"
                            hidden>
                        </span>


                        <svg
                            class="icon"
                            id="submitIcon"
                            viewBox="0 0 24 24"
                            aria-hidden="true">

                            <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>

                            <path d="m9 12 2 2 4-4"/>

                        </svg>


                        <span id="submitBtnText">

                            Verify &amp; Update Phone Number

                        </span>


                        <svg
                            class="icon button-arrow"
                            id="submitArrow"
                            viewBox="0 0 24 24"
                            aria-hidden="true">

                            <path d="M5 12h14"/>

                            <path d="m12 5 7 7-7 7"/>

                        </svg>

                    </button>

                </form>


                <!-- =================================
                     USE DIFFERENT PHONE NUMBER
                ================================= -->

                <div class="back-navigation">

                    <a href="{{ route('phone.form', ['token' => $token]) }}"
                        class="back-link">

                        <svg class="icon"
                            viewBox="0 0 24 24"
                            aria-hidden="true">

                            <path d="M19 12H5"/>

                            <path d="m12 19-7-7 7-7"/>

                        </svg>

                        Use a different number

                    </a>

                </div>


                <!-- =================================
                     SECURITY INFORMATION
                ================================= -->

                <div class="security-section">

                    <div class="security-notice">

                        <div class="security-icon">

                            <svg class="icon"
                                viewBox="0 0 24 24"
                                aria-hidden="true">

                                <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>

                                <path d="m9 12 2 2 4-4"/>

                            </svg>

                        </div>


                        <div class="security-content">

                            <strong>

                                Keep your verification code private

                            </strong>

                            <p>

                                Never share your OTP with anyone,
                                including anyone claiming to be
                                from IndieKonnect.

                                Use the verification code only
                                on this page.

                            </p>

                        </div>

                    </div>

                </div>


                <!-- Privacy caption -->

                <div class="privacy-caption">

                    <svg class="icon"
                        viewBox="0 0 24 24"
                        aria-hidden="true">

                        <rect x="4" y="11"
                            width="16" height="10" rx="2"/>

                        <path d="M8 11V7a4 4 0 0 1 8 0v4"/>

                    </svg>

                    <span>

                        Secure account verification

                    </span>

                </div>

            </div>


            <!-- =================================
                 CARD FOOTER
            ================================= -->

            <footer class="card-footer">

                <p class="footer-tagline">

                    CONNECT BEYOND BOUNDARIES

                </p>


                <a href="{{ $frontendUrl }}"
                    class="footer-link">

                    {{ parse_url($frontendUrl, PHP_URL_HOST) ?: 'www.indiekonnect.com' }}

                </a>

            </footer>

        </article>


        <footer class="site-footer">

            <p class="copyright">

                &copy; {{ date('Y') }} IndieKonnect.
                All rights reserved.

            </p>

        </footer>

    </main>


    <!-- ========================================
         OTP JAVASCRIPT
    ======================================== -->

    <script>

        (function () {

            'use strict';

            const form =
                document.getElementById('otpForm');

            const otpInput =
                document.getElementById('otp');

            const otpControl =
                document.getElementById('otpControl');

            const otpBoxes =
                document.querySelectorAll('.otp-box');

            const otpError =
                document.getElementById('otpError');

            const otpCompletion =
                document.getElementById('otpCompletion');

            const digitCount =
                document.getElementById('digitCount');

            const completeMessage =
                document.getElementById('completeMessage');

            const submitBtn =
                document.getElementById('submitBtn');

            const submitBtnText =
                document.getElementById('submitBtnText');

            const submitSpinner =
                document.getElementById('submitSpinner');

            const submitIcon =
                document.getElementById('submitIcon');

            const submitArrow =
                document.getElementById('submitArrow');


            if (!form || !otpInput || !otpControl || !submitBtn) {
                return;
            }


            let isSubmitting = false;


            /* ========================================
               NORMALIZE OTP
            ======================================== */

            function normalizeOtp(value) {

                return String(value)
                    .replace(/[^0-9]/g, '')
                    .slice(0, 6);

            }


            /* ========================================
               SYNCHRONIZE SIX OTP BOXES
            ======================================== */

            function updateOtpBoxes() {

                const value = normalizeOtp(otpInput.value);

                if (otpInput.value !== value) {
                    otpInput.value = value;
                }

                const activeIndex = Math.min(
                    otpInput.selectionStart ?? value.length,
                    value.length,
                    5
                );


                otpBoxes.forEach(function (box, index) {

                    box.textContent = value[index] || '';

                    box.classList.toggle(
                        'filled',
                        Boolean(value[index])
                    );

                    box.classList.toggle(
                        'active',
                        index === activeIndex
                    );

                });


                digitCount.textContent =
                    value.length + ' of 6 digits entered';


                completeMessage.hidden =
                    value.length !== 6;


                submitBtn.disabled =
                    isSubmitting || value.length !== 6;

            }


            /* ========================================
               SHOW INLINE VALIDATION ERROR
            ======================================== */

            function showError(message) {

                otpError.textContent = message;

                otpError.hidden = false;

                otpControl.classList.add('is-invalid');

                otpInput.setAttribute(
                    'aria-invalid',
                    'true'
                );

                otpInput.focus();

            }


            /* ========================================
               CLEAR INLINE ERROR
            ======================================== */

            function clearError() {

                otpError.textContent = '';

                otpError.hidden = true;

                otpControl.classList.remove('is-invalid');

                otpInput.removeAttribute('aria-invalid');

            }


            /* ========================================
               OTP INPUT EVENTS
            ======================================== */

            otpInput.addEventListener('input', function () {

                clearError();

                updateOtpBoxes();

            });


            otpInput.addEventListener('focus', function () {

                updateOtpBoxes();

            });


            otpInput.addEventListener('keyup', function () {

                updateOtpBoxes();

            });


            otpInput.addEventListener('select', function () {

                updateOtpBoxes();

            });


            /* ========================================
               SUPPORT OTP COPY AND PASTE
            ======================================== */

            otpInput.addEventListener('paste', function (event) {

                if (!event.clipboardData) {
                    return;
                }

                event.preventDefault();

                const clipboardText =
                    event.clipboardData.getData('text');

                const pastedOtp = normalizeOtp(clipboardText);


                if (!pastedOtp) {

                    showError(
                        'Please paste a valid numeric verification code.'
                    );

                    return;

                }


                otpInput.value = pastedOtp;

                otpInput.setSelectionRange(
                    pastedOtp.length,
                    pastedOtp.length
                );

                clearError();

                updateOtpBoxes();

            });


            /* ========================================
               SUPPORT CLICKING INDIVIDUAL OTP BOXES
            ======================================== */

            otpInput.addEventListener('click', function (event) {

                let selectedIndex = -1;

                otpBoxes.forEach(function (box, index) {

                    const rect = box.getBoundingClientRect();

                    if (
                        event.clientX >= rect.left &&
                        event.clientX <= rect.right
                    ) {

                        selectedIndex = index;

                    }

                });


                if (selectedIndex >= 0) {

                    const start = Math.min(
                        selectedIndex,
                        otpInput.value.length
                    );

                    const end = Math.min(
                        start + 1,
                        otpInput.value.length
                    );

                    otpInput.setSelectionRange(start, end);

                }

                updateOtpBoxes();

            });


            /* ========================================
               LOADING STATE
            ======================================== */

            function setLoading() {

                isSubmitting = true;

                submitBtn.disabled = true;

                /*
                 * Readonly keeps the OTP included
                 * in the form submission.
                 */

                otpInput.readOnly = true;

                submitBtnText.textContent =
                    'Verifying your code...';

                submitSpinner.hidden = false;

                submitIcon.hidden = true;

                submitArrow.hidden = true;

                form.setAttribute('aria-busy', 'true');

            }


            /* ========================================
               FORM SUBMISSION
            ======================================== */

            form.addEventListener('submit', function (event) {

                if (isSubmitting) {

                    event.preventDefault();

                    return;

                }


                const otp = normalizeOtp(otpInput.value);


                if (!/^[0-9]{6}$/.test(otp)) {

                    event.preventDefault();

                    showError(
                        'Please enter a valid 6-digit verification code.'
                    );

                    return;

                }


                otpInput.value = otp;

                clearError();

                setLoading();

                /*
                 * Existing Laravel form submission
                 * continues normally.
                 *
                 * POST:
                 * otp = 123456
                 */

            });


            /* ========================================
               RESTORE STATE ON BROWSER BACK
            ======================================== */

            window.addEventListener('pageshow', function (event) {

                isSubmitting = false;

                otpInput.readOnly = false;

                submitBtnText.textContent =
                    'Verify & Update Phone Number';

                submitSpinner.hidden = true;

                submitIcon.hidden = false;

                submitArrow.hidden = false;

                form.removeAttribute('aria-busy');


                /*
                 * Do not retain an old OTP when returning
                 * through the browser back-forward cache.
                 */

                if (event.persisted) {

                    otpInput.value = '';

                    clearError();

                }

                updateOtpBoxes();

            });


            /* ========================================
               INITIALIZE ENHANCED OTP INTERFACE
            ======================================== */

            otpControl.classList.add('enhanced');

            otpCompletion.hidden = false;

            updateOtpBoxes();

        })();

    </script>

</body>

</html>
