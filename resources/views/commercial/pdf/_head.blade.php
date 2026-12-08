{{-- Logo and title, then the brand band. Expects $title and $facts ([label => value], up to 6; empty values left out). --}}
@php($logo = 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('images/pdf-logo.png'))))
@php($facts = array_slice(array_filter($facts ?? [], fn ($v) => $v !== null && $v !== ''), 0, 6, true))
@php($half = (int) ceil(count($facts) / 2))
<table class="head"><tr><td><img src="{{ $logo }}" alt="Tujitume"></td><td class="title">{{ $title }}</td></tr></table>
@if($facts)
<div class="band"><table>
    @php($left = array_slice($facts, 0, $half, true))
    @php($right = array_slice($facts, $half, null, true))
    @for($i = 0; $i < $half; $i++)
        <tr>
            <td>@if(array_keys($left)[$i] ?? null)<b>{{ array_keys($left)[$i] }}</b> {{ array_values($left)[$i] }}@endif</td>
            <td>@if(array_keys($right)[$i] ?? null)<b>{{ array_keys($right)[$i] }}</b> {{ array_values($right)[$i] }}@endif</td>
        </tr>
    @endfor
</table></div>
@endif
