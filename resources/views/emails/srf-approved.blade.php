<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>SRF Approved</title>
</head>
<body style="margin:0; padding:24px 12px; background:#171717; color:#9eafc6; font-family:Arial,Helvetica,sans-serif; line-height:1.55;">
    <div style="width:100%; max-width:790px; margin:0 auto; background:#202629;">
        <div style="padding:28px 28px 22px; text-align:center;">
            <h1 style="margin:0; color:#b9c8d8; font-size:20px; font-weight:700;">Emerald Industrial CFZE</h1>
        </div>
        <div style="max-width:570px; margin:0 auto; padding:34px 32px 28px; background:#1d1d1d;">
            <h2 style="margin:0 0 14px; color:#b9c8d8; font-size:18px;">Hello {{ $recipientName }},</h2>
            <p style="margin:0 0 8px;">Your Service Requisition Form has been approved.</p>
            <p style="margin:0;"><strong style="color:#b9c8d8;">SRF Number:</strong> {{ $srf->formatted_id ?? $srf->srf_id }}</p>
            <p style="margin:0;"><strong style="color:#b9c8d8;">Approved By:</strong> {{ $approverName }}</p>
            @if($remarks)
                <p style="margin:0;"><strong style="color:#b9c8d8;">Remarks:</strong> {{ $remarks }}</p>
            @endif
            <div style="margin:34px 0; text-align:center;">
                <a href="{{ $srfUrl }}" style="display:inline-block; padding:12px 22px; border-radius:4px; background:#2f3d59; color:#ffffff; font-weight:700; text-decoration:none;">View SRF Details</a>
            </div>
            <p style="margin:0 0 16px;">The SRF has been passed to Procurement for the next step.</p>
            <p style="margin:0;">Regards,<br>Emerald Industrial CFZE</p>
        </div>
    </div>
</body>
</html>
