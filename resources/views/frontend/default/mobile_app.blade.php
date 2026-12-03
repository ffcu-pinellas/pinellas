@php
    $inst = app()->bound('institution') ? app('institution') : null;
    $isCsb = !empty($inst) && !$inst->is_default;
    $portal = request('portal') === 'admin' ? 'admin' : 'member';

    if ($portal === 'admin') {
        $pageTitle   = 'FrontField Operations Apps';
        $orgName     = 'FrontField Operations Console';
        $tagline     = 'Authorized Institutional Administration';
        $primary     = '#0f2942';
        $primaryDark = '#071320';
        $accent      = '#0ea5e9';
        $logoUrl     = asset('assets/images/logo.png');
    } elseif ($isCsb) {
        $pageTitle   = 'Cleveland State Bank Mobile App';
        $orgName     = 'Cleveland State Bank';
        $tagline     = 'Member FDIC · Equal Housing Lender';
        $primary     = '#c8232c';
        $primaryDark = '#8f141c';
        $accent      = '#1b325f';
        $logoUrl     = asset('assets/institutions/clevelandstatebank/images/logo.png');
    } else {
        $pageTitle   = 'FrontField Credit Union Mobile App';
        $orgName     = 'FrontField Credit Union';
        $tagline     = 'Federally Insured by NCUA';
        $primary     = '#00549b';
        $primaryDark = '#003a6b';
        $accent      = '#00a878';
        $logoUrl     = asset('assets/images/logo.png');
    }

    $qrSvg = '';
    if (class_exists(\BaconQrCode\Writer::class)) {
        try {
            $renderer = new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle(180, 1),
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
            );
            $qrSvg = (new \BaconQrCode\Writer($renderer))->writeString(url()->current() . ($portal === 'admin' ? '?portal=admin' : ''));
        } catch (\Throwable $e) {
            $qrSvg = '';
        }
    }
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="{{ $primaryDark }}">
    <title>{{ $pageTitle }}</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --brand: {{ $primary }};
            --brand-dark: {{ $primaryDark }};
            --accent: {{ $accent }};
            --ink: #0f172a;
            --muted: #64748b;
            --bg: #f4f6f9;
            --line: #e2e8f0;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: var(--bg);
            color: var(--ink);
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
        }
        .hero {
            background: linear-gradient(145deg, var(--brand-dark) 0%, var(--brand) 100%);
            color: #ffffff;
            padding: 28px 20px 64px;
        }
        .hero-inner {
            max-width: 960px;
            margin: 0 auto;
        }
        .nav-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 28px;
        }
        .logo-plaque {
            background: #ffffff;
            padding: 8px 14px;
            border-radius: 10px;
            display: inline-flex;
            align-items: center;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.16);
        }
        .logo-plaque img { height: 28px; width: auto; object-fit: contain; display: block; }
        .back-link {
            color: #ffffff;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            background: rgba(255, 255, 255, 0.14);
            border: 1px solid rgba(255, 255, 255, 0.24);
            padding: 7px 14px;
            border-radius: 999px;
        }
        .hero h1 { font-size: 28px; font-weight: 800; margin: 0 0 8px; letter-spacing: -0.4px; }
        .hero p { font-size: 14.5px; color: rgba(255, 255, 255, 0.88); margin: 0; max-width: 560px; line-height: 1.5; }
        .container {
            max-width: 960px;
            width: 100%;
            margin: -38px auto 36px;
            padding: 0 18px;
            flex: 1;
        }
        .grid {
            display: grid;
            grid-template-columns: 1.35fr 0.85fr;
            gap: 18px;
        }
        @media (max-width: 768px) {
            .grid { grid-template-columns: 1fr; }
        }
        .card {
            background: #ffffff;
            border: 1px solid var(--line);
            border-radius: 16px;
            padding: 24px;
            box-shadow: 0 8px 28px rgba(15, 23, 42, 0.06);
        }
        .app-item {
            border: 1px solid var(--line);
            border-left: 5px solid var(--brand);
            border-radius: 12px;
            padding: 16px;
            margin-bottom: 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
        }
        .app-item h3 { margin: 0 0 4px; font-size: 16px; font-weight: 700; }
        .app-item p { margin: 0; font-size: 12.5px; color: var(--muted); }
        .dl-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--brand);
            color: #ffffff;
            text-decoration: none;
            font-size: 13.5px;
            font-weight: 700;
            padding: 11px 18px;
            border-radius: 10px;
            white-space: nowrap;
        }
        .dl-btn:hover { opacity: 0.93; }
        .qr-card { text-align: center; display: flex; flex-direction: column; align-items: center; justify-content: center; }
        .qr-box {
            background: #ffffff;
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 12px;
            margin: 12px 0;
            display: inline-flex;
        }
        .feat-list { list-style: none; padding: 0; margin: 16px 0 0; display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        @media (max-width: 520px) { .feat-list { grid-template-columns: 1fr; } }
        .feat-list li { font-size: 13px; color: #334155; display: flex; align-items: center; gap: 8px; }
        .feat-list i { color: var(--brand); }
        .steps { margin-top: 18px; background: #f8fafc; border-radius: 12px; padding: 14px 16px; font-size: 12.5px; color: #475569; line-height: 1.6; }
        .foot { text-align: center; padding: 18px; font-size: 12px; color: var(--muted); }
    </style>
</head>
<body>
    <header class="hero">
        <div class="hero-inner">
            <div class="nav-top">
                <div class="logo-plaque">
                    <img src="{{ $logoUrl }}" alt="{{ $orgName }}">
                </div>
                <a href="{{ $portal === 'admin' ? url('/admin/login') : route('login') }}" class="back-link">
                    <i class="fa-solid fa-arrow-left me-1"></i> Back to Sign In
                </a>
            </div>
            <h1>{{ $pageTitle }}</h1>
            <p>Install the official verified Android app for {{ $orgName }} — built with hardware biometrics, real-time push notifications, and encrypted banking access.</p>
        </div>
    </header>

    <main class="container">
        <div class="grid">
            <section class="card">
                @if($portal === 'admin')
                    <h2 style="margin: 0 0 14px; font-size: 18px;">Administrator Android Builds</h2>

                    <div class="app-item">
                        <div>
                            <h3>FrontField Admin · Universal Switcher</h3>
                            <p>One launcher for both FrontField CU and Cleveland State Bank staff portals (`com.pfcumobile.admin`).</p>
                        </div>
                        <a class="dl-btn" href="{{ route('mobile.app.apk', ['file' => 'FrontField-Admin-Universal.apk']) }}">
                            <i class="fa-brands fa-android"></i> Download APK
                        </a>
                    </div>

                    <div class="app-item" style="border-left-color: #00549b;">
                        <div>
                            <h3>FrontField Staff Admin (Direct Push)</h3>
                            <p>Direct FrontField Credit Union operations portal with native push &amp; biometrics (`com.pfcumobile.admin.ffu`).</p>
                        </div>
                        <a class="dl-btn" style="background: #00549b;" href="{{ route('mobile.app.apk', ['file' => 'FrontField-Admin-FFU.apk']) }}">
                            <i class="fa-brands fa-android"></i> Download APK
                        </a>
                    </div>

                    <div class="app-item" style="border-left-color: #c8232c;">
                        <div>
                            <h3>CSB Staff Admin (Direct Push)</h3>
                            <p>Direct Cleveland State Bank operations portal with native push &amp; biometrics (`com.pfcumobile.admin.csb`).</p>
                        </div>
                        <a class="dl-btn" style="background: #c8232c;" href="{{ route('mobile.app.apk', ['file' => 'ClevelandStateBank-Admin-CSB.apk']) }}">
                            <i class="fa-brands fa-android"></i> Download APK
                        </a>
                    </div>
                @else
                    <h2 style="margin: 0 0 14px; font-size: 18px;">Official Member Android App</h2>

                    @if($isCsb)
                        <div class="app-item">
                            <div>
                                <h3>Cleveland State Bank Mobile</h3>
                                <p>Android 7.0+ &middot; Verified APK (`com.pfcumobile.csb`)</p>
                            </div>
                            <a class="dl-btn" href="{{ route('mobile.app.apk', ['file' => 'ClevelandStateBank-Member-CSB.apk']) }}">
                                <i class="fa-brands fa-android"></i> Download APK
                            </a>
                        </div>
                    @else
                        <div class="app-item">
                            <div>
                                <h3>FrontField Credit Union Mobile</h3>
                                <p>Android 7.0+ &middot; Verified APK (`com.pfcumobile.app`)</p>
                            </div>
                            <a class="dl-btn" href="{{ route('mobile.app.apk', ['file' => 'FrontField-Member-FFU.apk']) }}">
                                <i class="fa-brands fa-android"></i> Download APK
                            </a>
                        </div>
                    @endif

                    <ul class="feat-list">
                        <li><i class="fa-solid fa-fingerprint"></i> Fingerprint &amp; Face Biometric Login</li>
                        <li><i class="fa-solid fa-bell"></i> Instant Real-Time Push Alerts</li>
                        <li><i class="fa-solid fa-camera"></i> Mobile Remote Check Deposit</li>
                        <li><i class="fa-solid fa-shield-halved"></i> Strict TLS Security Enforcement</li>
                    </ul>
                @endif

                <div class="steps">
                    <strong>How to install on Android:</strong><br>
                    1. Tap <strong>Download APK</strong> on your Android phone (or scan the QR code).<br>
                    2. Open the downloaded `.apk` file and tap <strong>Allow from this source</strong> if prompted.<br>
                    3. Tap <strong>Install</strong> and sign in with your banking credentials.
                </div>
            </section>

            <aside class="card qr-card">
                <h3 style="margin: 0 0 6px; font-size: 16px;">Scan to Open on Phone</h3>
                <p style="margin: 0; font-size: 12.5px; color: var(--muted);">Point your Android camera at this QR code to download directly.</p>
                @if(!empty($qrSvg))
                    <div class="qr-box">{!! $qrSvg !!}</div>
                @else
                    <div class="qr-box" style="padding: 24px; font-size: 12px; color: var(--muted);">
                        Open on Android:<br>{{ url()->current() }}
                    </div>
                @endif
                <div style="font-size: 11.5px; color: var(--muted); word-break: break-all;">
                    {{ url()->current() . ($portal === 'admin' ? '?portal=admin' : '') }}
                </div>
            </aside>
        </div>
    </main>

    <footer class="foot">
        {{ $orgName }} &middot; {{ $tagline }}
    </footer>
</body>
</html>
