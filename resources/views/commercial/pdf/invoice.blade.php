{{-- Customer invoice PDF. Expects $invoice (InvoiceResource::shape, customer whitelist) and $organization. --}}
<html><head><meta charset="utf-8">@include('commercial.pdf._style')</head><body>
<h1>Invoice {{ $invoice['number'] ?? 'Draft' }}</h1>
<div class="muted">Tujitume · billed to {{ $organization }}</div>
<table style="margin-top:10px"><tbody>
    <tr><td class="muted" style="width:30%">Status</td><td>{{ $invoice['status']['label'] }}</td></tr>
    <tr><td class="muted">Issue date</td><td>{{ $invoice['issue_date'] }}</td></tr>
    <tr><td class="muted">Due date</td><td>{{ $invoice['due_date'] }}</td></tr>
    @if($invoice['period_start'])<tr><td class="muted">Period</td><td>{{ $invoice['period_start'] }} – {{ $invoice['period_end'] }}</td></tr>@endif
</tbody></table>

<h2>Lines</h2>
<table>
    <thead><tr><th>Description</th><th class="right">Qty</th><th class="right">Unit price</th><th class="right">Amount</th></tr></thead>
    <tbody>
    @foreach($invoice['lines'] as $line)
        <tr><td>{{ $line['description'] }}</td><td class="right">{{ $line['quantity'] }}</td>
            <td class="right">{{ $line['unit_price']['display'] }}</td>
            <td class="right">{{ $line['amount']['display'] }}@if($line['amount']['kes_display'])<br><span class="kes">{{ $line['amount']['kes_display'] }}</span>@endif</td></tr>
    @endforeach
    <tr><td colspan="3" class="right">Subtotal</td><td class="right">{{ $invoice['subtotal']['display'] }}</td></tr>
    <tr><td colspan="3" class="right">Tax</td><td class="right">{{ $invoice['tax']['display'] }}</td></tr>
    <tr class="total"><td colspan="3" class="right">Total</td><td class="right">{{ $invoice['total']['display'] }}@if($invoice['total']['kes_display'])<br><span class="kes">{{ $invoice['total']['kes_display'] }}</span>@endif</td></tr>
    <tr><td colspan="3" class="right">Paid</td><td class="right">{{ $invoice['amount_paid']['display'] }}</td></tr>
    <tr><td colspan="3" class="right">Balance due</td><td class="right">{{ $invoice['balance_due']['display'] }}@if($invoice['balance_due']['kes_display'])<br><span class="kes">{{ $invoice['balance_due']['kes_display'] }}</span>@endif</td></tr>
    </tbody>
</table>
@if($invoice['fx'])<p class="muted">KES at {{ $invoice['fx']['rate'] }} per USD ({{ $invoice['fx']['as_of'] }}). Pay with M-Pesa in Billing &amp; AI usage.</p>@endif
</body></html>
