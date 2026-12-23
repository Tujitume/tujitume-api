<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => $from.' asked you to take over their work'])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $name }},</p>

        @if ($temporary)
            <p><strong>{{ $from }}</strong> at <strong>{{ $organization }}</strong> asked you to cover for them from <strong>{{ $starts }}</strong> to <strong>{{ $ends }}</strong>. When the period ends, everything returns to them automatically.</p>
        @else
            <p><strong>{{ $from }}</strong> at <strong>{{ $organization }}</strong> asked you to take over some of their responsibilities for good.</p>
        @endif

        @if (! empty($roles))
            <p>Roles: <strong>{{ implode(', ', $roles) }}</strong></p>
        @endif
        @if ($approvals)
            <p>Their pending approval tasks are included.</p>
        @endif

        <p>Sign in and open <strong>Delegations</strong> to accept or reject.</p>

        @include('programs.partials.brand_footer')
    </div>
</div>
