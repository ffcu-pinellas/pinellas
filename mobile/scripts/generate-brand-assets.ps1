# Generates per-institution Android branding (adaptive icons with real emblems, splash screens, and colors.xml).
#
#   pwsh -File mobile/scripts/generate-brand-assets.ps1
#
# Output: mobile/branding/<brand>/res/... + www/logo.png  (committed; applied at build time)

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

function New-Gradient([System.Drawing.Rectangle]$rect, [string]$from, [string]$to, [single]$angle = 90) {
    $a = [System.Drawing.ColorTranslator]::FromHtml($from)
    $b = [System.Drawing.ColorTranslator]::FromHtml($to)
    return [System.Drawing.Drawing2D.LinearGradientBrush]::new($rect, $a, $b, $angle)
}

function New-CenterFormat {
    $sf = [System.Drawing.StringFormat]::new()
    $sf.Alignment = [System.Drawing.StringAlignment]::Center
    $sf.LineAlignment = [System.Drawing.StringAlignment]::Center
    return $sf
}

function Get-CroppedEmblem([string]$imgPath, [double]$rx, [double]$ry, [double]$rw, [double]$rh) {
    $src = [System.Drawing.Image]::FromFile($imgPath)
    $sx = [int]($src.Width * $rx)
    $sy = [int]($src.Height * $ry)
    $sw = [int]($src.Width * $rw)
    $sh = [int]($src.Height * $rh)
    $crop = [System.Drawing.Bitmap]::new($sw, $sh, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
    $g = [System.Drawing.Graphics]::FromImage($crop)
    $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $g.Clear([System.Drawing.Color]::Transparent)
    $destRect = [System.Drawing.Rectangle]::new(0, 0, $sw, $sh)
    $srcRect  = [System.Drawing.Rectangle]::new($sx, $sy, $sw, $sh)
    $g.DrawImage($src, $destRect, $srcRect, [System.Drawing.GraphicsUnit]::Pixel)
    $g.Dispose()
    $src.Dispose()
    return $crop
}

function Draw-ContainedImage([System.Drawing.Graphics]$g, [System.Drawing.Image]$img, [double]$x, [double]$y, [double]$w, [double]$h) {
    $scale = [Math]::Min($w / $img.Width, $h / $img.Height)
    $dw = [int]($img.Width * $scale)
    $dh = [int]($img.Height * $scale)
    $dx = [int]($x + ($w - $dw) / 2)
    $dy = [int]($y + ($h - $dh) / 2)
    $g.DrawImage($img, $dx, $dy, $dw, $dh)
}

function Save-BrandColors($cfg) {
    $vdir = Join-Path $outRoot "$($cfg.id)\res\values"
    New-Item -ItemType Directory -Force -Path $vdir | Out-Null

    $bgXml = @"
<?xml version="1.0" encoding="utf-8"?>
<resources>
    <color name="ic_launcher_background">$($cfg.iconBg)</color>
</resources>
"@
    Set-Content -Path (Join-Path $vdir 'ic_launcher_background.xml') -Value $bgXml -Encoding UTF8

    $colorsXml = @"
<?xml version="1.0" encoding="utf-8"?>
<resources>
    <color name="colorPrimary">$($cfg.primary)</color>
    <color name="colorPrimaryDark">$($cfg.primaryDark)</color>
    <color name="colorAccent">$($cfg.accent)</color>
    <color name="splash_bg">$($cfg.splashFrom)</color>
    <color name="nav_bar_color">$($cfg.navBar)</color>
    <color name="ic_launcher_background">$($cfg.iconBg)</color>
</resources>
"@
    Set-Content -Path (Join-Path $vdir 'colors.xml') -Value $colorsXml -Encoding UTF8
}

function Save-BrandSplash($cfg) {
    $w = 1242; $h = 2688
    $bmp = [System.Drawing.Bitmap]::new($w, $h)
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $g.TextRenderingHint = [System.Drawing.Text.TextRenderingHint]::AntiAlias

    $rect = [System.Drawing.Rectangle]::new(0, 0, $w, $h)
    $bgBrush = New-Gradient $rect $cfg.splashFrom $cfg.splashTo 135
    $g.FillRectangle($bgBrush, $rect)
    $bgBrush.Dispose()

    # Subtle architectural curved arcs / bank vault watermark
    $arcAlpha = if ($cfg.lightSplash) { 18 } else { 24 }
    $arcColor = if ($cfg.lightSplash) { [System.Drawing.ColorTranslator]::FromHtml($cfg.accent) } else { [System.Drawing.Color]::White }
    for ($i = 1; $i -le 4; $i++) {
        $pen = [System.Drawing.Pen]::new([System.Drawing.Color]::FromArgb($arcAlpha, $arcColor.R, $arcColor.G, $arcColor.B), 3)
        $rr = 280 + ($i * 140)
        $g.DrawEllipse($pen, ($w / 2 - $rr), (860 - $rr), ($rr * 2), ($rr * 2))
        $pen.Dispose()
    }

    # Top subtle accent bar
    $topBar = [System.Drawing.SolidBrush]::new([System.Drawing.ColorTranslator]::FromHtml($cfg.accent))
    $g.FillRectangle($topBar, 0, 0, $w, 14)
    $topBar.Dispose()

    # Elevated white logo plaque
    $cardW = 900; $cardH = 440
    $cardX = ($w - $cardW) / 2; $cardY = 880
    $shadowPath = New-RoundedRect ($cardX + 0) ($cardY + 18) $cardW $cardH 48
    $shadowBrush = [System.Drawing.SolidBrush]::new([System.Drawing.Color]::FromArgb(42, 0, 0, 0))
    $g.FillPath($shadowBrush, $shadowPath)
    $shadowBrush.Dispose(); $shadowPath.Dispose()

    $cardPath = New-RoundedRect $cardX $cardY $cardW $cardH 48
    $g.FillPath([System.Drawing.Brushes]::White, $cardPath)
    if ($cfg.lightSplash) {
        $cardBorder = [System.Drawing.Pen]::new([System.Drawing.Color]::FromArgb(226, 232, 240), 3)
        $g.DrawPath($cardBorder, $cardPath)
        $cardBorder.Dispose()
    }
    $cardPath.Dispose()

    $logoPath = Join-Path $repoRoot $cfg.logoRel
    if (Test-Path $logoPath) {
        $logo = [System.Drawing.Image]::FromFile($logoPath)
        Draw-ContainedImage $g $logo ($cardX + 90) ($cardY + 75) ($cardW - 180) ($cardH - 150)
        $logo.Dispose()
    }

    $sf = New-CenterFormat
    $titleColor = if ($cfg.lightSplash) { [System.Drawing.ColorTranslator]::FromHtml('#0F172A') } else { [System.Drawing.Brushes]::White }
    $titleBrush = if ($cfg.lightSplash) { [System.Drawing.SolidBrush]::new($titleColor) } else { [System.Drawing.Brushes]::White }

    $nameFont = [System.Drawing.Font]::new('Segoe UI', 48, [System.Drawing.FontStyle]::Bold)
    $g.DrawString($cfg.title, $nameFont, $titleBrush, [single]($w / 2), [single]($cardY + $cardH + 115), $sf)
    $nameFont.Dispose()
    if ($cfg.lightSplash) { $titleBrush.Dispose() }

    $subFont = [System.Drawing.Font]::new('Segoe UI', 26, [System.Drawing.FontStyle]::Regular)
    $subColor = if ($cfg.lightSplash) { [System.Drawing.Color]::FromArgb(220, 71, 85, 105) } else { [System.Drawing.Color]::FromArgb(215, 255, 255, 255) }
    $subBrush = [System.Drawing.SolidBrush]::new($subColor)
    $g.DrawString($cfg.sub, $subFont, $subBrush, [single]($w / 2), [single]($cardY + $cardH + 195), $sf)
    $subFont.Dispose(); $subBrush.Dispose()

    if ($cfg.badgeText) {
        $bw = 380; $bh = 66
        $bx = ($w - $bw) / 2; $by = $cardY - 120
        $bp = New-RoundedRect $bx $by $bw $bh 33
        $bb = [System.Drawing.SolidBrush]::new([System.Drawing.ColorTranslator]::FromHtml($cfg.accent))
        $g.FillPath($bb, $bp)
        $bf = [System.Drawing.Font]::new('Segoe UI', 24, [System.Drawing.FontStyle]::Bold)
        $g.DrawString($cfg.badgeText, $bf, [System.Drawing.Brushes]::White, [single]($w / 2), [single]($by + $bh / 2), $sf)
        $bf.Dispose(); $bb.Dispose(); $bp.Dispose()
    }

    $tagFont = [System.Drawing.Font]::new('Segoe UI', 22, [System.Drawing.FontStyle]::Bold)
    $tagColor = if ($cfg.lightSplash) { [System.Drawing.Color]::FromArgb(140, 15, 23, 42) } else { [System.Drawing.Color]::FromArgb(150, 255, 255, 255) }
    $tagBrush = [System.Drawing.SolidBrush]::new($tagColor)
    $g.DrawString($cfg.footerText, $tagFont, $tagBrush, [single]($w / 2), [single]($h - 240), $sf)
    $tagFont.Dispose(); $tagBrush.Dispose()

    $dir = Join-Path $outRoot "$($cfg.id)\res\drawable"
    New-Item -ItemType Directory -Force -Path $dir | Out-Null
    $bmp.Save((Join-Path $dir 'splash.jpg'), [System.Drawing.Imaging.ImageFormat]::Jpeg)
    $g.Dispose(); $bmp.Dispose()

    # Android 12+ centered splash icon (432x432 transparent canvas with crisp emblem in center safe zone)
    $siSize = 432
    $sbmp = [System.Drawing.Bitmap]::new($siSize, $siSize, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
    $sg = [System.Drawing.Graphics]::FromImage($sbmp)
    $sg.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $sg.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $sg.Clear([System.Drawing.Color]::Transparent)

    $emblem = Get-CroppedEmblem (Join-Path $repoRoot $cfg.emblemSrc) $cfg.emblemRx $cfg.emblemRy $cfg.emblemRw $cfg.emblemRh
    # Crisp rounded tile inside Android 12 288dp safe zone (center ~230px)
    $tileSize = 236
    $tx = ($siSize - $tileSize) / 2
    $ty = ($siSize - $tileSize) / 2
    $tp = New-RoundedRect $tx $ty $tileSize $tileSize 52
    $tb = [System.Drawing.SolidBrush]::new([System.Drawing.ColorTranslator]::FromHtml($cfg.emblemCardBg))
    $sg.FillPath($tb, $tp)
    $tb.Dispose(); $tp.Dispose()
    Draw-ContainedImage $sg $emblem ($tx + 28) ($ty + 28) ($tileSize - 56) ($tileSize - 56)
    $emblem.Dispose()
    $sg.Dispose()
    $sbmp.Save((Join-Path $dir 'splash_icon.png'), [System.Drawing.Imaging.ImageFormat]::Png)
    $sbmp.Dispose()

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

function Save-BrandIcons($cfg) {
    $densities = @{
        'mdpi' = 48; 'hdpi' = 72; 'xhdpi' = 96; 'xxhdpi' = 144; 'xxxhdpi' = 192
    }
    $emblem = Get-CroppedEmblem (Join-Path $repoRoot $cfg.emblemSrc) $cfg.emblemRx $cfg.emblemRy $cfg.emblemRw $cfg.emblemRh

    foreach ($d in $densities.Keys) {
        $size = $densities[$d]
        $dir = Join-Path $outRoot "$($cfg.id)\res\mipmap-$d"
        New-Item -ItemType Directory -Force -Path $dir | Out-Null

        # 1. Legacy Square Icon
        $bmp = [System.Drawing.Bitmap]::new($size, $size, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
        $g = [System.Drawing.Graphics]::FromImage($bmp)
        $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
        $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $rect = [System.Drawing.Rectangle]::new(0, 0, $size, $size)
        $bg = New-Gradient $rect $cfg.iconBg $cfg.iconBg2 135
        $g.FillRectangle($bg, $rect); $bg.Dispose()

        $pad = $size * 0.16
        if ($cfg.emblemCardBg -ne $cfg.iconBg) {
            $card = New-RoundedRect ($size * 0.14) ($size * 0.14) ($size * 0.72) ($size * 0.72) ($size * 0.18)
            $cb = [System.Drawing.SolidBrush]::new([System.Drawing.ColorTranslator]::FromHtml($cfg.emblemCardBg))
            $g.FillPath($cb, $card); $cb.Dispose(); $card.Dispose()
            $pad = $size * 0.22
        }
        Draw-ContainedImage $g $emblem $pad $pad ($size - $pad * 2) ($size - $pad * 2)

        if ($cfg.iconBadge) {
            $bh = [Math]::Max(12, [int]($size * 0.24))
            $bw = [int]($size * 0.64)
            $bx = [int](($size - $bw) / 2)
            $by = [int]($size - $bh - [Math]::Max(2, $size * 0.06))
            $bp = New-RoundedRect $bx $by $bw $bh ($bh / 2)
            $bb = [System.Drawing.SolidBrush]::new([System.Drawing.ColorTranslator]::FromHtml($cfg.accent))
            $g.FillPath($bb, $bp); $bb.Dispose(); $bp.Dispose()
            $bf = [System.Drawing.Font]::new('Segoe UI', [single]([Math]::Max(5, $bh * 0.44)), [System.Drawing.FontStyle]::Bold)
            $g.DrawString($cfg.iconBadge, $bf, [System.Drawing.Brushes]::White, [single]($size / 2), [single]($by + $bh / 2), (New-CenterFormat))
            $bf.Dispose()
        }

        $g.Dispose()
        $bmp.Save((Join-Path $dir 'ic_launcher.png'), [System.Drawing.Imaging.ImageFormat]::Png)
        $bmp.Dispose()

        # 2. Legacy Round Icon
        $bmp = [System.Drawing.Bitmap]::new($size, $size, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
        $g = [System.Drawing.Graphics]::FromImage($bmp)
        $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
        $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $circle = [System.Drawing.Drawing2D.GraphicsPath]::new()
        $circle.AddEllipse(0, 0, $size, $size)
        $g.SetClip($circle)
        $bg = New-Gradient $rect $cfg.iconBg $cfg.iconBg2 135
        $g.FillPath($bg, $circle); $bg.Dispose()
        Draw-ContainedImage $g $emblem ($size * 0.18) ($size * 0.18) ($size * 0.64) ($size * 0.64)
        if ($cfg.iconBadge) {
            $bh = [Math]::Max(11, [int]($size * 0.22))
            $by = $size - $bh
            $bb = [System.Drawing.SolidBrush]::new([System.Drawing.ColorTranslator]::FromHtml($cfg.accent))
            $g.FillRectangle($bb, 0, $by, $size, $bh); $bb.Dispose()
            $bf = [System.Drawing.Font]::new('Segoe UI', [single]([Math]::Max(5, $bh * 0.44)), [System.Drawing.FontStyle]::Bold)
            $g.DrawString($cfg.iconBadge, $bf, [System.Drawing.Brushes]::White, [single]($size / 2), [single]($by + $bh * 0.45), (New-CenterFormat))
            $bf.Dispose()
        }
        $g.ResetClip(); $circle.Dispose(); $g.Dispose()
        $bmp.Save((Join-Path $dir 'ic_launcher_round.png'), [System.Drawing.Imaging.ImageFormat]::Png)
        $bmp.Dispose()

        # 3. Adaptive Foreground (transparent canvas sized 108dp scaled cleanly for Android safe zone ~66dp)
        $fgSize = [int]([Math]::Round($size * 108.0 / 48.0))
        $bmp = [System.Drawing.Bitmap]::new($fgSize, $fgSize, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
        $g = [System.Drawing.Graphics]::FromImage($bmp)
        $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
        $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $g.Clear([System.Drawing.Color]::Transparent)

        $safeSize = $fgSize * 0.54
        $safePad = ($fgSize - $safeSize) / 2
        if ($cfg.emblemCardBg -ne $cfg.iconBg) {
            $card = New-RoundedRect $safePad $safePad $safeSize $safeSize ($safeSize * 0.22)
            $cb = [System.Drawing.SolidBrush]::new([System.Drawing.ColorTranslator]::FromHtml($cfg.emblemCardBg))
            $g.FillPath($cb, $card); $cb.Dispose(); $card.Dispose()
            $innerPad = $safePad + $safeSize * 0.14
            $innerSize = $safeSize * 0.72
            Draw-ContainedImage $g $emblem $innerPad $innerPad $innerSize $innerSize
        } else {
            Draw-ContainedImage $g $emblem $safePad $safePad $safeSize $safeSize
        }

        if ($cfg.iconBadge) {
            $bh = [Math]::Max(14, [int]($fgSize * 0.14))
            $bw = [int]($fgSize * 0.36)
            $bx = [int](($fgSize - $bw) / 2)
            $by = [int]($safePad + $safeSize - ($bh * 0.62))
            $bp = New-RoundedRect $bx $by $bw $bh ($bh / 2)
            $bb = [System.Drawing.SolidBrush]::new([System.Drawing.ColorTranslator]::FromHtml($cfg.accent))
            $g.FillPath($bb, $bp); $bb.Dispose(); $bp.Dispose()
            $bf = [System.Drawing.Font]::new('Segoe UI', [single]([Math]::Max(6, $bh * 0.44)), [System.Drawing.FontStyle]::Bold)
            $g.DrawString($cfg.iconBadge, $bf, [System.Drawing.Brushes]::White, [single]($fgSize / 2), [single]($by + $bh / 2), (New-CenterFormat))
            $bf.Dispose()
        }

        $g.Dispose()
        $bmp.Save((Join-Path $dir 'ic_launcher_foreground.png'), [System.Drawing.Imaging.ImageFormat]::Png)
        $bmp.Dispose()
    }

    $emblem.Dispose()
}

function Save-WwwLogo($cfg) {
    $wwwDir = Join-Path $outRoot "$($cfg.id)\www"
    New-Item -ItemType Directory -Force -Path $wwwDir | Out-Null
    Copy-Item -Path (Join-Path $repoRoot $cfg.logoRel) -Destination (Join-Path $wwwDir 'logo.png') -Force
}

$brands = @(
    @{
        id = 'ffu'
        title = 'FrontField Credit Union'
        sub = 'Federally Insured by NCUA'
        footerText = 'SECURE MOBILE BANKING'
        badgeText = $null
        primary = '#00549b'; primaryDark = '#003a6b'; accent = '#00a878'; navBar = '#003a6b'
        splashFrom = '#00549b'; splashTo = '#002c52'; lightSplash = $false
        iconBg = '#05284A'; iconBg2 = '#00549B'; emblemCardBg = '#05284A'; iconBadge = $null
        logoRel = 'assets/images/logo.png'
        emblemSrc = 'assets/images/logo.png'; emblemRx = 0.014; emblemRy = 0.055; emblemRw = 0.252; emblemRh = 0.89
    },
    @{
        id = 'csb'
        title = 'Cleveland State Bank'
        sub = 'Member FDIC  ·  Equal Housing Lender'
        footerText = 'CSB DIGITAL BANKING'
        badgeText = $null
        primary = '#c8232c'; primaryDark = '#8f141c'; accent = '#1b325f'; navBar = '#8f141c'
        splashFrom = '#c8232c'; splashTo = '#7d1118'; lightSplash = $false
        iconBg = '#FFFFFF'; iconBg2 = '#F8FAFC'; emblemCardBg = '#FFFFFF'; iconBadge = $null
        logoRel = 'assets/institutions/clevelandstatebank/images/logo.png'
        emblemSrc = 'assets/institutions/clevelandstatebank/images/csb-modal-logo.png'; emblemRx = 0.285; emblemRy = 0.015; emblemRw = 0.43; emblemRh = 0.515
    },
    @{
        id = 'admin'
        title = 'FrontField Operations'
        sub = 'Multi-Institution Admin Console'
        footerText = 'RESTRICTED STAFF PORTAL'
        badgeText = 'ADMIN CONSOLE'
        primary = '#0f2942'; primaryDark = '#09192a'; accent = '#0ea5e9'; navBar = '#09192a'
        splashFrom = '#0f2942'; splashTo = '#071320'; lightSplash = $false
        iconBg = '#0B1727'; iconBg2 = '#132B47'; emblemCardBg = '#0B1727'; iconBadge = 'ADMIN'
        logoRel = 'assets/images/logo.png'
        emblemSrc = 'assets/images/logo.png'; emblemRx = 0.014; emblemRy = 0.055; emblemRw = 0.252; emblemRh = 0.89
    },
    @{
        id = 'admin-ffu'
        title = 'FrontField Staff Admin'
        sub = 'FrontField Credit Union Operations'
        footerText = 'FRONTFIELD STAFF PORTAL'
        badgeText = 'FFU ADMIN'
        primary = '#003a6b'; primaryDark = '#061d38'; accent = '#0ea5e9'; navBar = '#061d38'
        splashFrom = '#0c2d52'; splashTo = '#051529'; lightSplash = $false
        iconBg = '#081C34'; iconBg2 = '#003A6B'; emblemCardBg = '#081C34'; iconBadge = 'ADMIN'
        logoRel = 'assets/images/logo.png'
        emblemSrc = 'assets/images/logo.png'; emblemRx = 0.014; emblemRy = 0.055; emblemRw = 0.252; emblemRh = 0.89
    },
    @{
        id = 'admin-csb'
        title = 'CSB Staff Admin'
        sub = 'Cleveland State Bank Operations'
        footerText = 'CSB STAFF PORTAL'
        badgeText = 'CSB ADMIN'
        primary = '#991b22'; primaryDark = '#4a0b10'; accent = '#c8232c'; navBar = '#1e1b1e'
        splashFrom = '#261418'; splashTo = '#6e1017'; lightSplash = $false
        iconBg = '#18181B'; iconBg2 = '#27272A'; emblemCardBg = '#FFFFFF'; iconBadge = 'ADMIN'
        logoRel = 'assets/institutions/clevelandstatebank/images/logo.png'
        emblemSrc = 'assets/institutions/clevelandstatebank/images/csb-modal-logo.png'; emblemRx = 0.285; emblemRy = 0.015; emblemRw = 0.43; emblemRh = 0.515
    }
)

foreach ($b in $brands) {
    Save-BrandColors $b
    Save-BrandSplash $b
    Save-BrandIcons  $b
    Save-WwwLogo     $b
    Write-Output "Generated brand assets for $($b.id)"
}
