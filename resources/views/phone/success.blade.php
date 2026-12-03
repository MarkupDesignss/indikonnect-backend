<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="robots" content="noindex, nofollow, noarchive">

    <meta name="referrer" content="no-referrer">

    <meta name="theme-color" content="#141414">

    <title>Phone Number Updated Successfully | IndieKonnect</title>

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

            --success: #16803C;
            --success-light: #EDF8F0;
            --success-border: #CDE9D3;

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

        a {
            color: inherit;
            text-decoration: none;
            -webkit-tap-highlight-color: transparent;
        }

        a:focus-visible {
            outline: 3px solid var(--brand-yellow);
            outline-offset: 4px;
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
            border-left: 1px solid #D4D4D4;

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

            color: var(--text-secondary);
            font-size: 12px;
        }

        .page-context strong {
            color: var(--text-primary);
        }

        .success-card {
            overflow: hidden;

            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);

            box-shadow: var(--shadow);

            animation: card-enter 0.5s ease-out;
        }

        @keyframes card-enter {

            from {
                opacity: 0;
                transform: translateY(14px);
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
           PREMIUM SUCCESS HERO
        ======================================== */

        .hero {
            position: relative;
            overflow: hidden;

            padding: 24px 32px 36px;

            background: var(--primary);
            color: var(--white);

            text-align: center;
        }

        .hero::before {
            content: "";
            position: absolute;

            width: 280px;
            height: 280px;

            top: -150px;
            right: -145px;

            border: 36px solid rgba(255, 201, 40, 0.045);
            border-radius: 50%;

            pointer-events: none;
        }

        .hero::after {
            content: "";
            position: absolute;

            width: 280px;
            height: 280px;

            bottom: -170px;
            left: -155px;

            border: 35px solid rgba(255, 201, 40, 0.045);
            border-radius: 50%;

            pointer-events: none;
        }

        .hero-illustration {
            position: relative;

            width: 100%;
            max-width: 320px;

            margin: 0 auto 14px;
        }

        .hero-illustration svg {
            display: block;
            width: 100%;
            height: auto;
        }


        /* ========================================
           SUCCESS ILLUSTRATION ANIMATIONS
        ======================================== */

        .success-ring {
            transform-box: fill-box;
            transform-origin: center;

            animation: ring-enter 0.6s ease-out both;
        }

        @keyframes ring-enter {

            from {
                opacity: 0;
                transform: scale(0.7);
            }

            to {
                opacity: 1;
                transform: scale(1);
            }

        }

        .phone-illustration {
            animation: phone-enter 0.5s ease-out 0.15s both;
        }

        @keyframes phone-enter {

            from {
                opacity: 0;
                transform: translateY(8px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }

        }

        .success-tick {
            stroke-dasharray: 40;
            stroke-dashoffset: 0;

            animation: draw-check 0.65s ease-out 0.35s both;
        }

        @keyframes draw-check {

            from {
                stroke-dashoffset: 40;
            }

            to {
                stroke-dashoffset: 0;
            }

        }

        .success-indicator {
            transform-box: fill-box;
            transform-origin: center;

            animation: indicator-enter 0.4s ease-out 0.7s both;
        }

        @keyframes indicator-enter {

            from {
                opacity: 0;
                transform: scale(0);
            }

            to {
                opacity: 1;
                transform: scale(1);
            }

        }

        .decoration {
            animation: decoration-enter 0.6s ease-out 0.4s both;
        }

        @keyframes decoration-enter {

            from {
                opacity: 0;
            }

            to {
                opacity: 0.65;
            }

        }

        .eyebrow {
            position: relative;

            margin: 0 0 12px;

            color: var(--brand-yellow);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 2px;
            text-transform: uppercase;
        }

        .hero h1 {
            position: relative;

            margin: 0;

            color: var(--white);
            font-size: 34px;
            line-height: 1.25;
            font-weight: 700;
            letter-spacing: -1.1px;
        }

        .hero-description {
            position: relative;

            max-width: 410px;
            margin: 14px auto 0;

            color: #C5C5C5;
            font-size: 14px;
            line-height: 1.7;
        }


        /* ========================================
           MAIN CARD CONTENT
        ======================================== */

        .card-body {
            padding: 32px;
        }

        .status-container {
            display: flex;
            justify-content: center;

            margin-bottom: 20px;
        }

        .success-status {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;

            padding: 8px 13px;

            background: var(--success-light);
            border: 1px solid var(--success-border);
            border-radius: 30px;

            color: var(--success);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.5px;
        }

        .success-status .icon {
            width: 16px;
            height: 16px;
        }

        .intro-text {
            max-width: 440px;
            margin: 0 auto 28px;

            color: var(--text-secondary);
            font-size: 14px;
            line-height: 1.8;

            text-align: center;
        }


        /* ========================================
           VERIFICATION PROGRESS
        ======================================== */

        .verification-card {
            padding: 22px 18px;
            margin-bottom: 26px;

            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
        }

        .verification-card h2 {
            margin: 0 0 24px;

            color: var(--text-primary);
            font-size: 15px;
            font-weight: 700;
        }

        .verification-steps {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));

            margin: 0;
            padding: 0;

            list-style: none;
        }

        .verification-step {
            position: relative;
            min-width: 0;

            text-align: center;
        }

        .verification-step:not(:last-child)::after {
            content: "";

            position: absolute;
            z-index: 0;

            top: 18px;
            left: 50%;

            width: 100%;
            height: 2px;

            background: var(--brand-yellow);
        }

        .step-icon {
            position: relative;
            z-index: 1;

            width: 38px;
            height: 38px;

            margin: 0 auto 12px;

            display: flex;
            align-items: center;
            justify-content: center;

            background: var(--brand-yellow);
            border: 3px solid var(--surface);
            border-radius: 50%;

            color: var(--primary);
        }

        .step-icon .icon {
            width: 17px;
            height: 17px;
            stroke-width: 2.5;
        }

        .step-title {
            display: block;

            margin: 0 4px 4px;

            color: var(--text-primary);
            font-size: 11px;
            font-weight: 700;
            line-height: 1.5;
        }

        .step-status {
            display: block;

            color: var(--success);
            font-size: 10px;
            line-height: 1.5;
        }


        /* ========================================
           SECURITY NOTICE
        ======================================== */

        .security-notice {
            display: flex;
            align-items: flex-start;
            gap: 12px;

            padding: 18px;
            margin-bottom: 26px;

            background: var(--yellow-light);
            border: 1px solid var(--yellow-border);
            border-radius: var(--radius-md);
        }

        .security-icon {
            width: 38px;
            height: 38px;

            flex-shrink: 0;

            display: flex;
            align-items: center;
            justify-content: center;

            background: #FFE7A0;
            color: #765600;

            border-radius: var(--radius-sm);
        }

        .security-icon .icon {
            width: 21px;
            height: 21px;
        }

        .security-content strong {
            display: block;

            margin-bottom: 5px;

            color: #594409;
            font-size: 13px;
            font-weight: 700;
        }

        .security-content p {
            margin: 0;

            color: #786838;
            font-size: 12px;
            line-height: 1.75;
        }


        /* ========================================
           PRIMARY ACTION BUTTON
        ======================================== */

        .button-primary {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;

            width: 100%;
            min-height: 54px;

            padding: 15px 20px;

            background: var(--primary);
            border: 1px solid var(--primary);
            border-radius: var(--radius-sm);

            color: var(--white);
            font-size: 14px;
            font-weight: 700;
            line-height: 1.5;

            text-align: center;
            cursor: pointer;

            transition:
                background 0.2s ease,
                transform 0.2s ease,
                box-shadow 0.2s ease;
        }

        .button-primary:hover {
            background: var(--primary-hover);

            box-shadow:
                0 6px 18px rgba(0, 0, 0, 0.12);
        }

        .button-primary:active {
            transform: translateY(1px);
        }

        .button-primary .home-icon {
            width: 18px;
            height: 18px;
        }

        .button-primary .arrow-icon {
            width: 19px;
            height: 19px;

            color: var(--brand-yellow);

            transition: transform 0.2s ease;
        }

        .button-primary:hover .arrow-icon {
            transform: translateX(4px);
        }


        /* ========================================
           CLOSE WINDOW INFORMATION
        ======================================== */

        .close-window-note {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 7px;

            margin: 17px 0 0;

            color: var(--text-secondary);
            font-size: 12px;
            line-height: 1.6;

            text-align: center;
        }

        .close-window-note .icon {
            width: 14px;
            height: 14px;
        }


        /* ========================================
           THANK YOU FOOTER
        ======================================== */

        .thank-you-footer {
            padding: 24px 20px;

            background: var(--surface);
            border-top: 1px solid var(--border);

            text-align: center;
        }

        .thank-you-footer h2 {
            margin: 0 0 7px;

            color: var(--text-primary);
            font-size: 13px;
            line-height: 1.6;
            font-weight: 700;
        }

        .thank-you-footer p {
            margin: 0;

            color: var(--text-secondary);
            font-size: 11px;
            line-height: 1.7;
        }


        /* ========================================
           WEBSITE FOOTER
        ======================================== */

        .site-footer {
            padding: 30px 16px 24px;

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

            .success-card {
                border-radius: 16px;
            }

            .hero {
                padding: 20px 20px 28px;
            }

            .hero-illustration {
                max-width: 260px;
                margin-bottom: 10px;
            }

            .hero h1 {
                font-size: 28px;
                letter-spacing: -0.7px;
            }

            .hero-description {
                font-size: 13px;
            }

            .eyebrow {
                font-size: 9px;
                letter-spacing: 1.5px;
            }

            .card-body {
                padding: 24px 20px;
            }

            .intro-text {
                font-size: 13px;
                margin-bottom: 24px;
            }

            .verification-card {
                padding: 20px 12px;
            }

            .verification-card h2 {
                font-size: 14px;
            }

            .step-title {
                font-size: 10px;
            }

            .step-status {
                font-size: 9px;
            }

            .security-notice {
                padding: 14px;
                gap: 10px;
            }

            .security-icon {
                width: 34px;
                height: 34px;
            }

            .thank-you-footer {
                padding: 20px 16px;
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

            .button-primary {
                padding: 14px 12px;
                font-size: 13px;
            }

            .close-window-note {
                font-size: 11px;
            }

        }


        /* ========================================
           ACCESSIBILITY: REDUCED MOTION
        ======================================== */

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


            <!-- Secure portal label -->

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
         MAIN PAGE CONTENT
    ======================================== -->

    <main class="page-container">


        <!-- Page context -->

        <div class="page-context">

            <span>Account</span>

            <span aria-hidden="true">/</span>

            <span>Phone Verification</span>

            <span aria-hidden="true">/</span>

            <strong>Completed</strong>

        </div>


        <article class="success-card">

            <div class="brand-accent"></div>


            <!-- =================================
                 SUCCESS HERO
            ================================= -->

            <section class="hero">


                <!-- Animated phone success illustration -->

                <div class="hero-illustration">

                    <svg viewBox="0 0 320 180" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">


                        <!-- Decorative background rings -->

                        <circle cx="160" cy="90" r="82" fill="#FFC928" opacity="0.04" />

                        <circle cx="160" cy="90" r="68" fill="none" stroke="#FFC928"
                            stroke-opacity="0.25" stroke-dasharray="4 7" />

                        <circle cx="160" cy="90" r="55" fill="#FFC928" opacity="0.13" />


                        <!-- Main yellow success circle -->

                        <circle class="success-ring" cx="160" cy="90" r="46" fill="#FFC928" />


                        <!-- Phone outline -->

                        <g class="phone-illustration" fill="none" stroke="#141414" stroke-width="3.5"
                            stroke-linecap="round" stroke-linejoin="round">

                            <rect x="141" y="58" width="38" height="64" rx="8" />

                            <path d="M155 66h10" stroke-width="2.5" />

                            <path d="M156 114h8" stroke-width="2.5" />


                            <!-- Animated phone checkmark -->

                            <path class="success-tick" d="M150 90l7 7 14-15" />

                        </g>


                        <!-- Verified success indicator -->

                        <g class="success-indicator">

                            <circle cx="194" cy="123" r="17" fill="#16803C" stroke="#141414"
                                stroke-width="4" />

                            <path d="M186 123l5 5 10-11" fill="none" stroke="#FFFFFF" stroke-width="2.5"
                                stroke-linecap="round" stroke-linejoin="round" />

                        </g>


                        <!-- Celebration decorations -->

                        <g class="decoration" stroke="#FFC928" stroke-width="1.8" stroke-linecap="round">

                            <path d="M64 38v10M59 43h10" />

                            <path d="M241 38v12M235 44h12" />

                            <path d="M77 121v10M72 126h10" />

                            <path d="M249 127v10M244 132h10" />

                            <path d="M118 11v8M114 15h8" />

                            <path d="M222 156v8M218 160h8" />

                        </g>


                        <g class="decoration" fill="#FFC928">

                            <circle cx="96" cy="69" r="3" />

                            <circle cx="228" cy="83" r="3" />

                            <circle cx="117" cy="161" r="2" />

                            <rect x="99" y="147" width="6" height="6" rx="1"
                                transform="rotate(30 102 150)" />

                            <rect x="221" y="18" width="6" height="6" rx="1"
                                transform="rotate(25 224 21)" />

                        </g>

                    </svg>

                </div>


                <p class="eyebrow">

                    Account Verification Complete

                </p>


                <h1>

                    Phone number updated<br>
                    successfully.

                </h1>


                <p class="hero-description">

                    You're all set! Your contact
                    information is up to date.

                </p>

            </section>


            <!-- =================================
                 SUCCESS CONTENT
            ================================= -->

            <div class="card-body">


                <!-- Success status -->

                <div class="status-container">

                    <span class="success-status">

                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                            <circle cx="12" cy="12" r="10" />

                            <path d="m8 12 3 3 5-6" />

                        </svg>

                        VERIFICATION SUCCESSFUL

                    </span>

                </div>


                <!-- Confirmation message -->

                <p class="intro-text">

                    Your new phone number has been
                    successfully verified and updated
                    in your IndieKonnect account.

                    No further action is required.

                </p>


                <!-- =================================
                     COMPLETED VERIFICATION TRACKER
                ================================= -->

                <section class="verification-card" aria-labelledby="verificationHeading">

                    <h2 id="verificationHeading">

                        Verification status

                    </h2>


                    <ol class="verification-steps">


                        <!-- Phone number submitted -->

                        <li class="verification-step">

                            <div class="step-icon">

                                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                    <path d="m5 12 4 4L19 6" />

                                </svg>

                            </div>


                            <span class="step-title">

                                Phone number<br>
                                submitted

                            </span>


                            <span class="step-status">

                                Completed

                            </span>

                        </li>


                        <!-- OTP verified -->

                        <li class="verification-step">

                            <div class="step-icon">

                                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                    <path d="m5 12 4 4L19 6" />

                                </svg>

                            </div>


                            <span class="step-title">

                                OTP<br>
                                verified

                            </span>


                            <span class="step-status">

                                Completed

                            </span>

                        </li>


                        <!-- Phone number updated -->

                        <li class="verification-step">

                            <div class="step-icon">

                                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                    <path d="m5 12 4 4L19 6" />

                                </svg>

                            </div>


                            <span class="step-title">

                                Number<br>
                                updated

                            </span>


                            <span class="step-status">

                                Completed

                            </span>

                        </li>

                    </ol>

                </section>


                <!-- =================================
                     ACCOUNT SECURITY NOTICE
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

                            Your account security matters

                        </strong>


                        <p>

                            If you did not authorize this
                            phone number change, please
                            contact our customer support
                            team immediately.

                            Never share your password
                            or OTP with anyone.

                        </p>

                    </div>

                </div>


                <!-- =================================
                     RETURN TO HOMEPAGE
                ================================= -->

                <a href="{{ $frontendUrl }}" class="button-primary">

                    <svg class="icon home-icon" viewBox="0 0 24 24" aria-hidden="true">

                        <path d="m3 10 9-7 9 7" />

                        <path d="M5 9v12h14V9" />

                        <path d="M9 21v-7h6v7" />

                    </svg>


                    <span>

                        Return to Homepage

                    </span>


                    <svg class="icon arrow-icon" viewBox="0 0 24 24" aria-hidden="true">

                        <path d="M5 12h14" />

                        <path d="m12 5 7 7-7 7" />

                    </svg>

                </a>


                <!-- Close window message -->

                <p class="close-window-note">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <rect x="3" y="5" width="18" height="14" rx="2" />

                        <path d="M3 9h18" />

                    </svg>


                    <span>

                        You may now safely close this window.

                    </span>

                </p>

            </div>


            <!-- =================================
                 THANK YOU FOOTER
            ================================= -->

            <div class="thank-you-footer">

                <h2>

                    Thank you for being a part of IndieKonnect.

                </h2>


                <p>

                    One Nation, One Network, Endless Possibilities.

                </p>

            </div>

        </article>


        <!-- =====================================
             WEBSITE FOOTER
        ===================================== -->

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

</body>

</html>
