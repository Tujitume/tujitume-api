{{-- Customer proposal PDF, in the app's report look (_style / _head). Expects $proposal, $organization, $sections
     (ProposalBuilder::sections: customer whitelist only). --}}
<html><head><meta charset="utf-8">@include('commercial.pdf._style')</head><body>
@php($pilot = \App\Modules\Commercial\Pricing\ProposalBuilder::isPilot($proposal))
@include('commercial.pdf._head', ['title' => 'Proposal', 'facts' => [
    'Prepared for' => $organization,
    'Proposal' => $proposal->number,
    'Version' => (string) $proposal->version,
    'Valid until' => $proposal->valid_until?->format('j M Y'),
    'Prices in' => $proposal->currency,
    'Kind' => $pilot ? 'Pilot' : 'Full account',
]])

@if($proposal->status === 'accepted' && $proposal->accepted_at)
    {{-- Accepted: a clean round seal with the day --}}
    <div class="stamp">
        <div class="ring"></div>
        <table class="seal"><tr><td>
            <div class="top">PROPOSAL</div>
            <div class="word">ACCEPTED</div>
            <div class="rule"></div>
            <div class="who">{{ $proposal->accepted_at->timezone('Africa/Nairobi')->format('j M Y') }}</div>
        </td></tr></table>
    </div>
@endif

@foreach($sections as $section)
    <h2>{{ $section['title'] }}</h2>
    @if(!empty($section['body']))<p>{!! nl2br(e($section['body'])) !!}</p>@endif
    @if(!empty($section['lines']))
        <table class="grid">
            <thead><tr><th>Item</th><th class="right" style="width:24%">Normal price</th><th class="right" style="width:24%">{{ $pilot ? 'Pilot price' : 'Introductory price' }}</th></tr></thead>
            <tbody>
            @foreach($section['lines'] as $line)
                <tr>
                    <td>{{ $line['description'] }}@if(!empty($line['credits']))<br><span class="muted">{{ $line['credits'] }} credits @if(!empty($line['validity_days'])) · valid {{ $line['validity_days'] }} days @endif</span>@endif</td>
                    <td class="right">{{ $line['normal_price']['display'] ?? '' }}@if(!empty($line['normal_price']['kes_display']))<br><span class="kes">{{ $line['normal_price']['kes_display'] }}</span>@endif</td>
                    <td class="right">
                        @if(!empty($line['pilot_price']))
                            {{ $line['pilot_price']['display'] }}@if(!empty($line['pilot_price']['kes_display']))<br><span class="kes">{{ $line['pilot_price']['kes_display'] }}</span>@endif
                            <br><span class="muted">until {{ \Carbon\Carbon::parse($line['pilot_price_expires_at'])->format('j M Y') }}</span>
                        @else — @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if(!empty($section['items']))
        <table class="grid"><tbody>
        @foreach($section['items'] as $item)
            <tr><td class="label">{{ $item['label'] }}</td><td>{{ $item['value'] }}</td></tr>
        @endforeach
        </tbody></table>
    @endif
@endforeach

<p class="note">AI usage is not unlimited: it is governed by the credits and controls above. KES amounts are shown for convenience at the exchange rate of the proposal date; prices are in {{ $proposal->currency }}.</p>
</body></html>
