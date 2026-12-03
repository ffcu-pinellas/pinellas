@php
    $bannerMode = $bannerMode ?? 'member';
    $inst = $currentInstitution ?? (app()->bound('institution') ? app('institution') : null);
    $isCsb = !empty($inst) && !$inst->is_default;

    if ($bannerMode === 'admin') {
        $bBg     = '#0f2942';
        $bBorder = '#1e3a5f';
        $bText   = '#f8fafc';
        $bLink   = '#7dd3fc';
        $bLabel  = 'FrontField Admin Android app available for faster approvals.';
        $bUrl    = route('mobile.app', ['portal' => 'admin']);
        $bScope  = 'admin';
    } elseif ($isCsb) {
        $bBg     = '#fdf2f2';
        $bBorder = '#f5c2c7';
        $bText   = '#7f1d1d';
        $bLink   = '#c8232c';
        $bLabel  = 'Get the Cleveland State Bank Android app for faster mobile banking.';
        $bUrl    = route('mobile.app');
        $bScope  = 'csb';
    } else {
        $bBg     = '#eef6fb';
        $bBorder = '#bfdbfe';
        $bText   = '#0b2545';
        $bLink   = '#00549b';
        $bLabel  = 'Get the FrontField Credit Union Android app for faster sign-in.';
        $bUrl    = route('mobile.app');
        $bScope  = 'ffu';
    }
    $bannerId = 'ffAndroidWebNotice_' . $bScope . '_' . substr(md5($bUrl . microtime(true) . rand()), 0, 6);
@endphp

<div id="{{ $bannerId }}" role="region" aria-label="Android app download notice" style="display: none; background: {{ $bBg }}; border: 1px solid {{ $bBorder }}; color: {{ $bText }}; border-radius: {{ !empty($fullBleedBanner) ? '0' : '8px' }}; padding: 9px 14px; margin: {{ !empty($compactBanner) ? '12px 0 0' : (!empty($fullBleedBanner) ? '0' : '0 0 14px') }}; font-size: 12.5px; line-height: 1.35; align-items: center; justify-content: space-between; gap: 10px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
    <div style="display: flex; align-items: center; gap: 8px; min-width: 0; flex: 1; white-space: nowrap; overflow: hidden;">
        <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="{{ $bLink }}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0;">
            <rect x="6" y="2" width="12" height="20" rx="2.5"></rect>
            <line x1="12" y1="18" x2="12.01" y2="18"></line>
        </svg>
        <span style="overflow: hidden; text-overflow: ellipsis;">{{ $bLabel }}</span>
        <a href="{{ $bUrl }}" style="color: {{ $bLink }}; font-weight: 700; text-decoration: underline; flex-shrink: 0;">Download</a>
    </div>
    <button type="button" class="ff-notice-dismiss" aria-label="Dismiss" style="background: transparent; border: 0; color: {{ $bText }}; opacity: 0.65; cursor: pointer; font-size: 16px; line-height: 1; padding: 0 2px; flex-shrink: 0;">&times;</button>
</div>

<script>
(function () {
    var el = document.getElementById('{{ $bannerId }}');
    if (!el) return;

    var ua = navigator.userAgent || '';
    var isNativeApp = (typeof window.Capacitor !== 'undefined')
        || (typeof window.NativeShell !== 'undefined')
        || /; wv\)/i.test(ua);
    var isApple = /iPhone|iPad|iPod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var isAndroid = /Android/i.test(ua);

    // Show strictly on Android phone web browsers — never in app, never on iPhone/iPad, never on desktop
    if (isNativeApp || isApple || !isAndroid) return;

    var key = 'ff_app_banner_dismissed_{{ $bScope }}';
    try {
        if (localStorage.getItem(key) === '1') return;
    } catch (e) {}

    el.style.display = 'flex';
    var closeBtn = el.querySelector('.ff-notice-dismiss');
    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            el.style.display = 'none';
            try { localStorage.setItem(key, '1'); } catch (e) {}
        });
    }
})();
</script>
