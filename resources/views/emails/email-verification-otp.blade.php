<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">

    <title>Email Verification OTP | IndieKonnect</title>

    <style>
        /* ========================================
           EMAIL RESET STYLES
        ======================================== */

        body {
            margin: 0;
            padding: 0;
            background-color: #F4F5F7;
            font-family: Arial, Helvetica, sans-serif;
            -webkit-text-size-adjust: 100%;
            -ms-text-size-adjust: 100%;
        }

        table {
            border-spacing: 0;
            mso-table-lspace: 0pt;
            mso-table-rspace: 0pt;
        }

        img {
            border: 0;
            outline: none;
            text-decoration: none;
        }

        a {
            text-decoration: none;
        }


        /* ========================================
           RESPONSIVE EMAIL DESIGN
        ======================================== */

        @media only screen and (max-width: 620px) {

            .email-container {
                width: 100% !important;
            }

            .outer-padding {
                padding: 12px !important;
            }

            .header-padding {
                padding: 20px !important;
            }

            .content-padding {
                padding: 24px 20px !important;
            }

            .hero-title {
                font-size: 28px !important;
                line-height: 36px !important;
            }

            .desktop-label {
                display: none !important;
            }

            .otp-padding {
                padding: 24px 12px !important;
            }

            .otp-code {
                font-size: 34px !important;
                line-height: 46px !important;
                letter-spacing: 6px !important;
            }

            .footer-title {
                font-size: 21px !important;
                line-height: 30px !important;
            }

        }

        @media only screen and (max-width: 360px) {

            .content-padding {
                padding: 22px 15px !important;
            }

            .otp-code {
                font-size: 28px !important;
                letter-spacing: 4px !important;
            }

        }
    </style>

</head>


