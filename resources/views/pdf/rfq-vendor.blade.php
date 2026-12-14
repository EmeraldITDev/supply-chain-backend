<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Request for Quotation {{ $rfqNumber }}</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #1f2937; }
        .header { border-bottom: 2px solid #047857; padding-bottom: 10px; margin-bottom: 14px; }
        .header table { width: 100%; }
        .company { font-size: 14px; font-weight: bold; color: #047857; }
        .doc-title { font-size: 16px; font-weight: bold; margin-top: 4px; }
        .muted { color: #6b7280; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .meta td { padding: 4px 6px; vertical-align: top; }
        .meta td.label { width: 22%; color: #6b7280; }
        .deadline { background: #fef3c7; border-left: 3px solid #f59e0b; padding: 8px 10px; margin-bottom: 14px; font-size: 11px; }
        table.lines { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        table.lines th { background: #ecfdf5; color: #065f46; text-align: left; padding: 6px; border: 1px solid #d1d5db; font-size: 9px; }
        table.lines td { padding: 6px; border: 1px solid #d1d5db; vertical-align: top; }
        table.lines td.num { text-align: right; }
        .price-cell { width: 70px; }
        h3 { font-size: 11px; margin: 12px 0 4px; color: #065f46; }
        .block { white-space: pre-wrap; margin-bottom: 8px; }
        .respond { border: 1px solid #d1d5db; padding: 8px 10px; margin-top: 12px; }
        .footer { margin-top: 18px; font-size: 8px; color: #9ca3af; text-align: center; }
    </style>
</head>
<body>
<div class="header">
    <table>
        <tr>
            <td>
                <div class="company">Emerald Industrial CFZE</div>
                <div class="doc-title">Request for Quotation</div>
                <div class="muted">{{ $rfqNumber }} &middot; Issued {{ $issuedDate }}</div>
            </td>
            <td style="text-align:right;">
                @if($logo)
                    <img src="{{ $logo }}" alt="Emerald" style="height:48px;">
                @endif
            </td>
        </tr>
    </table>
</div>

<table class="meta">
    <tr>
        <td class="label">To</td>
        <td><strong>{{ $vendorName }}</strong>@if($vendorEmail)<br><span class="muted">{{ $vendorEmail }}</span>@endif</td>
        <td class="label">RFQ title</td>
        <td>{{ $title }}</td>
    </tr>
    <tr>
        <td class="label">Requesting department</td>
        <td>{{ $department ?: '—' }}</td>
        <td class="label">Contact</td>
        <td>{{ $contactName }}@if($contactEmail)<br><span class="muted">{{ $contactEmail }}</span>@endif</td>
    </tr>
</table>

<div class="deadline">
    <strong>Quotation deadline:</strong> {{ $deadline }}
</div>

@if($description)
    <h3>Description</h3>
    <div class="block">{{ $description }}</div>
@endif

<h3>Items requested ({{ count($lines) }})</h3>
<table class="lines">
    <thead>
    <tr>
        <th style="width:22px;">#</th>
        <th>Item</th>
        <th style="width:52px;">Type</th>
        <th style="width:42px;">Qty</th>
        <th style="width:40px;">Unit</th>
        <th style="width:42px;">Currency</th>
        <th class="price-cell">Unit price</th>
        <th style="width:38px;">VAT %</th>
        <th style="width:48px;">Lead time (days)</th>
    </tr>
    </thead>
    <tbody>
    @foreach($lines as $i => $line)
        <tr>
            <td>{{ $i + 1 }}</td>
            <td>
                <strong>{{ $line['itemName'] }}</strong>
                <div class="muted">{{ $line['category'] }}</div>
                @if(!empty($line['description']))<div>{{ $line['description'] }}</div>@endif
                @if(!empty($line['specifications']))<div class="muted">Specs: {{ $line['specifications'] }}</div>@endif
            </td>
            <td>{{ ucfirst($line['lineType'] ?? '') }}</td>
            <td class="num">{{ $line['quantity'] }}</td>
            <td>{{ $line['unit'] }}</td>
            <td>{{ $line['currency'] }}</td>
            <td></td>
            <td></td>
            <td></td>
        </tr>
    @endforeach
    </tbody>
</table>
<div class="muted">Please quote in the currency shown for each item. Prices for items you cannot supply may be left blank.</div>

@if($paymentTerms)
    <h3>Payment terms</h3>
    <div class="block">{{ $paymentTerms }}</div>
@endif
@if($deliveryTerms)
    <h3>Delivery terms</h3>
    <div class="block">{{ $deliveryTerms }}</div>
@endif
@if($terms)
    <h3>Terms and conditions</h3>
    <div class="block">{{ $terms }}</div>
@endif
@if($notes)
    <h3>Notes</h3>
    <div class="block">{{ $notes }}</div>
@endif

<div class="respond">
    <strong>How to respond</strong><br>
    @if($isUnregistered)
        Reply to {{ $contactEmail ?: 'the contact above' }} with your priced quotation (unit price, VAT %, lead time and quotation validity) before the deadline.
    @else
        Log in to the Emerald vendor portal ({{ $portalUrl }}), open RFQ {{ $rfqNumber }} and submit your quotation before the deadline.
    @endif
</div>

<div class="footer">Generated by the Emerald Supply Chain portal &middot; {{ $rfqNumber }}</div>
</body>
</html>
