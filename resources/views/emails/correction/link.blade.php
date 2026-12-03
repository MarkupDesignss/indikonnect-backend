<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">

    <title>Update Your Details | IndieKonnect</title>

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

            .content-padding {
                padding: 24px 20px !important;
            }

            .header-padding {
                padding: 20px !important;
            }

            .hero-title {
                font-size: 27px !important;
                line-height: 35px !important;
            }

            .desktop-label {
                display: none !important;
            }

            .expiry-date {
                font-size: 15px !important;
            }

            .detail-value {
                font-size: 13px !important;
            }
        }
    </style>
</head>

<body style="margin:0;padding:0;background-color:#F4F5F7;font-family:Arial,Helvetica,sans-serif;">

    @php
        $frontendUrl = config('app.frontend_url') ?: 'https://www.indiekonnect.com';

        $logoUrl = rtrim(config('app.url'), '/') . '/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png';

        $editableFields = collect($req->editable_fields)->map(
            fn($field) => match ($field) {
                'full_name' => 'Full Name',
                'date_of_birth' => 'Date of Birth',
                'dob' => 'Date of Birth',
                default => ucwords(str_replace('_', ' ', $field)),
            },
        );

        $expiryDate = optional($req->token_expires_at)->format('d M Y, h:i A');
    @endphp

    <!-- Email inbox preview text -->
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">
        Your IndieKonnect profile correction request
        #{{ $req->id }} has been approved.
        Use your secure link to update your details.
    </div>

    <!-- Outer email wrapper -->
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#F4F5F7"
        style="background-color:#F4F5F7;">

        <tr>
            <td align="center" class="outer-padding" style="padding:40px 16px;">

                <!-- Main email container -->
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" bgcolor="#FFFFFF"
                    class="email-container"
                    style="width:100%;max-width:600px;background-color:#FFFFFF;border:1px solid #E8E8E8;border-radius:16px;overflow:hidden;">

                    <!-- Top brand accent -->
                    <tr>
                        <td height="6" bgcolor="#FFC928" style="height:6px;font-size:0;line-height:0;">
                            &nbsp;
                        </td>
                    </tr>

                    <!-- Brand header -->
                    <tr>
                        <td class="header-padding" style="padding:24px 30px;background-color:#FFFFFF;">

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <!-- Brand logo -->
                                    <td width="72" valign="middle">

                                        <a href="{{ $frontendUrl }}" target="_blank" style="text-decoration:none;">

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

                                    <!-- Customer care label -->
                                    <td align="right" valign="middle" class="desktop-label"
                                        style="font-size:10px;font-weight:bold;line-height:18px;letter-spacing:1.2px;color:#777777;">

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

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>

                                    <!-- Approval icon -->
                                    <td valign="middle" align="left">

                                        <table role="presentation" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td width="54" height="54" valign="middle" align="center"
                                                    bgcolor="#FFC928"
                                                    style="width:54px;height:54px;border-radius:50%;font-size:29px;font-weight:bold;color:#141414;">

                                                    &#10003;

                                                </td>
                                            </tr>

                                        </table>

                                    </td>

                                    <!-- Approval badge -->
                                    <td valign="middle" align="right">

                                        <span
                                            style="display:inline-block;padding:8px 12px;background-color:#30291A;border:1px solid #655322;border-radius:6px;color:#FFC928;font-size:10px;font-weight:bold;line-height:16px;letter-spacing:0.7px;">

                                            &#10003;&nbsp; REQUEST APPROVED

                                        </span>

                                    </td>

                                </tr>

                            </table>

                            <!-- Section label -->
                            <p
                                style="margin:24px 0 12px;font-size:10px;font-weight:bold;line-height:18px;letter-spacing:2.2px;color:#FFC928;">

                                PROFILE CORRECTION

                            </p>

                            <!-- Main headline -->
                            <h1 class="hero-title"
                                style="margin:0;font-size:34px;line-height:43px;font-weight:700;letter-spacing:-1px;color:#FFFFFF;">

                                You're approved to<br>
                                update your details.

                            </h1>

                            <!-- Supporting description -->
                            <p style="margin:16px 0 0;font-size:14px;line-height:24px;color:#C5C5C5;">

                                One final step to keep your IndieKonnect
                                profile accurate and up to date.

                            </p>

                        </td>
                    </tr>

                    <!-- Main content -->
                    <tr>
                        <td class="content-padding" style="padding:32px;background-color:#FFFFFF;">

                            <!-- Personalized greeting -->
                            <h2 style="margin:0 0 12px;font-size:20px;line-height:28px;font-weight:bold;color:#141414;">

                                Hi {{ $req->user->full_name }},

                            </h2>

                            <p style="margin:0 0 26px;font-size:14px;line-height:24px;color:#666666;">

                                Good news! Your profile correction
                                request has been reviewed and

                                <strong style="color:#16803C;">
                                    approved.
                                </strong>

                                You can now securely update your
                                requested information using the
                                personalized link below.

                            </p>

                            <!-- Request summary card -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                style="border:1px solid #E5E5E5;border-radius:12px;overflow:hidden;">

                                <!-- Summary heading -->
                                <tr>
                                    <td bgcolor="#F7F7F7" style="padding:16px 18px;border-bottom:1px solid #E5E5E5;">

                                        <h3
                                            style="margin:0;font-size:14px;font-weight:bold;line-height:20px;color:#141414;">

                                            Request Summary

                                        </h3>

                                    </td>
                                </tr>

                                <!-- Request details -->
                                <tr>
                                    <td style="padding:4px 18px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <!-- Request ID -->
                                            <tr>
                                                <td width="40%"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:13px;line-height:20px;color:#777777;">

                                                    Request ID

                                                </td>

                                                <td align="right" class="detail-value"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:15px;font-weight:bold;line-height:22px;color:#141414;">

                                                    #{{ $req->id }}

                                                </td>
                                            </tr>

                                            <!-- Approval status -->
                                            <tr>
                                                <td
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:13px;line-height:20px;color:#777777;">

                                                    Current Status

                                                </td>

                                                <td align="right"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;">

                                                    <span
                                                        style="display:inline-block;padding:7px 12px;background-color:#EDF8F0;border:1px solid #CDE9D3;border-radius:6px;font-size:11px;font-weight:bold;line-height:16px;color:#16803C;">

                                                        &#10003;&nbsp; Approved

                                                    </span>

                                                </td>
                                            </tr>

                                        </table>

                                    </td>
                                </tr>

                                <!-- Correction reason -->
                                <tr>
                                    <td style="padding:14px 18px 18px;">

                                        <p style="margin:0 0 8px;font-size:12px;line-height:18px;color:#777777;">

                                            Reason for Correction

                                        </p>

                                        <p
                                            style="margin:0;font-size:14px;font-weight:bold;line-height:22px;color:#141414;word-break:break-word;">

                                            {{ $req->reason_label }}

                                        </p>

                                    </td>
                                </tr>

                                <!-- Divider -->
                                <tr>
                                    <td style="padding:0 18px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td height="1" bgcolor="#EEEEEE"
                                                    style="height:1px;font-size:0;line-height:0;">

                                                    &nbsp;

                                                </td>
                                            </tr>

                                        </table>

                                    </td>
                                </tr>

                                <!-- Editable fields -->
                                <tr>
                                    <td style="padding:18px;">

                                        <p style="margin:0 0 12px;font-size:12px;line-height:18px;color:#777777;">

                                            Information You Can Update

                                        </p>

                                        @forelse ($editableFields as $field)
                                            <span
                                                style="display:inline-block;margin:0 6px 8px 0;padding:8px 12px;background-color:#FFF3CC;border:1px solid #EFD78A;border-radius:6px;font-size:12px;font-weight:bold;line-height:18px;color:#755500;">

                                                {{ $field }}

                                            </span>

                                        @empty

                                            <span style="font-size:13px;line-height:20px;color:#777777;">

                                                No fields specified

                                            </span>
                                        @endforelse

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

                            <!-- Secure link expiration card -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#FFF8E5"
                                style="background-color:#FFF8E5;border:1px solid #F0DFAB;border-radius:12px;">

                                <tr>
                                    <td style="padding:20px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>

                                                <!-- Clock icon -->
                                                <td width="54" valign="middle">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>
                                                            <td width="42" height="42" valign="middle"
                                                                align="center" bgcolor="#FFE6A0"
                                                                style="width:42px;height:42px;border-radius:8px;color:#7B5900;font-size:26px;font-weight:bold;">

                                                                &#9201;

                                                            </td>
                                                        </tr>

                                                    </table>

                                                </td>

                                                <!-- Expiry information -->
                                                <td valign="middle">

                                                    <p
                                                        style="margin:0 0 6px;font-size:10px;line-height:17px;font-weight:bold;letter-spacing:0.8px;color:#82672B;">

                                                        YOUR SECURE LINK EXPIRES ON

                                                    </p>

                                                    <p class="expiry-date"
                                                        style="margin:0;font-size:18px;font-weight:bold;line-height:27px;color:#141414;">

                                                        {{ $expiryDate ?: 'Expiry unavailable' }}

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

                                            <strong style="color:#6F5417;">
                                                Single use only.
                                            </strong>

                                            This personalized link can be
                                            used only once to update your
                                            approved information.

                                        </p>

                                    </td>
                                </tr>

                            </table>

                            <!-- Primary action button -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td align="center" style="padding:28px 0 12px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td align="center" bgcolor="#141414"
                                                    style="background-color:#141414;border-radius:8px;">

                                                    <a href="{{ $url }}" target="_blank"
                                                        rel="noopener noreferrer"
                                                        style="display:block;padding:18px 24px;border:1px solid #141414;border-radius:8px;font-size:15px;font-weight:bold;line-height:22px;color:#FFFFFF;text-align:center;text-decoration:none;">

                                                        Update My Details

                                                        <span style="color:#FFC928;font-size:20px;">

                                                            &nbsp; &#8594;

                                                        </span>

                                                    </a>

                                                </td>
                                            </tr>

                                        </table>

                                    </td>
                                </tr>

                            </table>

                            <!-- CTA helper text -->
                            <p
                                style="margin:0 0 26px;text-align:center;font-size:11px;line-height:19px;color:#777777;">

                                Secure, personalized and single-use link.

                            </p>

                            <!-- Alternative link section -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#F7F7F7"
                                style="width:100%;table-layout:fixed;background-color:#F7F7F7;border:1px solid #E5E5E5;border-radius:8px;">

                                <tr>
                                    <td style="padding:18px;">

                                        <p
                                            style="margin:0 0 7px;font-size:12px;font-weight:bold;line-height:19px;color:#141414;">

                                            Having trouble with the button?

                                        </p>

                                        <p style="margin:0 0 12px;font-size:12px;line-height:20px;color:#777777;">

                                            Copy and paste the secure link
                                            below into your browser.

                                        </p>

                                        <p
                                            style="margin:0;font-size:11px;line-height:19px;word-break:break-all;overflow-wrap:anywhere;">

                                            <a href="{{ $url }}" target="_blank" rel="noopener noreferrer"
                                                style="color:#555555;text-decoration:underline;word-break:break-all;">

                                                {{ $url }}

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

                            <!-- Security notice -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td width="4" bgcolor="#FFC928" style="width:4px;">

                                        &nbsp;

                                    </td>

                                    <td style="padding:16px 0 16px 14px;">

                                        <p
                                            style="margin:0 0 6px;font-size:13px;line-height:20px;font-weight:bold;color:#141414;">

                                            Keep Your Information Secure

                                        </p>

                                        <p style="margin:0;font-size:12px;line-height:21px;color:#666666;">

                                            Do not forward this email or
                                            share your personalized update
                                            link with anyone.

                                            If you did not initiate this
                                            request, please contact our
                                            customer support team immediately.

                                        </p>

                                    </td>
                                </tr>

                            </table>

                            <!-- Closing -->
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

                    <!-- Footer -->
                    <tr>
                        <td align="center" bgcolor="#F7F7F7" style="padding:28px 24px;border-top:1px solid #E5E5E5;">

                            <!-- Brand tagline -->
                            <p
                                style="margin:0 0 14px;font-size:10px;font-weight:bold;line-height:18px;letter-spacing:1.8px;color:#141414;">

                                CONNECT BEYOND BOUNDARIES

                            </p>

                            <!-- Automated email notice -->
                            <p style="margin:0 0 16px;font-size:11px;line-height:20px;color:#777777;">

                                This is an automated email.<br>
                                Please do not reply directly to this message.

                            </p>

                            <!-- Website link -->
                            <a href="{{ $frontendUrl }}" target="_blank"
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

                    <!-- Bottom brand accent -->
                    <tr>
                        <td height="5" bgcolor="#FFC928" style="height:5px;font-size:0;line-height:0;">

                            &nbsp;

                        </td>
                    </tr>

                </table>

                <!-- Outside footer -->
                <p
                    style="max-width:540px;margin:20px 0 0;font-size:11px;line-height:18px;color:#888888;text-align:center;">

                    You are receiving this email because your
                    IndieKonnect profile correction request
                    has been approved.

                </p>

            </td>
        </tr>

    </table>

</body>

</html>
