<#
.SYNOPSIS
    Installs the local Android build toolchain for mobile/build.sh on Windows.

.DESCRIPTION
    Installs:
      - Eclipse Temurin JDK 21 (winget, with portable-zip fallback)
      - Android command-line tools + SDK Platform 36 + Build-Tools 36.0.0
      - Verifies bash (Git for Windows) is available for build.sh

    Sets user-level environment variables:
      JAVA_HOME, ANDROID_HOME, ANDROID_SDK_ROOT
    and prepends the JDK, cmdline-tools, platform-tools, and Git bin dirs to PATH.

    Safe to re-run (idempotent). Run on a fast network connection.

.NOTES
    Run from a normal (non-admin) PowerShell prompt is fine; winget may prompt for
    elevation the first time. If winget is unavailable or fails, the script falls
    back to a portable JDK zip that needs no installer.
#>

[CmdletBinding()]
param(
    [string]$InstallRoot = "$env:USERPROFILE\android-build-tools",
    [switch]$Force
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

function Write-Step($msg) { Write-Host "==> $msg" -ForegroundColor Cyan }
function Write-Ok($msg)   { Write-Host "    [ok] $msg" -ForegroundColor Green }
function Write-Warn2($msg){ Write-Host "    [warn] $msg" -ForegroundColor Yellow }

# ---------------------------------------------------------------------------
# 0. Prep
# ---------------------------------------------------------------------------
Write-Step "Android build toolchain setup"
New-Item -ItemType Directory -Force -Path $InstallRoot | Out-Null
$jdkDir      = Join-Path $InstallRoot 'jdk21'
$androidDir  = Join-Path $InstallRoot 'android-sdk'
$cmdlineDir  = Join-Path $androidDir 'cmdline-tools'
New-Item -ItemType Directory -Force -Path $jdkDir, $androidDir, $cmdlineDir | Out-Null

# ---------------------------------------------------------------------------
# 1. JDK 21
# ---------------------------------------------------------------------------
function Test-Java21 {
    $cmd = Get-Command java -ErrorAction SilentlyContinue
    if ($cmd) {
        try {
            $v = (& java -version 2>&1 | Out-String)
            if ($v -match 'version "21') { return $true }
        } catch {}
    }
    return $false
}

if ((Test-Java21) -and -not $Force) {
    Write-Ok "JDK 21 already on PATH"
}
else {
    Write-Step "Installing JDK 21 (Temurin)"
    $installed = $false

    if (Get-Command winget -ErrorAction SilentlyContinue) {
        try {
            Write-Host "    trying winget..."
            winget install EclipseAdoptium.Temurin.21.JDK --silent `
                --accept-package-agreements --accept-source-agreements 2>&1 | Out-Host
            if (Test-Java21) { $installed = $true; Write-Ok "JDK 21 installed via winget" }
        } catch {
            Write-Warn2 "winget failed: $($_.Exception.Message)"
        }
    } else {
        Write-Warn2 "winget not available"
    }

    if (-not $installed) {
        Write-Host "    falling back to portable JDK zip..."
        $zip = Join-Path $env:TEMP 'jdk21.zip'
        $url = 'https://api.adoptium.net/v3/binary/latest/21/ga/windows/x64/jdk/hotspot/normal/eclipse?project=jdk'
        Invoke-WebRequest -Uri $url -OutFile $zip -UseBasicParsing
        $extractTmp = Join-Path $env:TEMP "jdk21_extract_$(Get-Random)"
        Expand-Archive -Path $zip -DestinationPath $extractTmp -Force
        $inner = Get-ChildItem $extractTmp -Directory | Select-Object -First 1
        if (-not $inner) { throw "Portable JDK extraction failed (no inner dir)." }
        # Move contents into $jdkDir
        Get-ChildItem $inner.FullName | Move-Item -Destination $jdkDir -Force
        Remove-Item $extractTmp -Recurse -Force -ErrorAction SilentlyContinue
        Remove-Item $zip -Force -ErrorAction SilentlyContinue
        Write-Ok "Portable JDK 21 extracted to $jdkDir"
    }
}

# Resolve a JDK 21 home for env vars (winget install location or portable dir)
$javaHome = $null
$candidates = @(
    (Get-ChildItem 'C:\Program Files\Eclipse Adoptium\jdk-21*' -Directory -ErrorAction SilentlyContinue | Select-Object -First 1).FullName,
    (Get-ChildItem 'C:\Program Files\Java\jdk-21*' -Directory -ErrorAction SilentlyContinue | Select-Object -First 1).FullName,
    (Join-Path $jdkDir (Get-ChildItem $jdkDir -Directory -ErrorAction SilentlyContinue | Select-Object -First 1).Name)
)
foreach ($c in $candidates) { if ($c -and (Test-Path (Join-Path $c 'bin\java.exe'))) { $javaHome = $c; break } }
if (-not $javaHome) { $javaHome = $jdkDir }
Write-Ok "JAVA_HOME = $javaHome"

# ---------------------------------------------------------------------------
# 2. Android command-line tools + SDK 36
# ---------------------------------------------------------------------------
Write-Step "Installing Android SDK Platform 36 + Build-Tools 36.0.0"
$cmdlineToolsBin = Join-Path $cmdlineDir 'latest\bin'
$sdkmanager = Join-Path $cmdlineToolsBin 'sdkmanager.bat'

if (-not (Test-Path $sdkmanager)) {
    Write-Host "    downloading Android command-line tools..."
    $zip = Join-Path $env:TEMP 'cmdline-tools.zip'
    # Pinned to a known-good cmdline-tools build; update if Google rotates it.
    $url = 'https://dl.google.com/android/repository/commandlinetools-win-11076708_latest.zip'
    Invoke-WebRequest -Uri $url -OutFile $zip -UseBasicParsing
    $extractTmp = Join-Path $env:TEMP "cmdline_extract_$(Get-Random)"
    Expand-Archive -Path $zip -DestinationPath $extractTmp -Force
    # The zip extracts to a top-level "cmdline-tools" dir; flatten into latest/
    $innerCmd = Join-Path $extractTmp 'cmdline-tools'
    New-Item -ItemType Directory -Force -Path $cmdlineToolsBin | Out-Null
    Get-ChildItem $innerCmd | Move-Item -Destination $cmdlineToolsBin -Force
    Remove-Item $extractTmp -Recurse -Force -ErrorAction SilentlyContinue
    Remove-Item $zip -Force -ErrorAction SilentlyContinue
    Write-Ok "cmdline-tools installed to $cmdlineToolsBin"
} else {
    Write-Ok "cmdline-tools already present"
}

# Accept licenses and install required packages
Write-Host "    accepting licenses + installing SDK packages (this downloads ~1 GB)..."
$env:JAVA_HOME = $javaHome
& $sdkmanager --sdk_root=$androidDir --licenses 2>&1 | Out-Null
& $sdkmanager --sdk_root=$androidDir "platform-tools" "platforms;android-36" "build-tools;36.0.0" 2>&1 | Out-Host

$platform36 = Join-Path $androidDir 'platforms\android-36'
$buildtools36 = Join-Path $androidDir 'build-tools\36.0.0'
if ((Test-Path $platform36) -and (Test-Path $buildtools36)) {
    Write-Ok "Android SDK 36 + build-tools 36.0.0 installed"
} else {
    throw "Android SDK packages missing after install. Check network and re-run."
}

# ---------------------------------------------------------------------------
# 3. bash (Git for Windows)
# ---------------------------------------------------------------------------
Write-Step "Checking bash (needed by build.sh)"
$bash = $null
foreach ($p in @(
    "$env:USERPROFILE\scoop\apps\git\current\bin\bash.exe",
    'C:\Program Files\Git\bin\bash.exe',
    'C:\Program Files\Git\usr\bin\bash.exe'
)) { if (Test-Path $p) { $bash = $p; break } }
if ($bash) {
    Write-Ok "bash found: $bash"
} else {
    Write-Warn2 "bash not found. Install Git for Windows: winget install Git.Git"
}

# ---------------------------------------------------------------------------
# 4. Environment variables (user scope, idempotent)
# ---------------------------------------------------------------------------
Write-Step "Setting user environment variables"
[Environment]::SetEnvironmentVariable('JAVA_HOME', $javaHome, 'User')
[Environment]::SetEnvironmentVariable('ANDROID_HOME', $androidDir, 'User')
[Environment]::SetEnvironmentVariable('ANDROID_SDK_ROOT', $androidDir, 'User')

$userPath = [Environment]::GetEnvironmentVariable('Path', 'User')
$prepend = @(
    (Join-Path $javaHome 'bin'),
    $cmdlineToolsBin,
    (Join-Path $androidDir 'platform-tools'),
    (Join-Path $androidDir 'build-tools\36.0.0')
) | Where-Object { Test-Path $_ }

# Remove any prior entries we added, then prepend fresh (dedup)
$parts = $userPath -split ';' | Where-Object { $_ -and ($prepend -notcontains $_) }
$newPath = (($prepend + $parts) -join ';')
[Environment]::SetEnvironmentVariable('Path', $newPath, 'User')
Write-Ok "JAVA_HOME, ANDROID_HOME, ANDROID_SDK_ROOT, PATH updated (User scope)"

# ---------------------------------------------------------------------------
# 5. Verify
# ---------------------------------------------------------------------------
Write-Step "Verification (open a NEW shell after this finishes)"
Write-Host "    java       : $(& (Join-Path $javaHome 'bin\java.exe') -version 2>&1 | Select-Object -First 1)"
Write-Host "    sdkmanager : $(Test-Path $sdkmanager)"
Write-Host "    platform-36: $(Test-Path $platform36)"
Write-Host "    build-36   : $(Test-Path $buildtools36)"
Write-Host "    bash       : $bash"
Write-Host ""
Write-Host "Done. Open a new terminal, then build a variant with:" -ForegroundColor Green
Write-Host "    bash mobile/build.sh mobile/variants/member-csb.json" -ForegroundColor Yellow
Write-Host "    bash mobile/build.sh mobile/variants/admin-csb.json" -ForegroundColor Yellow
Write-Host "    bash mobile/build.sh mobile/variants/admin-ffu.json"  -ForegroundColor Yellow