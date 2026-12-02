# Generates per-institution Android branding (splash + launcher icons).
#
#   pwsh -File mobile/scripts/generate-brand-assets.ps1
#
# Output: mobile/branding/<brand>/res/...  (committed; applied at build time)
# Requires Windows + System.Drawing (run once, not in CI).

Add-Type -AssemblyName System.Drawing

$ErrorActionPreference = 'Stop'
$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$repoRoot  = Split-Path -Parent (Split-Path -Parent $scriptDir)
$outRoot   = Join-Path $repoRoot 'mobile\branding'

function New-RoundedRect([double]$x, [double]$y, [double]$w, [double]$h, [double]$r) {
    $p = [System.Drawing.Drawing2D.GraphicsPath]::new()
    $d = $r * 2
    $p.AddArc([single]$x, [single]$y, [single]$d, [single]$d, 180, 90)
    $p.AddArc([single]($x + $w - $d), [single]$y, [single]$d, [single]$d, 270, 90)
    $p.AddArc([single]($x + $w - $d), [single]($y + $h - $d), [single]$d, [single]$d, 0, 90)
    $p.AddArc([single]$x, [single]($y + $h - $d), [single]$d, [single]$d, 90, 90)
    $p.CloseFigure()
    return $p
}

function New-Gradient([System.Drawing.Rectangle]$rect, [string]$from, [string]$to) {
    $a = [System.Drawing.ColorTranslator]::FromHtml($from)
    $b = [System.Drawing.ColorTranslator]::FromHtml($to)
    $br = [System.Drawing.Drawing2D.LinearGradientBrush]::new($rect, $a, $b, 90)
    return $br
}

function New-CenterFormat {
    $sf = [System.Drawing.StringFormat]::new()
    $sf.Alignment = [System.Drawing.StringAlignment]::Center
    $sf.LineAlignment = [System.Drawing.StringAlignment]::Center
    return $sf
}

function Save-Splash([string]$brandId, [string]$name, [string]$sub, [string]$from, [string]$to, [string]$logoRel) {
    $w = 1242; $h = 2688
    $bmp = [System.Drawing.Bitmap]::new($w, $h)
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $g.TextRenderingHint = [System.Drawing.Text.TextRenderingHint]::AntiAlias

    $rect = [System.Drawing.Rectangle]::new(0, 0, $w, $h)
    $bg = New-Gradient $rect $from $to
    $g.FillRectangle($bg, $rect)

    # Soft translucent rings for depth
    $ringPen = [System.Drawing.Pen]::new([System.Drawing.Color]::FromArgb(30, 255, 255, 255), 2)
    for ($i = 1; $i -le 4; $i++) {
        $rr = 250 + ($i * 120)
        $g.DrawEllipse($ringPen, ($w / 2 - $rr), (760 - $rr), ($rr * 2), ($rr * 2))
    }

    # White card with the brand logo
    $cardW = 860; $cardH = 470
    $cardX = ($w - $cardW) / 2; $cardY = 900
    $cardPath = New-RoundedRect $cardX $cardY $cardW $cardH 44
    $g.FillPath([System.Drawing.Brushes]::White, $cardPath)

    $logoPath = Join-Path $repoRoot $logoRel
    if (Test-Path $logoPath) {
        $logo = [System.Drawing.Image]::FromFile($logoPath)
        $maxW = $cardW - 130; $maxH = $cardH - 130
        $scale = [Math]::Min($maxW / $logo.Width, $maxH / $logo.Height)
        $lw = [int]($logo.Width * $scale); $lh = [int]($logo.Height * $scale)
        $lx = $cardX + ($cardW - $lw) / 2; $ly = $cardY + ($cardH - $lh) / 2
        $g.DrawImage($logo, [int]$lx, [int]$ly, $lw, $lh)
        $logo.Dispose()
    } else {
        $f = [System.Drawing.Font]::new('Segoe UI', 54, [System.Drawing.FontStyle]::Bold)
        $g.DrawString($name, $f, [System.Drawing.Brushes]::Black, [single]($w / 2), [single]($cardY + $cardH / 2), (New-CenterFormat))
        $f.Dispose()
    }

    $sf = New-CenterFormat

    $nameFont = [System.Drawing.Font]::new('Segoe UI', 52, [System.Drawing.FontStyle]::Bold)
    $g.DrawString($name, $nameFont, [System.Drawing.Brushes]::White, [single]($w / 2), [single]($cardY + $cardH + 120), $sf)
    $nameFont.Dispose()

    $subFont = [System.Drawing.Font]::new('Segoe UI', 27)
    $subBrush = [System.Drawing.SolidBrush]::new([System.Drawing.Color]::FromArgb(200, 255, 255, 255))
    $g.DrawString($sub, $subFont, $subBrush, [single]($w / 2), [single]($cardY + $cardH + 200), $sf)
    $subFont.Dispose(); $subBrush.Dispose()

    $tagFont = [System.Drawing.Font]::new('Segoe UI', 22, [System.Drawing.FontStyle]::Bold)
    $tagBrush = [System.Drawing.SolidBrush]::new([System.Drawing.Color]::FromArgb(120, 255, 255, 255))
    $g.DrawString('SECURE MOBILE BANKING', $tagFont, $tagBrush, [single]($w / 2), [single]($h - 260), $sf)
    $tagFont.Dispose(); $tagBrush.Dispose()

    $dir = Join-Path $outRoot "$brandId\res\drawable"
    New-Item -ItemType Directory -Force -Path $dir | Out-Null
    $bmp.Save((Join-Path $dir 'splash.jpg'), [System.Drawing.Imaging.ImageFormat]::Jpeg)

    $g.Dispose(); $bmp.Dispose()

    # Layer-list used by AppTheme.NoActionBarLaunch
    $xml = @"
<?xml version="1.0" encoding="utf-8"?>
<layer-list xmlns:android="http://schemas.android.com/apk/res/android">
    <item>
        <bitmap android:src="@drawable/splash" android:gravity="fill" />
    </item>
</layer-list>
"@
    Set-Content -Path (Join-Path $dir 'splash_screen.xml') -Value $xml -Encoding UTF8
}

