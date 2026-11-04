<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $invoice->number }}</title>
    <style>
        @page { margin: 34px 40px; }
        * { box-sizing: border-box; }
        body { color: #172b3a; font: 10px DejaVu Sans, sans-serif; line-height: 1.5; }
        .top { width: 100%; border-bottom: 3px solid #087e87; padding-bottom: 16px; }
        .brand { width: 64%; vertical-align: top; }
        .document { width: 36%; text-align: right; vertical-align: top; }
        .logo { max-width: 130px; max-height: 62px; margin-bottom: 7px; }
        h1 { margin: 0 0 4px; color: #075d68; font-size: 22px; }
        h2 { margin: 0 0 5px; font-size: 13px; }
        h3 { margin: 0 0 7px; color: #536574; font-size: 9px; text-transform: uppercase; letter-spacing: .08em; }
        .muted { color: #657582; }
        .parties { width: 100%; margin: 20px 0 14px; }
        .parties td { width: 50%; vertical-align: top; }
        .facts { width: 100%; margin: 14px 0; border-collapse: separate; border-spacing: 5px; }
        .facts td { width: 33.33%; padding: 10px; background: #f2f7f7; vertical-align: top; }
        .items { margin-top: 16px; width: 100%; border-collapse: collapse; }
        .items tr { page-break-inside: avoid; }
        .items thead { display: table-header-group; }
        .items th { background: #edf7f7; color: #075d68; font-weight: bold; text-align: left; }
        .items th, .items td { border-bottom: 1px solid #dce6e8; padding: 9px 7px; }
        .right { text-align: right !important; }
        .totals { margin: 14px 0 0 auto; width: 45%; border-collapse: collapse; }
        .totals td { padding: 5px 2px; }
        .grand { border-top: 2px solid #087e87; color: #075d68; font-size: 14px; font-weight: bold; }
        .balance { border-top: 2px solid #087e87; color: #075d68; font-size: 14px; font-weight: bold; }
        .notes { margin-top: 20px; padding: 13px; border: 1px solid #dce6e8; page-break-inside: avoid; }
        .footer { position: fixed; bottom: -18px; left: 0; right: 0; border-top: 1px solid #dce6e8; padding-top: 7px; color: #657582; font-size: 8px; text-align: center; }
    </style>
</head>
<body>
    <table class="top"><tr>
        <td class="brand">
            @if($logo)<img class="logo" src="{{ $logo }}" alt="Company logo"><br>@endif
            <h2>{{ $companyName }}</h2>
            @if($profile?->registrationNumber)<div>Company registration no.: {{ $profile->registrationNumber }}</div>@endif
            @if($profile?->tourismRegistrationNo)<div>Tourism registration no.: {{ $profile->tourismRegistrationNo }}</div>@endif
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
            @if($address)<div>{{ implode(', ', $address) }}</div>@endif
            @if($profile?->phonePrimary)<div>Phone: {{ $profile->phonePrimary }}</div>@endif
            @if($profile?->email)<div>Email: {{ $profile->email }}</div>@endif
            @if($profile?->sstRegistrationNo)<div>SST no.: {{ $profile->sstRegistrationNo }}</div>@endif
            @if($profile?->tin)<div>TIN: {{ $profile->tin }}</div>@endif
            @if($profile?->website)<div>Website: {{ $profile->website }}</div>@endif
        </td>
        <td class="document"><h1>INVOICE</h1><strong>{{ $invoice->number }}</strong><br>
            <span class="muted">Issued {{ \Illuminate\Support\Carbon::parse($invoice->date)->format('d M Y') }}</span><br>
            <span class="muted">Due {{ \Illuminate\Support\Carbon::parse($invoice->dueDate)->format('d M Y') }}</span><br>
            <strong>{{ str($invoice->status)->replace('_', ' ')->title() }}</strong>
        </td>
    </tr></table>

    <table class="parties"><tr>
        <td><h3>Bill to</h3><strong>{{ $customer->name ?? 'Customer' }}</strong>
            @if($customer?->code)<br>{{ $customer->code }}@endif
            @if($customer?->email)<br>{{ $customer->email }}@endif
            @if($customer?->phone)<br>{{ $customer->phone }}@endif
        </td>
        <td class="right"><h3>Booking &amp; package</h3><strong>{{ $bookingInfo['packageName'] ?? 'Travel package' }}</strong><br>
            <span>{{ $bookingInfo['destination'] ?? 'Destination to be confirmed' }}</span><br>
            <span class="muted">Booking reference {{ $bookingInfo['reference'] }}</span>
        </td>
    </tr></table>

    <table class="facts"><tr>
        <td><h3>Departure</h3><strong>{{ $bookingInfo['departureDate'] ? \Illuminate\Support\Carbon::parse($bookingInfo['departureDate'])->format('d/m/Y') : 'To be confirmed' }}</strong></td>
        <td><h3>Return</h3><strong>{{ $bookingInfo['returnDate'] ? \Illuminate\Support\Carbon::parse($bookingInfo['returnDate'])->format('d/m/Y') : 'To be confirmed' }}</strong></td>
        <td><h3>Travellers</h3><strong>{{ $bookingInfo['travelers'] }}</strong></td>
    </tr></table>

    <table class="items"><thead><tr><th>Description</th><th class="right">Qty</th><th class="right">Unit price</th><th class="right">Discount</th><th class="right">Tax</th><th class="right">Total</th></tr></thead><tbody>
        @foreach($lines as $line)
            @if((float) $line->quantity !== 0.0)
            <tr><td>{{ $line->description }}</td><td class="right">{{ number_format((float) $line->quantity, 4) }}</td><td class="right">{{ number_format((float) $line->unitPrice, 2) }}</td><td class="right">{{ number_format((float) $line->discount, 2) }}</td><td class="right">{{ number_format((float) $line->taxAmount, 2) }}</td><td class="right">{{ number_format((float) $line->total, 2) }}</td></tr>
            @endif
        @endforeach
    </tbody></table>
    <table class="totals"><tr><td>Subtotal</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->subtotal, 2) }}</td></tr><tr><td>Tax</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->taxTotal, 2) }}</td></tr><tr class="grand"><td>Invoice total</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->total, 2) }}</td></tr><tr><td>Paid</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->paid, 2) }}</td></tr><tr class="balance"><td>Balance due</td><td class="right">{{ $invoice->currency }} {{ number_format((float) $invoice->balance, 2) }}</td></tr></table>
    @if($invoice->notes)<div class="notes"><h3>Notes</h3>{{ $invoice->notes }}</div>@endif
    <div class="footer">{{ $companyName }} · Invoice {{ $invoice->number }} · Booking {{ $bookingInfo['reference'] }}</div>
</body>
</html>
