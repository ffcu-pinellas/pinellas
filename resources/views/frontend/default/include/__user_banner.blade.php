@php
    $bannerUser = $user ?? auth()->user();
@endphp
@if (isset($bannerUser) && $bannerUser->banner_enabled && trim((string) $bannerUser->banner_text) !== '')
    @php
        $bannerBg = trim((string) ($bannerUser->banner_bg ?? ''));
        if (!preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?([0-9a-fA-F]{2})?$/', $bannerBg)) {
            $bannerBg = '#C8102E';
        }
    @endphp
    <div class="user-dashboard-banner mb-3" role="alert" style="background: {{ $bannerBg }}; color: #ffffff; border-radius: 12px; padding: 16px 20px; box-shadow: 0 6px 18px rgba(0,0,0,.18); display: flex; align-items: center; gap: 14px;">
        <i class="fas fa-bullhorn" style="font-size: 26px; flex-shrink: 0;"></i>
        <div style="font-size: 16px; font-weight: 700; line-height: 1.45; word-break: break-word;">{!! nl2br(e(trim((string) $bannerUser->banner_text))) !!}</div>
    </div>
@endif
