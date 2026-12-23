<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => $title])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $name }},</p>

        <p><strong>{{ $inviter }}</strong> invited you to be a trainer for <strong>{{ $organization }}</strong> on Tujitume.</p>

        @if ($hasAccount)
            <p>Sign in with your service provider account and accept the invitation. You keep offering your services as before.</p>
        @else
            <p>Create a free service provider account with this email address ({{ $email }}), then open the link below to accept. You can offer your services on Tujitume with the same account.</p>
        @endif

        <p>As a trainer you see the programs, cohorts and sessions you are given, the deliverables asked of you and your contracts. Nothing else of the organization is shared with you.</p>

        @include('programs.partials.brand_button', ['label' => 'Open the invitation', 'url' => $url])

        <p style="margin-top:1.5rem;font-size:13px;color:#6b7280;">The invitation ends on {{ $expires }}. Not expecting this? You can ignore this email.</p>

        @include('programs.partials.brand_footer')
    </div>
</div>
