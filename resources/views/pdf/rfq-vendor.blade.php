<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Request for Quotation {{ $rfqNumber }}</title>
    <style>
        @page { margin: 26px 30px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #111827; }
        .frame { border: 2px solid #111827; padding: 14px 16px; }
        table { border-collapse: collapse; }
        .w100 { width: 100%; }
        .company-name { font-family: 'DejaVu Serif', serif; font-size: 15px; font-weight: bold; }
        .muted { color: #4b5563; }
        .requester-phone { color: #0b4f63; font-weight: bold; }
        .banner { background: #0b4f63; color: #ffffff; text-align: center; font-family: 'DejaVu Serif', serif;
                  font-size: 14px; font-weight: bold; padding: 8px 6px; letter-spacing: 1px; line-height: 1.5; }
        .boxed td { border: 1px solid #111827; padding: 3px 6px; }
        .boxed td.k { width: 46%; }
        .boxed td.v { text-align: center; }
        .facts td { padding: 2px 6px; }
        .facts td.k { color: #111827; }
        table.lines { width: 100%; margin-top: 14px; }
        table.lines th { border: 1px solid #111827; padding: 5px 4px; font-size: 9px; text-align: center; background: #f3f4f6; }
        table.lines td { border: 1px solid #111827; padding: 5px 4px; vertical-align: middle; text-align: center; }
        table.lines td.long { text-align: center; font-size: 9px; line-height: 1.35; }
        h3 { font-size: 11px; margin: 14px 0 4px; }
        ol.terms { margin: 0; padding-left: 16px; }
        ol.terms li { margin-bottom: 2px; }
        .block { white-space: pre-wrap; margin-bottom: 6px; }
        .respond { border: 1px solid #9ca3af; padding: 6px 8px; margin-top: 12px; }
        .signature { margin-top: 30px; text-align: right; }
        .signature .line { display: inline-block; width: 220px; border-top: 1px dotted #111827; text-align: center; padding-top: 3px; font-weight: bold; }
    </style>
</head>
<body>
<div class="frame">

    {{-- Header: company + requester (left), logo (right) --}}
    <table class="w100">
        <tr>
            <td style="vertical-align: top;">
                <div class="company-name">{{ $company['name'] }}</div>
                <div>{{ $company['address'] }}</div>
                <div>{{ $company['website'] }}</div>
                @if($requesterName)
                    <div>Requester; {{ $requesterName }}@if($requesterEmail) ({{ $requesterEmail }})@endif</div>
                @endif
                @if($requesterPhone)
                    <div class="requester-phone">{{ $requesterPhone }}</div>
                @endif
            </td>
            <td style="vertical-align: top; text-align: right; width: 34%;">
                @if($logo)
                    <img src="{{ $logo }}" alt="{{ $company['name'] }}" style="height: 52px;">
                @endif
            </td>
        </tr>
    </table>

    <table class="w100" style="margin-top: 14px;">
        <tr>
            <td style="width: 58%;"></td>
            <td><div class="banner">REQUEST FOR<br>QUOTATION (RFQ)</div></td>
        </tr>
    </table>

    {{-- Incoterm / validity / custom fields (left); dates and RFQ number (right) --}}
    <table class="w100" style="margin-top: 14px;">
        <tr>
            <td style="vertical-align: top; width: 48%;">
                <table class="boxed w100">
                    <tr><td class="k">INCOTERM</td><td class="v">{{ $incoterm ?: '—' }}</td></tr>
                    <tr><td class="k">Quote Validity</td><td class="v">{{ $quoteValidity ?: '—' }}</td></tr>
                    @foreach($customFields as $field)
                        <tr><td class="k">{{ $field['label'] }}</td><td class="v">{{ $field['value'] !== '' ? $field['value'] : '—' }}</td></tr>
                    @endforeach
                </table>
            </td>
            <td style="width: 6%;"></td>
            <td style="vertical-align: top;">
                <table class="facts w100">
                    <tr><td class="k">RFQ Issuance Date</td><td>{{ $issuedDate }}</td></tr>
                    <tr><td class="k">RFQ Closing Date</td><td>{{ $closingDate }}</td></tr>
                    <tr><td class="k">RFQ NO</td><td>{{ $rfqNumber }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="w100" style="margin-top: 12px;">
        <tr>
            <td><strong>To:</strong> {{ $vendorName }}@if($vendorEmail) <span class="muted">({{ $vendorEmail }})</span>@endif</td>
            <td style="text-align: right;"><strong>Subject:</strong> {{ $title }}</td>
        </tr>
        <tr>
            <td colspan="2" style="padding-top: 3px;"><strong>Quotation deadline:</strong> {{ $deadline }}</td>
        </tr>
    </table>

    @if($description)
        <div class="block" style="margin-top: 6px;">{{ $description }}</div>
    @endif

    {{-- Items: only this vendor's lines --}}
    <table class="lines">
        <thead>
        <tr>
            <th style="width: 34px;">PR Item No</th>
            <th style="width: 70px;">Item Ref/Part No.</th>
            <th style="width: 82px;">Short Text</th>
            <th style="width: 34px;">UOM</th>
            <th>Long Text / Description</th>
            @foreach($lineColumns as $column)
                <th style="width: 60px;">{{ $column }}</th>
            @endforeach
            <th style="width: 40px;">Currency</th>
            <th style="width: 40px;">PR Quantity</th>
        </tr>
        </thead>
        <tbody>
        @foreach($lines as $i => $line)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td>{{ $line['partNumber'] ?: '—' }}</td>
                <td>{{ $line['itemName'] }}</td>
                <td>{{ $line['unit'] }}</td>
                <td class="long">
                    @if(!empty($line['description'])){{ $line['description'] }}@endif
                    @if(!empty($line['description']) && !empty($line['specifications']))<br>@endif
                    @if(!empty($line['specifications'])){{ $line['specifications'] }}@endif
                    @if(empty($line['description']) && empty($line['specifications']))—@endif
                </td>
                @foreach($lineColumns as $column)
                    <td>{{ $line['customValues'][$column] ?? '—' }}</td>
                @endforeach
                <td>{{ $line['currency'] }}</td>
                <td>{{ $line['quantity'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <div class="muted" style="margin-top: 4px;">Quote each item in the currency shown. Items you cannot supply may be left unquoted.</div>

    @if($paymentTerms)
        <h3>Payment Terms</h3>
        <div class="block">{{ $paymentTerms }}</div>
    @endif
    @if($deliveryTerms)
        <h3>Delivery Terms</h3>
        <div class="block">{{ $deliveryTerms }}</div>
    @endif

    @if(count($termsList))
        <h3>RFQ Terms and Conditions</h3>
        <ol class="terms">
            @foreach($termsList as $term)
                <li>{{ $term }}</li>
            @endforeach
        </ol>
    @endif

    @if($notes)
        <h3>Notes</h3>
        <div class="block">{{ $notes }}</div>
    @endif

    <div class="respond">
        <strong>How to respond</strong><br>
        @if($isUnregistered)
            Reply to {{ $contactEmail ?: ($requesterEmail ?: 'the requester above') }} with your priced quotation (unit price, VAT %, lead time and quotation validity) before the closing date.
        @else
            Log in to the Emerald vendor portal ({{ $portalUrl }}), open RFQ {{ $rfqNumber }} and submit your quotation before the closing date.
        @endif
    </div>

    <div class="signature"><span class="line">Signature</span></div>
</div>
</body>
</html>
