<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => 'Site Visit Cancelled'])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p>Hi {{ $recipientName ?? 'there' }},</p>

        <p>The site visit on <strong>{{ $checkpoint_name ?? 'your checkpoint' }}</strong> under <strong>{{ $program_title }}</strong>@if (!empty($visit_date)) planned for {{ $visit_date }} at {{ $visit_time ?? '' }} ({{ $visit_timezone ?? '' }})@endif was cancelled by the program. Nothing more is needed from you for it.</p>
        @if (!empty($reason))<p>Reason: {{ $reason }}</p>@endif

        @include('programs.partials.brand_button', ['label' => 'View Site Visit'])

        @include('programs.partials.brand_footer')
    </div>
</div>
