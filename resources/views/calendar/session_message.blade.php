{{-- Calendar session email (Phase 4): invitation, update, cancellation, removal, reminder. The .ics file is attached. --}}
@php
    $titles = [
        'invite' => $role === 'facilitator' ? 'You are facilitating a session' : 'You are invited',
        'facilitator' => 'You are facilitating a session',
        'update' => 'A session has changed',
        'cancel' => 'A session was cancelled',
        'removed' => 'You are no longer invited',
        'reminder' => 'Session reminder',
    ];
@endphp
<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => $titles[$kind] ?? $session->title])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $name }},</p>

        @if ($kind === 'cancel')
            <p><strong>{{ $session->title }}</strong> on <strong>{{ $when }}</strong> was cancelled by {{ $organization }}.</p>
            @if ($reason)<p>Reason: {{ $reason }}</p>@endif
            <p>The attached calendar file removes it from your calendar.</p>
        @elseif ($kind === 'removed')
            <p>You are no longer invited to <strong>{{ $session->title }}</strong> on <strong>{{ $when }}</strong>.</p>
            <p>The attached calendar file removes it from your calendar.</p>
        @else
            @if ($kind === 'update')
                <p><strong>{{ $session->title }}</strong> has changed. Here are the new details.</p>
                @if ($reason)<p>Reason: {{ $reason }}</p>@endif
            @elseif ($kind === 'reminder')
                <p>This is a reminder that <strong>{{ $session->title }}</strong> is coming up.</p>
            @elseif ($role === 'facilitator')
                <p>{{ $organization }} has asked you to facilitate <strong>{{ $session->title }}</strong>.</p>
            @else
                <p>{{ $organization }} invites you to <strong>{{ $session->title }}</strong>.</p>
            @endif

            <p>
                <strong>When:</strong> {{ $when }} ({{ $duration }} minutes)<br/>
                @if ($session->isPhysical() && ($session->venue_name || $session->venue_address))
                    <strong>Where:</strong> {{ trim(($session->venue_name ?? '').' '.($session->venue_address ? '— '.$session->venue_address : '')) }}<br/>
                @endif
                @if ($session->isPhysical() && $session->map_url)
                    <strong>Map:</strong> <a href="{{ $session->map_url }}">{{ $session->map_url }}</a><br/>
                @endif
                @if ($session->isVirtual() && $session->virtual_url)
                    <strong>Join online:</strong> <a href="{{ $session->virtual_url }}">{{ $session->virtual_url }}</a><br/>
                @endif
            </p>

            @if ($session->instructions)
                <p style="white-space:pre-line;">{{ $session->instructions }}</p>
            @endif

            <p>Add it to your calendar with the attached file (Google Calendar, Outlook and phones).</p>

            @if ($guest_checkin_url)
                <p>On the day, check in with your personal link: <a href="{{ $guest_checkin_url }}">check in</a>. It works only for check-in at this session.</p>
            @endif
        @endif

        @if ($action_url)
            <p style="margin-top:1.5rem;"><a href="{{ $action_url }}" style="display:inline-block;padding:10px 18px;border-radius:10px;background-color:{{ $brand['accent'] ?? '#0f766e' }};color:{{ $brand['on_accent'] ?? '#ffffff' }};text-decoration:none;font-weight:600;">{{ $action_label }}</a></p>
        @endif

        @include('programs.partials.brand_footer')
    </div>
</div>
