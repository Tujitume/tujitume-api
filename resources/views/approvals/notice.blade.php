<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => $title])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $name }},</p>

        @foreach ($lines as $line)
            <p>{{ $line }}</p>
        @endforeach

        <p>Sign in and open <strong>Approvals</strong> to see it.</p>

        @include('programs.partials.brand_footer')
    </div>
</div>
