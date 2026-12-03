<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="color-scheme" content="light">

    <meta name="supported-color-schemes" content="light">

    <title>Update Your Phone Number | IndieKonnect</title>

    <style>
        body {
            margin: 0;
            padding: 0;
            background-color: #F4F5F7;
            font-family: Arial, Helvetica, sans-serif;
            -webkit-font-smoothing: antialiased;
            -webkit-text-size-adjust: 100%;
            -ms-text-size-adjust: 100%;
        }

        table {
            border-spacing: 0;
        }

        img {
            border: 0;
            outline: none;
            text-decoration: none;
        }

        a {
            text-decoration: none;
        }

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
                font-size: 27px !important;
                line-height: 35px !important;
            }

            .desktop-label {
                display: none !important;
            }

            .expiry-value {
                font-size: 20px !important;
            }

            .button-link {
                padding: 16px 12px !important;
                font-size: 13px !important;
            }

        }
    </style>

</head>


<body style="margin:0;padding:0;background-color:#F4F5F7;font-family:Arial,Helvetica,sans-serif;">

    @php

        $frontendUrl = config('app.frontend_url') ?: 'https://www.indiekonnect.com';

        $logoUrl = rtrim(config('app.url'), '/') . '/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png';

    @endphp


    <!-- ========================================
         EMAIL INBOX PREVIEW TEXT
    ======================================== -->

    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">

        Your IndieKonnect phone number change request
        has been approved. Use your secure link
        to update and verify your new mobile number.

    </div>


    <!-- ========================================
         OUTER EMAIL WRAPPER
    ======================================== -->

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#F4F5F7"
        style="width:100%;background-color:#F4F5F7;">

        <tr>

            <td align="center" class="outer-padding" style="padding:40px 16px;">


                <!-- Main email container -->

                <table role="presentation" width="600" cellpadding="0" cellspacing="0" bgcolor="#FFFFFF"
                    class="email-container"
                    style="width:100%;max-width:600px;background-color:#FFFFFF;border:1px solid #E8E8E8;border-radius:16px;overflow:hidden;">


                    <!-- =================================
                         TOP BRAND ACCENT
                    ================================= -->

                    <tr>

                        <td height="6" bgcolor="#FFC928" style="height:6px;font-size:0;line-height:0;">

                            &nbsp;

                        </td>

                    </tr>


                    <!-- =================================
                         BRAND HEADER
                    ================================= -->

                    <tr>

                        <td class="header-padding" style="padding:24px 30px;background-color:#FFFFFF;">

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>


                                    <!-- Company logo -->

                                    <td width="72" valign="middle">

                                        <a href="{{ $frontendUrl }}" target="_blank" rel="noopener noreferrer"
                                            style="text-decoration:none;">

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


                                    <!-- Account security label -->

                                    <td align="right" valign="middle" class="desktop-label"
                                        style="font-size:10px;line-height:18px;font-weight:bold;letter-spacing:1.2px;color:#777777;">

                                        ACCOUNT SECURITY

                                    </td>

                                </tr>

                            </table>

                        </td>

                    </tr>


                    <!-- =================================
                         PREMIUM BLACK HERO
                    ================================= -->

                    <tr>

                        <td align="center" bgcolor="#141414" class="content-padding"
                            style="padding:34px 32px 38px;background-color:#141414;">


                            <!-- Phone verification illustration -->

                            <table role="presentation" cellpadding="0" cellspacing="0">

                                <tr>

                                    <td width="80" height="80" align="center" valign="middle" bgcolor="#FFC928"
                                        style="width:80px;height:80px;background-color:#FFC928;border:8px solid #302A1C;border-radius:50%;">

                                        <table role="presentation" cellpadding="0" cellspacing="0" align="center">

                                            <tr>

                                                <td width="31" height="52" align="center" valign="middle"
                                                    style="width:31px;height:52px;border:3px solid #141414;border-radius:7px;font-size:24px;line-height:30px;font-weight:bold;color:#141414;">

                                                    &#10003;

                                                </td>

                                            </tr>

                                        </table>

                                    </td>

                                </tr>

                            </table>


                            <!-- Section label -->

                            <p
                                style="margin:24px 0 12px;font-size:10px;font-weight:bold;line-height:18px;letter-spacing:2px;color:#FFC928;">

                                PHONE NUMBER CHANGE APPROVED

                            </p>


                            <!-- Main headline -->

                            <h1 class="hero-title"
                                style="margin:0;font-size:34px;line-height:43px;font-weight:700;letter-spacing:-1px;color:#FFFFFF;">

                                It's time to update<br>
                                your phone number.

                            </h1>


                            <!-- Supporting description -->

                            <p style="margin:16px 0 0;font-size:14px;line-height:24px;color:#C5C5C5;">

                                Stay connected with a secure
                                and up-to-date IndieKonnect account.

                            </p>

                        </td>

                    </tr>


                    <!-- =================================
                         MAIN EMAIL CONTENT
                    ================================= -->

                    <tr>

                        <td class="content-padding" style="padding:32px;background-color:#FFFFFF;">


                            <!-- Personalized greeting -->

                            <h2 style="margin:0 0 12px;font-size:20px;line-height:28px;font-weight:bold;color:#141414;">

                                Hello {{ $userName }},

                            </h2>


                            <!-- Introduction -->

                            <p style="margin:0 0 24px;font-size:14px;line-height:24px;color:#666666;">

                                Good news! Your phone number change
                                request has been reviewed and approved.

                                You can now securely update your
                                registered phone number using the
                                personalized link below.

                            </p>


                            <!-- =================================
                                 APPROVAL STATUS
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#EDF8F0"
                                style="background-color:#EDF8F0;border:1px solid #CDE9D3;border-radius:8px;">

                                <tr>

                                    <td style="padding:14px 16px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <td width="30" valign="middle"
                                                    style="font-size:19px;font-weight:bold;color:#16803C;">

                                                    &#10003;

                                                </td>


                                                <td valign="middle"
                                                    style="font-size:13px;line-height:21px;font-weight:bold;color:#16803C;">

                                                    Phone number change request approved

                                                </td>

                                            </tr>

                                        </table>

                                    </td>

                                </tr>

                            </table>


                            <!-- Section spacing -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <td height="24" style="height:24px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                            </table>


                            <!-- =================================
                                 TWO-STEP VERIFICATION PROCESS
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#F8F8F8"
                                style="background-color:#F8F8F8;border:1px solid #E5E5E5;border-radius:12px;">

                                <tr>

                                    <td style="padding:20px 18px;">


                                        <!-- Process heading -->

                                        <h3
                                            style="margin:0 0 22px;font-size:15px;line-height:23px;font-weight:bold;color:#141414;">

                                            Complete your update
                                            in two simple steps

                                        </h3>


                                        <!-- STEP 01 -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <td width="54" valign="top">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>

                                                            <td width="38" height="38" align="center"
                                                                valign="middle" bgcolor="#FFC928"
                                                                style="width:38px;height:38px;background-color:#FFC928;border-radius:8px;font-size:15px;line-height:22px;font-weight:bold;color:#141414;">

                                                                01

                                                            </td>

                                                        </tr>

                                                    </table>

                                                </td>


                                                <td valign="top">

                                                    <p
                                                        style="margin:0 0 5px;font-size:10px;line-height:16px;font-weight:bold;letter-spacing:1px;color:#777777;">

                                                        STEP 01

                                                    </p>


                                                    <p
                                                        style="margin:0 0 6px;font-size:14px;line-height:21px;font-weight:bold;color:#141414;">

                                                        Enter your new phone number

                                                    </p>


                                                    <p style="margin:0;font-size:12px;line-height:21px;color:#666666;">

                                                        Provide the mobile number
                                                        you want to register with
                                                        your IndieKonnect account.

                                                    </p>

                                                </td>

                                            </tr>

                                        </table>


                                        <!-- Divider -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <td height="18" style="height:18px;font-size:0;line-height:0;">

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

                                                <td height="18" style="height:18px;font-size:0;line-height:0;">

                                                    &nbsp;

                                                </td>

                                            </tr>

                                        </table>


                                        <!-- STEP 02 -->

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <td width="54" valign="top">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>

                                                            <td width="38" height="38" align="center"
                                                                valign="middle" bgcolor="#FFC928"
                                                                style="width:38px;height:38px;background-color:#FFC928;border-radius:8px;font-size:15px;line-height:22px;font-weight:bold;color:#141414;">

                                                                02

                                                            </td>

                                                        </tr>

                                                    </table>

                                                </td>


                                                <td valign="top">

                                                    <p
                                                        style="margin:0 0 5px;font-size:10px;line-height:16px;font-weight:bold;letter-spacing:1px;color:#777777;">

                                                        STEP 02

                                                    </p>


                                                    <p
                                                        style="margin:0 0 6px;font-size:14px;line-height:21px;font-weight:bold;color:#141414;">

                                                        Verify with an OTP

                                                    </p>


                                                    <p style="margin:0;font-size:12px;line-height:21px;color:#666666;">

                                                        Enter the 6-digit
                                                        verification code sent
                                                        via SMS to your new
                                                        mobile number.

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

                                    <td height="24" style="height:24px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                            </table>


                            <!-- =================================
                                 LINK EXPIRATION CARD
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#FFF8E5"
                                style="background-color:#FFF8E5;border:1px solid #F0DFAB;border-radius:12px;">

                                <tr>

                                    <td style="padding:20px 18px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>


                                                <!-- Expiration icon -->

                                                <td width="56" valign="middle">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>

                                                            <td width="42" height="42" align="center"
                                                                valign="middle" bgcolor="#FFE7A0"
                                                                style="width:42px;height:42px;background-color:#FFE7A0;border-radius:8px;font-size:25px;color:#765600;">

                                                                &#9201;

                                                            </td>

                                                        </tr>

                                                    </table>

                                                </td>


                                                <!-- Dynamic expiration duration -->

                                                <td valign="middle">

                                                    <p
                                                        style="margin:0 0 6px;font-size:10px;font-weight:bold;line-height:17px;letter-spacing:0.8px;color:#82672B;">

                                                        YOUR SECURE LINK EXPIRES IN

                                                    </p>


                                                    <p class="expiry-value"
                                                        style="margin:0;font-size:24px;font-weight:bold;line-height:32px;color:#141414;">

                                                        {{ $expiresInMinutes }}
                                                        {{ $expiresInMinutes == 1 ? 'minute' : 'minutes' }}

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

                                                <td height="1" bgcolor="#E9DBB6"
                                                    style="height:1px;font-size:0;line-height:0;">

                                                    &nbsp;

                                                </td>

                                            </tr>

                                        </table>


                                        <!-- Single-use notice -->

                                        <p style="margin:14px 0 0;font-size:12px;line-height:21px;color:#786838;">

                                            <strong style="color:#594409;">

                                                Single use only.

                                            </strong>

                                            This personalized update
                                            link can only be used once.

                                            Please complete your phone
                                            number verification before
                                            the link expires.

                                        </p>

                                    </td>

                                </tr>

                            </table>


                            <!-- =================================
                                 PRIMARY UPDATE BUTTON
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <td align="center" style="padding:28px 0 12px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <td align="center" bgcolor="#141414"
                                                    style="background-color:#141414;border-radius:8px;">

                                                    <a href="{{ $link }}" target="_blank"
                                                        rel="noopener noreferrer" class="button-link"
                                                        style="display:block;padding:18px 24px;border:1px solid #141414;border-radius:8px;font-size:15px;font-weight:bold;line-height:23px;color:#FFFFFF;text-decoration:none;text-align:center;">

                                                        Update My Phone Number

                                                        <span style="font-size:20px;color:#FFC928;">

                                                            &nbsp; &#8594;

                                                        </span>

                                                    </a>

                                                </td>

                                            </tr>

                                        </table>

                                    </td>

                                </tr>

                            </table>


                            <!-- Button helper text -->

                            <p
                                style="margin:0 0 26px;text-align:center;font-size:11px;line-height:19px;color:#777777;">

                                Secure, personalized and
                                single-use update link.

                            </p>


                            <!-- =================================
                                 ALTERNATIVE UPDATE LINK
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#F8F8F8"
                                style="width:100%;table-layout:fixed;background-color:#F8F8F8;border:1px solid #E5E5E5;border-radius:8px;">

                                <tr>

                                    <td style="padding:18px;">


                                        <p
                                            style="margin:0 0 8px;font-size:13px;font-weight:bold;line-height:20px;color:#141414;">

                                            Having trouble with the button?

                                        </p>


                                        <p style="margin:0 0 12px;font-size:12px;line-height:21px;color:#777777;">

                                            Copy and paste the following
                                            secure update link into your
                                            browser.

                                        </p>


                                        <p
                                            style="margin:0;font-size:11px;line-height:20px;word-break:break-all;overflow-wrap:anywhere;">

                                            <a href="{{ $link }}" target="_blank" rel="noopener noreferrer"
                                                style="color:#555555;text-decoration:underline;word-break:break-all;overflow-wrap:anywhere;">

                                                {{ $link }}

                                            </a>

                                        </p>

                                    </td>

                                </tr>

                            </table>


                            <!-- Section divider -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <td height="26" style="height:26px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                                <tr>

                                    <td height="1" bgcolor="#EEEEEE"
                                        style="height:1px;font-size:0;line-height:0;">

                                        &nbsp;

                                    </td>

                                </tr>

                            </table>


                            <!-- =================================
                                 ACCOUNT SECURITY NOTICE
                            ================================= -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                style="margin-top:24px;">

                                <tr>

                                    <td width="4" bgcolor="#FFC928" style="width:4px;">

                                        &nbsp;

                                    </td>


                                    <td style="padding:4px 0 4px 15px;">

                                        <p
                                            style="margin:0 0 7px;font-size:13px;line-height:20px;font-weight:bold;color:#141414;">

                                            Didn't request this change?

                                        </p>


                                        <p style="margin:0;font-size:12px;line-height:22px;color:#666666;">

                                            If you did not request a phone
                                            number change, do not click
                                            the update link.

                                            Please contact our customer
                                            support team immediately.

                                            Never share your personalized
                                            update link, password or OTP
                                            with anyone, including anyone
                                            claiming to be from IndieKonnect.

                                        </p>

                                    </td>

                                </tr>

                            </table>


                            <!-- =================================
                                 EMAIL CLOSING
                            ================================= -->

                            <p style="margin:28px 0 6px;font-size:13px;line-height:22px;color:#777777;">

                                Warm regards,

                            </p>


                            <p style="margin:0;font-size:15px;font-weight:bold;line-height:24px;color:#141414;">

                                Team IndieKonnect

                            </p>


                            <p style="margin:2px 0 0;font-size:12px;line-height:20px;color:#777777;">

                                Customer Support

                            </p>

                        </td>

                    </tr>


                    <!-- =================================
                         BRAND FOOTER
                    ================================= -->

                    <tr>

                        <td align="center" bgcolor="#F8F8F8"
                            style="padding:28px 24px;background-color:#F8F8F8;border-top:1px solid #E5E5E5;">


                            <!-- Brand tagline -->

                            <p
                                style="margin:0 0 14px;font-size:10px;font-weight:bold;line-height:18px;letter-spacing:1.8px;color:#141414;">

                                CONNECT BEYOND BOUNDARIES

                            </p>


                            <!-- Automated email notice -->

                            <p style="margin:0 0 16px;font-size:11px;line-height:20px;color:#777777;">

                                This is an automated email.<br>

                                Please do not reply directly
                                to this message.

                            </p>


                            <!-- Dynamic website link -->

                            <a href="{{ $frontendUrl }}" target="_blank" rel="noopener noreferrer"
                                style="font-size:12px;font-weight:bold;line-height:20px;color:#141414;text-decoration:none;">

                                {{ parse_url($frontendUrl, PHP_URL_HOST) ?: 'www.indiekonnect.com' }}

                            </a>


                            <!-- Dynamic copyright -->

                            <p style="margin:14px 0 0;font-size:10px;line-height:18px;color:#888888;">

                                &copy; {{ date('Y') }} IndieKonnect.
                                All rights reserved.

                            </p>

                        </td>

                    </tr>


                    <!-- =================================
                         BOTTOM BRAND ACCENT
                    ================================= -->

                    <tr>

                        <td height="5" bgcolor="#FFC928" style="height:5px;font-size:0;line-height:0;">

                            &nbsp;

                        </td>

                    </tr>

                </table>


                <!-- =================================
                     OUTSIDE EMAIL FOOTER
                ================================= -->

                <p
                    style="max-width:540px;margin:20px 0 0;font-size:11px;line-height:19px;color:#888888;text-align:center;">

                    You are receiving this email because
                    a phone number change request
                    was approved for your IndieKonnect account.

                </p>

            </td>

        </tr>

    </table>

</body>

</html>
