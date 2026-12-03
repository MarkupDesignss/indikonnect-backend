<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">

    <title>New Correction Request | IndieKonnect</title>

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

            .hero-title {
                font-size: 27px !important;
                line-height: 35px !important;
            }

            .desktop-label {
                display: none !important;
            }

            .detail-label {
                font-size: 12px !important;
            }

            .detail-value {
                font-size: 12px !important;
            }

            .header-padding {
                padding: 20px !important;
            }
        }
    </style>
</head>

<body style="margin:0;padding:0;background-color:#F4F5F7;font-family:Arial,Helvetica,sans-serif;">

    @php
        $frontendUrl = config('app.frontend_url') ?: 'https://www.indiekonnect.com';

        $logoUrl = rtrim(config('app.url'), '/') . '/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png';

        $adminUrl = url('/admin/correction');

        $editableFields = collect($req->editable_fields)->map(
            fn($field) => match ($field) {
                'full_name' => 'Full Name',
                'date_of_birth' => 'Date of Birth',
                'dob' => 'Date of Birth',
                default => ucwords(str_replace('_', ' ', $field)),
            },
        );
    @endphp

    <!-- Email inbox preview -->
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">
        Action required: A new distributor profile correction
        request #{{ $req->id }} is pending your review.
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
                                    <!-- Company logo -->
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

                                    <!-- Admin label -->
                                    <td align="right" valign="middle" class="desktop-label"
                                        style="font-size:10px;line-height:18px;font-weight:bold;letter-spacing:1.2px;color:#777777;">

                                        ADMIN OPERATIONS

                                    </td>
                                </tr>

                            </table>

                        </td>
                    </tr>

                    <!-- Premium black hero -->
                    <tr>
                        <td bgcolor="#141414" class="content-padding" style="padding:32px;background-color:#141414;">

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <!-- Request icon -->
                                    <td align="left" valign="middle">

                                        <table role="presentation" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td width="52" height="52" align="center" valign="middle"
                                                    bgcolor="#FFC928"
                                                    style="width:52px;height:52px;border-radius:12px;color:#141414;font-size:28px;font-weight:bold;">

                                                    &#9998;

                                                </td>
                                            </tr>

                                        </table>

                                    </td>

                                    <!-- Action required -->
                                    <td align="right" valign="middle">

                                        <span
                                            style="display:inline-block;padding:8px 12px;background-color:#30291A;border:1px solid #655322;border-radius:6px;color:#FFC928;font-size:10px;font-weight:bold;letter-spacing:0.8px;line-height:16px;">

                                            &#9679;&nbsp; ACTION REQUIRED

                                        </span>

                                    </td>
                                </tr>

                            </table>

                            <!-- Section label -->
                            <p
                                style="margin:24px 0 12px;color:#FFC928;font-size:10px;font-weight:bold;line-height:18px;letter-spacing:2px;">

                                DISTRIBUTOR MANAGEMENT

                            </p>

                            <!-- Heading -->
                            <h1 class="hero-title"
                                style="margin:0;font-size:34px;line-height:42px;font-weight:700;letter-spacing:-1px;color:#FFFFFF;">

                                New profile<br>
                                correction request.

                            </h1>

                            <!-- Description -->
                            <p style="margin:16px 0 0;font-size:14px;line-height:24px;color:#C5C5C5;">

                                A distributor has submitted a request
                                that requires your review.

                            </p>

                        </td>
                    </tr>

                    <!-- Main email body -->
                    <tr>
                        <td class="content-padding" style="padding:32px;background-color:#FFFFFF;">

                            <!-- Greeting -->
                            <h2 style="margin:0 0 12px;font-size:20px;font-weight:bold;line-height:28px;color:#141414;">

                                Hi Admin,

                            </h2>

                            <p style="margin:0 0 26px;font-size:14px;line-height:24px;color:#666666;">

                                A new profile correction request has been
                                received. Please review the distributor's
                                information and requested changes before
                                proceeding.

                            </p>

                            <!-- Request reference card -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#FFF8E5"
                                style="background-color:#FFF8E5;border:1px solid #F0DFAB;border-radius:12px;">

                                <tr>
                                    <td style="padding:20px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td valign="middle">

                                                    <p
                                                        style="margin:0 0 8px;font-size:10px;font-weight:bold;letter-spacing:1.2px;color:#8A7028;">

                                                        REQUEST REFERENCE

                                                    </p>

                                                    <p
                                                        style="margin:0;font-size:26px;line-height:34px;font-weight:bold;color:#141414;">

                                                        #{{ $req->id }}

                                                    </p>

                                                </td>

                                                <td align="right" valign="middle">

                                                    <span
                                                        style="display:inline-block;padding:8px 10px;background-color:#FFE7A0;border:1px solid #EBD48E;border-radius:6px;font-size:11px;font-weight:bold;line-height:17px;color:#735000;">

                                                        &#9679;&nbsp; Pending Review

                                                    </span>

                                                </td>
                                            </tr>

                                        </table>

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

                            <!-- Distributor information card -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                style="border:1px solid #E5E5E5;border-radius:12px;overflow:hidden;">

                                <!-- Card heading -->
                                <tr>
                                    <td bgcolor="#F7F7F7" style="padding:16px 18px;border-bottom:1px solid #E5E5E5;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td width="36" valign="middle">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>
                                                            <td width="26" height="26" align="center"
                                                                bgcolor="#141414"
                                                                style="border-radius:6px;font-size:11px;font-weight:bold;color:#FFC928;">

                                                                01

                                                            </td>
                                                        </tr>

                                                    </table>

                                                </td>

                                                <td valign="middle">

                                                    <h3
                                                        style="margin:0;font-size:14px;font-weight:bold;color:#141414;">

                                                        Distributor Information

                                                    </h3>

                                                </td>
                                            </tr>

                                        </table>

                                    </td>
                                </tr>

                                <!-- Distributor data -->
                                <tr>
                                    <td style="padding:4px 18px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <!-- Email address -->
                                            <tr>
                                                <td width="38%" valign="top" class="detail-label"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:13px;line-height:20px;color:#777777;">

                                                    Email Address

                                                </td>

                                                <td align="right" valign="top" class="detail-value"
                                                    style="padding:16px 0;border-bottom:1px solid #EEEEEE;font-size:13px;line-height:20px;font-weight:bold;color:#141414;word-break:break-word;">

                                                    {{ $req->email }}

                                                </td>
                                            </tr>

                                            <!-- Distributor ID -->
                                            <tr>
                                                <td class="detail-label"
                                                    style="padding:16px 0;font-size:13px;line-height:20px;color:#777777;">

                                                    Distributor ID

                                                </td>

                                                <td align="right" class="detail-value"
                                                    style="padding:16px 0;font-size:13px;line-height:20px;font-weight:bold;color:#141414;">

                                                    {{ $req->user->distributor_id ?? 'N/A' }}

                                                </td>
                                            </tr>

                                            <!-- Current name -->
                                            @if ($req->needsNameUpdate())
                                                <tr>
                                                    <td valign="top" class="detail-label"
                                                        style="padding:16px 0;border-top:1px solid #EEEEEE;font-size:13px;line-height:20px;color:#777777;">

                                                        Current Name

                                                    </td>

                                                    <td align="right" valign="top" class="detail-value"
                                                        style="padding:16px 0;border-top:1px solid #EEEEEE;font-size:13px;line-height:20px;font-weight:bold;color:#141414;word-break:break-word;">

                                                        {{ $req->user->full_name ?? 'N/A' }}

                                                    </td>
                                                </tr>
                                            @endif

                                            <!-- Current date of birth -->
                                            @if ($req->needsDobUpdate())
                                                <tr>
                                                    <td class="detail-label"
                                                        style="padding:16px 0;border-top:1px solid #EEEEEE;font-size:13px;line-height:20px;color:#777777;">

                                                        Current DOB

                                                    </td>

                                                    <td align="right" class="detail-value"
                                                        style="padding:16px 0;border-top:1px solid #EEEEEE;font-size:13px;line-height:20px;font-weight:bold;color:#141414;">

                                                        {{ optional($req->user->date_of_birth)->format('d M Y') ?? 'N/A' }}

                                                    </td>
                                                </tr>
                                            @endif

                                        </table>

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

                            <!-- Requested changes card -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                style="border:1px solid #E5E5E5;border-radius:12px;overflow:hidden;">

                                <!-- Card heading -->
                                <tr>
                                    <td bgcolor="#F7F7F7" style="padding:16px 18px;border-bottom:1px solid #E5E5E5;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td width="36" valign="middle">

                                                    <table role="presentation" cellpadding="0" cellspacing="0">

                                                        <tr>
                                                            <td width="26" height="26" align="center"
                                                                bgcolor="#141414"
                                                                style="border-radius:6px;font-size:11px;font-weight:bold;color:#FFC928;">

                                                                02

                                                            </td>
                                                        </tr>

                                                    </table>

                                                </td>

                                                <td valign="middle">

                                                    <h3
                                                        style="margin:0;font-size:14px;font-weight:bold;color:#141414;">

                                                        Requested Changes

                                                    </h3>

                                                </td>
                                            </tr>

                                        </table>

                                    </td>
                                </tr>

                                <!-- Correction reason -->
                                <tr>
                                    <td style="padding:20px 18px 16px;">

                                        <p style="margin:0 0 8px;font-size:12px;line-height:18px;color:#777777;">

                                            Reason for Correction

                                        </p>

                                        <p
                                            style="margin:0;font-size:15px;font-weight:bold;line-height:24px;color:#141414;word-break:break-word;">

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

                                <!-- Dynamic editable fields -->
                                <tr>
                                    <td style="padding:18px;">

                                        <p style="margin:0 0 12px;font-size:12px;line-height:18px;color:#777777;">

                                            Fields to be Updated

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

                            <!-- Spacing -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td height="24" style="height:24px;font-size:0;line-height:0;">
                                        &nbsp;
                                    </td>
                                </tr>

                            </table>

                            <!-- Verification information -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                                bgcolor="#F7F7F7"
                                style="background-color:#F7F7F7;border:1px solid #E5E5E5;border-radius:8px;">

                                <tr>
                                    <td width="4" bgcolor="#FFC928" style="width:4px;">

                                        &nbsp;

                                    </td>

                                    <td style="padding:18px;">

                                        <p
                                            style="margin:0 0 7px;font-size:13px;font-weight:bold;line-height:20px;color:#141414;">

                                            Verification Required

                                        </p>

                                        <p style="margin:0;font-size:12px;line-height:21px;color:#666666;">

                                            Please verify the distributor's
                                            information before approving
                                            any changes to their profile.

                                            Ensure that the requested
                                            corrections comply with the
                                            applicable verification process.

                                        </p>

                                    </td>
                                </tr>

                            </table>

                            <!-- Primary CTA -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                <tr>
                                    <td align="center" style="padding:28px 0 12px;">

                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

                                            <tr>
                                                <td align="center" bgcolor="#141414"
                                                    style="background-color:#141414;border-radius:8px;">

                                                    <a href="{{ $adminUrl }}" target="_blank"
                                                        style="display:block;padding:17px 20px;border:1px solid #141414;border-radius:8px;font-size:14px;font-weight:bold;line-height:22px;color:#FFFFFF;text-decoration:none;text-align:center;">

                                                        Review Correction Request

                                                        <span style="color:#FFC928;font-size:19px;">

                                                            &nbsp; &#8594;

                                                        </span>

                                                    </a>

                                                </td>
                                            </tr>

                                        </table>

                                    </td>
                                </tr>

                            </table>

                            <!-- CTA supporting text -->
                            <p
                                style="margin:0 0 30px;text-align:center;font-size:11px;line-height:19px;color:#777777;">

                                Sign in to the admin panel to review
                                and manage this request.

                            </p>

                            <!-- Closing -->
                            <p style="margin:0 0 6px;font-size:13px;line-height:22px;color:#777777;">

                                Regards,

                            </p>

                            <p style="margin:0;font-size:15px;font-weight:bold;line-height:24px;color:#141414;">

                                IndieKonnect Operations

                            </p>

                            <p style="margin:2px 0 0;font-size:12px;line-height:20px;color:#777777;">

                                Distributor Management System

                            </p>

                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td align="center" bgcolor="#F7F7F7" style="padding:28px 24px;border-top:1px solid #E5E5E5;">

                            <!-- Internal notification -->
                            <p
                                style="margin:0 0 12px;font-size:10px;font-weight:bold;line-height:18px;letter-spacing:1.5px;color:#141414;">

                                INTERNAL ADMIN NOTIFICATION

                            </p>

                            <p style="margin:0 0 16px;font-size:11px;line-height:20px;color:#777777;">

                                This automated email is intended for
                                authorized administrators only.<br>

                                Please do not reply directly to this message.

                            </p>

                            <!-- Website -->
                            <a href="{{ $frontendUrl }}" target="_blank"
                                style="font-size:12px;font-weight:bold;line-height:20px;color:#141414;text-decoration:none;">

                                {{ parse_url($frontendUrl, PHP_URL_HOST) ?: 'www.indiekonnect.com' }}

                            </a>

                            <!-- Copyright -->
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

                <!-- Outer confidentiality notice -->
                <p
                    style="max-width:540px;margin:20px 0 0;font-size:11px;line-height:18px;color:#888888;text-align:center;">

                    Confidential: This email contains distributor
                    information intended for authorized personnel.
                    Please handle it securely.

                </p>

            </td>
        </tr>

    </table>

</body>

</html>
