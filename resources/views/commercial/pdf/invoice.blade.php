{{-- Customer invoice PDF, in the app's report look (_style / _head). Expects $invoice (InvoiceResource::shape, customer
     whitelist) and $organization. --}}
<html><head><meta charset="utf-8">@include('commercial.pdf._style')</head><body>
@include('commercial.pdf._head', ['title' => 'Invoice '.($invoice['number'] ?? 'Draft'), 'facts' => [
    'Billed to' => $organization,
    'Status' => $invoice['status']['label'] ?? null,
    'Issue date' => $invoice['issue_date'] ?? null,
    'Due date' => $invoice['due_date'] ?? null,
    'Period' => ! empty($invoice['period_start']) ? $invoice['period_start'].' – '.$invoice['period_end'] : null,
    'Balance due' => $invoice['balance_due']['display'] ?? null,
]])

<h2>Lines</h2>
<table class="grid">
    <thead><tr><th>Description</th><th class="right" style="width:9%">Qty</th><th class="right" style="width:20%">Unit price</th><th class="right" style="width:22%">Amount</th></tr></thead>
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
    <tr class="total"><td colspan="3" class="right">Balance due</td><td class="right">{{ $invoice['balance_due']['display'] }}@if($invoice['balance_due']['kes_display'])<br><span class="kes">{{ $invoice['balance_due']['kes_display'] }}</span>@endif</td></tr>
    </tbody>
</table>
@if($invoice['fx'])<p class="note">KES at {{ $invoice['fx']['rate'] }} per USD ({{ $invoice['fx']['as_of'] }}). Pay with M-Pesa in Billing &amp; AI usage.</p>@endif
</body></html>
