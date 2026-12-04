<!DOCTYPE html>
<html>

<head>
    <meta charset="UTF-8">
    <title>Welcome to IndieKonnect</title>
</head>

<body style="margin:0; padding:0; background-color:#f4f4f4; font-family:Arial,sans-serif;">

    <div style="max-width:600px; margin:30px auto; background:#ffffff; padding:30px; border-radius:8px;">

        <h2 style="color:#222; text-align:center;">
            Welcome to IndieKonnect!
        </h2>

        <p>Hello {{ $user->name ?? 'Distributor' }},</p>

        <p>
            Congratulations! Your Distributor account has been successfully
            created on <strong>IndieKonnect</strong>.
        </p>

        <p>You can now log in using your registered email address and password.</p>

        <div style="background:#f7f7f7; padding:20px; border-radius:6px; margin:20px 0;">
            <h3 style="margin-top:0;">Your Login Details</h3>

            <p>
                <strong>Name:</strong>
                {{ $user->name ?? 'N/A' }}
            </p>

            <p>
                <strong>Email:</strong>
                {{ $user->email }}
            </p>

            <p>
                <strong>Password:</strong>
                {{ $password }}
            </p>
        </div>

        <p>
            Please keep your login credentials secure and do not share
            your password with anyone.
        </p>

        <p>
            Thank you for joining IndieKonnect. We look forward to
            building a successful partnership with you!
        </p>

        <p>
            Best Regards,<br>
            <strong>Team IndieKonnect</strong>
        </p>

    </div>

</body>

</html>
