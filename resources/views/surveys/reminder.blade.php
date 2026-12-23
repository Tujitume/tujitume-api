<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => 'A reminder about a survey'])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $name }},</p>

        <p>You have not answered the survey <strong>{{ $survey }}</strong> from <strong>{{ $organization }}</strong> yet.@if ($required) Taking part is required.@endif</p>

        @if ($due)
            <p>It closes for you on <strong>{{ $due }}</strong>. Answers you saved are kept.</p>
        @endif

        @if ($anonymous)
            <p>This survey is anonymous: your answers are not linked to your name.</p>
        @endif

        @include('programs.partials.brand_button')
        @include('programs.partials.brand_footer')
    </div>
</div>
