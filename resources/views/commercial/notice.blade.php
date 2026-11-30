{{-- Commercial module notices (CommercialNotifier). Expects $email_title, $lines (array of escaped strings), optional $first_name, $action_label, $action_url. Never contains internal cost data. --}}
<div style="max-width:720px;margin:auto;margin-top:2rem;background-color:white;border-radius:1.25rem;border:1px solid #e5e7eb;overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => $email_title])

    <div style="padding:20px 24px;font-size:14px;line-height:1.65;color:#1f2937;">
        @if(!empty($first_name))<p>Hi {{ $first_name }},</p>@endif
        @foreach(($lines ?? []) as $line)
            <p>{!! $line !!}</p>
        @endforeach

        @if(!empty($action_url) && !empty($action_label))
            <div style="text-align:center;margin:2rem 0 1rem;">
                <a href="{{ $action_url }}" style="background-color:#14532d;color:white;display:inline-block;padding:0.85rem 2rem;border-radius:999px;text-decoration:none;font-weight:700;font-size:1rem;">{{ $action_label }}</a>
            </div>
            <p style="font-size:12px;color:#6b7280;word-break:break-all;">If the button does not work, copy this address into your browser: {{ $action_url }}</p>
        @endif

        @include('programs.partials.brand_footer')
    </div>
</div>
