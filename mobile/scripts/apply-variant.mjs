#!/usr/bin/env node
/**
 * Applies a build variant to a Capacitor project.
 *
 * Usage: node mobile/scripts/apply-variant.mjs mobile/variants/<variant>.json
 *
 * Rewrites:
 *   - capacitor.config.json   (appId / appName / server.url + allowNavigation / webDir)
 *   - android/app/build.gradle (applicationId)
 *   - android/app/src/main/res/values/strings.xml
 *   - android/app/src/main/res/** (per-institution branding: splash + launcher icons)
 *   - android/app/google-services.json (disabled when the variant has no Firebase app)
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

if (variant.role === 'member') {
    config.server = {
        url: `https://${variant.host}${variant.startPath || '/login'}`,
        allowNavigation: [variant.host],
    };
} else {
    config.server = {
        allowNavigation: Array.isArray(variant.hosts) ? variant.hosts : [],
    };
}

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

/* 4. Per-institution branding (splash + launcher icons) ------------------ */
if (variant.brand) {
    const brandRes = path.join(root, 'mobile', 'branding', variant.brand, 'res');
    if (!fs.existsSync(brandRes)) {
        console.error(`[variant] Missing branding assets: ${brandRes}`);
        process.exit(1);
    }
    copyDir(brandRes, resDir);
    console.log(`[variant] Applied branding: ${variant.brand}`);

    // Optional branded fallback page assets (logo used by www/index.html)
    const brandWww = path.join(root, 'mobile', 'branding', variant.brand, 'www');
    if (fs.existsSync(brandWww)) {
        copyDir(brandWww, path.join(projectDir, 'www'));
    }
}

/* 5. google-services.json ------------------------------------------------ */
const gsPath = path.join(androidDir, 'app', 'google-services.json');
if (variant.googleServices === false && fs.existsSync(gsPath)) {
    const disabled = gsPath + '.disabled';
    if (fs.existsSync(disabled)) fs.rmSync(disabled, { force: true });
    fs.renameSync(gsPath, disabled);
    console.log('[variant] google-services.json disabled (no Firebase app for this package).');
}

/* 6. Keep the resolved variant next to the project for the build script -- */
writeJson(path.join(projectDir, '.variant.json'), variant);

console.log(
    `[variant] ${variant.name} -> appId=${variant.appId} | ${
        variant.role === 'member'
            ? `url=https://${variant.host}${variant.startPath || '/login'}`
            : 'admin institution picker'
    }`
);
