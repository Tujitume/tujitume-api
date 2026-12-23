<div style="max-width:1024px;margin:auto;margin-top:4rem;background-color:white;border-radius:1.25rem;box-shadow:0 4px 6px rgba(0,0,0,0.1);overflow:hidden;">
    @include('programs.partials.brand_header', ['title' => $sender.' mentioned you'])

    <div style="padding:20px;font-size:14px;line-height:1.6;">
        <p><strong>{{ $sender }}</strong> mentioned you in the group <strong>{{ $group }}</strong>:</p>

        @if(!empty($excerpt))
            <p style="padding:12px 16px;background:#f5f7fa;border-radius:8px;">{{ $excerpt }}</p>
        @endif

        @if(!empty($action_url))
            <p><a href="{{ $action_url }}" style="display:inline-block;padding:10px 18px;background:#0f766e;color:#fff;border-radius:8px;text-decoration:none;">{{ $action_label ?? 'Open the group' }}</a></p>
        @endif

        <p style="color:#6b7280;font-size:12px;">You can mute a group in Messages › Groups. Mentions still reach you.</p>

        @include('programs.partials.brand_footer')
    </div>
</div>