<body style="margin:0;padding:0;background-color:#F4F5F7;font-family:Arial,Helvetica,sans-serif;">

    @php

        $frontendUrl = config('app.frontend_url') ?: 'https://www.indiekonnect.com';

        $logoUrl = rtrim(config('app.url'), '/') . '/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png';

        $customerName = $foundUser->full_name ?? 'User';

    @endphp


    <!-- ========================================
         EMAIL INBOX PREVIEW TEXT
    ======================================== -->

    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">

        Welcome to IndieKonnect! Verify your email
        address using your personal verification code.

    </div>


    <!-- ========================================
         OUTER EMAIL WRAPPER
    ======================================== -->

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#F4F5F7"
        style="width:100%;background-color:#F4F5F7;">

        <tr>

            <td align="center" class="outer-padding" style="padding:40px 16px;">


                <!-- Outlook desktop width fallback -->

                <!--[if mso]>
                <table role="presentation" width="600" cellpadding="0" cellspacing="0">
                    <tr>
                        <td>
                <![endif]-->


                <!-- =================================
                     MAIN EMAIL CONTAINER
                ================================= -->

                <table role="presentation" width="600" cellpadding="0" cellspacing="0" bgcolor="#FFFFFF"
                    class="email-container"
                    style="width:100%;max-width:600px;background-color:#FFFFFF;border:1px solid #E5E5E5;border-radius:16px;overflow:hidden;">


                    <!-- Top brand accent -->

                    <tr>

                        <td height="6" bgcolor="#FFC928" style="height:6px;font-size:0;line-height:0;">

                            &nbsp;

                        </td>

                    </tr>


                    <!-- =================================
                         PREMIUM BRAND HEADER
                    ================================= -->

                    <tr>

                        <td bgcolor="#FFFFFF" class="header-padding"
                            style="padding:24px 30px;background-color:#FFFFFF;">

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>


                                    <!-- Dynamic company logo -->

                                    <td width="72" valign="middle">

                                        <a href="{{ $frontendUrl }}" target="_blank" rel="noopener noreferrer">

                                            <img src="{{ $logoUrl }}" alt="IndieKonnect" width="60"
                                                style="display:block;width:60px;max-width:60px;height:auto;">

                                        </a>

                                    </td>


                                    <!-- Brand tagline -->

                                    <td valign="middle" style="border-left:1px solid #E2E2E2;padding-left:14px;">

                                        <p
                                            style="margin:0;font-size:9px;line-height:16px;letter-spacing:2px;color:#555555;">

                                            CONNECT<br>
                                            BEYOND<br>
                                            BOUNDARIES

                                        </p>

                                    </td>


                                    <!-- Email verification label -->

                                    <td align="right" valign="middle" class="desktop-label"
                                        style="font-size:10px;line-height:18px;font-weight:bold;letter-spacing:1px;color:#666666;">

                                        EMAIL VERIFICATION

                                    </td>

                                </tr>

                            </table>

                        </td>

                    </tr>


                    <!-- =================================
                         PREMIUM WELCOME HERO
                    ================================= -->

                    <tr>

                        <td align="center" bgcolor="#141414" class="content-padding"
                            style="padding:36px 32px 40px;background-color:#141414;">


                            <!-- Email illustration -->

                            <table role="presentation" cellpadding="0" cellspacing="0" align="center">

                                <tr>

                                    <td width="82" height="82" align="center" valign="middle" bgcolor="#FFC928"
                                        style="width:82px;height:82px;background-color:#FFC928;border:9px solid #302A1C;border-radius:50%;font-size:44px;line-height:54px;font-weight:bold;color:#141414;">

                                        &#9993;

                                    </td>

                                </tr>

                            </table>


                            <!-- Welcome label -->

                            <p
                                style="margin:25px 0 12px;font-size:10px;line-height:18px;font-weight:bold;letter-spacing:2.2px;color:#FFC928;">

                                WELCOME TO INDIEKONNECT

                            </p>


                            <!-- Main headline -->

                            <h1 class="hero-title"
                                style="margin:0;font-size:36px;line-height:44px;font-weight:700;letter-spacing:-1px;color:#FFFFFF;">

                                Your journey<br>
                                starts here.

                            </h1>


                            <!-- Supporting description -->

                            <p style="margin:16px 0 0;font-size:14px;line-height:24px;color:#C5C5C5;">

                                Verify your email address to get
                                one step closer to a world of
                                endless possibilities.

                            </p>

                        </td>

                    </tr>


                    <!-- =================================
                         MAIN EMAIL CONTENT
                    ================================= -->

                    <tr>

                        <td bgcolor="#FFFFFF" class="content-padding" style="padding:32px;background-color:#FFFFFF;">


                            <!-- Personalized greeting -->

                            <h2 style="margin:0 0 14px;font-size:21px;line-height:29px;font-weight:bold;color:#141414;">

                                Hello {{ $customerName }},

                            </h2>


                            <!-- Welcome message -->

                            <p style="margin:0 0 16px;font-size:14px;line-height:25px;color:#666666;">

                                Thank you for registering with
                                <strong style="color:#141414;">
                                    IndieKonnect!
                                </strong>

                                We're delighted to have you with us.

                            </p>


                            <!-- Verification instructions -->

                            <p style="margin:0 0 26px;font-size:14px;line-height:25px;color:#666666;">

                                To verify your email address,
                                please enter the verification
                                code below on the email
                                verification screen.

                            </p>


                            <!-- =================================
                                 PREMIUM OTP CARD
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#FFFDF5"
                                style="width:100%;table-layout:fixed;background-color:#FFFDF5;border:1px solid #E7CC72;border-radius:12px;overflow:hidden;">


                                <!-- OTP card yellow accent -->

                                <tr>

                                    <td height="5" bgcolor="#FFC928" style="height:5px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>


                                <tr>

                                    <td align="center" class="otp-padding" style="padding:30px 20px;">


                                        <!-- OTP label -->

                                        <p
                                            style="margin:0 0 20px;font-size:11px;line-height:19px;font-weight:bold;letter-spacing:1.5px;color:#806000;">

                                            YOUR EMAIL VERIFICATION CODE

                                        </p>


                                        <!-- Dynamic email OTP -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                            bgcolor="#FFFFFF"
                                            style="width:100%;max-width:340px;background-color:#FFFFFF;border:1px solid #E9D99F;border-radius:10px;">

                                            <tr>

                                                <td align="center" class="otp-code"
                                                    style="padding:20px 8px;font-family:Arial,Helvetica,sans-serif;font-size:44px;line-height:56px;font-weight:bold;letter-spacing:10px;color:#141414;white-space:nowrap;user-select:all;">

                                                    {{ $emailOtp }}

                                                </td>

                                            </tr>

                                        </table>


                                        <!-- OTP helper text -->

                                        <p style="margin:18px 0 0;font-size:12px;line-height:22px;color:#786838;">

                                            Enter this code on the
                                            email verification screen.

                                        </p>


                                        <p
                                            style="margin:8px 0 0;font-size:10px;line-height:18px;font-weight:bold;letter-spacing:0.8px;color:#806000;">

                                            PERSONAL VERIFICATION CODE

                                        </p>

                                    </td>

                                </tr>

                            </table>


                            <!-- Section spacing -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <td height="26" style="height:26px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                            </table>


                            <!-- =================================
                                 EMAIL VERIFICATION STEPS
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#F8F8F8"
                                style="background-color:#F8F8F8;border:1px solid #E5E5E5;border-radius:12px;">

                                <tr>

                                    <td style="padding:22px 18px;">


                                        <h3
                                            style="margin:0 0 22px;font-size:16px;line-height:24px;font-weight:bold;color:#141414;">

                                            Complete your email verification

                                        </h3>


                                        <!-- STEP 01 -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <td width="52" valign="top">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>

                                                            <td width="36" height="36" align="center"
                                                                valign="middle" bgcolor="#FFC928"
                                                                style="width:36px;height:36px;background-color:#FFC928;border-radius:8px;font-size:13px;font-weight:bold;color:#141414;">

                                                                01

                                                            </td>

                                                        </tr>

                                                    </table>

                                                </td>


                                                <td valign="top">

                                                    <p
                                                        style="margin:0 0 5px;font-size:14px;line-height:21px;font-weight:bold;color:#141414;">

                                                        Return to IndieKonnect

                                                    </p>

                                                    <p style="margin:0;font-size:12px;line-height:21px;color:#666666;">

                                                        Open your email
                                                        verification screen.

                                                    </p>

                                                </td>

                                            </tr>

                                        </table>


                                        <!-- Divider -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td height="16" style="height:16px;font-size:0;line-height:0;">
                                                    &nbsp;
                                                </td>
                                            </tr>

                                            <tr>
                                                <td height="1" bgcolor="#E5E5E5"
                                                    style="height:1px;font-size:0;line-height:0;">
                                                    &nbsp;
                                                </td>
                                            </tr>

                                            <tr>
                                                <td height="16" style="height:16px;font-size:0;line-height:0;">
                                                    &nbsp;
                                                </td>
                                            </tr>

                                        </table>


                                        <!-- STEP 02 -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <td width="52" valign="top">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>

                                                            <td width="36" height="36" align="center"
                                                                valign="middle" bgcolor="#FFC928"
                                                                style="width:36px;height:36px;background-color:#FFC928;border-radius:8px;font-size:13px;font-weight:bold;color:#141414;">

                                                                02

                                                            </td>

                                                        </tr>

                                                    </table>

                                                </td>


                                                <td valign="top">

                                                    <p
                                                        style="margin:0 0 5px;font-size:14px;line-height:21px;font-weight:bold;color:#141414;">

                                                        Enter your verification code

                                                    </p>

                                                    <p style="margin:0;font-size:12px;line-height:21px;color:#666666;">

                                                        Use the OTP provided
                                                        in this email to verify
                                                        your email address.

                                                    </p>

                                                </td>

                                            </tr>

                                        </table>


                                        <!-- Divider -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td height="16" style="height:16px;font-size:0;line-height:0;">
                                                    &nbsp;
                                                </td>
                                            </tr>

                                            <tr>
                                                <td height="1" bgcolor="#E5E5E5"
                                                    style="height:1px;font-size:0;line-height:0;">
                                                    &nbsp;
                                                </td>
                                            </tr>

                                            <tr>
                                                <td height="16" style="height:16px;font-size:0;line-height:0;">
                                                    &nbsp;
                                                </td>
                                            </tr>

                                        </table>


                                        <!-- STEP 03 -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <td width="52" valign="top">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>

                                                            <td width="36" height="36" align="center"
                                                                valign="middle" bgcolor="#FFC928"
                                                                style="width:36px;height:36px;background-color:#FFC928;border-radius:8px;font-size:13px;font-weight:bold;color:#141414;">

                                                                03

                                                            </td>

                                                        </tr>

                                                    </table>

                                                </td>


                                                <td valign="top">

                                                    <p
                                                        style="margin:0 0 5px;font-size:14px;line-height:21px;font-weight:bold;color:#141414;">

                                                        Continue your journey

                                                    </p>

                                                    <p style="margin:0;font-size:12px;line-height:21px;color:#666666;">

                                                        Complete your verification
                                                        and explore what
                                                        IndieKonnect has to offer.

                                                    </p>

                                                </td>

                                            </tr>

                                        </table>

                                    </td>

                                </tr>

                            </table>


                            <!-- Section spacing -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <td height="26" style="height:26px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                            </table>


                            <!-- =================================
                                 IMPORTANT SECURITY NOTICE
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#FFF8E5"
                                style="background-color:#FFF8E5;border:1px solid #F0DFAB;border-radius:10px;">

                                <tr>


                                    <!-- Yellow side accent -->

                                    <td width="4" bgcolor="#FFC928" style="width:4px;">

                                        &nbsp;

                                    </td>


                                    <td style="padding:18px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>


                                                <!-- Security icon -->

                                                <td width="48" valign="top">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>

                                                            <td width="34" height="34" align="center"
                                                                valign="middle" bgcolor="#FFE7A0"
                                                                style="width:34px;height:34px;background-color:#FFE7A0;border-radius:8px;font-size:21px;font-weight:bold;color:#765600;">

                                                                !

                                                            </td>

                                                        </tr>

                                                    </table>

                                                </td>


                                                <!-- Security message -->

                                                <td valign="top">

                                                    <p
                                                        style="margin:0 0 7px;font-size:14px;line-height:21px;font-weight:bold;color:#594409;">

                                                        Keep your verification code private

                                                    </p>


                                                    <p style="margin:0;font-size:12px;line-height:22px;color:#786838;">

                                                        Never share this OTP
                                                        with anyone, including
                                                        anyone claiming to be
                                                        from IndieKonnect.

                                                        Your account security
                                                        is important to us.

                                                    </p>

                                                </td>

                                            </tr>

                                        </table>

                                    </td>

                                </tr>

                            </table>


                            <!-- Section divider -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <td height="28" style="height:28px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                                <tr>

                                    <td height="1" bgcolor="#E5E5E5"
                                        style="height:1px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                                <tr>

                                    <td height="24" style="height:24px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                            </table>


                            <!-- =================================
                                 UNREQUESTED REGISTRATION
                            ================================= -->

                            <h3
                                style="margin:0 0 10px;font-size:15px;line-height:23px;font-weight:bold;color:#141414;">

                                Didn't register with IndieKonnect?

                            </h3>


                            <p style="margin:0;font-size:13px;line-height:23px;color:#666666;">

                                If you did not create an
                                IndieKonnect account, you can
                                ignore this email.

                                Please do not share the
                                verification code with anyone.

                            </p>


                            <!-- =================================
                                 EMAIL CLOSING
                            ================================= -->

                            <p style="margin:28px 0 6px;font-size:13px;line-height:22px;color:#666666;">

                                Warm regards,

                            </p>


                            <p style="margin:0;font-size:16px;line-height:24px;font-weight:bold;color:#141414;">

                                Team IndieKonnect

                            </p>


                            <p style="margin:3px 0 0;font-size:12px;line-height:21px;color:#666666;">

                                Customer Experience &amp; Account Security

                            </p>

                        </td>

                    </tr>


                    <!-- =================================
                         PREMIUM BRAND BANNER
                    ================================= -->

                    <tr>

                        <td align="center" bgcolor="#141414" class="content-padding"
                            style="padding:30px 24px;background-color:#141414;">


                            <!-- Brand statement -->

                            <h2 class="footer-title"
                                style="margin:0;font-size:25px;line-height:34px;font-weight:bold;letter-spacing:-0.5px;color:#FFC928;">

                                One Nation. One Network.

                            </h2>


                            <p
                                style="margin:8px 0 20px;font-size:18px;line-height:26px;font-weight:400;color:#FFFFFF;">

                                Endless Possibilities.

                            </p>


                            <!-- Yellow decorative divider -->

                            <table role="presentation" width="46" cellpadding="0" cellspacing="0"
                                align="center">

                                <tr>

                                    <td height="3" bgcolor="#FFC928"
                                        style="height:3px;font-size:0;line-height:0;border-radius:3px;">

                                        &nbsp;

                                    </td>

                                </tr>

                            </table>


                            <p
                                style="margin:16px 0 0;font-size:10px;line-height:18px;font-weight:bold;letter-spacing:2px;color:#BBBBBB;">

                                CONNECT BEYOND BOUNDARIES

                            </p>

                        </td>

                    </tr>


                    <!-- =================================
                         EMAIL FOOTER
                    ================================= -->

                    <tr>

                        <td align="center" bgcolor="#F8F8F8" style="padding:28px 24px;background-color:#F8F8F8;">


                            <!-- Dynamic website link -->

                            <p style="margin:0 0 16px;">

                                <a href="{{ $frontendUrl }}" target="_blank" rel="noopener noreferrer"
                                    style="font-size:13px;line-height:21px;font-weight:bold;color:#141414;text-decoration:none;">

                                    {{ parse_url($frontendUrl, PHP_URL_HOST) ?: 'www.indiekonnect.com' }}

                                </a>

                            </p>
                            +


                            <!-- Automated email notice -->

                            <p style="margin:0 0 14px;font-size:11px;line-height:20px;color:#666666;">

                                This is an automated verification email.<br>

                                Please do not reply directly
                                to this message.

                            </p>


                            <!-- Dynamic copyright -->

                            <p style="margin:0;font-size:11px;line-height:18px;color:#666666;">

                                &copy; {{ date('Y') }} IndieKonnect.
                                All rights reserved.

                            </p>

                        </td>

                    </tr>


                    <!-- Bottom yellow brand accent -->

                    <tr>

                        <td height="5" bgcolor="#FFC928" style="height:5px;font-size:0;line-height:0;">

                            &nbsp;

                        </td>

                    </tr>

                </table>


                <!--[if mso]>
                        </td>
                    </tr>
                </table>
                <![endif]-->


                <!-- =================================
                     OUTSIDE EMAIL FOOTER
                ================================= -->

                <p
                    style="max-width:540px;margin:20px 0 0;font-size:11px;line-height:19px;color:#666666;text-align:center;">

                    You are receiving this email because
                    an email verification was requested
                    during IndieKonnect registration.

                    Please keep your verification code confidential.

                </p>

            </td>

        </tr>

    </table>

</body>

</html>
