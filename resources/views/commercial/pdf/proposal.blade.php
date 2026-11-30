{{-- Customer proposal PDF. Expects $proposal, $organization, $sections (ProposalBuilder::sections: customer whitelist only). --}}
<html><head><meta charset="utf-8">@include('commercial.pdf._style')</head><body>
<h1>Proposal for {{ $organization }}</h1>
<div class="muted">{{ $proposal->number }} · version {{ $proposal->version }} · valid until {{ $proposal->valid_until?->toDateString() }} · prices in {{ $proposal->currency }}</div>

@foreach($sections as $section)
    <h2>{{ $section['title'] }}</h2>
    @if(!empty($section['body']))<p>{{ $section['body'] }}</p>@endif
    @if(!empty($section['lines']))
        <table>
            <thead><tr><th>Item</th><th class="right">Normal price</th><th class="right">Pilot price</th></tr></thead>
            <tbody>
            @foreach($section['lines'] as $line)
                <tr>
                    <td>{{ $line['description'] }}@if(!empty($line['credits']))<br><span class="muted">{{ $line['credits'] }} credits @if(!empty($line['validity_days'])) · valid {{ $line['validity_days'] }} days @endif</span>@endif</td>
                    <td class="right">{{ $line['normal_price']['display'] ?? '' }}@if(!empty($line['normal_price']['kes_display']))<br><span class="kes">{{ $line['normal_price']['kes_display'] }}</span>@endif</td>
                    <td class="right">
                        @if(!empty($line['pilot_price']))
                            {{ $line['pilot_price']['display'] }}@if(!empty($line['pilot_price']['kes_display']))<br><span class="kes">{{ $line['pilot_price']['kes_display'] }}</span>@endif
                            <br><span class="badge">until {{ $line['pilot_price_expires_at'] }}</span>
                        @else — @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if(!empty($section['items']))
        <table><tbody>
        @foreach($section['items'] as $item)
            <tr><td style="width:38%" class="muted">{{ $item['label'] }}</td><td>{{ $item['value'] }}</td></tr>
        @endforeach
        </tbody></table>
    @endif
@endforeach

<p class="muted" style="margin-top:18px">This customized pilot is not unlimited: AI usage is governed by the credits and controls above. KES amounts are shown for convenience at the exchange rate of the proposal date; prices are in USD.</p>
</body></html>
