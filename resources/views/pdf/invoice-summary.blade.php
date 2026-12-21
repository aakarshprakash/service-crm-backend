{{-- First page of "all invoices of this job": printed inside the invoice design's own page, so it only adds its own classes. --}}
<style>
    .sum { font-size: 10px; color: #111; }
    .sum h1 { font-size: 17px; margin: 0; letter-spacing: .04em; }
    .sum h2 { font-size: 11px; margin: 16px 0 5px; }
    .sum .soft { color: #555; }
    .sum table.list th { text-align: left; font-size: 9px; padding: 5px 6px; border-top: 1px solid #333; border-bottom: 1px solid #333; background: #f1f5f9; }
    .sum table.list td { padding: 4px 6px; border-bottom: 1px solid #ddd; vertical-align: top; }
    .sum table.list tr.bill td { font-weight: bold; padding-top: 8px; border-bottom: 1px solid #999; }
    .sum table.list tr.end td { border-bottom: 1px solid #333; }
    .sum table.list .r { text-align: right; white-space: nowrap; }
    .sum table.sums td { padding: 3px 6px; }
    .sum table.sums tr.big td { font-size: 13px; font-weight: bold; border-top: 1px solid #333; padding-top: 6px; }
</style>
<div class="sum" style="padding: {{ $margin }}">
    <table>
        <tr>
            <td style="width:58%; vertical-align:top">
                @if ($first['logo'])<img src="{{ $first['logo'] }}" style="max-height:56px; max-width:190px"><br>@endif
                <div style="font-size:13px; font-weight:bold; margin-top:4px">{{ $tenant->name }}</div>
                @if ($tenant->address)<div class="soft">{!! nl2br(e($tenant->address)) !!}</div>@endif
                @if ($tenant->phone)<div class="soft">{{ $tenant->phone }}</div>@endif
                @if ($hasGst && $tenant->gstin)<div class="soft">GSTIN {{ $tenant->gstin }}</div>@endif
            </td>
            <td style="vertical-align:top; text-align:right">
                <h1>BILL SUMMARY</h1>
                @if ($job)<div style="font-weight:bold; font-size:11px; margin-top:4px">Job {{ $job->crm_call_id }}</div>@endif
                <div class="soft">{{ count($bills) }} invoices, as on {{ now($tz)->format('d M Y') }}</div>
            </td>
        </tr>
    </table>

    <table style="margin-top:14px">
        <tr>
            <td style="width:50%; vertical-align:top">
                <div class="soft">Billed to</div>
                <div style="font-weight:bold; font-size:11px">{{ $customer?->name }}</div>
                @if ($customer?->phone)<div>{{ $customer->phone }}</div>@endif
                @if ($customer?->address)<div class="soft">{{ $customer->address }}{{ $customer->city ? ', '.$customer->city : '' }} {{ $customer->pincode }}</div>@endif
            </td>
            <td style="vertical-align:top">
                @php $unit_ = $job?->customerProduct; $brand = $unit_?->product?->brand?->name ?? $unit_?->brand?->name; @endphp
                @if ($brand || $unit_?->model_no)<div class="soft">Product</div><div>{{ trim($brand.' '.$unit_?->model_no) }}</div>@endif
                @if ($unit_?->serial_no)<div class="soft">Serial no {{ $unit_->serial_no }}</div>@endif
                @if ($job?->complaintType)<div class="soft">{{ $job->complaintType->name }}</div>@endif
            </td>
        </tr>
    </table>

    <table class="list" style="margin-top:14px">
        <thead><tr><th>Item / service</th><th class="r" style="width:9%">Qty</th><th class="r" style="width:20%">Amount ({{ $unit }})</th></tr></thead>
        <tbody>
        @foreach ($bills as $bill)
            <tr class="bill">
                <td colspan="2">{{ $bill['invoice']->invoice_number }}, {{ $bill['invoice']->generated_at->timezone($tz)->format('d M Y') }}{{ $bill['invoice']->is_gst ? ' (GST invoice)' : '' }}</td>
                <td class="r"></td>
            </tr>
            @foreach ($bill['lines'] as $l)
                <tr><td style="padding-left:16px">{{ $l['description'] }}</td><td class="r">{{ $bill['qty']($l['qty']) }}</td><td class="r">{{ $amount($bill['invoice']->is_gst ? $l['taxable'] : $l['gross']) }}</td></tr>
            @endforeach
            @if (! $bill['invoice']->is_gst && $bill['discount'] > 0)<tr><td colspan="2" style="padding-left:16px">Discount</td><td class="r">- {{ $amount($bill['discount']) }}</td></tr>@endif
            @if ($bill['tax'] > 0)<tr><td colspan="2" style="padding-left:16px">GST</td><td class="r">{{ $amount($bill['tax']) }}</td></tr>@endif
            <tr class="end">
                <td colspan="2" style="padding-left:16px"><strong>Invoice total</strong> <span class="soft">paid {{ $amount((int) $bill['invoice']->paid_amount) }}, balance {{ $amount((int) $bill['invoice']->balance_amount) }}</span></td>
                <td class="r"><strong>{{ $amount((int) $bill['invoice']->total_amount) }}</strong></td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <table style="margin-top:12px; page-break-inside: avoid">
        <tr>
            <td style="width:54%; vertical-align:top; padding-right:14px">
                <div class="soft">Total in words</div>
                <div style="font-weight:bold">{{ $words }}</div>
                @if ($upiQr)
                    <table style="width:auto; margin-top:10px"><tr>
                        <td style="padding:0"><img src="{{ $upiQr }}" alt="UPI QR" style="width:84px; height:84px"></td>
                        <td style="padding-left:10px; vertical-align:middle"><strong>Scan to pay {{ $unit }} {{ $amount($upi['amount']) }}</strong><br><span class="soft">{{ $upi['vpa'] }}<br>Pays all the invoices above</span></td>
                    </tr></table>
                @endif
            </td>
            <td style="vertical-align:top">
                <table class="sums">
                    @if ($tax > 0)<tr><td>GST included</td><td style="text-align:right">{{ $amount($tax) }}</td></tr>@endif
                    <tr class="big"><td>Total of {{ count($bills) }} invoices</td><td style="text-align:right">{{ $amount($total) }}</td></tr>
                    <tr><td>Paid</td><td style="text-align:right">{{ $amount($paid) }}</td></tr>
                    <tr class="big"><td>Balance due</td><td style="text-align:right">{{ $amount($balance) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    @if ($payments->isNotEmpty())
        <h2>Payments received</h2>
        <table class="list">
            <thead><tr><th>Date</th><th>Paid by</th><th>Receipt</th><th>Invoice</th><th class="r">Amount ({{ $unit }})</th></tr></thead>
            <tbody>
            @foreach ($payments as [$number, $p])
                <tr><td>{{ $p->paid_at?->timezone($tz)->format('d M Y') }}</td><td>{{ $p->method === 'upi' ? 'UPI' : ucfirst(str_replace('_', ' ', $p->method)) }}</td><td>{{ $p->receipt_number }}</td><td>{{ $number }}</td><td class="r">{{ $amount((int) $p->amount) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif
    <div class="soft" style="margin-top:12px; font-size:8.5px">This page adds up the invoices of this job for convenience. It is not a tax invoice: the invoices follow on the next pages.</div>
</div>
