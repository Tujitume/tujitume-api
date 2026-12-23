{{-- Phase 10D (meetings module): when, how long, and the link (online) or the address (in person) of a site visit --}}
<table role="presentation" style="width:100%;border-collapse:collapse;margin:12px 0;font-size:14px;">
    <tr><td style="padding:6px 0;color:#6b7280;width:140px;">Type</td><td style="padding:6px 0;"><strong>{{ ($visit_type ?? '') === 'online' ? 'Online' : 'In person' }}</strong></td></tr>
    <tr><td style="padding:6px 0;color:#6b7280;">Date</td><td style="padding:6px 0;"><strong>{{ $visit_date }}</strong></td></tr>
    <tr><td style="padding:6px 0;color:#6b7280;">Time</td><td style="padding:6px 0;"><strong>{{ $visit_time ?? '' }}</strong> ({{ $visit_timezone ?? '' }})</td></tr>
    @if (!empty($visit_length))<tr><td style="padding:6px 0;color:#6b7280;">Length</td><td style="padding:6px 0;">{{ $visit_length }}</td></tr>@endif
    @if (($visit_type ?? '') === 'online')
    <tr><td style="padding:6px 0;color:#6b7280;">Meeting link</td><td style="padding:6px 0;">@if (!empty($visit_link))<a href="{{ $visit_link }}" style="word-break:break-all;">{{ $visit_link }}</a>@else The officer will add the link soon. You will be told when it is ready. @endif</td></tr>
    @else
    <tr><td style="padding:6px 0;color:#6b7280;">Address</td><td style="padding:6px 0;">{{ !empty($visit_address) ? $visit_address : 'The business location on your profile' }}</td></tr>
    @endif
</table>
