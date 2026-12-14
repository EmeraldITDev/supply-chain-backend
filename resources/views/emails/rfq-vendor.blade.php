<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 640px; margin: 0 auto; padding: 20px; }
        .header { background-color: #047857; color: #fff; padding: 18px; text-align: center; border-radius: 5px 5px 0 0; }
        .header h1 { margin: 0; font-size: 20px; }
        .content { background-color: #f9fafb; padding: 26px; border: 1px solid #e5e7eb; }
        .box { background: #fff; border: 1px solid #d1d5db; padding: 14px 18px; border-radius: 5px; margin: 16px 0; }
        .deadline { background-color: #FEF3C7; border-left: 4px solid #F59E0B; padding: 12px; margin: 16px 0; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th { text-align: left; background: #ecfdf5; padding: 6px; border-bottom: 1px solid #d1d5db; }
        td { padding: 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .button { display: inline-block; background-color: #047857; color: #fff !important; padding: 11px 26px; text-decoration: none; border-radius: 5px; margin: 12px 0; }
        .footer { text-align: center; margin-top: 24px; color: #6b7280; font-size: 13px; }
    </style>
</head>
<body>
<div class="header">
    <h1>{{ $heading }}</h1>
</div>
<div class="content">
    <p>Dear {{ $vendorName }},</p>

    @foreach($intro as $paragraph)
        <p>{{ $paragraph }}</p>
    @endforeach

    <div class="box">
        <strong>{{ $rfqNumber }}</strong> &mdash; {{ $title }}
        @if(!empty($lines))
            <table style="margin-top:10px;">
                <thead><tr><th>Item</th><th>Qty</th><th>Currency</th></tr></thead>
                <tbody>
                @foreach($lines as $line)
                    <tr>
                        <td>{{ $line['itemName'] }}</td>
                        <td>{{ $line['quantity'] }} {{ $line['unit'] }}</td>
                        <td>{{ $line['currency'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>

    @if($deadline)
        <div class="deadline"><strong>Quotation deadline:</strong> {{ $deadline }}</div>
    @endif

    @if($showPortalButton)
        <p style="text-align:center;"><a class="button" href="{{ $portalUrl }}">Open vendor portal</a></p>
    @endif

    @foreach($outro as $paragraph)
        <p>{{ $paragraph }}</p>
    @endforeach

    <p>Regards,<br>{{ $contactName }}<br>Procurement, Emerald Industrial CFZE</p>
</div>
<div class="footer">This email was sent by the Emerald Supply Chain portal.</div>
</body>
</html>
