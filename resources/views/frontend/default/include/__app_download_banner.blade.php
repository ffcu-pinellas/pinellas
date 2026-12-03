@php
    $bannerMode = $bannerMode ?? 'member';
    $isCompactLogin = !empty($compactBanner);
    $inst = $currentInstitution ?? (app()->bound('institution') ? app('institution') : null);
    $isCsb = !empty($inst) && !$inst->is_default;

    if ($bannerMode === 'admin') {
        $bPrimary = '#0f2942';
        $bAccent  = '#0ea5e9';
        $bTitle   = 'Staff Operations Mobile App';
        $bSub     = 'Manage approvals, push alerts & members securely from Android.';
        $bUrl     = route('mobile.app', ['portal' => 'admin']);
        $bScope   = 'admin';
    } elseif ($isCsb) {
        $bPrimary = '#8f141c';
        $bAccent  = '#c8232c';
        $bTitle   = 'Cleveland State Bank Android App';
        $bSub     = 'Biometric sign-in, instant alerts & mobile check deposit.';
        $bUrl     = route('mobile.app');
        $bScope   = 'csb';
    } else {
        $bPrimary = '#003a6b';
        $bAccent  = '#00549b';
        $bTitle   = 'FrontField Credit Union Android App';
        $bSub     = 'Fingerprint login, real-time account alerts & mobile check deposit.';
        $bUrl     = route('mobile.app');
        $bScope   = 'ffu';
    }

    $qrSvg = '';
    if (!$isCompactLogin && class_exists(\BaconQrCode\Writer::class)) {
        try {
            $renderer = new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle(76, 1),
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
            );
            $qrSvg = (new \BaconQrCode\Writer($renderer))->writeString($bUrl);
        } catch (\Throwable $e) {
            $qrSvg = '';
        }
    }
    $bannerId = 'ffWebAppBanner_' . $bScope . ($isCompactLogin ? '_login' : '_dash');
@endphp

<div id="{{ $bannerId }}" data-app-banner-scope="{{ $bScope }}" style="display: none; background: linear-gradient(135deg, {{ $bPrimary }} 0%, {{ $bAccent }} 100%); color: #ffffff; border-radius: {{ $isCompactLogin ? '10px' : '14px' }}; padding: {{ $isCompactLogin ? '12px 14px' : '14px 18px' }}; margin: {{ $isCompactLogin ? '14px 0 0' : '0 0 18px' }}; box-shadow: 0 8px 22px rgba(15, 23, 42, 0.14); align-items: center; justify-content: space-between; gap: 14px; position: relative;">
    <div style="display: flex; align-items: center; gap: 12px; min-width: 0; flex: 1;">
        @if(!$isCompactLogin && !empty($qrSvg))
            <div class="d-none d-md-flex" title="Scan with your Android camera" style="background: #ffffff; padding: 4px; border-radius: 8px; flex-shrink: 0; line-height: 0;">
                {!! $qrSvg !!}
            </div>
        @endif
        <div style="min-width: 0; flex: 1;">
            <div style="font-size: {{ $isCompactLogin ? '13px' : '14.5px' }}; font-weight: 700; line-height: 1.25; margin-bottom: 2px; color: #ffffff;">
                {{ $bTitle }}
            </div>
            <div style="font-size: {{ $isCompactLogin ? '11.5px' : '12.5px' }}; color: rgba(255, 255, 255, 0.88); line-height: 1.35;">
                {{ $bSub }}@if(!$isCompactLogin && !empty($qrSvg)) <span class="d-none d-md-inline">Scan QR or click Download.</span>@endif
            </div>
        </div>
    </div>

    <div style="display: flex; align-items: center; gap: 8px; flex-shrink: 0;">
        <a href="{{ $bUrl }}" style="display: inline-flex; align-items: center; gap: 6px; background: #ffffff; color: {{ $bPrimary }}; font-size: 12.5px; font-weight: 700; padding: 8px 13px; border-radius: 8px; text-decoration: none; white-space: nowrap; box-shadow: 0 2px 6px rgba(0, 0, 0, 0.14);">
            Download App
        </a>
        <button type="button" class="ff-banner-close" aria-label="Dismiss" style="background: rgba(255, 255, 255, 0.18); border: 0; color: #ffffff; width: 28px; height: 28px; border-radius: 50%; cursor: pointer; font-size: 16px; line-height: 1; display: inline-flex; align-items: center; justify-content: center;">
            &times;
        </button>
    </div>
</div>

<script>
(function () {
    var el = document.getElementById('{{ $bannerId }}');
    if (!el) return;

    // Never render inside Capacitor / native Android WebView shells
    var ua = navigator.userAgent || '';
    var isApp = (typeof window.Capacitor !== 'undefined')
        || (typeof window.NativeShell !== 'undefined')
        || /; wv\)/i.test(ua);
    if (isApp) return;

    var key = 'ff_app_banner_dismissed_{{ $bScope }}';
    try {
        if (localStorage.getItem(key) === '1') return;
    } catch (e) {}

    el.style.display = 'flex';
    var closeBtn = el.querySelector('.ff-banner-close');
    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            el.style.display = 'none';
            try { localStorage.setItem(key, '1'); } catch (e) {}
        });
    }
})();
</script>