function Save-Icon([string]$brandId, [string]$mono, [string]$from, [string]$to) {
    $densities = @{
        'mdpi' = 48; 'hdpi' = 72; 'xhdpi' = 96; 'xxhdpi' = 144; 'xxxhdpi' = 192
    }

    foreach ($d in $densities.Keys) {
        $size = $densities[$d]
        $dir = Join-Path $outRoot "$brandId\res\mipmap-$d"
        New-Item -ItemType Directory -Force -Path $dir | Out-Null

        # Square (round-rect) icon
        $bmp = [System.Drawing.Bitmap]::new($size, $size)
        $g = [System.Drawing.Graphics]::FromImage($bmp)
        $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
        $g.TextRenderingHint = [System.Drawing.Text.TextRenderingHint]::AntiAlias
        $rect = [System.Drawing.Rectangle]::new(0, 0, $size, $size)
        $g.FillRectangle((New-Gradient $rect $from $to), $rect)
        $font = [System.Drawing.Font]::new('Segoe UI', [single]($size * 0.34), [System.Drawing.FontStyle]::Bold)
        $g.DrawString($mono, $font, [System.Drawing.Brushes]::White, [single]($size / 2), [single]($size / 2), (New-CenterFormat))
        $font.Dispose(); $g.Dispose()
        $bmp.Save((Join-Path $dir 'ic_launcher.png'), [System.Drawing.Imaging.ImageFormat]::Png)
        $bmp.Dispose()

        # Round icon
        $bmp = [System.Drawing.Bitmap]::new($size, $size)
        $g = [System.Drawing.Graphics]::FromImage($bmp)
        $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
        $g.TextRenderingHint = [System.Drawing.Text.TextRenderingHint]::AntiAlias
        $circle = [System.Drawing.Drawing2D.GraphicsPath]::new()
        $circle.AddEllipse(0, 0, $size, $size)
        $rect = [System.Drawing.Rectangle]::new(0, 0, $size, $size)
        $g.FillPath((New-Gradient $rect $from $to), $circle)
        $font = [System.Drawing.Font]::new('Segoe UI', [single]($size * 0.34), [System.Drawing.FontStyle]::Bold)
        $g.DrawString($mono, $font, [System.Drawing.Brushes]::White, [single]($size / 2), [single]($size / 2), (New-CenterFormat))
        $font.Dispose(); $circle.Dispose(); $g.Dispose()
        $bmp.Save((Join-Path $dir 'ic_launcher_round.png'), [System.Drawing.Imaging.ImageFormat]::Png)
        $bmp.Dispose()

        # Adaptive foreground (white monogram, transparent, safe zone)
        $fs = [int]($size * 0.72)
        $bmp = [System.Drawing.Bitmap]::new($fs, $fs)
        $g = [System.Drawing.Graphics]::FromImage($bmp)
        $g.TextRenderingHint = [System.Drawing.Text.TextRenderingHint]::AntiAlias
        $font = [System.Drawing.Font]::new('Segoe UI', [single]($fs * 0.40), [System.Drawing.FontStyle]::Bold)
        $g.DrawString($mono, $font, [System.Drawing.Brushes]::White, [single]($fs / 2), [single]($fs / 2), (New-CenterFormat))
        $font.Dispose(); $g.Dispose()
        $bmp.Save((Join-Path $dir 'ic_launcher_foreground.png'), [System.Drawing.Imaging.ImageFormat]::Png)
        $bmp.Dispose()
    }

    # Adaptive background color
    $vdir = Join-Path $outRoot "$brandId\res\values"
    New-Item -ItemType Directory -Force -Path $vdir | Out-Null
    $xml = @"
<?xml version="1.0" encoding="utf-8"?>
<resources>
    <color name="ic_launcher_background">$from</color>
</resources>
"@
    Set-Content -Path (Join-Path $vdir 'ic_launcher_background.xml') -Value $xml -Encoding UTF8
}

# ---- Brands ---------------------------------------------------------------
Save-Splash 'ffu' 'FrontField Credit Union' 'Federally Insured by NCUA' '#00549b' '#003a6b' 'assets/images/logo.png'
Save-Icon   'ffu' 'FF' '#00549b' '#003a6b'

Save-Splash 'csb' 'Cleveland State Bank' 'Member FDIC | Equal Housing Lender' '#c8232c' '#8f141c' 'assets/institutions/clevelandstatebank/images/logo.png'
Save-Icon   'csb' 'CSB' '#c8232c' '#8f141c'

Save-Splash 'admin' 'FrontField Admin' 'Banking Operations Console' '#102a43' '#06172a' 'assets/images/logo.png'
Save-Icon   'admin' 'FF' '#102a43' '#06172a'

Write-Output "Brand assets generated under $outRoot"
