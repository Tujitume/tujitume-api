<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => 'Site Visit Moved'])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $recipientName ?? 'there' }},</p>

        <p>The site visit on <strong>{{ $checkpoint_name ?? 'your checkpoint' }}</strong> under <strong>{{ $program_title }}</strong> has a new time. Here are the details:</p>

        @if (!empty($visit_date))
            @include('programs.partials.site_visit_details')
        @endif

        @include('programs.partials.brand_button', ['label' => 'View Site Visit'])

        @include('programs.partials.brand_footer')
    </div>
</div>
