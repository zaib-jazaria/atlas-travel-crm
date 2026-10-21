<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice->number }}</title>
    <style>
        @page { margin: 32px 38px; }
        * { box-sizing: border-box; }
        body { color: #172b3a; font: 11px DejaVu Sans, sans-serif; line-height: 1.45; }
        .top { width: 100%; border-bottom: 2px solid #087e87; padding-bottom: 18px; }
        .brand { width: 64%; vertical-align: top; }
        .document { width: 36%; text-align: right; vertical-align: top; }
        .logo { max-width: 120px; max-height: 64px; margin-bottom: 8px; }
        h1 { margin: 0 0 5px; color: #075d68; font-size: 23px; }
        h2 { margin: 0 0 8px; font-size: 12px; }
        .muted { color: #657582; }
        .details { margin-top: 24px; width: 100%; }
        .details td { width: 50%; vertical-align: top; }
        .items { margin-top: 24px; width: 100%; border-collapse: collapse; }
        .items tr { page-break-inside: avoid; }
        .items thead { display: table-header-group; }
        .items th { background: #edf7f7; color: #075d68; font-weight: bold; text-align: left; }
        .items th, .items td { border-bottom: 1px solid #dce6e8; padding: 9px 7px; }
        .right { text-align: right !important; }
        .totals { margin: 14px 0 0 auto; width: 42%; border-collapse: collapse; }
        .totals td { padding: 4px 0; }
        .grand { border-top: 1px solid #087e87; color: #075d68; font-size: 15px; font-weight: bold; }
        .notes { margin-top: 22px; padding: 12px; background: #f6f9f9; }
        .footer { position: fixed; bottom: -14px; left: 0; right: 0; border-top: 1px solid #dce6e8; padding-top: 8px; color: #657582; font-size: 9px; }
    </style>
</head>
<body>
    <table class="top"><tr>
        <td class="brand">
            @if($logo)<img class="logo" src="{{ $logo }}" alt="Company logo"><br>@endif
            <h2>{{ $companyName }}</h2>
            <div>Registration no.: {{ $profile->registrationNumber ?? '—' }}</div>
            <div>Tourism registration no.: {{ $profile->tourismRegistrationNo ?? '—' }}</div>
            @php
                $address = array_filter([
                    $profile->legalAddress1 ?? null, $profile->legalAddress2 ?? null,
                    trim(implode(' ', array_filter([$profile->legalPostCode ?? null, $profile->legalCity ?? null]))),
                    $profile->legalState ?? null, $profile->legalCountry ?? null,
                ]);
                if ($address === []) {
                    $address = array_filter([
                        $profile->mailingAddress1 ?? null, $profile->mailingAddress2 ?? null,
                        trim(implode(' ', array_filter([$profile->mailingPostCode ?? null, $profile->mailingCity ?? null]))),
                        $profile->mailingState ?? null, $profile->mailingCountry ?? null,
                    ]);
                }
            @endphp
            <div>{{ $address ? implode(', ', $address) : 'Address not provided' }}</div>
            <div>Phone: {{ $profile->phonePrimary ?? '—' }}</div>
            <div>Email: {{ $profile->email ?? '—' }}</div>
            @if($profile?->sstRegistrationNo)<div>SST no.: {{ $profile->sstRegistrationNo }}</div>@endif
            <div>TIN: {{ $profile->tin ?? '—' }}</div>
            <div>Website: {{ $profile->website ?? '—' }}</div>
        </td>
        <td class="document"><h1>INVOICE</h1><strong>{{ $invoice->number }}</strong><br>
            <span class="muted">Date: {{ \Illuminate\Support\Carbon::parse($invoice->date)->format('d M Y') }}</span><br>
            <span class="muted">Due: {{ \Illuminate\Support\Carbon::parse($invoice->dueDate)->format('d M Y') }}</span><br>
            <span class="muted">Status: {{ $invoice->status }}</span>
        </td>
    </tr></table>

    <table class="details"><tr><td><span class="muted">BILL TO</span><br><strong>{{ $customer->name ?? 'Customer' }}</strong>
        @if($customer?->code)<br>{{ $customer->code }}@endif
        @if($customer?->email)<br>{{ $customer->email }}@endif
        @if($customer?->phone)<br>{{ $customer->phone }}@endif
    </td><td class="right"><span class="muted">CURRENCY</span><br><strong>{{ $invoice->currency }}</strong></td></tr></table>

    @if(isset($bookingInfo))
        <div class="notes" style="border-left: 3px solid #087e87; page-break-inside: avoid;">
            <h2 style="color: #075d68;">Booking details</h2>
            <table style="width: 100%;"><tr>
                <td style="width: 50%; vertical-align: top;">
                    <strong>Reference:</strong> {{ $bookingInfo['reference'] }}<br>
                    <strong>Package:</strong> {{ $bookingInfo['packageCode'] }} · {{ $bookingInfo['packageName'] }}<br>
                    <strong>Destination:</strong> {{ $bookingInfo['destination'] ?? '—' }}
                </td>
                <td style="vertical-align: top;">
                    <strong>Travellers:</strong> {{ $bookingInfo['travelers'] }}<br>
                    <strong>Departure:</strong> {{ $bookingInfo['departureDate'] ? \Illuminate\Support\Carbon::parse($bookingInfo['departureDate'])->format('d M Y') : '—' }}<br>
                    <strong>Return:</strong> {{ $bookingInfo['returnDate'] ? \Illuminate\Support\Carbon::parse($bookingInfo['returnDate'])->format('d M Y') : '—' }}
                </td>
            </tr></table>
        </div>
    @endif

    <table class="items"><thead><tr><th>Description</th><th class="right">Qty</th><th class="right">Unit price</th><th class="right">Discount</th><th class="right">Tax</th><th class="right">Total</th></tr></thead><tbody>
        @foreach($lines as $line)
            <tr><td>{{ $line->description }}</td><td class="right">{{ number_format((float) $line->quantity, 4) }}</td><td class="right">{{ number_format((float) $line->unitPrice, 2) }}</td><td class="right">{{ number_format((float) $line->discount, 2) }}</td><td class="right">{{ number_format((float) $line->taxAmount, 2) }}</td><td class="right">{{ number_format((float) $line->total, 2) }}</td></tr>
        @endforeach
    </tbody></table>
    <table class="totals"><tr><td>Subtotal</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->subtotal, 2) }}</td></tr><tr><td>Tax</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->taxTotal, 2) }}</td></tr><tr class="grand"><td>Total</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->total, 2) }}</td></tr><tr><td>Paid</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->paid, 2) }}</td></tr><tr><td>Balance due</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->balance, 2) }}</td></tr></table>
    @if($invoice->notes)<div class="notes"><strong>Notes</strong><br>{{ $invoice->notes }}</div>@endif
    <div class="footer">{{ $companyName }} · {{ $invoice->number }}</div>
</body>
</html>
