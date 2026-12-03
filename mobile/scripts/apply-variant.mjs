#!/usr/bin/env node
/**
 * Applies a build variant to a Capacitor project.
 *
 * Usage: node mobile/scripts/apply-variant.mjs mobile/variants/<variant>.json
 *
 * Rewrites:
 *   - capacitor.config.json        (appId / appName / server.url / allowNavigation / SplashScreen)
 *   - android/app/build.gradle     (applicationId)
 *   - android/app/src/main/res/values/strings.xml
 *   - android/app/src/main/res/**  (per-institution branding: splash, colors, adaptive icons)
 *   - www/index.html               (admin picker for universal admin, or branded offline fallback)
 *   - android/app/google-services.json (active only when variant matches a Firebase client)
 */
import fs from 'node:fs';
import path from 'node:path';

const variantPath = process.argv[2];
if (!variantPath) {
    console.error('usage: node mobile/scripts/apply-variant.mjs <variant.json>');
    process.exit(1);
}

const root = process.cwd();
const variant = JSON.parse(fs.readFileSync(path.resolve(variantPath), 'utf8'));

const projectDir = path.resolve(root, variant.projectDir || '.');
const androidDir = path.join(projectDir, 'android');
const resDir = path.join(androidDir, 'app', 'src', 'main', 'res');
const wwwDir = path.join(projectDir, 'www');

const readJson = (p) => JSON.parse(fs.readFileSync(p, 'utf8'));
const writeJson = (p, v) => fs.writeFileSync(p, JSON.stringify(v, null, 2) + '\n');
const mustExist = (p) => {
    if (!fs.existsSync(p)) {
        console.error(`[variant] Missing file: ${p}`);
        process.exit(1);
    }
};

function copyDir(src, dest) {
    if (!fs.existsSync(src)) return;
    fs.mkdirSync(dest, { recursive: true });
    for (const entry of fs.readdirSync(src, { withFileTypes: true })) {
        const s = path.join(src, entry.name);
        const d = path.join(dest, entry.name);
        if (entry.isDirectory()) copyDir(s, d);
        else fs.copyFileSync(s, d);
    }
}

/* 1. Capacitor config ---------------------------------------------------- */
const configPath = path.join(projectDir, 'capacitor.config.json');
mustExist(configPath);
const config = readJson(configPath);

config.appId = variant.appId;
config.appName = variant.appName;
config.webDir = 'www';

const isRemote = variant.role === 'member' || variant.role === 'admin-remote';
if (isRemote) {
    const defaultStart = variant.role === 'admin-remote' ? '/admin/login' : '/login';
    config.server = {
        url: `https://${variant.host}${variant.startPath || defaultStart}`,
        allowNavigation: [variant.host],
    };
} else {
    config.server = {
        allowNavigation: Array.isArray(variant.hosts) ? variant.hosts : [],
    };
}

const theme = variant.theme || {};
config.plugins = config.plugins || {};
config.plugins.SplashScreen = {
    launchShowDuration: 450,
    launchAutoHide: true,
    backgroundColor: theme.splashBg || '#00549b',
    androidSplashResourceName: 'splash',
    androidScaleType: 'CENTER_CROP',
    showSpinner: true,
    androidSpinnerStyle: 'small',
    spinnerColor: theme.spinnerColor || '#ffffff',
    splashFullScreen: false,
    splashImmersive: false,
    layoutName: 'launch_screen',
    splashFadeOutDuration: 250,
};

writeJson(configPath, config);

/* 2. Gradle applicationId ------------------------------------------------ */
const gradlePath = path.join(androidDir, 'app', 'build.gradle');
mustExist(gradlePath);
let gradle = fs.readFileSync(gradlePath, 'utf8');
if (!/applicationId\s+"[^"]+"/.test(gradle)) {
    console.error('[variant] Could not find applicationId in build.gradle');
    process.exit(1);
}
gradle = gradle.replace(/applicationId\s+"[^"]+"/, `applicationId "${variant.appId}"`);
fs.writeFileSync(gradlePath, gradle);

