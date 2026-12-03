<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="robots" content="noindex, nofollow, noarchive">

    <meta name="referrer" content="no-referrer">

    <meta name="theme-color" content="#141414">

    <title>Details Updated Successfully | IndieKonnect</title>

    <style>
        /* =========================================
           INDIEKONNECT DESIGN SYSTEM
        ========================================= */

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


        /* =========================================
           WEBSITE HEADER
        ========================================= */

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


        /* =========================================
           MAIN PAGE LAYOUT
        ========================================= */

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
                transform: translateY(15px);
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


        /* =========================================
           PREMIUM SUCCESS HERO
        ========================================= */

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
            width: 300px;
            height: 300px;
            top: -160px;
            right: -160px;

            border: 40px solid rgba(255, 201, 40, 0.045);
            border-radius: 50%;
            pointer-events: none;
        }

        .hero::after {
            content: "";
            position: absolute;
            width: 280px;
            height: 280px;
            bottom: -170px;
            left: -150px;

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


        /* =========================================
           SUCCESS ANIMATIONS
        ========================================= */

        .success-ring {
            transform-box: fill-box;
            transform-origin: center;

            animation: ring-enter 0.7s ease-out both;
        }

        @keyframes ring-enter {

            from {
                opacity: 0;
                transform: scale(0.65);
            }

            to {
                opacity: 1;
                transform: scale(1);
            }

        }

        .success-tick {
            stroke-dasharray: 85;
            stroke-dashoffset: 0;

            animation: draw-check 0.65s ease-out 0.25s both;
        }

        @keyframes draw-check {

            from {
                stroke-dashoffset: 85;
            }

            to {
                stroke-dashoffset: 0;
            }

        }

        .success-indicator {
            transform-box: fill-box;
            transform-origin: center;

            animation: indicator-enter 0.45s ease-out 0.65s both;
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
            letter-spacing: 2.2px;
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
            margin: 14px auto 0;
            max-width: 400px;

            color: #C5C5C5;
            font-size: 14px;
            line-height: 1.7;
        }


        /* =========================================
           MAIN CARD CONTENT
        ========================================= */

        .card-content {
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
            max-width: 430px;
            margin: 0 auto 28px;

            color: var(--text-secondary);
            font-size: 14px;
            line-height: 1.8;
            text-align: center;
        }


        /* =========================================
           COMPLETED PROGRESS TRACKER
        ========================================= */

        .journey-card {
            padding: 22px 18px;
            margin-bottom: 26px;

            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
        }

        .journey-card h2 {
            margin: 0 0 24px;

            color: var(--text-primary);
            font-size: 15px;
            font-weight: 700;
        }

        .journey-steps {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));

            margin: 0;
            padding: 0;
            list-style: none;
        }

        .journey-step {
            position: relative;
            min-width: 0;
            text-align: center;
        }

        .journey-step:not(:last-child)::after {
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


        /* =========================================
           SECURITY INFORMATION
        ========================================= */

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


        /* =========================================
           PRIMARY BUTTON
        ========================================= */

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
                box-shadow 0.2s ease,
                transform 0.2s ease;
        }

        .button-primary:hover {
            background: var(--primary-hover);
            box-shadow: 0 6px 18px rgba(0, 0, 0, 0.12);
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

        .close-window-note {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;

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


        /* =========================================
           THANK YOU FOOTER
        ========================================= */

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


        /* =========================================
           WEBSITE FOOTER
        ========================================= */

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
            color: var(--primary);
            text-decoration: underline;
        }

        .copyright {
            margin: 10px 0 0;

            color: var(--text-muted);
            font-size: 11px;
        }


        /* =========================================
           RESPONSIVE DESIGN
        ========================================= */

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
                letter-spacing: 1.6px;
            }

            .card-content {
                padding: 24px 20px;
            }

            .intro-text {
                font-size: 13px;
                margin-bottom: 24px;
            }

            .journey-card {
                padding: 20px 12px;
            }

            .journey-card h2 {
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

            .card-content {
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


        /* =========================================
           ACCESSIBILITY: REDUCED MOTION
        ========================================= */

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


    <!-- =========================================
         WEBSITE HEADER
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


    <!-- =========================================
         MAIN PAGE CONTENT
    ========================================= -->

    <main class="page-container">

        <div class="page-context">

            <span>Account</span>

            <span aria-hidden="true">/</span>

            <span>Profile Correction</span>

            <span aria-hidden="true">/</span>

            <strong>Completed</strong>

        </div>


        <article class="success-card">

            <div class="brand-accent"></div>


            <!-- =================================
                 SUCCESS HERO SECTION
            ================================= -->

            <section class="hero">

                <div class="hero-illustration">

                    <!-- Custom animated success illustration -->

                    <svg viewBox="0 0 320 180" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">

                        <!-- Outer decorative ring -->

                        <circle cx="160" cy="90" r="82" fill="#FFC928" opacity="0.035" />

                        <circle cx="160" cy="90" r="68" fill="none" stroke="#FFC928"
                            stroke-opacity="0.22" stroke-dasharray="4 7" />

                        <circle cx="160" cy="90" r="55" fill="#FFC928" opacity="0.12" />


                        <!-- Main yellow success circle -->

                        <circle class="success-ring" cx="160" cy="90" r="46" fill="#FFC928" />


                        <!-- Animated checkmark -->

                        <path class="success-tick" d="M137 90l15 15 31-33" fill="none" stroke="#141414"
                            stroke-width="6" stroke-linecap="round" stroke-linejoin="round" />


                        <!-- Green completion indicator -->

                        <g class="success-indicator">

                            <circle cx="194" cy="125" r="17" fill="#16803C" stroke="#141414"
                                stroke-width="4" />

                            <path d="M187 125l5 5 9-10" fill="none" stroke="#FFFFFF" stroke-width="2.5"
                                stroke-linecap="round" stroke-linejoin="round" />

                        </g>


                        <!-- Decorative celebration accents -->

                        <g class="decoration" stroke="#FFC928" stroke-width="1.8" stroke-linecap="round">

                            <path d="M64 39v10M59 44h10" />

                            <path d="M246 42v12M240 48h12" />

                            <path d="M73 124v10M68 129h10" />

                            <path d="M254 130v8M250 134h8" />

                            <path d="M119 11v8M115 15h8" />

                            <path d="M220 155v8M216 159h8" />

                        </g>


                        <g class="decoration" fill="#FFC928">

                            <circle cx="97" cy="72" r="3" />

                            <circle cx="235" cy="87" r="2.5" />

                            <circle cx="114" cy="160" r="2" />

                            <rect x="91" y="142" width="6" height="6" rx="1"
                                transform="rotate(25 94 145)" />

                            <rect x="224" y="18" width="6" height="6" rx="1"
                                transform="rotate(25 227 21)" />

                        </g>

                    </svg>

                </div>


                <p class="eyebrow">

                    Profile Correction Complete

                </p>


                <h1>

                    Details updated<br>
                    successfully.

                </h1>


                <p class="hero-description">

                    Your profile is now up to date.

                </p>

            </section>


            <!-- =================================
                 SUCCESS CONTENT
            ================================= -->

            <div class="card-content">


                <!-- Success status -->

                <div class="status-container">

                    <span class="success-status">

                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                            <circle cx="12" cy="12" r="10" />

                            <path d="m8 12 3 3 5-6" />

                        </svg>

                        UPDATE COMPLETED

                    </span>

                </div>


                <!-- Success confirmation -->

                <p class="intro-text">

                    Your requested profile corrections have been
                    saved successfully.

                    No further action is required from your side.

                </p>


                <!-- =================================
                     COMPLETED CORRECTION JOURNEY
                ================================= -->

                <section class="journey-card" aria-labelledby="journeyHeading">

                    <h2 id="journeyHeading">

                        Your correction journey

                    </h2>


                    <ol class="journey-steps">


                        <!-- Step 1 -->

                        <li class="journey-step">

                            <div class="step-icon">

                                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                    <path d="m5 12 4 4L19 6" />

                                </svg>

                            </div>


                            <span class="step-title">

                                Request<br>
                                submitted

                            </span>


                            <span class="step-status">

                                Completed

                            </span>

                        </li>


                        <!-- Step 2 -->

                        <li class="journey-step">

                            <div class="step-icon">

                                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                    <path d="m5 12 4 4L19 6" />

                                </svg>

                            </div>


                            <span class="step-title">

                                Request<br>
                                approved

                            </span>


                            <span class="step-status">

                                Completed

                            </span>

                        </li>


                        <!-- Step 3 -->

                        <li class="journey-step">

                            <div class="step-icon">

                                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                    <path d="m5 12 4 4L19 6" />

                                </svg>

                            </div>


                            <span class="step-title">

                                Details<br>
                                updated

                            </span>


                            <span class="step-status">

                                Completed

                            </span>

                        </li>

                    </ol>

                </section>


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

                            Your secure session is complete

                        </strong>


                        <p>

                            Your one-time correction link can no
                            longer be used.

                            This helps protect your personal
                            information and prevents unauthorized
                            reuse of the link.

                        </p>

                    </div>

                </div>


                <!-- =================================
                     RETURN TO HOMEPAGE BUTTON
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


                <!-- Window close information -->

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
