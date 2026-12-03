<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">

    <title>Request Received | IndieKonnect</title>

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

        @media only screen and (max-width: 620px) {
            .email-container {
                width: 100% !important;
            }

            .outer-padding {
                padding: 12px !important;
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

            .mobile-button {
                display: block !important;
                text-align: center !important;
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
        Your profile correction request #{{ $req->id }}
        has been successfully received by IndieKonnect.
    </div>

    <!-- Outer wrapper -->
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#F4F5F7">

        <tr>
            <td align="center" class="outer-padding" style="padding:40px 16px;">

                <!-- Main email container -->
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" class="email-container"
                    bgcolor="#FFFFFF"
                    style="width:100%;max-width:600px;background-color:#FFFFFF;border:1px solid #E8E8E8;border-radius:16px;overflow:hidden;">

                    <!-- Brand accent -->
                    <tr>
                        <td bgcolor="#FFC928" height="6" style="height:6px;font-size:0;line-height:0;">
                            &nbsp;
                        </td>
                    </tr>

                    <!-- Header -->
                    <tr>
                        <td style="padding:24px 30px;background-color:#FFFFFF;">

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td width="70" valign="middle">

                                        <a href="{{ $frontendUrl }}" style="text-decoration:none;">

                                            <img src="{{ $logoUrl }}" alt="IndieKonnect" width="60"
                                                style="display:block;width:60px;max-width:60px;height:auto;">

                                        </a>

                                    </td>

                                    <td valign="middle" style="border-left:1px solid #E2E2E2;padding-left:14px;">

                                        <p
                                            style="margin:0;font-size:9px;line-height:16px;letter-spacing:2px;color:#555555;">
                                            CONNECT<br>
                                            BEYOND<br>
                                            BOUNDARIES
                                        </p>

                                    </td>

                                    <td align="right" valign="middle" class="desktop-label"
                                        style="font-size:10px;font-weight:bold;letter-spacing:1.5px;color:#777777;">

                                        CUSTOMER CARE

                                    </td>
                                </tr>

                            </table>

                        </td>
                    </tr>

                    <!-- Premium hero section -->
                    <tr>
                        <td bgcolor="#141414" class="content-padding"
                            style="padding:34px 32px 38px;background-color:#141414;">

                            <!-- Success icon -->
                            <table role="presentation" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td width="52" height="52" align="center" valign="middle" bgcolor="#FFC928"
                                        style="width:52px;height:52px;border-radius:50%;font-size:27px;font-weight:bold;color:#141414;">

                                        &#10003;

                                    </td>
                                </tr>

                            </table>

                            <!-- Eyebrow -->
                            <p
                                style="margin:22px 0 12px;font-size:10px;font-weight:bold;letter-spacing:2.4px;color:#FFC928;text-transform:uppercase;">
                                Request Confirmation
                            </p>

                            <!-- Main headline -->
                            <h1 class="hero-title"
                                style="margin:0;font-size:34px;font-weight:700;line-height:42px;letter-spacing:-1px;color:#FFFFFF;">

                                We've received<br>
                                your request.

                            </h1>

                            <!-- Supporting text -->
                            <p style="margin:14px 0 0;font-size:14px;line-height:23px;color:#C5C5C5;">

                                Your profile correction request is now
                                under review.

                            </p>

                        </td>
                    </tr>

                    <!-- Main body -->
                    <tr>
                        <td class="content-padding" style="padding:32px;background-color:#FFFFFF;">

                            <!-- Greeting -->
                            <h2 style="margin:0 0 12px;font-size:19px;line-height:27px;color:#171717;font-weight:600;">

                                Hi {{ $req->user->full_name }},

                            </h2>

                            <p style="margin:0 0 26px;font-size:14px;line-height:24px;color:#666666;">

                                Thank you for reaching out to
                                <strong style="color:#171717;">
                                    IndieKonnect.
                                </strong>

                                Your profile correction request has been
                                successfully submitted to our support team.

                            </p>

                            <!-- Request summary card -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                style="border:1px solid #E5E5E5;border-radius:12px;overflow:hidden;">

                                <!-- Card header -->
                                <tr>
                                    <td bgcolor="#F7F7F7" style="padding:16px 18px;border-bottom:1px solid #E5E5E5;">

                                        <h3 style="margin:0;font-size:14px;font-weight:bold;color:#171717;">

                                            Request Summary

                                        </h3>

                                    </td>
                                </tr>

                                <tr>
                                    <td style="padding:4px 18px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <!-- Request ID -->
                                            <tr>
                                                <td width="42%"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:13px;color:#777777;">

                                                    Request ID

                                                </td>

                                                <td align="right"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:14px;font-weight:bold;color:#171717;">

                                                    #{{ $req->id }}

                                                </td>
                                            </tr>

                                            <!-- Reason -->
                                            <tr>
                                                <td width="42%" valign="top"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:13px;color:#777777;">

                                                    Request Reason

                                                </td>

                                                <td align="right"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:13px;line-height:20px;font-weight:600;color:#171717;word-break:break-word;">

                                                    {{ $req->reason_label }}

                                                </td>
                                            </tr>

                                            <!-- Current status -->
                                            <tr>
                                                <td style="padding:16px 0;font-size:13px;color:#777777;">

                                                    Current Status

                                                </td>

                                                <td align="right" style="padding:16px 0;">

                                                    <span
                                                        style="display:inline-block;background-color:#FFF4D2;color:#926000;border:1px solid #F3D98A;border-radius:6px;padding:7px 10px;font-size:11px;line-height:16px;font-weight:bold;">

                                                        &#9679;&nbsp;
                                                        Pending Review

                                                    </span>

                                                </td>
                                            </tr>

                                        </table>

                                    </td>
                                </tr>

                            </table>

                            <!-- Section spacing -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td height="30">&nbsp;</td>
                                </tr>
                            </table>

                            <!-- Next steps -->
                            <h3 style="margin:0 0 22px;font-size:18px;font-weight:bold;color:#171717;">

                                What happens next?

                            </h3>

                            <!-- Step 1 -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td width="44" valign="top">

                                        <table role="presentation" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td width="32" height="32" align="center" bgcolor="#FFC928"
                                                    style="border-radius:50%;font-size:15px;font-weight:bold;color:#171717;">

                                                    &#10003;

                                                </td>
                                            </tr>

                                        </table>

                                    </td>

                                    <td valign="top" style="padding:1px 0 22px;">

                                        <p style="margin:0 0 5px;font-size:14px;font-weight:bold;color:#171717;">

                                            Request submitted

                                        </p>

                                        <p style="margin:0;font-size:13px;line-height:21px;color:#777777;">

                                            We have received your request
                                            successfully.

                                        </p>

                                    </td>
                                </tr>

                                <!-- Step 2 -->
                                <tr>
                                    <td width="44" valign="top">

                                        <table role="presentation" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td width="32" height="32" align="center" bgcolor="#141414"
                                                    style="border-radius:50%;font-size:12px;font-weight:bold;color:#FFFFFF;">

                                                    02

                                                </td>
                                            </tr>

                                        </table>

                                    </td>

                                    <td valign="top" style="padding:1px 0 22px;">

                                        <p style="margin:0 0 5px;font-size:14px;font-weight:bold;color:#171717;">

                                            Admin verification

                                        </p>

                                        <p style="margin:0;font-size:13px;line-height:21px;color:#777777;">

                                            Our team will review your request
                                            and verify the submitted information.

                                        </p>

                                    </td>
                                </tr>

                                <!-- Step 3 -->
                                <tr>
                                    <td width="44" valign="top">

                                        <table role="presentation" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td width="32" height="32" align="center" bgcolor="#F0F0F0"
                                                    style="border-radius:50%;font-size:12px;font-weight:bold;color:#666666;">

                                                    03

                                                </td>
                                            </tr>

                                        </table>

                                    </td>

                                    <td valign="top" style="padding:1px 0 24px;">

                                        <p style="margin:0 0 5px;font-size:14px;font-weight:bold;color:#171717;">

                                            Secure update link

                                        </p>

                                        <p style="margin:0;font-size:13px;line-height:21px;color:#777777;">

                                            You will receive a follow-up email
                                            with a secure link to update your details.

                                        </p>

                                    </td>
                                </tr>

                            </table>

                            <!-- Security information -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#FFFAEB"
                                style="background-color:#FFFAEB;border:1px solid #F5E7B8;border-radius:8px;">

                                <tr>
                                    <td width="4" bgcolor="#FFC928" style="width:4px;">

                                        &nbsp;

                                    </td>

                                    <td style="padding:16px 18px;">

                                        <p style="margin:0 0 6px;font-size:13px;font-weight:bold;color:#55420C;">

                                            Your security matters

                                        </p>

                                        <p style="margin:0;font-size:12px;line-height:20px;color:#786838;">

                                            If you did not initiate this request,
                                            please contact our support team immediately.
                                            Never share your password or OTP with anyone.

                                        </p>

                                    </td>
                                </tr>

                            </table>

                            <!-- Website button -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td align="center" style="padding:28px 0 30px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td align="center" bgcolor="#141414"
                                                    style="border-radius:8px;background-color:#141414;">

                                                    <a href="{{ $frontendUrl }}" target="_blank"
                                                        class="mobile-button"
                                                        style="display:block;padding:16px 24px;border:1px solid #141414;border-radius:8px;color:#FFFFFF;font-size:14px;font-weight:bold;line-height:20px;text-align:center;text-decoration:none;">

                                                        Visit IndieKonnect
                                                        &nbsp; &#8594;

                                                    </a>

                                                </td>
                                            </tr>

                                        </table>

                                    </td>
                                </tr>

                            </table>

                            <!-- Closing -->
                            <p style="margin:0 0 6px;font-size:13px;line-height:22px;color:#777777;">

                                Warm regards,

                            </p>

                            <p style="margin:0;font-size:15px;font-weight:bold;line-height:24px;color:#171717;">

                                Team IndieKonnect

                            </p>

                            <p style="margin:2px 0 0;font-size:12px;line-height:20px;color:#888888;">

                                Customer Support

                            </p>

                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td align="center" bgcolor="#F8F8F8" style="padding:26px 24px;border-top:1px solid #E8E8E8;">

                            <p
                                style="margin:0 0 15px;font-size:10px;font-weight:bold;letter-spacing:1.8px;line-height:18px;color:#171717;">

                                CONNECT BEYOND BOUNDARIES

                            </p>

                            <p style="margin:0 0 12px;font-size:11px;line-height:19px;color:#888888;">

                                This is an automated email.
                                Please do not reply directly to this message.

                            </p>

                            <a href="{{ $frontendUrl }}" target="_blank"
                                style="font-size:12px;font-weight:600;line-height:20px;color:#171717;text-decoration:none;">

                                {{ parse_url($frontendUrl, PHP_URL_HOST) ?: 'www.indiekonnect.com' }}

                            </a>

                            <p style="margin:14px 0 0;font-size:10px;line-height:18px;color:#999999;">

                                &copy; {{ date('Y') }} IndieKonnect.
                                All rights reserved.

                            </p>

                        </td>
                    </tr>

                    <!-- Bottom brand accent -->
                    <tr>
                        <td height="5" bgcolor="#FFC928" style="height:5px;font-size:0;line-height:0;">

                            &nbsp;

                        </td>
                    </tr>

                </table>

                <!-- Outside footer -->
                <p style="margin:20px 0 0;font-size:11px;line-height:18px;color:#999999;text-align:center;">

                    You are receiving this email because a profile
                    correction request was submitted to IndieKonnect.

                </p>

            </td>
        </tr>

    </table>

</body>

</html>
