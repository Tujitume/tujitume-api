<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => 'Required reading'])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $name }},</p>

        @if($organization)
            <p><strong>{{ $organization }}</strong> shared <strong>{{ $title }}</strong> with you as required reading.</p>
        @else
            <p><strong>{{ $title }}</strong> was shared with you as required reading.</p>
        @endif

        @if($acknowledge)
            <p>Please open it in your library, read it, and confirm that you have read it.</p>
        @else
            <p>Please open it in your library and read it.</p>
        @endif

        @include('programs.partials.brand_button')

        @include('programs.partials.brand_footer')
    </div>
</div>
