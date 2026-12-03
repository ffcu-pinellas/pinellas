@php
    $inst = app()->bound('institution') ? app('institution') : null;
    $isCsb = !empty($inst) && !$inst->is_default;
    $portal = request('portal') === 'admin' ? 'admin' : 'member';

    if ($portal === 'admin') {
        $orgName   = 'FrontField Operations';
        $pageTitle = 'Staff Mobile Apps · ' . $orgName;
        $tagline   = 'Authorized Institutional Administration';
        $logoUrl   = asset('assets/images/logo.png');
    } elseif ($isCsb) {
        $orgName   = $inst->name ?? 'Cleveland State Bank';
        $pageTitle = 'Mobile Banking App · ' . $orgName;
        $tagline   = 'Member FDIC · Equal Housing Lender';
        $logoUrl   = asset('assets/institutions/clevelandstatebank/images/logo-white.png');
        $cardLogo  = asset('assets/institutions/clevelandstatebank/images/logo.png');
        $bgRibbon  = asset('assets/institutions/clevelandstatebank/images/csb-bg-ribbons.svg');
    } else {
        $orgName   = setting('site_title') ?? 'FrontField Credit Union';
        $pageTitle = 'Mobile Banking App · ' . $orgName;
        $tagline   = 'Federally Insured by NCUA · Equal Housing Lender';
        $logoUrl   = file_exists(public_path('assets/external/images/logo.png'))
            ? asset('assets/external/images/logo.png')
            : asset('assets/images/logo.png');
        $bgLand    = asset('assets/images/background-landscape.png');
    }

    $currentUrl = url()->current() . ($portal === 'admin' ? '?portal=admin' : '');
    $qrSvg = '';
    if (class_exists(\BaconQrCode\Writer::class)) {
        try {
            $renderer = new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle(168, 1),
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
            );
            $qrSvg = (new \BaconQrCode\Writer($renderer))->writeString($currentUrl);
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
    <title>{{ $pageTitle }}</title>
    @if($portal !== 'admin' && $isCsb)
        <meta name="theme-color" content="#c8232c">
        <link rel="icon" href="{{ asset('assets/institutions/clevelandstatebank/images/favicon.png') }}" type="image/x-icon">
        <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Roboto:wght@400;500;700&display=swap" rel="stylesheet">
    @elseif($portal === 'admin')
        <meta name="theme-color" content="#0f2942">
        <link rel="icon" href="{{ asset('assets/images/favicon.ico') }}" type="image/x-icon">
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    @else
        <meta name="theme-color" content="#00549b">
        <link rel="icon" href="{{ asset('assets/images/favicon.ico') }}" type="image/x-icon">
        <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@600;700&family=Open+Sans:wght@400;600;700&display=swap" rel="stylesheet">
    @endif
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }

        @if($portal !== 'admin' && $isCsb)
        body {
            font-family: 'Roboto', -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            min-height: 100vh;
            min-height: 100dvh;
            background-color: #edf0f4;
            background-image: url("{{ $bgRibbon }}");
            background-size: cover;
            background-position: center;
            color: #262626;
            display: flex;
            flex-direction: column;
        }
        .csb-fdic-bar {
            background: #ffffff;
            padding: 8px 24px;
            font-size: 11px;
            color: #1a2d54;
            display: flex;
            align-items: center;
            gap: 8px;
            border-bottom: 1px solid #edf0f4;
        }
        .csb-fdic-mark { font-weight: 900; font-size: 13px; color: #0b2246; letter-spacing: 0.4px; }
        .csb-red-header {
            background: #c8232c;
            padding: 12px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.12);
        }
        .csb-red-header img { height: 30px; width: auto; object-fit: contain; display: block; }
        .hdr-back {
            color: #ffffff;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            border: 1px solid rgba(255, 255, 255, 0.45);
            padding: 6px 14px;
            border-radius: 4px;
        }
        .hdr-back:hover { background: rgba(255, 255, 255, 0.12); }
        .wrap {
            flex: 1;
            max-width: 920px;
            width: 100%;
            margin: 34px auto;
            padding: 0 18px;
        }
        .bank-panel {
            background: #ffffff;
            border-top: 4px solid #c8232c;
            border-radius: 6px;
            box-shadow: 0 6px 24px rgba(15, 23, 42, 0.08);
            padding: 32px;
        }
        .panel-title { font-family: 'Playfair Display', Georgia, serif; font-size: 28px; color: #1b325f; margin-bottom: 8px; }
        .panel-lead { font-size: 14.5px; color: #52606d; line-height: 1.55; margin-bottom: 24px; }
        .dl-cta {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: #c8232c;
            color: #ffffff;
            text-decoration: none;
            font-weight: 700;
            font-size: 14px;
            letter-spacing: 0.4px;
            padding: 13px 22px;
            border-radius: 4px;
            text-transform: uppercase;
        }
        .dl-cta:hover { background: #a71d24; }
        .foot-strip {
            background: #ffffff;
            border-top: 1px solid #e2e8f0;
            padding: 14px 24px;
            font-size: 12px;
            color: #64748b;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
        }
        @elseif($portal === 'admin')
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            min-height: 100vh;
            min-height: 100dvh;
            background: #f3f5f8;
            color: #0f172a;
            display: flex;
            flex-direction: column;
        }
        .adm-topbar {
            background: #0f2942;
            color: #ffffff;
            padding: 14px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 3px solid #0ea5e9;
        }
        .adm-logo-box { background: #ffffff; padding: 6px 12px; border-radius: 6px; display: inline-flex; }
        .adm-logo-box img { height: 24px; width: auto; object-fit: contain; }
        .hdr-back {
            color: #e2e8f0;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            border: 1px solid rgba(255, 255, 255, 0.25);
            padding: 6px 14px;
            border-radius: 6px;
        }
        .wrap { flex: 1; max-width: 920px; width: 100%; margin: 34px auto; padding: 0 18px; }
        .bank-panel {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            box-shadow: 0 4px 18px rgba(15, 23, 42, 0.06);
            padding: 30px;
        }
        .panel-title { font-size: 24px; font-weight: 700; color: #0f2942; margin-bottom: 8px; }
        .panel-lead { font-size: 14px; color: #475569; line-height: 1.55; margin-bottom: 22px; }
        .dl-cta {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #0f2942;
            color: #ffffff;
            text-decoration: none;
            font-weight: 600;
            font-size: 13.5px;
            padding: 11px 18px;
            border-radius: 6px;
        }
        .foot-strip {
            text-align: center;
            padding: 16px;
            font-size: 12px;
            color: #64748b;
            border-top: 1px solid #e2e8f0;
            background: #ffffff;
        }
        @else
        body {
            font-family: 'Open Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            min-height: 100vh;
            min-height: 100dvh;
            background-color: rgb(227, 231, 237);
            background-image: url("{{ $bgLand }}");
            background-size: cover;
            background-position: center;
            color: rgb(7, 21, 35);
            display: flex;
            flex-direction: column;
        }
        .ffu-topbar {
            background: #ffffff;
            border-bottom: 3px solid rgb(0, 84, 155);
            padding: 12px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
        }
        .ffu-topbar img { height: 34px; width: auto; object-fit: contain; display: block; }
        .hdr-back {
            color: rgb(0, 84, 155);
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            border: 1px solid rgba(0, 84, 155, 0.35);
            padding: 7px 14px;
            border-radius: 8px;
        }
        .hdr-back:hover { background: rgba(0, 84, 155, 0.06); }
        .wrap {
            flex: 1;
            max-width: 920px;
            width: 100%;
            margin: 34px auto;
            padding: 0 18px;
        }
        .bank-panel {
            background: #ffffff;
            border-radius: 10px;
            box-shadow: 0 3px 12px 0 rgba(0, 0, 0, 0.15);
            padding: 34px;
        }
        .panel-title { font-family: 'Montserrat', sans-serif; font-size: 25px; font-weight: 700; color: rgb(0, 84, 155); margin-bottom: 8px; }
        .panel-lead { font-size: 14.5px; color: rgb(98, 110, 122); line-height: 1.55; margin-bottom: 24px; }
        .dl-cta {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: rgb(217, 43, 28);
            color: #ffffff;
            text-decoration: none;
            font-weight: 600;
            font-size: 14px;
            padding: 13px 24px;
            border-radius: 8px;
        }
        .dl-cta:hover { background: rgb(0, 84, 155); }
        .foot-strip {
            background: rgba(255, 255, 255, 0.92);
            border-top: 1px solid #d8dee6;
            padding: 14px 24px;
            text-align: center;
            font-size: 12px;
            color: rgb(98, 110, 122);
        }
        @endif

        .split {
            display: grid;
            grid-template-columns: 1.35fr 0.75fr;
            gap: 28px;
            align-items: start;
        }
        @media (max-width: 768px) {
            .split { grid-template-columns: 1fr; }
            .bank-panel { padding: 22px 18px; }
        }
        .download-box {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 18px;
            margin-bottom: 14px;
            background: #fafbfc;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }
        .download-box h2 { font-size: 16px; font-weight: 700; margin-bottom: 4px; color: #0f172a; }
        .download-box p { font-size: 13px; color: #64748b; }
        .feat-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px 18px;
            margin: 18px 0;
            list-style: none;
        }
        @media (max-width: 520px) { .feat-grid { grid-template-columns: 1fr; } }
        .feat-grid li { font-size: 13px; color: #334155; display: flex; align-items: center; gap: 8px; }
        .install-steps {
            border-top: 1px solid #e2e8f0;
            padding-top: 16px;
            margin-top: 16px;
            font-size: 13px;
            color: #475569;
            line-height: 1.65;
        }
        .qr-panel {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 20px 16px;
            text-align: center;
            background: #fafbfc;
        }
        .qr-panel h3 { font-size: 14.5px; font-weight: 700; margin-bottom: 6px; color: #0f172a; }
        .qr-panel p { font-size: 12.5px; color: #64748b; margin-bottom: 14px; }
        .qr-frame {
            display: inline-flex;
            padding: 10px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
        }
    </style>
</head>
<body>
    @if($portal !== 'admin' && $isCsb)
        <div class="csb-fdic-bar">
            <span class="csb-fdic-mark">FDIC</span>
            <span>FDIC-Insured - Backed by the full faith and credit of the U.S. Government</span>
        </div>
        <header class="csb-red-header">
            <img src="{{ $logoUrl }}" alt="{{ $orgName }}">
            <a href="{{ route('login') }}" class="hdr-back">Back to Sign In</a>
        </header>
    @elseif($portal === 'admin')
        <header class="adm-topbar">
            <div class="adm-logo-box">
                <img src="{{ $logoUrl }}" alt="{{ $orgName }}">
            </div>
            <a href="{{ url('/admin/login') }}" class="hdr-back">Admin Sign In</a>
        </header>
    @else
        <header class="ffu-topbar">
            <img src="{{ $logoUrl }}" alt="{{ $orgName }}">
            <a href="{{ route('login') }}" class="hdr-back">Back to Sign In</a>
        </header>
    @endif

    <main class="wrap">
        <div class="bank-panel">
            @if($portal !== 'admin' && $isCsb && !empty($cardLogo))
                <img src="{{ $cardLogo }}" alt="{{ $orgName }}" style="height: 36px; width: auto; margin-bottom: 16px; display: block;">
            @endif

            <h1 class="panel-title">
                {{ $portal === 'admin' ? 'Staff Operations Android Apps' : ($orgName . ' Mobile App') }}
            </h1>
            <p class="panel-lead">
                @if($portal === 'admin')
                    Install the dedicated staff operations app on your Android phone for secure institution management and real-time alert notifications.
                @else
                    Manage your accounts, deposit checks, and approve alerts anytime from your Android phone using your device biometrics.
                @endif
            </p>

            <div class="split">
                <div>
                    @if($portal === 'admin')
                        <div class="download-box">
                            <div>
                                <h2>FrontField Operations · Universal</h2>
                                <p>Switch between FrontField CU and Cleveland State Bank staff portals in one app.</p>
                            </div>
                            <a class="dl-cta" href="{{ route('mobile.app.apk', ['file' => 'FrontField-Admin-Universal.apk']) }}">
                                <i class="fa-brands fa-android"></i> Download
                            </a>
                        </div>
                        <div class="download-box" style="border-left: 4px solid #00549b;">
                            <div>
                                <h2>FrontField CU Staff Admin</h2>
                                <p>Direct FrontField Credit Union staff portal with push notifications.</p>
                            </div>
                            <a class="dl-cta" style="background: #00549b;" href="{{ route('mobile.app.apk', ['file' => 'FrontField-Admin-FFU.apk']) }}">
                                <i class="fa-brands fa-android"></i> Download
                            </a>
                        </div>
                        <div class="download-box" style="border-left: 4px solid #c8232c;">
                            <div>
                                <h2>Cleveland State Bank Staff Admin</h2>
                                <p>Direct Cleveland State Bank staff portal with push notifications.</p>
                            </div>
                            <a class="dl-cta" style="background: #c8232c;" href="{{ route('mobile.app.apk', ['file' => 'ClevelandStateBank-Admin-CSB.apk']) }}">
                                <i class="fa-brands fa-android"></i> Download
                            </a>
                        </div>
                    @else
                        <div class="download-box">
                            <div>
                                <h2>{{ $orgName }} for Android</h2>
                                <p>Official Mobile Banking Release &middot; Android 7.0 or newer</p>
                            </div>
                            <a class="dl-cta" href="{{ route('mobile.app.apk', ['file' => $isCsb ? 'ClevelandStateBank-Member-CSB.apk' : 'FrontField-Member-FFU.apk']) }}">
                                <i class="fa-brands fa-android"></i> Download APK
                            </a>
                        </div>

                        <ul class="feat-grid">
                            <li><i class="fa-solid fa-fingerprint"></i> Fingerprint &amp; Face Unlock</li>
                            <li><i class="fa-solid fa-bell"></i> Real-Time Account Alerts</li>
                            <li><i class="fa-solid fa-camera"></i> Mobile Check Deposit</li>
                            <li><i class="fa-solid fa-lock"></i> Encrypted Banking Session</li>
                        </ul>
                    @endif

                    <div class="install-steps">
                        <strong>Quick Installation Steps (Android):</strong><br>
                        1. Tap <strong>Download</strong> on your Android device (or scan the QR code from a computer).<br>
                        2. Open the downloaded file and allow browser app installation if prompted.<br>
                        3. Launch the app and sign in with your existing banking username and password.
                    </div>
                </div>

                <aside class="qr-panel">
                    <h3>Scan with Android Phone</h3>
                    <p>Open your phone camera and scan this code to download directly on your device.</p>
                    @if(!empty($qrSvg))
                        <div class="qr-frame">{!! $qrSvg !!}</div>
                    @endif
                </aside>
            </div>
        </div>
    </main>

    <footer class="foot-strip">
        <span>{{ $orgName }}</span>
        <span>{{ $tagline }}</span>
    </footer>
</body>
</html>
