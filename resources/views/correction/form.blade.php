<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="robots" content="noindex, nofollow, noarchive">

    <meta name="referrer" content="no-referrer">

    <meta name="theme-color" content="#141414">

    <title>Update Your Details | IndieKonnect</title>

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

            --success: #16803C;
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
            scroll-behavior: smooth;
            color-scheme: light;
        }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--background);
            color: var(--text-primary);
            font-family: Arial, Helvetica, sans-serif;
            font-size: 14px;
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
        }

        button,
        input {
            font: inherit;
        }

        button,
        a,
        input {
            -webkit-tap-highlight-color: transparent;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button:focus-visible,
        a:focus-visible {
            outline: 3px solid var(--brand-yellow);
            outline-offset: 4px;
        }

        button:disabled {
            opacity: 0.65;
            cursor: not-allowed;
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
           HEADER
        ======================================== */

        .site-header {
            background: var(--white);
            border-bottom: 1px solid var(--border);
        }

        .header-container {
            max-width: 1200px;
            min-height: 82px;
            margin: auto;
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
            padding: 48px 20px 28px;
        }

        .page-context {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            margin-bottom: 20px;
            font-size: 12px;
            color: var(--text-secondary);
        }

        .page-context strong {
            color: var(--text-primary);
        }

        .correction-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            overflow: hidden;
            box-shadow: var(--shadow);
        }

        .brand-accent {
            height: 5px;
            background: var(--brand-yellow);
        }

        /* ========================================
           HERO SECTION
        ======================================== */

        .hero {
            position: relative;
            overflow: hidden;
            padding: 30px 32px;
            background: var(--primary);
            color: var(--white);
        }

        .hero::before {
            content: "";
            position: absolute;
            width: 260px;
            height: 260px;
            right: -145px;
            top: -110px;
            border: 35px solid rgba(255, 201, 40, 0.07);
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
            width: 52px;
            height: 52px;
            background: var(--brand-yellow);
            color: var(--primary);
            border-radius: var(--radius-md);

            display: flex;
            align-items: center;
            justify-content: center;
        }

        .hero-icon .icon {
            width: 27px;
            height: 27px;
        }

        .approved-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 10px;
            border: 1px solid rgba(255, 201, 40, 0.3);
            border-radius: 6px;
            background: rgba(255, 201, 40, 0.09);
            color: var(--brand-yellow);
            font-size: 10px;
            letter-spacing: 0.6px;
            font-weight: 700;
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
            letter-spacing: 2px;
            text-transform: uppercase;
        }

        .hero h1 {
            position: relative;
            margin: 0;
            font-size: 34px;
            font-weight: 700;
            letter-spacing: -1.2px;
            line-height: 1.22;
        }

        .hero-description {
            position: relative;
            margin: 14px 0 0;
            max-width: 440px;
            color: #C5C5C5;
            font-size: 14px;
            line-height: 1.7;
        }

        /* ========================================
           REQUEST PROGRESS
        ======================================== */

        .progress-container {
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

        .progress-segment.completed {
            background: var(--brand-yellow);
        }

        .progress-labels {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 6px;
            margin-top: 9px;
            color: #BBBBBB;
            font-size: 10px;
        }

        .progress-labels span:nth-child(2) {
            text-align: center;
        }

        .progress-labels span:last-child {
            text-align: right;
        }

        .progress-labels .active {
            color: var(--brand-yellow);
            font-weight: 600;
        }

        /* ========================================
           MAIN CONTENT
        ======================================== */

        .card-content {
            padding: 32px;
        }

        .request-summary {
            padding: 4px 18px;
            margin-bottom: 30px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
        }

        .summary-row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            padding: 13px 0;
            border-bottom: 1px solid var(--border);
        }

        .summary-row:last-child {
            border-bottom: 0;
        }

        .summary-label {
            flex-shrink: 0;
            color: var(--text-secondary);
            font-size: 12px;
        }

        .summary-value {
            min-width: 0;
            color: var(--text-primary);
            font-size: 13px;
            font-weight: 600;
            text-align: right;
            overflow-wrap: anywhere;
        }

        .request-number {
            font-size: 15px;
            font-weight: 700;
        }

        .summary-reason {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 5px;
        }

        .summary-reason .summary-value {
            text-align: left;
        }

        .section-heading {
            margin-bottom: 24px;
        }

        .section-heading h2 {
            margin: 0 0 5px;
            font-size: 20px;
            font-weight: 700;
            letter-spacing: -0.4px;
        }

        .section-heading p {
            margin: 0;
            font-size: 13px;
            color: var(--text-secondary);
        }

        /* ========================================
           FORM INPUTS
        ======================================== */

        .form-group {
            margin-bottom: 24px;
        }

        .form-label {
            display: block;
            margin-bottom: 8px;
            color: var(--text-primary);
            font-size: 13px;
            font-weight: 700;
        }

        .required {
            color: var(--danger);
            margin-left: 2px;
        }

        .input-wrapper {
            position: relative;
        }

        .input-icon {
            position: absolute;
            top: 50%;
            left: 15px;
            transform: translateY(-50%);
            pointer-events: none;
            color: var(--text-muted);
        }

        .input-icon .icon {
            width: 19px;
            height: 19px;
        }

        .form-input {
            display: block;
            width: 100%;
            min-width: 0;
            min-height: 52px;
            padding: 13px 14px 13px 44px;

            background: var(--white);
            border: 1px solid var(--border-dark);
            border-radius: var(--radius-sm);
            color: var(--text-primary);
            font-size: 15px;

            outline: none;
            transition:
                border-color 0.2s ease,
                box-shadow 0.2s ease,
                background 0.2s ease;
        }

        .form-input::placeholder {
            color: #858585;
        }

        .form-input:hover {
            border-color: #999999;
        }

        .form-input:focus {
            border-color: #BD9200;
            box-shadow: 0 0 0 4px rgba(255, 201, 40, 0.2);
        }

        .form-input.is-invalid {
            border-color: var(--danger);
        }

        .form-input.is-invalid:focus {
            box-shadow: 0 0 0 4px rgba(185, 28, 28, 0.1);
        }

        input[type="date"] {
            appearance: auto;
            -webkit-appearance: auto;
        }

        input[type="date"]::-webkit-calendar-picker-indicator {
            cursor: pointer;
            opacity: 0.65;
        }

        .field-helper {
            margin: 7px 0 0;
            color: var(--text-muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .field-error {
            margin: 7px 0 0;
            color: var(--danger);
            font-size: 12px;
            font-weight: 600;
        }

        /* ========================================
           VALIDATION ERROR
        ======================================== */

        .error-box {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 15px;
            margin-bottom: 24px;
            background: var(--danger-light);
            border: 1px solid #FECACA;
            border-radius: var(--radius-sm);
            color: var(--danger);
        }

        .error-box strong {
            display: block;
            margin-bottom: 3px;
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
            margin: 28px 0 24px;
            background: var(--yellow-light);
            border: 1px solid var(--yellow-border);
            border-radius: var(--radius-md);
        }

        .security-icon {
            width: 36px;
            height: 36px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #FFE7A0;
            color: #765600;
            border-radius: var(--radius-sm);
        }

        .security-notice strong {
            display: block;
            margin-bottom: 4px;
            color: #594409;
            font-size: 13px;
        }

        .security-notice p {
            margin: 0;
            color: #786838;
            font-size: 12px;
            line-height: 1.7;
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
            padding: 13px 20px;
            border: 1px solid transparent;
            border-radius: var(--radius-sm);
            font-size: 14px;
            font-weight: 700;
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
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.12);
        }

        .button-primary:active:not(:disabled) {
            transform: translateY(1px);
        }

        .button-primary .icon {
            color: var(--brand-yellow);
        }

        .button-secondary {
            background: var(--white);
            border-color: var(--border-dark);
            color: var(--primary);
        }

        .button-secondary:hover:not(:disabled) {
            background: var(--surface);
        }

        .button-full {
            width: 100%;
            min-height: 54px;
        }

        .privacy-caption {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 7px;
            margin: 16px 0 0;
            text-align: center;
            color: var(--text-secondary);
            font-size: 11px;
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
            border: 0;
            border-radius: 18px;
            background: var(--white);
            color: var(--text-primary);
            box-shadow: 0 24px 80px rgba(0, 0, 0, 0.25);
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
            margin-bottom: 15px;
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
            border: 1px solid #555555;
            border-radius: 7px;
            color: var(--white);
            background: transparent;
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
        }

        .preview-card {
            padding: 4px 16px;
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            background: var(--surface);
        }

        .preview-row {
            padding: 13px 0;
            border-bottom: 1px solid var(--border);
        }

        .preview-row:last-child {
            border-bottom: 0;
        }

        .preview-label {
            display: block;
            margin-bottom: 5px;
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

        .modal-warning {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 14px;
            margin-top: 18px;
            background: var(--yellow-light);
            border: 1px solid var(--yellow-border);
            border-radius: var(--radius-sm);
            color: #786838;
            font-size: 12px;
        }

        .modal-warning p {
            margin: 0;
        }

        .modal-warning .icon {
            color: #886500;
        }

        .modal-footer {
            display: grid;
            grid-template-columns: 1fr 1.4fr;
            gap: 12px;
            padding: 20px 24px;
            border-top: 1px solid var(--border);
            background: var(--surface);
        }

        /* ========================================
           LOADING STATE
        ======================================== */

        .spinner {
            display: inline-block;
            width: 17px;
            height: 17px;
            border: 2px solid rgba(255, 255, 255, 0.3);
            border-top-color: var(--brand-yellow);
            border-radius: 50%;
            animation: spin 0.7s linear infinite;
        }

        .spinner[hidden],
        [hidden] {
            display: none !important;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

        /* ========================================
           FOOTER
        ======================================== */

        .site-footer {
            padding: 30px 16px 12px;
            text-align: center;
        }

        .footer-tagline {
            margin: 0 0 10px;
            color: var(--text-primary);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.8px;
        }

        .footer-link {
            display: inline-block;
            color: var(--text-secondary);
            font-size: 12px;
        }

        .footer-link:hover {
            text-decoration: underline;
            color: var(--primary);
        }

        .copyright {
            margin: 10px 0 0;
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
                letter-spacing: 1.5px;
                line-height: 13px;
            }

            .secure-portal {
                font-size: 10px;
                gap: 5px;
            }

            .page-container {
                padding: 28px 14px 20px;
            }

            .hero {
                padding: 24px 22px;
            }

            .hero h1 {
                font-size: 28px;
                letter-spacing: -0.8px;
            }

            .hero-description {
                font-size: 13px;
            }

            .hero-icon {
                width: 44px;
                height: 44px;
            }

            .approved-badge {
                font-size: 9px;
            }

            .card-content {
                padding: 24px 20px;
            }

            .request-summary {
                padding: 4px 14px;
            }

            .summary-row {
                gap: 12px;
            }

            .summary-label,
            .summary-value {
                font-size: 12px;
            }

            .section-heading h2 {
                font-size: 19px;
            }

            .form-input {
                font-size: 16px;
            }

            .security-notice {
                padding: 14px;
                gap: 10px;
            }

            .privacy-caption {
                font-size: 10px;
            }

            .modal-header,
            .modal-body {
                padding: 20px;
            }

            .modal-footer {
                padding: 16px 20px;
            }

            .modal-footer .button {
                padding: 12px;
                font-size: 13px;
            }

        }

        @media (max-width: 360px) {

            .secure-portal span {
                display: none;
            }

            .summary-row:not(.summary-reason) {
                flex-wrap: wrap;
                gap: 3px;
            }

            .summary-value {
                text-align: left;
            }

            .modal-footer {
                grid-template-columns: 1fr;
            }

        }

        @media (prefers-reduced-motion: reduce) {

            *,
            *::before,
            *::after {
                animation-duration: 0.01ms !important;
                transition-duration: 0.01ms !important;
                scroll-behavior: auto !important;
            }

        }
    </style>

</head>

<body>

    @php

        $frontendUrl = config('app.frontend_url') ?: 'https://www.indiekonnect.com';

        $logoUrl = rtrim(config('app.url'), '/') . '/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png';

        $needsName = $req->needsNameUpdate();

        $needsDob = $req->needsDobUpdate();

        $maxDob = now()->subYears(18)->format('Y-m-d');

    @endphp

    <!-- ========================================
         BRAND HEADER
    ========================================= -->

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
    ========================================= -->

    <main class="page-container">

        <div class="page-context">

            <span>Account</span>

            <span aria-hidden="true">/</span>

            <strong>Profile Correction</strong>

        </div>

        <article class="correction-card">

            <div class="brand-accent"></div>

            <!-- Hero -->

            <section class="hero">

                <div class="hero-top">

                    <div class="hero-icon">

                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                            <circle cx="9" cy="7" r="4" />

                            <path d="M2 21v-2a7 7 0 0 1 11-5.7" />

                            <path d="m16 13 4 4" />

                            <path d="m14 21 1-4 5-5 3 3-5 5-4 1z" />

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
                    Profile Correction
                </p>

                <h1>

                    @if ($needsName && $needsDob)
                        Update your name &amp; date of birth.
                    @elseif ($needsName)
                        Update your full name.
                    @elseif ($needsDob)
                        Update your date of birth.
                    @else
                        Profile correction.
                    @endif

                </h1>

                <p class="hero-description">

                    Keep your IndieKonnect profile accurate by
                    updating your approved personal information.

                </p>

                <!-- Progress -->

                <div class="progress-container" aria-label="Request approved. Profile update pending.">

                    <div class="progress-track" aria-hidden="true">

                        <span class="progress-segment completed"></span>

                        <span class="progress-segment completed"></span>

                        <span class="progress-segment"></span>

                    </div>

                    <div class="progress-labels" aria-hidden="true">

                        <span>Requested</span>

                        <span class="active">Approved</span>

                        <span>Complete</span>

                    </div>

                </div>

            </section>


            <!-- ========================================
                 FORM CONTENT
            ========================================= -->

            <div class="card-content">

                <!-- Request summary -->

                <div class="request-summary">

                    <div class="summary-row">

                        <span class="summary-label">
                            Request reference
                        </span>

                        <span class="summary-value request-number">

                            #{{ $req->id }}

                        </span>

                    </div>

                    <div class="summary-row">

                        <span class="summary-label">
                            Registered email
                        </span>

                        <span class="summary-value">

                            {{ $req->user->email }}

                        </span>

                    </div>

                    <div class="summary-row summary-reason">

                        <span class="summary-label">
                            Reason for correction
                        </span>

                        <span class="summary-value">

                            {{ $req->reason_label }}

                        </span>

                    </div>

                </div>


                <!-- Section heading -->

                <div class="section-heading">

                    <h2>Personal information</h2>

                    <p>
                        Enter your correct details as per your
                        official records.
                    </p>

                </div>


                <!-- Server validation errors -->

                @if ($errors->any())
                    <div class="error-box" role="alert">

                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                            <circle cx="12" cy="12" r="10" />

                            <path d="M12 8v4" />

                            <path d="M12 16h.01" />

                        </svg>

                        <div>

                            <strong>Please check your information</strong>

                            <p>{{ $errors->first() }}</p>

                        </div>

                    </div>
                @endif


                <!-- Update form -->

                <form method="POST" action="{{ route('correction.update', $token) }}" id="correctionForm">

                    @csrf


                    <!-- Full name -->

                    @if ($needsName)
                        <div class="form-group">

                            <label for="full_name" class="form-label">

                                Full name
                                <span class="required">*</span>

                            </label>

                            <div class="input-wrapper">

                                <span class="input-icon">

                                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                        <circle cx="12" cy="8" r="4" />

                                        <path d="M4 21v-2a8 8 0 0 1 16 0v2" />

                                    </svg>

                                </span>

                                <input type="text" name="full_name" id="full_name"
                                    class="form-input @error('full_name') is-invalid @enderror"
                                    value="{{ old('full_name', $req->full_name) }}" placeholder="Enter your full name"
                                    autocomplete="name"
                                    aria-describedby="nameHelper @error('full_name') nameError @enderror"
                                    @error('full_name')
                                        aria-invalid="true"
                                    @enderror
                                    required>

                            </div>

                            <p class="field-helper" id="nameHelper">

                                Enter your name exactly as it appears
                                on your official documents.

                            </p>

                            @error('full_name')
                                <p class="field-error" id="nameError">

                                    {{ $message }}

                                </p>
                            @enderror

                        </div>
                    @endif


                    <!-- Date of birth -->

                    @if ($needsDob)
                        <div class="form-group">

                            <label for="date_of_birth" class="form-label">

                                Date of birth
                                <span class="required">*</span>

                            </label>

                            <div class="input-wrapper">

                                <span class="input-icon">

                                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                        <rect x="3" y="5" width="18" height="16" rx="2" />

                                        <path d="M16 3v4M8 3v4M3 10h18" />

                                    </svg>

                                </span>

                                <input type="date" name="date_of_birth" id="date_of_birth"
                                    class="form-input @error('date_of_birth') is-invalid @enderror"
                                    value="{{ old('date_of_birth', optional($req->date_of_birth ?? $req->user->date_of_birth)->format('Y-m-d')) }}"
                                    max="{{ $maxDob }}" autocomplete="bday"
                                    aria-describedby="dobHelper @error('date_of_birth') dobError @enderror"
                                    @error('date_of_birth')
                                        aria-invalid="true"
                                    @enderror
                                    required>

                            </div>

                            <p class="field-helper" id="dobHelper">

                                You must be at least 18 years old.

                            </p>

                            @error('date_of_birth')
                                <p class="field-error" id="dobError">

                                    {{ $message }}

                                </p>
                            @enderror

                        </div>
                    @endif


                    <!-- Security notice -->

                    <div class="security-notice">

                        <div class="security-icon">

                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z" />

                                <path d="m9 12 2 2 4-4" />

                            </svg>

                        </div>

                        <div>

                            <strong>One-time update</strong>

                            <p>

                                This secure link can only be used once.
                                Please verify your information carefully
                                before submitting your changes.

                            </p>

                        </div>

                    </div>


                    @if ($needsName || $needsDob)
                        <!-- Primary save button -->

                        <button type="submit" id="saveBtn" class="button button-primary button-full">

                            <span class="spinner" id="saveSpinner" aria-hidden="true" hidden>
                            </span>

                            <span id="saveBtnText">

                                Review &amp; Save Details

                            </span>

                            <svg class="icon" id="saveArrow" viewBox="0 0 24 24" aria-hidden="true">

                                <path d="M5 12h14" />

                                <path d="m12 5 7 7-7 7" />

                            </svg>

                        </button>
                    @else
                        <div class="error-box" role="alert">

                            <div>

                                <strong>No editable fields available</strong>

                                <p>
                                    Please contact customer support
                                    for assistance with this request.
                                </p>

                            </div>

                        </div>
                    @endif

                    <noscript>

                        <p class="field-helper">

                            JavaScript is disabled. Please verify all
                            your information before submitting the form.

                        </p>

                    </noscript>

                </form>


                <!-- Privacy information -->

                <div class="privacy-caption">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <rect x="4" y="11" width="16" height="10" rx="2" />

                        <path d="M8 11V7a4 4 0 0 1 8 0v4" />

                    </svg>

                    <span>

                        Your personal information is kept confidential.

                    </span>

                </div>

            </div>

        </article>


        <!-- ========================================
             FOOTER
        ========================================= -->

        <footer class="site-footer">

            <p class="footer-tagline">

                CONNECT BEYOND BOUNDARIES

            </p>

            <a href="{{ $frontendUrl }}" class="footer-link">

                {{ parse_url($frontendUrl, PHP_URL_HOST) ?: 'www.indiekonnect.com' }}

            </a>

            <p class="copyright">

                &copy; {{ date('Y') }} IndieKonnect.
                All rights reserved.

            </p>

        </footer>

    </main>


    <!-- ========================================
         CONFIRMATION MODAL
    ========================================= -->

    <dialog id="confirmModal" class="confirmation-modal" aria-labelledby="modalTitle"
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

                        <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z" />

                        <path d="m9 12 2 2 4-4" />

                    </svg>

                </div>

                <h2 id="modalTitle">

                    Confirm your update

                </h2>

                <p>One final step before saving your details.</p>

            </div>


            <div class="modal-body">

                <p class="modal-description" id="modalDescription">

                    Please review your updated information carefully
                    and confirm that all the details are correct.

                </p>


                <!-- Dynamic preview -->

                <div class="preview-card">

                    @if ($needsName)
                        <div class="preview-row">

                            <span class="preview-label">

                                Updated full name

                            </span>

                            <strong class="preview-value" id="previewName">

                            </strong>

                        </div>
                    @endif

                    @if ($needsDob)
                        <div class="preview-row">

                            <span class="preview-label">

                                Updated date of birth

                            </span>

                            <strong class="preview-value" id="previewDob">

                            </strong>

                        </div>
                    @endif

                </div>


                <!-- Final warning -->

                <div class="modal-warning">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <path d="M10.3 3.9 2 18a2 2 0 0 0 1.7 3h16.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z" />

                        <path d="M12 9v4M12 17h.01" />

                    </svg>

                    <p>

                        <strong>This action cannot be undone using this link.</strong>

                        Once submitted successfully, your secure
                        update link will become invalid.

                    </p>

                </div>

            </div>


            <!-- Modal actions -->

            <div class="modal-footer">

                <button type="button" id="cancelBtn" class="button button-secondary" autofocus>

                    Go Back

                </button>

                <button type="button" id="confirmBtn" class="button button-primary">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <path d="m5 12 4 4L19 6" />

                    </svg>

                    Confirm &amp; Save

                </button>

            </div>

        </div>

    </dialog>


    <!-- ========================================
         JAVASCRIPT
    ========================================= -->

    <script>
        (function() {

            'use strict';

            const form = document.getElementById('correctionForm');

            const modal = document.getElementById('confirmModal');

            const nameInput = document.getElementById('full_name');

            const dobInput = document.getElementById('date_of_birth');

            const previewName = document.getElementById('previewName');

            const previewDob = document.getElementById('previewDob');

            const saveBtn = document.getElementById('saveBtn');

            const saveBtnText = document.getElementById('saveBtnText');

            const saveSpinner = document.getElementById('saveSpinner');

            const saveArrow = document.getElementById('saveArrow');

            const cancelBtn = document.getElementById('cancelBtn');

            const confirmBtn = document.getElementById('confirmBtn');

            const closeModalBtn = document.getElementById('closeModalBtn');


            if (!form || !modal || !saveBtn) {
                return;
            }


            let confirmed = false;

            let isSubmitting = false;

            let previousBodyOverflow = '';


            /* ========================================
               FORMAT DATE WITHOUT TIMEZONE SHIFT
            ======================================== */

            function formatDate(value) {

                if (!value) {
                    return '';
                }

                const parts = value.split('-');

                if (parts.length !== 3) {
                    return value;
                }

                const year = parts[0];

                const month = Number(parts[1]);

                const day = parts[2];

                const months = [
                    'Jan', 'Feb', 'Mar', 'Apr',
                    'May', 'Jun', 'Jul', 'Aug',
                    'Sep', 'Oct', 'Nov', 'Dec'
                ];

                if (month < 1 || month > 12) {
                    return value;
                }

                return `${day} ${months[month - 1]} ${year}`;

            }


            /* ========================================
               FORM VALIDATION
            ======================================== */

            function validateForm() {

                if (nameInput) {

                    nameInput.setCustomValidity('');

                    const fullName = nameInput.value.trim();

                    if (!fullName) {

                        nameInput.setCustomValidity(
                            'Please enter your full name.'
                        );

                    } else {

                        nameInput.value = fullName;

                    }

                }


                if (dobInput) {

                    dobInput.setCustomValidity('');

                    if (!dobInput.value) {

                        dobInput.setCustomValidity(
                            'Please select your date of birth.'
                        );

                    } else if (
                        dobInput.max &&
                        dobInput.value > dobInput.max
                    ) {

                        dobInput.setCustomValidity(
                            'You must be at least 18 years old.'
                        );

                    }

                }


                return form.reportValidity();

            }


            /* Clear custom validation while editing */

            if (nameInput) {

                nameInput.addEventListener('input', function() {

                    nameInput.setCustomValidity('');

                });

            }


            if (dobInput) {

                dobInput.addEventListener('input', function() {

                    dobInput.setCustomValidity('');

                });

            }


            /* ========================================
               OPEN CONFIRMATION MODAL
            ======================================== */

            function openModal() {

                if (previewName && nameInput) {

                    previewName.textContent = nameInput.value.trim();

                }


                if (previewDob && dobInput) {

                    previewDob.textContent = formatDate(dobInput.value);

                }


                /*
                 * Fallback confirmation for browsers
                 * that do not support native dialogs.
                 */

                if (typeof modal.showModal !== 'function') {

                    const details = [];

                    if (nameInput) {

                        details.push(
                            'Full Name: ' + nameInput.value.trim()
                        );

                    }

                    if (dobInput) {

                        details.push(
                            'Date of Birth: ' + formatDate(dobInput.value)
                        );

                    }

                    const message =
                        'Please confirm your updated information:\n\n' +
                        details.join('\n') +
                        '\n\nThis link can only be used once. Proceed?';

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
               CLOSE CONFIRMATION MODAL
            ======================================== */

            function closeModal() {

                if (modal.open) {

                    modal.close();

                }

            }


            modal.addEventListener('close', function() {

                document.body.style.overflow = previousBodyOverflow;

                if (!isSubmitting) {

                    saveBtn.focus();

                }

            });


            /* ========================================
               SUBMISSION LOADING STATE
            ======================================== */

            function setLoading() {

                isSubmitting = true;

                saveBtn.disabled = true;

                confirmBtn.disabled = true;

                form.setAttribute('aria-busy', 'true');

                saveBtnText.textContent = 'Saving your details...';

                saveSpinner.hidden = false;

                saveArrow.hidden = true;

            }


            /* ========================================
               CONFIRMED FORM SUBMISSION
            ======================================== */

            function submitConfirmedForm() {

                if (isSubmitting) {
                    return;
                }

                closeModal();

                if (!validateForm()) {
                    return;
                }

                confirmed = true;

                /*
                 * requestSubmit preserves native
                 * browser validation and submit events.
                 */

                if (typeof form.requestSubmit === 'function') {

                    form.requestSubmit(saveBtn);

                } else {

                    setLoading();

                    form.submit();

                }

            }


            /* ========================================
               HANDLE FORM SUBMIT
            ======================================== */

            form.addEventListener('submit', function(event) {

                if (isSubmitting) {

                    event.preventDefault();

                    return;

                }


                if (confirmed) {

                    confirmed = false;

                    if (!validateForm()) {

                        event.preventDefault();

                        return;

                    }

                    setLoading();

                    return;

                }


                event.preventDefault();

                if (!validateForm()) {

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


            /* Close when clicking outside modal */

            modal.addEventListener('click', function(event) {

                if (event.target !== modal) {
                    return;
                }

                const bounds = modal.getBoundingClientRect();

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
             * Native dialog supports Escape key
             * and keyboard focus management.
             */


            /* ========================================
               RESTORE STATE ON BROWSER BACK
            ======================================== */

            window.addEventListener('pageshow', function() {

                confirmed = false;

                isSubmitting = false;

                saveBtn.disabled = false;

                confirmBtn.disabled = false;

                saveBtnText.textContent = 'Review & Save Details';

                saveSpinner.hidden = true;

                saveArrow.hidden = false;

                form.removeAttribute('aria-busy');

                closeModal();

            });

        })();
    </script>

</body>

</html>
