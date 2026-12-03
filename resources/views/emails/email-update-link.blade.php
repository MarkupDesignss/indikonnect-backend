<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">

    <title>Confirm Your New Email | IndieKonnect</title>

    <style>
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

            .email-value {
                font-size: 14px !important;
                line-height: 22px !important;
            }

            .expiry-value {
                font-size: 21px !important;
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

    <!-- Email inbox preview text -->

    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">
        Your IndieKonnect email change request has been approved.
        Confirm your new email address to complete the update.
    </div>

    <!-- Outer email wrapper -->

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

                <!-- Main email container -->

                <table role="presentation" width="600" cellpadding="0" cellspacing="0" bgcolor="#FFFFFF"
                    class="email-container"
                    style="width:100%;max-width:600px;background-color:#FFFFFF;border:1px solid #E8E8E8;border-radius:16px;overflow:hidden;">

                    <!-- Top yellow brand accent -->

                    <tr>
                        <td height="6" bgcolor="#FFC928" style="height:6px;font-size:0;line-height:0;">
                            &nbsp;
                        </td>
                    </tr>

                    <!-- =================================
                         BRAND HEADER
                    ================================== -->

                    <tr>
                        <td class="header-padding" bgcolor="#FFFFFF"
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

                                    <!-- Security label -->

                                    <td align="right" valign="middle" class="desktop-label"
                                        style="font-size:10px;line-height:18px;font-weight:bold;letter-spacing:1px;color:#666666;">

                                        ACCOUNT SECURITY
                                    </td>

                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- =================================
                         PREMIUM BLACK HERO
                    ================================== -->

                    <tr>
                        <td align="center" bgcolor="#141414" class="content-padding"
                            style="padding:34px 32px 38px;background-color:#141414;">

                            <!-- Email illustration -->

                            <table role="presentation" cellpadding="0" cellspacing="0" align="center">

                                <tr>
                                    <td width="80" height="80" align="center" valign="middle" bgcolor="#FFC928"
                                        style="width:80px;height:80px;background-color:#FFC928;border:8px solid #302A1C;border-radius:50%;font-size:42px;line-height:48px;font-weight:bold;color:#141414;">

                                        &#9993;
                                    </td>
                                </tr>
                            </table>

                            <!-- Hero label -->

                            <p
                                style="margin:24px 0 12px;font-size:10px;line-height:18px;font-weight:bold;letter-spacing:2px;color:#FFC928;">

                                EMAIL CHANGE APPROVED

                            </p>

                            <!-- Main headline -->

                            <h1 class="hero-title"
                                style="margin:0;font-size:34px;line-height:43px;font-weight:700;letter-spacing:-1px;color:#FFFFFF;">

                                Confirm your new<br>
                                email address.

                            </h1>

                            <!-- Supporting text -->

                            <p style="margin:16px 0 0;font-size:14px;line-height:24px;color:#C5C5C5;">

                                One final step to keep your account
                                connected and secure.

                            </p>

                        </td>
                    </tr>

                    <!-- =================================
                         MAIN EMAIL CONTENT
                    ================================== -->

                    <tr>
                        <td class="content-padding" bgcolor="#FFFFFF" style="padding:32px;background-color:#FFFFFF;">

                            <!-- Personalized greeting -->

                            <h2 style="margin:0 0 12px;font-size:20px;line-height:28px;font-weight:bold;color:#141414;">

                                Hello {{ $userName }},

                            </h2>

                            <!-- Introduction -->

                            <p style="margin:0 0 22px;font-size:14px;line-height:24px;color:#666666;">

                                Good news! Your email change request
                                has been reviewed and approved.

                                Please confirm your new email address
                                to complete the update.

                            </p>

                            <!-- =================================
                                 APPROVAL STATUS
                            ================================== -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#EDF8F0"
                                style="background-color:#EDF8F0;border:1px solid #CDE9D3;border-radius:8px;">

                                <tr>
                                    <td width="22" valign="middle"
                                        style="padding:12px 0 12px 16px;font-size:19px;font-weight:bold;color:#16803C;">

                                        &#10003;

                                    </td>

                                    <td valign="middle"
                                        style="padding:12px 16px 12px 8px;font-size:13px;line-height:21px;font-weight:bold;color:#16803C;">

                                        Email change request approved

                                    </td>
                                </tr>
                            </table>

                            <!-- Spacing -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td height="22" style="height:22px;font-size:0;line-height:0;">
                                        &nbsp;
                                    </td>
                                </tr>
                            </table>

                            <!-- =================================
                                 NEW EMAIL ADDRESS CARD
                            ================================== -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#F8F8F8"
                                style="width:100%;table-layout:fixed;background-color:#F8F8F8;border:1px solid #E5E5E5;border-radius:12px;">

                                <tr>
                                    <td style="padding:20px 18px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                            style="table-layout:fixed;">

                                            <tr>

                                                <!-- Email icon -->

                                                <td width="56" valign="middle">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>
                                                            <td width="42" height="42" align="center"
                                                                valign="middle" bgcolor="#EEEEEE"
                                                                style="width:42px;height:42px;border-radius:9px;color:#141414;font-size:25px;">

                                                                &#9993;

                                                            </td>
                                                        </tr>
                                                    </table>

                                                </td>

                                                <!-- Dynamic email address -->

                                                <td valign="middle">

                                                    <p
                                                        style="margin:0 0 6px;font-size:10px;font-weight:bold;line-height:17px;letter-spacing:1px;color:#666666;">

                                                        YOUR NEW EMAIL ADDRESS

                                                    </p>

                                                    <p class="email-value"
                                                        style="margin:0;font-size:17px;font-weight:bold;line-height:26px;color:#141414;word-break:break-all;overflow-wrap:anywhere;">

                                                        {{ $newEmail }}

                                                    </p>

                                                </td>

                                            </tr>
                                        </table>

                                    </td>
                                </tr>
                            </table>

                            <!-- =================================
                                 PRIMARY CONFIRMATION BUTTON
                            ================================== -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td align="center" style="padding:26px 0 12px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td align="center" bgcolor="#141414"
                                                    style="background-color:#141414;border-radius:8px;mso-padding-alt:18px 24px;">

                                                    <a href="{{ $link }}" target="_blank"
                                                        rel="noopener noreferrer" class="button-link"
                                                        style="display:block;padding:18px 24px;border:1px solid #141414;border-radius:8px;font-size:15px;font-weight:bold;line-height:23px;color:#FFFFFF;text-decoration:none;text-align:center;mso-padding-alt:0;">

                                                        Confirm My Email Address

                                                        <span style="font-size:20px;color:#FFC928;">
                                                            &nbsp;&#8594;
                                                        </span>

                                                    </a>

                                                </td>
                                            </tr>
                                        </table>

                                    </td>
                                </tr>
                            </table>

                            <p
                                style="margin:0 0 24px;text-align:center;font-size:11px;line-height:19px;color:#666666;">

                                Secure and personalized confirmation link.

                            </p>

                            <!-- =================================
                                 LINK EXPIRATION CARD
                            ================================== -->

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

                                                <!-- Dynamic expiration -->

                                                <td valign="middle">

                                                    <p
                                                        style="margin:0 0 6px;font-size:10px;font-weight:bold;line-height:17px;letter-spacing:1px;color:#765600;">

                                                        CONFIRMATION LINK EXPIRES IN

                                                    </p>

                                                    <p class="expiry-value"
                                                        style="margin:0;font-size:24px;font-weight:bold;line-height:32px;color:#141414;">

                                                        {{ $expiresInMinutes }}
                                                        {{ $expiresInMinutes == 1 ? 'minute' : 'minutes' }}

                                                    </p>

                                                </td>

                                            </tr>
                                        </table>

                                        <!-- Single-use notice -->

                                        <p
                                            style="margin:16px 0 0;padding-top:14px;border-top:1px solid #E9DBB6;font-size:12px;line-height:21px;color:#786838;">

                                            <strong style="color:#594409;">
                                                Single use only.
                                            </strong>

                                            This personalized confirmation link
                                            can only be used once. Please complete
                                            your verification before it expires.

                                        </p>

                                    </td>
                                </tr>
                            </table>

                            <!-- Spacing -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td height="24" style="height:24px;font-size:0;line-height:0;">
                                        &nbsp;
                                    </td>
                                </tr>
                            </table>

                            <!-- =================================
                                 ALTERNATIVE CONFIRMATION LINK
                            ================================== -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#F8F8F8"
                                style="width:100%;table-layout:fixed;background-color:#F8F8F8;border:1px solid #E5E5E5;border-radius:8px;">

                                <tr>
                                    <td style="padding:18px;">

                                        <p
                                            style="margin:0 0 8px;font-size:13px;font-weight:bold;line-height:20px;color:#141414;">

                                            Having trouble with the button?

                                        </p>

                                        <p style="margin:0 0 12px;font-size:12px;line-height:21px;color:#666666;">

                                            Copy and paste the following
                                            confirmation link into your browser.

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
                                 ACCOUNT SECURITY NOTICE
                            ================================== -->

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <td width="4" bgcolor="#FFC928" style="width:4px;">
                                        &nbsp;
                                    </td>

                                    <td style="padding:4px 0 4px 15px;">

                                        <p
                                            style="margin:0 0 7px;font-size:13px;font-weight:bold;line-height:20px;color:#141414;">

                                            Didn't request this change?

                                        </p>

                                        <p style="margin:0;font-size:12px;line-height:22px;color:#666666;">

                                            If you did not request an email
                                            address change, do not click
                                            the confirmation link.

                                            Please contact our customer support
                                            team immediately.

                                            Never share your verification link,
                                            password or OTP with anyone.

                                        </p>

                                    </td>

                                </tr>
                            </table>

                            <!-- =================================
                                 EMAIL CLOSING
                            ================================== -->

                            <p style="margin:28px 0 6px;font-size:13px;line-height:22px;color:#666666;">

                                Warm regards,

                            </p>

                            <p style="margin:0;font-size:15px;font-weight:bold;line-height:24px;color:#141414;">

                                Team IndieKonnect

                            </p>

                            <p style="margin:2px 0 0;font-size:12px;line-height:20px;color:#666666;">

                                Customer Support

                            </p>

                        </td>
                    </tr>

                    <!-- =================================
                         BRAND FOOTER
                    ================================== -->

                    <tr>
                        <td align="center" bgcolor="#F8F8F8"
                            style="padding:28px 24px;background-color:#F8F8F8;border-top:1px solid #E5E5E5;">

                            <!-- Brand tagline -->

                            <p
                                style="margin:0 0 14px;font-size:10px;font-weight:bold;line-height:18px;letter-spacing:1.8px;color:#141414;">

                                CONNECT BEYOND BOUNDARIES

                            </p>

                            <!-- Automated email notice -->

                            <p style="margin:0 0 16px;font-size:11px;line-height:20px;color:#666666;">

                                This is an automated email.<br>
                                Please do not reply directly to this message.

                            </p>

                            <!-- Website link -->

                            <a href="{{ $frontendUrl }}" target="_blank" rel="noopener noreferrer"
                                style="font-size:12px;font-weight:bold;line-height:20px;color:#141414;text-decoration:none;">

                                {{ parse_url($frontendUrl, PHP_URL_HOST) ?: 'www.indiekonnect.com' }}

                            </a>

                            <!-- Dynamic copyright -->

                            <p style="margin:14px 0 0;font-size:11px;line-height:18px;color:#666666;">

                                &copy; {{ date('Y') }} IndieKonnect.
                                All rights reserved.

                            </p>

                        </td>
                    </tr>

                    <!-- Bottom yellow accent -->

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

                <!-- Outside email footer -->

                <p
                    style="max-width:540px;margin:20px 0 0;font-size:11px;line-height:19px;color:#666666;text-align:center;">

                    You are receiving this email because an email
                    address change request was approved for
                    your IndieKonnect account.

                </p>

            </td>
        </tr>
    </table>

</body>

</html>
