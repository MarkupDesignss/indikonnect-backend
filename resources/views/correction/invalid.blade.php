<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="robots" content="noindex, nofollow, noarchive">

    <meta name="referrer" content="no-referrer">

    <meta name="theme-color" content="#141414">

    <title>Invalid or Expired Link | IndieKonnect</title>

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
            padding: 44px 20px 24px;
            margin: 0 auto;
            flex: 1;
        }

        .page-context {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-bottom: 20px;
            color: var(--text-secondary);
            font-size: 12px;
        }

        .page-context strong {
            color: var(--text-primary);
        }

        .error-card {
            overflow: hidden;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow);

            animation: card-enter 0.45s ease-out;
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


        /* =========================================
           PREMIUM HERO SECTION
        ========================================= */

        .hero {
            position: relative;
            overflow: hidden;
            padding: 28px 32px 36px;
            background: var(--primary);
            color: var(--white);
            text-align: center;
        }

        .hero::before {
            position: absolute;
            content: "";
            top: -140px;
            right: -150px;
            width: 280px;
            height: 280px;
            border: 38px solid rgba(255, 201, 40, 0.04);
            border-radius: 50%;
            pointer-events: none;
        }

        .hero::after {
            position: absolute;
            content: "";
            bottom: -170px;
            left: -160px;
            width: 280px;
            height: 280px;
            border: 35px solid rgba(255, 201, 40, 0.04);
            border-radius: 50%;
            pointer-events: none;
        }

        .hero-illustration {
            position: relative;
            width: 100%;
            max-width: 300px;
            margin: 0 auto 12px;
        }

        .hero-illustration svg {
            display: block;
            width: 100%;
            height: auto;
        }

        .eyebrow {
            position: relative;
            margin: 0 0 12px;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 2.4px;
            color: var(--brand-yellow);
            text-transform: uppercase;
        }

        .hero h1 {
            position: relative;
            margin: 0;
            color: var(--white);
            font-size: 32px;
            font-weight: 700;
            line-height: 1.25;
            letter-spacing: -1px;
        }

        .hero-description {
            position: relative;
            max-width: 390px;
            margin: 14px auto 0;
            color: #C5C5C5;
            font-size: 14px;
            line-height: 1.7;
        }


        /* =========================================
           CARD CONTENT
        ========================================= */

        .card-content {
            padding: 32px;
        }

        .status-container {
            display: flex;
            justify-content: center;
            margin-bottom: 20px;
        }

        .error-status {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 7px 13px;
            background: var(--danger-light);
            border: 1px solid #F2CCCC;
            border-radius: 30px;
            color: var(--danger);
            font-size: 11px;
            font-weight: 700;
        }

        .error-status .icon {
            width: 15px;
            height: 15px;
        }

        .intro-text {
            max-width: 420px;
            margin: 0 auto 28px;
            color: var(--text-secondary);
            font-size: 14px;
            line-height: 1.8;
            text-align: center;
        }


        /* =========================================
           POSSIBLE REASONS
        ========================================= */

        .reason-card {
            padding: 22px 20px;
            margin-bottom: 28px;
            background: #FAFAFA;
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
        }

        .reason-card h2 {
            margin: 0 0 20px;
            color: var(--text-primary);
            font-size: 15px;
            font-weight: 700;
        }

        .reason-item {
            display: flex;
            align-items: flex-start;
            gap: 13px;
            padding: 16px 0;
            border-bottom: 1px solid var(--border);
        }

        .reason-item:first-of-type {
            padding-top: 0;
        }

        .reason-item:last-child {
            padding-bottom: 0;
            border-bottom: none;
        }

        .reason-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            width: 38px;
            height: 38px;
            border-radius: 9px;
            background: #EEEEEE;
            color: #444444;
        }

        .reason-icon .icon {
            width: 19px;
            height: 19px;
        }

        .reason-content {
            min-width: 0;
        }

        .reason-content h3 {
            margin: 0 0 4px;
            color: var(--text-primary);
            font-size: 13px;
            line-height: 1.5;
            font-weight: 700;
        }

        .reason-content p {
            margin: 0;
            color: var(--text-secondary);
            font-size: 12px;
            line-height: 1.7;
        }


        /* =========================================
           NEXT ACTION
        ========================================= */

        .next-action {
            margin-bottom: 24px;
        }

        .next-action h2 {
            margin: 0 0 8px;
            color: var(--text-primary);
            font-size: 18px;
            font-weight: 700;
            letter-spacing: -0.3px;
        }

        .next-action p {
            margin: 0;
            color: var(--text-secondary);
            font-size: 13px;
            line-height: 1.8;
        }


        /* =========================================
           PRIMARY CTA BUTTON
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
            line-height: 1.5;
            font-weight: 700;
            text-align: center;

            cursor: pointer;

            transition:
                background 0.2s ease,
                transform 0.2s ease,
                box-shadow 0.2s ease;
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
            transform: translateX(3px);
        }


        /* =========================================
           SECURITY INFORMATION
        ========================================= */

        .security-notice {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 17px;
            margin-top: 26px;
            background: var(--yellow-light);
            border: 1px solid var(--yellow-border);
            border-radius: var(--radius-md);
        }

        .security-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            flex-shrink: 0;
            background: #FFE7A0;
            color: #765600;
            border-radius: 8px;
        }

        .security-content strong {
            display: block;
            margin-bottom: 5px;
            font-size: 13px;
            color: #594409;
        }

        .security-content p {
            margin: 0;
            color: #786838;
            font-size: 12px;
            line-height: 1.7;
        }


        /* =========================================
           CARD SUPPORT FOOTER
        ========================================= */

        .support-footer {
            padding: 20px 24px;
            background: var(--surface);
            border-top: 1px solid var(--border);
            text-align: center;
        }

        .support-heading {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            margin-bottom: 5px;
            color: var(--text-primary);
            font-size: 13px;
            font-weight: 700;
        }

        .support-heading .icon {
            width: 17px;
            height: 17px;
            color: var(--text-secondary);
        }

        .support-footer p {
            margin: 0;
            color: var(--text-secondary);
            font-size: 12px;
            line-height: 1.7;
        }


        /* =========================================
           WEBSITE FOOTER
        ========================================= */

        .site-footer {
            padding: 30px 16px 28px;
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

            .error-card {
                border-radius: 16px;
            }

            .hero {
                padding: 22px 20px 28px;
            }

            .hero-illustration {
                max-width: 250px;
            }

            .hero h1 {
                font-size: 27px;
                letter-spacing: -0.7px;
            }

            .hero-description {
                font-size: 13px;
            }

            .card-content {
                padding: 24px 20px;
            }

            .intro-text {
                font-size: 13px;
                margin-bottom: 24px;
            }

            .reason-card {
                padding: 18px 15px;
            }

            .reason-item {
                gap: 11px;
            }

            .reason-icon {
                width: 34px;
                height: 34px;
            }

            .next-action h2 {
                font-size: 17px;
            }

            .security-notice {
                padding: 14px;
                gap: 10px;
            }

            .support-footer {
                padding: 18px 16px;
            }

        }

        @media (max-width: 360px) {

            .secure-portal span {
                display: none;
            }

            .hero h1 {
                font-size: 24px;
            }

            .card-content {
                padding: 20px 16px;
            }

            .button-primary {
                padding: 14px 12px;
                font-size: 13px;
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
         MAIN CONTENT
    ========================================= -->

    <main class="page-container">

        <div class="page-context">

            <span>Account</span>

            <span aria-hidden="true">/</span>

            <strong>Profile Correction</strong>

        </div>


        <article class="error-card">

            <div class="brand-accent"></div>


            <!-- =================================
                 HERO SECTION
            ================================= -->

            <section class="hero">

                <!-- Custom broken link illustration -->

                <div class="hero-illustration">

                    <svg viewBox="0 0 300 160" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">

                        <!-- Decorative background circles -->

                        <circle cx="150" cy="78" r="72" fill="#FFC928" opacity="0.045" />

                        <circle cx="150" cy="78" r="59" fill="none" stroke="#FFC928"
                            stroke-opacity="0.17" stroke-dasharray="4 7" />

                        <circle cx="150" cy="78" r="45" fill="#FFC928" />


                        <!-- Broken link icon -->

                        <g transform="translate(123 51)" fill="none" stroke="#141414" stroke-width="3.5"
                            stroke-linecap="round" stroke-linejoin="round">

                            <path d="M21 33l-4 4a10 10 0 0 1-14-14l10-10a10 10 0 0 1 14 0" />

                            <path d="M33 21l4-4a10 10 0 0 1 14 14L41 41a10 10 0 0 1-14 0" />

                            <path d="M17 5l4 6" />

                            <path d="M35 49l4 6" />

                            <path d="M5 41l7-2" />

                            <path d="M43 15l7-2" />

                        </g>


                        <!-- Error indicator -->

                        <circle cx="181" cy="110" r="16" fill="#B91C1C" stroke="#141414" stroke-width="4" />

                        <path d="M181 102v9" stroke="#FFFFFF" stroke-width="2.5" stroke-linecap="round" />

                        <circle cx="181" cy="116" r="1.5" fill="#FFFFFF" />


                        <!-- Decorative accents -->

                        <g stroke="#FFC928" stroke-width="1.5" stroke-linecap="round" opacity="0.45">

                            <path d="M60 43v10M55 48h10" />

                            <path d="M238 103v10M233 108h10" />

                            <path d="M229 24v8M225 28h8" />

                            <path d="M85 136v6M82 139h6" />

                        </g>

                        <circle cx="82" cy="105" r="2.5" fill="#FFC928" opacity="0.4" />

                        <circle cx="218" cy="63" r="2.5" fill="#FFC928" opacity="0.4" />

                    </svg>

                </div>


                <p class="eyebrow">

                    Profile Correction

                </p>


                <h1>

                    This link is no longer valid.

                </h1>


                <p class="hero-description">

                    Your secure profile update link is unavailable.

                </p>

            </section>


            <!-- =================================
                 ERROR CONTENT
            ================================= -->

            <div class="card-content">


                <!-- Error status -->

                <div class="status-container">

                    <span class="error-status">

                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                            <circle cx="12" cy="12" r="10" />

                            <path d="M12 8v4" />

                            <path d="M12 16h.01" />

                        </svg>

                        Invalid or expired link

                    </span>

                </div>


                <!-- Explanation -->

                <p class="intro-text">

                    For your account's security, profile correction
                    links are valid for a limited period and can
                    only be used once.

                </p>


                <!-- =================================
                     POSSIBLE ERROR REASONS
                ================================= -->

                <section class="reason-card" aria-labelledby="reasonHeading">

                    <h2 id="reasonHeading">

                        Why am I seeing this?

                    </h2>


                    <!-- Reason 1: Expired link -->

                    <div class="reason-item">

                        <div class="reason-icon">

                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                <circle cx="12" cy="12" r="10" />

                                <path d="M12 6v6l4 2" />

                            </svg>

                        </div>

                        <div class="reason-content">

                            <h3>

                                The link has expired

                            </h3>

                            <p>

                                The validity period of your secure
                                correction link may have ended.

                            </p>

                        </div>

                    </div>


                    <!-- Reason 2: Already used -->

                    <div class="reason-item">

                        <div class="reason-icon">

                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                <circle cx="12" cy="12" r="10" />

                                <path d="m8 12 3 3 5-6" />

                            </svg>

                        </div>

                        <div class="reason-content">

                            <h3>

                                The link has already been used

                            </h3>

                            <p>

                                Your profile correction may have
                                already been completed using this link.

                            </p>

                        </div>

                    </div>


                    <!-- Reason 3: Invalid link -->

                    <div class="reason-item">

                        <div class="reason-icon">

                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                                <path d="M9 15l6-6" />

                                <path d="M10 7.5 12.5 5a4 4 0 0 1 5.7 5.7L16 13" />

                                <path d="M8 11l-2.2 2.3a4 4 0 0 0 5.7 5.7L14 16.5" />

                                <path d="m3 3 18 18" />

                            </svg>

                        </div>

                        <div class="reason-content">

                            <h3>

                                The link is invalid

                            </h3>

                            <p>

                                The correction link may be
                                incomplete or incorrect.

                            </p>

                        </div>

                    </div>

                </section>


                <!-- =================================
                     USER'S NEXT ACTION
                ================================= -->

                <section class="next-action">

                    <h2>

                        What should you do next?

                    </h2>

                    <p>

                        If you still need to correct your profile
                        information, please sign in to your
                        IndieKonnect account and raise a new
                        correction request.

                    </p>

                </section>


                <!-- Primary action -->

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

                            Your security comes first

                        </strong>

                        <p>

                            Never share your personalized correction
                            link, password or OTP with anyone.

                            If you believe this link is incorrect,
                            please contact our customer support team.

                        </p>

                    </div>

                </div>

            </div>


            <!-- =================================
                 SUPPORT FOOTER
            ================================= -->

            <div class="support-footer">

                <div class="support-heading">

                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true">

                        <path d="M3 14v-3a9 9 0 0 1 18 0v3" />

                        <rect x="3" y="12" width="4" height="7" rx="2" />

                        <rect x="17" y="12" width="4" height="7" rx="2" />

                        <path d="M21 17v1a4 4 0 0 1-4 4h-4" />

                    </svg>

                    <span>Need assistance?</span>

                </div>

                <p>

                    Our customer support team can help you
                    with your profile correction request.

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
