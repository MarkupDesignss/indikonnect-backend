<!DOCTYPE html>
<html>

<head>
    <title>Invalid Link</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
</head>

<body style="margin:0;padding:0;background:#f4f6f8;font-family:Arial,sans-serif;">
    <div
        style="max-width:480px;margin:60px auto;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,0.05);text-align:center;">
        <div style="background:#b91c1c;color:#fff;padding:18px 24px;">
            {{-- <img src="https://www.markupdesigns.net/indikonnect/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png"
                alt="Logo" style="max-height:44px;display:block;margin:0 auto 10px;"> --}}
            <img src="{{ rtrim(config('app.url'), '/') }}/storage/logos/MmVFOudCiVU3Y8C0sf2gEEXna5jSKroCDj8xYMo0.png"
                alt="Logo" style="max-height:44px;display:block;margin:0 auto 10px;">
            <h3 style="margin:0;font-size:18px;">❌ Link Invalid or Expired</h3>
        </div>
        <div style="padding:24px;color:#333;font-size:14px;">
            <p>This correction link is either invalid, already used, or expired.</p>
            <p>Please raise a new correction request if needed.</p>
        </div>
        <div style="background:#f9fafb;padding:14px 24px;font-size:12px;color:#888;">
            <a href="{{ config('app.frontend_url', env('FRONTEND_URL')) }}"
                style="color:#2563eb;text-decoration:none;">{{ config('app.frontend_url', env('FRONTEND_URL')) }}</a>
        </div>
    </div>
</body>

</html>
