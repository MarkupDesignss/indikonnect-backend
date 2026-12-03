<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="#141414">

    <title>Confirm Email Update | IndieKonnect</title>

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

        input,
        button {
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

            padding: 12px 32px;
            margin: 0 auto;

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
           MAIN PAGE LAYOUT
        ======================================== */

        .page-container {
            width: 100%;
            max-width: 620px;

            padding: 44px 20px 24px;
            margin: 0 auto;

            flex: 1;
        }

        .page-context {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 8px;

            margin-bottom: 20px;

            color: var(--text-secondary);
            font-size: 12px;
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

            width: 280px;
            height: 280px;

            top: -140px;
            right: -150px;

            border: 36px solid rgba(255, 201, 40, 0.06);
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

        .approved-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;

            padding: 8px 12px;

            background: rgba(255, 201, 40, 0.09);
            border: 1px solid rgba(255, 201, 40, 0.25);
            border-radius: 6px;

            color: var(--brand-yellow);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.6px;
        }

        .approved-badge .icon {
            width: 14px;
            height: 14px;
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

            color: var(--white);
            font-size: 34px;
            font-weight: 700;
            line-height: 1.25;
            letter-spacing: -1px;
        }

        .hero-description {
            position: relative;

            max-width: 440px;
            margin: 14px 0 0;

            color: #C5C5C5;
            font-size: 14px;
            line-height: 1.75;
        }


        /* ========================================
           REQUEST PROGRESS TRACKER
        ======================================== */

        .progress-container {
            position: relative;
            margin-top: 28px;
        }

        .progress-track {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 6px;
        }

        .progress-segment {
            height: 4px;
            border-radius: 10px;
            background: #454545;
        }

        .progress-segment.active {
            background: var(--brand-yellow);
        }

        .progress-labels {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 6px;

            margin-top: 10px;

            color: #BBBBBB;
            font-size: 11px;
        }

        .progress-labels span:nth-child(2) {
            text-align: center;
        }

        .progress-labels span:last-child {
            text-align: right;
        }

        .progress-labels .active {
            color: var(--brand-yellow);
            font-weight: 700;
        }


        /* ========================================
           MAIN CARD CONTENT
        ======================================== */

        .card-body {
            padding: 32px;
        }


        /* ========================================
           REQUEST SUMMARY
        ======================================== */

        .request-summary {
            overflow: hidden;

            margin-bottom: 30px;

            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
        }

        .summary-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;

            padding: 17px 18px;

            border-bottom: 1px solid var(--border);
        }

        .summary-heading {
            display: flex;
            align-items: center;
            gap: 9px;

            margin: 0;

            color: var(--text-primary);
            font-size: 14px;
            font-weight: 700;
        }

        .summary-heading .icon {
            width: 17px;
            height: 17px;
            color: var(--text-secondary);
        }

        .request-number {
            padding: 5px 10px;

            background: #EEEEEE;
            border: 1px solid #E0E0E0;
            border-radius: 5px;

            color: var(--primary);
            font-size: 12px;
            font-weight: 700;
        }

        .summary-content {
            padding: 0 18px;
        }

        .summary-row {
            padding: 15px 0;
            border-bottom: 1px solid var(--border);
        }

        .summary-row:last-child {
            border-bottom: 0;
        }

        .summary-label {
            display: block;
            margin-bottom: 5px;

            color: var(--text-secondary);
            font-size: 12px;
        }

        .summary-value {
            display: block;

            color: var(--text-primary);
            font-size: 14px;
            font-weight: 600;

            overflow-wrap: anywhere;
        }


        /* ========================================
           SECTION HEADING
        ======================================== */

        .section-heading {
            margin-bottom: 24px;
        }

        .section-heading h2 {
            margin: 0 0 8px;

            color: var(--text-primary);
            font-size: 22px;
            font-weight: 700;
            letter-spacing: -0.4px;
        }

        .section-heading p {
            margin: 0;

            color: var(--text-secondary);
            font-size: 13px;
            line-height: 1.8;
        }


        /* ========================================
           FORM INPUT
        ======================================== */

        .form-group {
            margin-bottom: 24px;
        }

        .form-label {
            display: block;
            margin-bottom: 9px;

            color: var(--text-primary);
            font-size: 13px;
            font-weight: 700;
        }

        .required {
            color: var(--danger);
        }

        .input-wrapper {
            position: relative;
        }

        .input-icon {
            position: absolute;
            top: 50%;
            left: 15px;

            transform: translateY(-50%);

            color: var(--text-muted);
            pointer-events: none;
        }

        .input-icon .icon {
            width: 19px;
            height: 19px;
        }

        .form-input {
            display: block;

            width: 100%;
            min-width: 0;
            min-height: 54px;

            padding: 14px 15px 14px 45px;

            background: var(--white);
            border: 1px solid var(--border-dark);
            border-radius: var(--radius-sm);

            color: var(--text-primary);
            font-size: 15px;

            outline: none;

            transition:
                border-color 0.2s ease,
                box-shadow 0.2s ease;
        }

        .form-input::placeholder {
            color: #858585;
        }

        .form-input:hover {
            border-color: #999999;
        }

        .form-input:focus {
            border-color: #BD9200;

            box-shadow:
                0 0 0 4px rgba(255, 201, 40, 0.2);
        }

        .form-input.is-invalid {
            border-color: var(--danger);
        }

        .form-input.is-invalid:focus {
            box-shadow:
                0 0 0 4px rgba(185, 28, 28, 0.1);
        }

        .field-helper {
            margin: 8px 0 0;

            color: var(--text-muted);
            font-size: 12px;
            line-height: 1.7;
        }

        .field-error {
            margin: 8px 0 0;

            color: var(--danger);
            font-size: 12px;
            font-weight: 600;
        }


        /* ========================================
           VALIDATION ERROR BOX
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
           SECURITY NOTICE
        ======================================== */

        .security-notice {
            display: flex;
            align-items: flex-start;
            gap: 12px;

            padding: 17px;
            margin: 26px 0;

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


        /* ========================================
           BUTTONS
        ======================================== */

        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;

            min-height: 48px;
            padding: 13px 18px;

            border: 1px solid transparent;
            border-radius: var(--radius-sm);

            font-size: 14px;
            font-weight: 700;
            line-height: 1.5;

            cursor: pointer;

            transition:
                background 0.2s ease,
                box-shadow 0.2s ease,
                transform 0.2s ease;
        }

        .button-primary {
            background: var(--primary);
            color: var(--white);
        }

        .button-primary:hover:not(:disabled) {
            background: var(--primary-hover);

            box-shadow:
                0 5px 16px rgba(0, 0, 0, 0.12);
        }

        .button-primary:active:not(:disabled) {
            transform: translateY(1px);
        }

        .button-primary .icon {
            color: var(--brand-yellow);
        }

        .button-primary:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        .button-secondary {
            background: var(--white);
            color: var(--primary);
            border-color: var(--border-dark);
        }

        .button-secondary:hover {
            background: var(--surface);
        }

        .button-full {
            width: 100%;
            min-height: 55px;
        }

        .button-arrow {
            transition: transform 0.2s ease;
        }

        .button-primary:hover:not(:disabled) .button-arrow {
            transform: translateX(3px);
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

        .privacy-caption {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 7px;

            margin: 20px 0 0;

            color: var(--text-secondary);
            font-size: 11px;
            text-align: center;
        }

        .privacy-caption .icon {
            width: 14px;
            height: 14px;
        }


        /* ========================================
           CONFIRMATION MODAL
        ======================================== */

        .confirmation-modal {
            width: calc(100% - 32px);
            max-width: 460px;
            max-height: calc(100vh - 32px);

            padding: 0;

            background: var(--white);
            color: var(--text-primary);

            border: 0;
            border-radius: 18px;

            box-shadow:
                0 24px 80px rgba(0, 0, 0, 0.25);

            overflow: auto;
        }

        .confirmation-modal[open] {
            animation: modal-enter 0.2s ease-out;
        }

        .confirmation-modal::backdrop {
            background: rgba(0, 0, 0, 0.58);
            backdrop-filter: blur(4px);
        }

        @keyframes modal-enter {

            from {
                opacity: 0;
                transform: translateY(12px) scale(0.98);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }

        }

        .modal-header {
            position: relative;

            padding: 24px;

            background: var(--primary);
            border-top: 4px solid var(--brand-yellow);
            color: var(--white);
        }

        .modal-header-icon {
            display: flex;
            align-items: center;
            justify-content: center;

            width: 44px;
            height: 44px;
            margin-bottom: 16px;

            background: var(--brand-yellow);
            color: var(--primary);
            border-radius: 10px;
        }

        .modal-header-icon .icon {
            width: 24px;
            height: 24px;
        }

        .modal-header h2 {
            margin: 0;
            padding-right: 18px;

            font-size: 23px;
            font-weight: 700;
            letter-spacing: -0.5px;
        }

        .modal-header p {
            margin: 8px 0 0;

            color: #BBBBBB;
            font-size: 13px;
        }

        .close-button {
            position: absolute;
            top: 18px;
            right: 18px;

            display: flex;
            align-items: center;
            justify-content: center;

            width: 32px;
            height: 32px;

            background: transparent;
            border: 1px solid #555555;
            border-radius: 7px;

            color: var(--white);
            cursor: pointer;
        }

        .close-button:hover {
            background: #333333;
        }

        .modal-body {
            padding: 24px;
        }

        .modal-description {
            margin: 0 0 20px;

            color: var(--text-secondary);
            font-size: 13px;
            line-height: 1.8;
        }

        .email-preview {
            padding: 16px;

            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
        }

        .preview-label {
            display: block;
            margin-bottom: 7px;

            color: var(--text-secondary);
            font-size: 12px;
        }

        .preview-value {
            display: block;

            color: var(--text-primary);
            font-size: 16px;
            font-weight: 700;

            overflow-wrap: anywhere;
        }

        .preview-arrow {
            display: flex;
            justify-content: center;

            margin: 14px 0;

            color: #888888;
        }

        .new-email-preview {
            padding: 15px;

            background: var(--yellow-light);
            border: 1px solid var(--yellow-border);
            border-radius: var(--radius-sm);
        }

        .modal-warning {
            display: flex;
            align-items: flex-start;
            gap: 9px;

            margin: 18px 0 0;

            color: var(--text-secondary);
            font-size: 12px;
            line-height: 1.75;
        }

        .modal-warning p {
            margin: 0;
        }

        .modal-footer {
            display: grid;
            grid-template-columns: 1fr 1.4fr;
            gap: 12px;

            padding: 20px 24px;

            background: var(--surface);
            border-top: 1px solid var(--border);
        }


        /* ========================================
           WEBSITE FOOTER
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
           RESPONSIVE DESIGN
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

            .approved-badge {
                font-size: 9px;
            }

            .progress-labels {
                font-size: 10px;
            }

            .card-body {
                padding: 24px 20px;
            }

            .section-heading h2 {
                font-size: 20px;
            }

            .form-input {
                font-size: 16px;
            }

            .summary-value {
                font-size: 13px;
            }

            .security-notice {
                padding: 14px;
                gap: 10px;
            }

            .modal-header,
            .modal-body {
                padding: 20px;
            }

            .modal-footer {
                padding: 16px 20px;
            }

            .modal-footer .button {
                font-size: 13px;
                padding: 12px;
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

            .modal-footer {
                grid-template-columns: 1fr;
            }

            .button {
                font-size: 12px;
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
    </style>

</head>


<body>

    @php

        $frontendUrl = config('app.frontend_url') ?: 'https://www.indiekonnect.com';

        $logoUrl = rtrim(config('app.url'), '/') . '/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png';

    @endphp


    <!-- ========================================
         WEBSITE HEADER
    ======================================== -->

    <header class="site-header">

        <div class="header-container">

            <a href="{{ $frontendUrl }}" class="brand" aria-label="IndieKonnect homepage">

                <img src="{{ $logoUrl }}" class="brand-logo" alt="IndieKonnect">

                <span class="brand-tagline">

                    Connect<br>
                    Beyond<br>
                    Boundaries

                </span>

            </a>


            <div class="secure-portal">

                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                    <rect x="4" y="11" width="16" height="10" rx="2" />

                    <path d="M8 11V7a4 4 0 0 1 8 0v4" />

                    <path d="M12 15v2" />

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

            <strong>Email Update</strong>

        </div>


        <article class="card">

            <div class="brand-accent"></div>


            <!-- =================================
                 PREMIUM HERO
            ================================= -->

            <section class="hero">

                <div class="hero-top">

                    <div class="hero-icon">

                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                            <rect x="3" y="5" width="18" height="14" rx="3" />

                            <path d="m3 7 9 6 9-6" />

                        </svg>

                    </div>


                    <span class="approved-badge">

                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                            <path d="m5 12 4 4L19 6" />

                        </svg>

                        REQUEST APPROVED

                    </span>

                </div>


                <p class="eyebrow">

                    Account Security

                </p>


                <h1>

                    Confirm your new<br>
                    email address.

                </h1>


                <p class="hero-description">

                    Keep your IndieKonnect account connected
                    with your updated email address.

                </p>


                <!-- Request progress -->

                <div class="progress-container" aria-label="Email change approved. Confirmation pending.">

                    <div class="progress-track" aria-hidden="true">

                        <span class="progress-segment active"></span>

                        <span class="progress-segment active"></span>

                        <span class="progress-segment"></span>

                    </div>


                    <div class="progress-labels" aria-hidden="true">

                        <span>Requested</span>

                        <span class="active">

                            Confirm email

                        </span>

                        <span>Complete</span>

                    </div>

                </div>

            </section>


            <!-- =================================
                 MAIN CONTENT
            ================================= -->

            <div class="card-body">


                <!-- =================================
                     REQUEST SUMMARY
                ================================= -->

                <section class="request-summary" aria-labelledby="summaryHeading">

                    <div class="summary-header">

                        <h2 class="summary-heading" id="summaryHeading">

                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                <rect x="5" y="3" width="14" height="18" rx="2" />

                                <path d="M9 8h6M9 12h6M9 16h4" />

                            </svg>

                            Request Summary

                        </h2>


                        <span class="request-number">

                            #{{ $req->id }}

                        </span>

                    </div>


                    <div class="summary-content">

                        <div class="summary-row">

                            <span class="summary-label">

                                Registered email address

                            </span>

                            <strong class="summary-value">

                                {{ $req->email }}

                            </strong>

                        </div>


                        <div class="summary-row">

                            <span class="summary-label">

                                Reason for correction

                            </span>

                            <strong class="summary-value">

                                {{ $req->reason_label }}

                            </strong>

                        </div>

                    </div>

                </section>


                <!-- Section heading -->

                <div class="section-heading">

                    <h2>New email address</h2>

                    <p>

                        Review your new email address carefully
                        before confirming the update.

                    </p>

                </div>


                <!-- =================================
                     SERVER VALIDATION ERRORS
                ================================= -->

                @if ($errors->any())
                    <div class="error-box" role="alert">

                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                            <circle cx="12" cy="12" r="10" />

                            <path d="M12 8v4M12 16h.01" />

                        </svg>


                        <div>

                            <strong>

                                Unable to confirm email update

                            </strong>

                            <p>

                                {{ $errors->first() }}

                            </p>

                        </div>

                    </div>
                @endif


                <!-- =================================
                     EMAIL UPDATE FORM
                ================================= -->

                <form method="POST" action="{{ route('email.correction.update', $token) }}" id="emailForm">

                    @csrf


                    <div class="form-group">

                        <label for="new_email" class="form-label">

                            New email address

                            <span class="required">*</span>

                        </label>


                        <div class="input-wrapper">

                            <span class="input-icon">

                                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                    <rect x="3" y="5" width="18" height="14" rx="3" />

                                    <path d="m3 7 9 6 9-6" />

                                </svg>

                            </span>


                            <input type="email" name="new_email" id="new_email"
                                class="form-input @error('new_email') is-invalid @enderror"
                                value="{{ old('new_email', $req->new_email) }}"
                                placeholder="Enter your new email address" autocomplete="email" inputmode="email"
                                autocapitalize="off" spellcheck="false" aria-describedby="emailHelper emailError"
                                @error('new_email')
                                    aria-invalid="true"
                                @enderror
                                required>

                        </div>


                        <!-- Client validation error -->

                        <p class="field-error" id="emailError" role="alert" hidden>
                        </p>


                        <p class="field-helper" id="emailHelper">

                            Make sure you have access to
                            this email address.

                        </p>


                        @error('new_email')
                            <p class="field-error">

                                {{ $message }}

                            </p>
                        @enderror

                    </div>


                    <!-- =================================
                         SECURITY NOTICE
                    ================================= -->

                    <div class="security-notice">

                        <div class="security-icon">

                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z" />

                                <path d="m9 12 2 2 4-4" />

                            </svg>

                        </div>


                        <div class="security-content">

                            <strong>

                                Secure email update

                            </strong>

                            <p>

                                Please ensure your new email
                                address is correct and accessible
                                before proceeding.

                                Never share your personalized
                                update link with anyone.

                            </p>

                        </div>

                    </div>


                    <!-- =================================
                         PRIMARY ACTION BUTTON
                    ================================= -->

                    <button type="submit" id="submitBtn" class="button button-primary button-full">

                        <span class="spinner" id="submitSpinner" aria-hidden="true" hidden>
                        </span>


                        <svg class="icon" id="submitIcon" viewBox="0 0 24 24" aria-hidden="true">

                            <rect x="3" y="5" width="18" height="14" rx="3" />

                            <path d="m3 7 9 6 9-6" />

                        </svg>


                        <span id="submitBtnText">

                            Confirm Email Update

                        </span>


                        <svg class="icon button-arrow" id="submitArrow" viewBox="0 0 24 24" aria-hidden="true">

                            <path d="M5 12h14" />

                            <path d="m12 5 7 7-7 7" />

                        </svg>

                    </button>


                    <noscript>

                        <p class="field-helper">

                            Please verify your new email address
                            carefully before submitting.

                        </p>

                    </noscript>

                </form>


                <!-- Privacy caption -->

                <div class="privacy-caption">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <rect x="4" y="11" width="16" height="10" rx="2" />

                        <path d="M8 11V7a4 4 0 0 1 8 0v4" />

                    </svg>

                    <span>Secure account verification</span>

                </div>

            </div>


            <!-- =================================
                 CARD FOOTER
            ================================= -->

            <footer class="card-footer">

                <p class="footer-tagline">

                    CONNECT BEYOND BOUNDARIES

                </p>


                <a href="{{ $frontendUrl }}" class="footer-link">

                    {{ parse_url($frontendUrl, PHP_URL_HOST) ?: 'www.indiekonnect.com' }}

                </a>

            </footer>

        </article>


        <!-- Website footer -->

        <footer class="site-footer">

            <p class="copyright">

                &copy; {{ date('Y') }} IndieKonnect.
                All rights reserved.

            </p>

        </footer>

    </main>


    <!-- ========================================
         EMAIL CONFIRMATION MODAL
    ======================================== -->

    <dialog class="confirmation-modal" id="confirmModal" aria-labelledby="modalTitle"
        aria-describedby="modalDescription">

        <div class="modal-inner">


            <div class="modal-header">

                <button type="button" class="close-button" id="closeModalBtn" aria-label="Close confirmation">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <path d="m6 6 12 12M18 6 6 18" />

                    </svg>

                </button>


                <div class="modal-header-icon">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <rect x="3" y="5" width="18" height="14" rx="3" />

                        <path d="m3 7 9 6 9-6" />

                    </svg>

                </div>


                <h2 id="modalTitle">

                    Confirm your email update

                </h2>


                <p>

                    Please review your email address
                    before proceeding.

                </p>

            </div>


            <!-- =================================
                 MODAL BODY
            ================================= -->

            <div class="modal-body">

                <p class="modal-description" id="modalDescription">

                    You are about to submit a change to
                    your registered email address.

                    Please verify the information below.

                </p>


                <!-- Current email -->

                <div class="email-preview">

                    <span class="preview-label">

                        Registered email address

                    </span>

                    <strong class="preview-value">

                        {{ $req->email }}

                    </strong>

                </div>


                <!-- Direction indicator -->

                <div class="preview-arrow">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <path d="M12 5v14" />

                        <path d="m5 12 7 7 7-7" />

                    </svg>

                </div>


                <!-- Dynamic new email preview -->

                <div class="new-email-preview">

                    <span class="preview-label">

                        New email address

                    </span>

                    <strong class="preview-value" id="previewEmail">

                    </strong>

                </div>


                <!-- Confirmation notice -->

                <div class="modal-warning">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <circle cx="12" cy="12" r="10" />

                        <path d="M12 8v4M12 16h.01" />

                    </svg>

                    <p>

                        Make sure the new email address is correct
                        and that you have access to its inbox.

                    </p>

                </div>

            </div>


            <!-- =================================
                 MODAL ACTIONS
            ================================= -->

            <div class="modal-footer">

                <button type="button" id="cancelBtn" class="button button-secondary" autofocus>

                    Go Back

                </button>


                <button type="button" id="confirmBtn" class="button button-primary">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <path d="m5 12 4 4L19 6" />

                    </svg>

                    Yes, Confirm

                </button>

            </div>

        </div>

    </dialog>


    <!-- ========================================
         JAVASCRIPT
    ======================================== -->

    <script>
        (function() {

            'use strict';


            const form =
                document.getElementById('emailForm');

            const emailInput =
                document.getElementById('new_email');

            const modal =
                document.getElementById('confirmModal');

            const previewEmail =
                document.getElementById('previewEmail');

            const emailError =
                document.getElementById('emailError');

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

            const cancelBtn =
                document.getElementById('cancelBtn');

            const confirmBtn =
                document.getElementById('confirmBtn');

            const closeModalBtn =
                document.getElementById('closeModalBtn');


            if (!form || !emailInput || !modal || !submitBtn) {
                return;
            }


            let confirmed = false;

            let isSubmitting = false;

            let previousBodyOverflow = '';


            /* ========================================
               INLINE ERROR HANDLING
            ======================================== */

            function showError(message) {

                emailError.textContent = message;

                emailError.hidden = false;

                emailInput.classList.add('is-invalid');

                emailInput.setAttribute(
                    'aria-invalid',
                    'true'
                );

                emailInput.focus();

            }


            function clearError() {

                emailError.textContent = '';

                emailError.hidden = true;

                emailInput.classList.remove('is-invalid');

                emailInput.removeAttribute('aria-invalid');

                emailInput.setCustomValidity('');

            }


            /* ========================================
               EMAIL VALIDATION
            ======================================== */

            function validateEmail() {

                clearError();

                const email = emailInput.value.trim();

                emailInput.value = email;


                if (!email) {

                    showError(
                        'Please enter your new email address.'
                    );

                    return false;

                }


                /*
                 * Preserve native browser email validation.
                 */

                if (!emailInput.checkValidity()) {

                    showError(
                        'Please enter a valid email address.'
                    );

                    return false;

                }


                return true;

            }


            emailInput.addEventListener(
                'input',
                function() {

                    clearError();

                }
            );


            /*
             * Display native validation failures
             * through the custom inline error.
             */

            emailInput.addEventListener(
                'invalid',
                function() {

                    const message = emailInput.validity.valueMissing ?
                        'Please enter your new email address.' :
                        'Please enter a valid email address.';

                    emailError.textContent = message;

                    emailError.hidden = false;

                    emailInput.classList.add('is-invalid');

                    emailInput.setAttribute(
                        'aria-invalid',
                        'true'
                    );

                }
            );


            /* ========================================
               OPEN CONFIRMATION MODAL
            ======================================== */

            function openModal() {

                /*
                 * textContent prevents HTML injection.
                 */

                previewEmail.textContent =
                    emailInput.value.trim();


                /*
                 * Fallback for older browsers.
                 */

                if (typeof modal.showModal !== 'function') {

                    const message =
                        'Confirm your new email address:\n\n' +
                        emailInput.value.trim() +
                        '\n\nDo you want to proceed?';

                    if (window.confirm(message)) {

                        submitConfirmedForm();

                    }

                    return;

                }


                if (!modal.open) {

                    previousBodyOverflow =
                        document.body.style.overflow;

                    modal.showModal();

                    document.body.style.overflow = 'hidden';

                    cancelBtn.focus();

                }

            }


            /* ========================================
               CLOSE MODAL
            ======================================== */

            function closeModal() {

                if (modal.open) {

                    modal.close();

                }

            }


            modal.addEventListener('close', function() {

                document.body.style.overflow =
                    previousBodyOverflow;

                if (!isSubmitting) {

                    submitBtn.focus();

                }

            });


            /* ========================================
               SUBMISSION LOADING STATE
            ======================================== */

            function setLoading() {

                isSubmitting = true;

                submitBtn.disabled = true;

                confirmBtn.disabled = true;


                /*
                 * Readonly rather than disabled:
                 * keeps the email in the POST payload.
                 */

                emailInput.readOnly = true;

                submitBtnText.textContent =
                    'Confirming your email...';

                submitSpinner.hidden = false;

                submitIcon.hidden = true;

                submitArrow.hidden = true;

                form.setAttribute('aria-busy', 'true');

            }


            /* ========================================
               CONFIRMED FORM SUBMISSION
            ======================================== */

            function submitConfirmedForm() {

                if (isSubmitting) {
                    return;
                }


                closeModal();


                if (!validateEmail()) {

                    return;

                }


                confirmed = true;


                /*
                 * requestSubmit preserves the browser's
                 * native validation and submit event.
                 */

                if (typeof form.requestSubmit === 'function') {

                    form.requestSubmit(submitBtn);

                } else {

                    setLoading();

                    form.submit();

                }

            }


            /* ========================================
               MAIN FORM SUBMISSION
            ======================================== */

            form.addEventListener('submit', function(event) {

                if (isSubmitting) {

                    event.preventDefault();

                    return;

                }


                /*
                 * Continue normal Laravel POST submission
                 * after explicit confirmation.
                 */

                if (confirmed) {

                    confirmed = false;


                    if (!validateEmail()) {

                        event.preventDefault();

                        return;

                    }


                    setLoading();

                    return;

                }


                event.preventDefault();


                if (!validateEmail()) {

                    return;

                }


                openModal();

            });


            /* ========================================
               MODAL BUTTON EVENTS
            ======================================== */

            cancelBtn.addEventListener('click', function() {

                closeModal();

            });


            closeModalBtn.addEventListener('click', function() {

                closeModal();

            });


            confirmBtn.addEventListener('click', function() {

                submitConfirmedForm();

            });


            /* ========================================
               CLOSE MODAL ON OUTSIDE CLICK
            ======================================== */

            modal.addEventListener('click', function(event) {

                if (event.target !== modal) {

                    return;

                }


                const bounds =
                    modal.getBoundingClientRect();


                const clickedOutside =

                    event.clientX < bounds.left ||

                    event.clientX > bounds.right ||

                    event.clientY < bounds.top ||

                    event.clientY > bounds.bottom;


                if (clickedOutside) {

                    closeModal();

                }

            });


            /*
             * Native dialog handles Escape key
             * and keyboard focus management.
             */


            /* ========================================
               RESTORE STATE ON BROWSER BACK
            ======================================== */

            window.addEventListener('pageshow', function() {

                confirmed = false;

                isSubmitting = false;

                submitBtn.disabled = false;

                confirmBtn.disabled = false;

                emailInput.readOnly = false;

                submitBtnText.textContent =
                    'Confirm Email Update';

                submitSpinner.hidden = true;

                submitIcon.hidden = false;

                submitArrow.hidden = false;

                form.removeAttribute('aria-busy');

                closeModal();

            });

        })();
    </script>

</body>

</html>
