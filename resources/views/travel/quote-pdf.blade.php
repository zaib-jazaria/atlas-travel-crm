<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Accepted quotation {{ $snapshot['reference'] ?? '' }}</title>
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
        .facts td { width: 33.33%; padding: 10px; background: #f2f7f7; border-radius: 4px; vertical-align: top; }
        .items { width: 100%; margin-top: 16px; border-collapse: collapse; }
        .items tr { page-break-inside: avoid; }
        .items th { background: #edf7f7; color: #075d68; text-align: left; }
        .items th, .items td { padding: 9px 7px; border-bottom: 1px solid #dce6e8; }
        .right { text-align: right; }
        .totals { width: 45%; margin: 14px 0 0 auto; border-collapse: collapse; }
        .totals td { padding: 5px 2px; }
        .grand { border-top: 2px solid #087e87; color: #075d68; font-size: 14px; font-weight: bold; }
        .notes, .ack { margin-top: 20px; padding: 13px; border: 1px solid #dce6e8; page-break-inside: avoid; }
        .ack { border: 2px solid #16845a; background: #f2fbf6; }
        .accepted { float: right; padding: 4px 9px; border: 2px solid #16845a; color: #126844; font-weight: bold; letter-spacing: .12em; }
        .ack-grid { width: 100%; margin-top: 12px; border-top: 1px solid #c8e7d7; }
        .ack-grid td { width: 50%; padding-top: 10px; vertical-align: top; }
        .signature { max-width: 220px; max-height: 65px; }
        .footer { position: fixed; bottom: -18px; left: 0; right: 0; border-top: 1px solid #dce6e8; padding-top: 7px; color: #657582; font-size: 8px; text-align: center; }
    </style>
</head>
<body>
    @php
        $company = $snapshot['company'] ?? [];
        $acknowledgement = $snapshot['acknowledgement'] ?? [];
        $issuedAt = $snapshot['issuedAt'] ?? $quote->createdAt;
        $acceptedAt = $acknowledgement['confirmedAt'] ?? $quote->respondedAt;
        $address = array_filter($company['address'] ?? []);
        $money = fn ($amount) => ($snapshot['currency'] ?? 'MYR').' '.number_format((float) $amount, 2);
        $passengerTypes = $snapshot['passengerTypes'] ?? [
            ['type' => 'Adult', 'count' => $snapshot['adults'] ?? $snapshot['travelers'] ?? 0, 'unitPrice' => $snapshot['unitPrice'] ?? 0],
            ['type' => 'Child', 'count' => $snapshot['children'] ?? 0, 'unitPrice' => $snapshot['unitPrice'] ?? 0],
            ['type' => 'Infant', 'count' => $snapshot['infants'] ?? 0, 'unitPrice' => $snapshot['unitPrice'] ?? 0],
        ];
        $passengerSummary = collect($passengerTypes)->filter(fn ($item) => (int) ($item['count'] ?? 0) > 0)
            ->map(fn ($item) => ($item['count'] ?? 0).' '.strtolower($item['type'] ?? 'passenger'))
            ->implode(' · ');
    @endphp
    <table class="top"><tr>
        <td class="brand">
            @if(!empty($company['logo']))<img class="logo" src="{{ $company['logo'] }}" alt="Company logo"><br>@endif
            <h2>{{ $company['name'] ?? 'Travel company' }}</h2>
            @if(!empty($company['registrationNumber']))<div>Company registration no.: {{ $company['registrationNumber'] }}</div>@endif
            @if(!empty($company['tourismRegistrationNo']))<div>Tourism registration no.: {{ $company['tourismRegistrationNo'] }}</div>@endif
            @if($address)<div>{{ implode(', ', $address) }}</div>@endif
            @if(!empty($company['phone']))<div>Phone: {{ $company['phone'] }}</div>@endif
            @if(!empty($company['email']))<div>Email: {{ $company['email'] }}</div>@endif
            @if(!empty($company['website']))<div>Website: {{ $company['website'] }}</div>@endif
            @if(!empty($company['sstRegistrationNo']))<div>SST no.: {{ $company['sstRegistrationNo'] }}</div>@endif
            @if(!empty($company['tin']))<div>TIN: {{ $company['tin'] }}</div>@endif
        </td>
        <td class="document">
            <h1>TRAVEL QUOTATION</h1>
            <span class="muted">Quotation No.</span><br>
            <strong>{{ $snapshot['reference'] ?? '—' }}</strong><br>
            <span class="muted">Version {{ $quote->version }}</span><br>
            <span class="muted">Issued {{ \Illuminate\Support\Carbon::parse($issuedAt)->format('d M Y') }}</span><br>
            <span class="muted">Valid until {{ \Illuminate\Support\Carbon::parse($quote->expiresAt)->format('d M Y') }}</span>
        </td>
    </tr></table>

    <table class="parties"><tr>
        <td><h3>Prepared for</h3><strong>{{ $snapshot['customerName'] ?? 'Customer' }}</strong>
            @if(!empty($snapshot['customerEmail']))<br>{{ $snapshot['customerEmail'] }}@endif
            @if(!empty($snapshot['customerPhone']))<br>{{ $snapshot['customerPhone'] }}@endif
        </td>
        <td class="right"><h3>Package &amp; destination</h3><strong>{{ $snapshot['packageName'] ?? 'Travel package' }}</strong><br>{{ $snapshot['destination'] ?? '—' }}</td>
    </tr></table>

    <table class="facts"><tr>
        <td><h3>Departure</h3><strong>{{ !empty($snapshot['departureDate']) ? \Illuminate\Support\Carbon::parse($snapshot['departureDate'])->format('d M Y') : 'To be confirmed' }}</strong></td>
        <td><h3>Travellers</h3><strong>{{ $snapshot['travelers'] ?? 0 }} total</strong><br><span class="muted">{{ $passengerSummary }}</span></td>
        <td><h3>Status</h3><strong>Accepted by customer</strong></td>
    </tr></table>

    <table class="items">
        <thead><tr><th>Description</th><th class="right">Quantity</th><th class="right">Unit price</th><th class="right">Amount</th></tr></thead>
        <tbody>
            @foreach($passengerTypes as $passenger)
                @if((int) ($passenger['count'] ?? 0) > 0)
                    @php
                        $passengerCount = (int) $passenger['count'];
                        $passengerUnitPrice = (float) ($passenger['unitPrice'] ?? $snapshot['unitPrice'] ?? 0);
                    @endphp
                    <tr>
                        <td><strong>{{ $snapshot['packageName'] ?? 'Travel package' }} · {{ $passenger['type'] ?? 'Passenger' }}</strong><br><span class="muted">{{ $snapshot['destination'] ?? '' }} travel package</span></td>
                        <td class="right">{{ $passengerCount }}</td>
                        <td class="right">{{ $money($passengerUnitPrice) }}</td>
                        <td class="right">{{ $money($passengerUnitPrice * $passengerCount) }}</td>
                    </tr>
                @endif
            @endforeach
            @foreach($extras as $item)
                @php
                    $quantity = (float) ($item['quantity'] ?? 0);
                    $unitPrice = (float) ($item['unitPrice'] ?? 0);
                    $amount = $quantity * $unitPrice * (!empty($item['perTraveler']) ? (int) ($snapshot['travelers'] ?? 0) : 1);
                @endphp
                <tr><td>{{ $item['name'] ?? 'Additional item' }}</td><td class="right">{{ $quantity }}{{ !empty($item['perTraveler']) ? ' per traveller' : '' }}</td><td class="right">{{ $money($unitPrice) }}</td><td class="right">{{ $money($amount) }}</td></tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals"><tr class="grand"><td>Total quotation</td><td class="right">{{ $money($snapshot['total'] ?? 0) }}</td></tr></table>

    @if(!empty($snapshot['specialRequirements']))
        <section class="notes"><h3>Package notes &amp; terms</h3><div>{{ $snapshot['specialRequirements'] }}</div></section>
    @endif

    <section class="ack">
        <span class="accepted">ACCEPTED</span>
        <h3>Customer acknowledgement</h3>
        <strong>Accepted and confirmed {{ $acceptedAt ? \Illuminate\Support\Carbon::parse($acceptedAt)->format('d M Y, g:i A') : '—' }}</strong>
        <table class="ack-grid"><tr>
            <td><span class="muted">Signed by</span><br><strong>{{ $acknowledgement['name'] ?? $quote->respondent ?? ($snapshot['customerName'] ?? 'Customer') }}</strong></td>
            <td><span class="muted">Customer signature</span><br>
                @if(!empty($acknowledgement['signature']))<img class="signature" src="{{ $acknowledgement['signature'] }}" alt="Customer signature">
                @else <em>No signature image was recorded for this acceptance.</em>@endif
            </td>
        </tr></table>
    </section>
    <div class="footer">{{ $company['name'] ?? 'Travel company' }} · Accepted quotation · {{ $snapshot['reference'] ?? '' }}</div>
</body>
</html>
