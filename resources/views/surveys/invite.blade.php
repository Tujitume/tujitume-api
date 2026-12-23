<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => 'A survey for you'])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $name }},</p>

        <p><strong>{{ $organization }}</strong> asks you to answer the survey <strong>{{ $survey }}</strong>.@if ($required) Taking part is required.@endif</p>

        @if ($due)
            <p>Please answer by <strong>{{ $due }}</strong>. You can save your answers and finish later.</p>
        @else
            <p>You can save your answers and finish later.</p>
        @endif

        @if ($anonymous)
            <p>This survey is anonymous: your answers are not linked to your name.</p>
        @endif

        @include('programs.partials.brand_button')
        @include('programs.partials.brand_footer')
    </div>
</div>
