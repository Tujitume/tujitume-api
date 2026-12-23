<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => $title])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hello {{ $recipientName }},</p>

        <p>{{ $body }}</p>

        <div style="background-color:#f3f4f6;padding:1rem;border-radius:0.5rem;margin:1.5rem 0;">
            <p style="margin:0.5rem 0;"><strong>Meeting:</strong> {{ $meeting_title }}</p>
            <p style="margin:0.5rem 0;"><strong>{{ $cancelled ? 'Was scheduled for' : 'When' }}:</strong> {{ $when }}</p>
            @if (!empty($length))
                <p style="margin:0.5rem 0;"><strong>Length:</strong> {{ $length }}</p>
            @endif
            @if (!empty($inPerson))
                <p style="margin:0.5rem 0;"><strong>Place:</strong> In person{{ !empty($address) ? ', ' . $address : '' }}</p>
                @if (!empty($mapUrl))
                    <p style="margin:0.5rem 0;"><a href="{{ $mapUrl }}">Open the map</a></p>
                @endif
            @endif
            <p style="margin:0.5rem 0;"><strong>{{ in_array($kind ?? 'invited', ['accepted', 'declined']) ? 'Answered by' : 'With' }}:</strong> {{ $otherName }}</p>
            @if (!empty($linkedTitle))
                <p style="margin:0.5rem 0;"><strong>For:</strong> {{ $linkedTitle }}</p>
            @endif
            @if (!empty($description))
                <p style="margin:0.5rem 0;"><strong>Details:</strong> {{ $description }}</p>
            @endif
            @if (!empty($reason))
                <p style="margin:0.5rem 0;"><strong>Reason:</strong> {{ $reason }}</p>
            @endif
        </div>

        @if ($cancelled)
            <p>No action is needed. If you still want to meet, you can schedule a new time from Meetings.</p>
        @elseif (($kind ?? 'invited') === 'declined')
            <p>Open Meetings to see who has answered. You can message {{ $otherName }} to agree a new time.</p>
        @elseif (($kind ?? 'invited') === 'accepted')
            <p>Open Meetings to see who has answered so far.</p>
        @elseif (($kind ?? 'invited') === 'missed')
            <p>Open Meetings to see the meeting. If this is a mistake, message {{ $otherName }}.</p>
        @elseif (in_array($kind ?? 'invited', ['booked', 'changed', 'reminder']))
            @if (!empty($joinUrl))
                @include('programs.partials.brand_button', ['label' => 'Join Meeting', 'url' => $joinUrl])
            @endif
            <p style="margin-top:1.5rem;font-size:13px;color:#6b7280;">You can add it to your calendar from Meetings.</p>
        @else
            @if (!isset($inPerson) || (empty($inPerson) && !empty($joinUrl)))
                @include('programs.partials.brand_button', ['label' => 'Join Meeting', 'url' => $joinUrl])
            @endif
            <p style="margin-top:1.5rem;font-size:13px;color:#6b7280;">Please accept or decline this invitation in Meetings so {{ $otherName }} knows whether to expect you.</p>
        @endif

        @include('programs.partials.brand_footer')
    </div>
</div>