/* 3. strings.xml --------------------------------------------------------- */
const stringsPath = path.join(resDir, 'values', 'strings.xml');
mustExist(stringsPath);
let strings = fs.readFileSync(stringsPath, 'utf8');
const setString = (name, value) => {
    const re = new RegExp(`<string name="${name}">[^<]*</string>`);
    if (re.test(strings)) {
        strings = strings.replace(re, `<string name="${name}">${value}</string>`);
    } else {
        strings = strings.replace('</resources>', `    <string name="${name}">${value}</string>\n</resources>`);
    }
};
setString('app_name', variant.appName);
setString('title_activity_main', variant.appName);
setString('package_name', variant.appId);
setString('custom_url_scheme', variant.appId);
fs.writeFileSync(stringsPath, strings);

/* 4. Per-institution branding (splash, colors, launcher icons) ----------- */
if (variant.brand) {
    const brandRes = path.join(root, 'mobile', 'branding', variant.brand, 'res');
    if (!fs.existsSync(brandRes)) {
        console.error(`[variant] Missing branding assets: ${brandRes}`);
        process.exit(1);
    }
    copyDir(brandRes, resDir);
    const duplicateBg = path.join(resDir, 'values', 'ic_launcher_background.xml');
    if (fs.existsSync(duplicateBg)) {
        fs.rmSync(duplicateBg, { force: true });
    }
    console.log(`[variant] Applied branding: ${variant.brand}`);

    const brandWww = path.join(root, 'mobile', 'branding', variant.brand, 'www');
    if (fs.existsSync(brandWww)) {
        copyDir(brandWww, wwwDir);
    }
}

/* 5. www/index.html (picker vs branded offline fallback) ----------------- */
fs.mkdirSync(wwwDir, { recursive: true });
if (variant.role === 'admin') {
    const pickerTpl = path.join(root, 'mobile', 'templates', 'admin-picker.html');
    if (fs.existsSync(pickerTpl)) {
        fs.copyFileSync(pickerTpl, path.join(wwwDir, 'index.html'));
    }
} else {
    const offlineTpl = path.join(root, 'mobile', 'templates', 'offline.html');
    if (fs.existsSync(offlineTpl)) {
        let html = fs.readFileSync(offlineTpl, 'utf8');
        html = html
            .replaceAll('{{PRIMARY}}', theme.primary || '#00549b')
            .replaceAll('{{PRIMARY_DARK}}', theme.primaryDark || '#003a6b')
            .replaceAll('{{ACCENT}}', theme.accent || '#00a878')
            .replaceAll('{{ORG_NAME}}', theme.orgName || variant.appName)
            .replaceAll('{{TAGLINE}}', theme.tagline || 'Secure Mobile Banking');
        fs.writeFileSync(path.join(wwwDir, 'index.html'), html);
    }
}

/* 6. google-services.json (restore or disable safely) -------------------- */
const gsPath = path.join(androidDir, 'app', 'google-services.json');
const gsDisabled = gsPath + '.disabled';

// Restore disabled file first so sequential builds in the same dir don't lose it.
if (!fs.existsSync(gsPath) && fs.existsSync(gsDisabled)) {
    fs.renameSync(gsDisabled, gsPath);
}

let hasMatchingClient = false;
if (variant.googleServices !== false && fs.existsSync(gsPath)) {
    try {
        const gs = readJson(gsPath);
        const clients = Array.isArray(gs.client) ? gs.client : [];
        hasMatchingClient = clients.some(
            (c) => c?.client_info?.android_client_info?.package_name === variant.appId
        );
    } catch {
        hasMatchingClient = false;
    }
}

if (!hasMatchingClient && fs.existsSync(gsPath)) {
    if (fs.existsSync(gsDisabled)) fs.rmSync(gsDisabled, { force: true });
    fs.renameSync(gsPath, gsDisabled);
    console.log(`[variant] google-services.json disabled (no Firebase client for ${variant.appId}).`);
}

/* 7. Keep the resolved variant next to the project for build logs -------- */
writeJson(path.join(projectDir, '.variant.json'), variant);

console.log(
    `[variant] ${variant.name} -> appId=${variant.appId} | ${
        isRemote
            ? `url=${config.server.url}`
            : 'universal admin institution picker'
    }`
);
