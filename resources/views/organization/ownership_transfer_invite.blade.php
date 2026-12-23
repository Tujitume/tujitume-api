<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => 'You are invited to own '.$organization])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $name }},</p>

        <p><strong>{{ $owner }}</strong> wants to make you the owner of <strong>{{ $organization }}</strong>.</p>

        <p>As the owner you hold the organization's plan and its verification, and you can withdraw from its wallet. {{ $owner }} stays a Super Admin.</p>

        <p>Sign in and open <strong>Team</strong> to accept or decline by <strong>{{ $expires }}</strong>. After that date the invitation ends.</p>

        @include('programs.partials.brand_footer')
    </div>
</div>
