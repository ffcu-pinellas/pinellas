# Android Mobile Apps — Revival & Multi-Institution Analysis

**Scope:** the two Capacitor Android apps in this repo — the **member app** (`android/`) and the **admin app** (`FRONTFIELD FCU ADMIN APP/`) — and what it takes to bring them back to life **per institution** (FrontField FCU + Cleveland State Bank).
**Type:** Read-only analysis. **No files were changed by this report.**
**Date:** 2026-12-02

---

## 1. Executive Summary

There are **two separate Capacitor 8 projects** in the repo. Both are **remote-URL WebView shells** — the native app is basically a branded browser that loads a Laravel URL (`server.url`). The "app" therefore lives or dies by:

1. the **target URL** being correct and reachable,
2. that URL's host being allowed (`allowNavigation`),
3. the **institution** the URL points at,
4. the web app itself (session/cookie/login) working inside a WebView.

**Current verdict: both apps are effectively dead/FFU-only.**

| App | Project folder | `server.url` | Institution support |
|---|---|---|---|
| Member | `android/` | `https://frontfieldcu.pro/login` | ❌ FFU only — no CSB |
| Admin | `FRONTFIELD FCU ADMIN APP/` | root: `https://frontfieldcu.pro/admin/login`; **shipped config: `https://FrontFieldcu.com/admin/login`** | ❌ FFU only, and the shipped config targets a *different* domain |

Root causes (details in §4):
- **Wrong/stale target domain** in the shipped admin app (`FrontFieldcu.com` vs `frontfieldcu.pro`).
- **No CSB at all** — no CSB host in `server.url` or `allowNavigation`, no CSB icons/branding, no CSB build.
- **Identity chaos** — each app has **4 different package/app-ids** across `capacitor.config.json`, `build.gradle`, `strings.xml` and `MainActivity`.
- **Build toolchain mismatch** — Capacitor 8.1.0 requires `compileSdk 36` / `targetSdk 36` / **Java 21**, but the projects pin `35 / 34 / 17`, so a fresh rebuild is likely to fail.
- **Push notification server key missing on Render** — `fcm_config/fcm_service_account.json` is git-ignored and not in the deployment.
- **Admin app has no push/biometric JS** wired into its layout.

**Recommended fix:** parameterise the same source into **4 signed APKs** (member-FFU, member-CSB, admin-FFU, admin-CSB) via a small build script, unify the identity fields, bump the toolchain, and fix the web-side session prerequisites. Alternative: a **single universal app** with an institution picker (§5, Option B).

---

## 2. Inventory — What Exists Today (facts)

### 2.1 Member app (`android/`)

| Item | Current value | File |
|---|---|---|
| `appId` (Capacitor) | `com.ffcumobile.app` | `capacitor.config.json` |
| `applicationId` (Gradle) | **`com.pfcumobile.app`** | `android/app/build.gradle:13` |
| `namespace` | `com.pfcumobile.app` | `android/app/build.gradle:4` |
| `package_name` string | **`com.frontfieldcu.app`** | `android/app/src/main/res/values/strings.xml:5` |
| `custom_url_scheme` | `com.frontfieldcu.app` | `strings.xml:6` |
| `MainActivity` package | `com.pfcumobile.app` | `MainActivity.java:1` |
| `appName` | "FrontField Credit Union" | config + strings |
| **`server.url`** | **`https://frontfieldcu.pro/login`** | `capacitor.config.json` |
| `allowNavigation` | `frontfieldcu.pro` only | `capacitor.config.json` |
| `webDir` | `public` (the whole Laravel `public/` dir) | `capacitor.config.json` |
| Bundled web assets | **646 files / 79.7 MB** | `android/app/src/main/assets/public` |
| `google-services.json` package | `com.pfcumobile.app` ✔ matches Gradle | `android/app/google-services.json` |
| Firebase project | `FrontField-mobile-app-de602` | same |
| `compileSdk / targetSdk / minSdk` | `35 / 34 / 24` | `android/variables.gradle` |
| Java | `17` | `android/app/build.gradle:7-10` |
| AGP | `8.9.0` | `android/build.gradle:10` |
| APK present | `android/app/release/FrontField FCU user.apk` — **66.2 MB** (Mar 4 2026) | local artifact |

### 2.2 Admin app (`FRONTFIELD FCU ADMIN APP/`)

| Item | Current value | File |
|---|---|---|
| `appId` (root config) | **`com.ffcumobile.admin`** | `FRONTFIELD FCU ADMIN APP/capacitor.config.json` |
| `appId` (generated/shipped) | **`com.pfcumobile.admin`** | `.../android/app/src/main/assets/capacitor.config.json` |
| `applicationId` (Gradle) | `com.pfcumobile.admin` | `.../android/app/build.gradle:7` |
| `namespace` | `com.pfcumobile.admin` | `.../android/app/build.gradle:4` |
| `package_name` string | **`com.frontfieldcu.admin`** | `.../android/app/src/main/res/values/strings.xml:5` |
| `MainActivity` package | `com.pfcumobile.admin` | `.../MainActivity.java:1` |
| `appName` | "FrontField Admin" | config + strings |
| **`server.url` (root)** | `https://frontfieldcu.pro/admin/login` | root config |
| **`server.url` (shipped/generated)** | **`https://FrontFieldcu.com/admin/login`** ⚠️ | `.../android/app/src/main/assets/capacitor.config.json:6` |
| `allowNavigation` | root: `frontfieldcu.pro` · shipped: `FrontFieldcu.com` | both configs |
| `webDir` | `public` — **but `FRONTFIELD FCU ADMIN APP/public/` does not exist** | — |
| Bundled web assets | only `cordova.js` + `cordova_plugins.js` (≈0 MB) | `.../assets/public` |
| `google-services.json` package | `com.pfcumobile.admin` **and** `com.pfcumobile.app` | `.../android/app/google-services.json` |
| `compileSdk / targetSdk / minSdk` | `35 / 34 / 24` | `.../android/variables.gradle` |
| APK present | `.../app/release/FrontField FCU Admin.apk` — **4.8 MB** (Mar 7 2026) | local artifact |

### 2.3 Toolchain reality check

`node_modules/@capacitor/android/capacitor/build.gradle` (installed **8.1.0**) requires:

| Requirement | Capacitor 8.1.0 | Both projects |
|---|---|---|
| `compileSdk` | **36** | 35 ❌ |
| `targetSdk` | **36** | 34 ❌ |
| Java source/target | **21** | 17 ❌ |
| AGP | **8.13.0** | 8.9.0 ⚠️ |
| `androidx.activity` | 1.11.0 | 1.8.2 ⚠️ |
| `androidx.appcompat` | 1.7.1 | 1.6.1 ⚠️ |
| `androidx.core` | 1.17.0 | 1.12.0 ⚠️ |
| `androidx.webkit` | 1.14.0 | 1.10.0 ⚠️ |

> The old `variables.gradle` / Java-17 pins will almost certainly break a fresh `assembleRelease` (unresolved API-36 / Java-21 symbols). The existing APKs were built before the Capacitor 8 bump — a rebuild right now is unlikely to succeed without fixing this.

---

## 3. How the Apps Actually Work (so the fix is aimed correctly)

```
Launcher → MainActivity(BridgeActivity)
              └─ Capacitor WebView loads server.url (remote Laravel page)
                    ├─ signed-in site (session cookie) is the bank UI
                    └─ native bridge plugins (push, biometrics, splash, privacy)
```

Native features present:

| Feature | Member | Admin |
|---|---|---|
| Splash + app icon | ✅ | ✅ |
| Remote URL loading | ✅ | ✅ |
| Push notifications (FCM) | ✅ `assets/frontend/js/notifications.js` loaded by the member layout | ❌ **no `notifications.js` referenced in the admin layout** |
| Biometrics (`@capgo/capacitor-native-biometric`) | ✅ `assets/frontend/js/biometrics.js` | ❌ not loaded |
| Privacy screen | ✅ plugin present, disabled in config | ❌ |
| App shortcuts | ✅ dependency | ✅ dependency |
| Deep links / app links | ❌ no intent-filter | ❌ no intent-filter |

**Important consequence:** because `server.url` is set, the `webDir: "public"` bundle is *not* used for the UI. The 79.7 MB of bundled Laravel assets in the member app are dead weight (only a fallback). The member APK is 66 MB because of this.

---

## 4. Why the Apps Are "Dead" — Issue Register

Severity: 🔴 blocks the app · 🟠 breaks a major feature · 🟡 hardening / maintenance

### 🔴 M1 — No institution support (the core ask)
Both apps hard-code a single FFU host. There is:
- no CSB `server.url`,
- no CSB host in `allowNavigation`,
- no CSB app identity/icon/splash,
- no institution picker.

**Impact:** a CSB member who installs the member app lands on `frontfieldcu.pro`. The web `ResolveInstitution` middleware then tries to redirect them to the CSB portal (e.g. `clevelandstatebank.onrender.com`), but that host is **not** in `allowNavigation` → Capacitor blocks it or punts to an external browser. The CSB app is unusable.
**Fix:** per-institution builds (or universal picker) — §5/§6.

### 🔴 M2 — Admin app targets the wrong (stale) domain
- Root config: `https://frontfieldcu.pro/admin/login`
- **Shipped/generated config: `https://FrontFieldcu.com/admin/login`** (different TLD `.com`, capitalised host).

The generated `android/app/src/main/assets/capacitor.config.json` is git-ignored and was produced from an **older** config. The APK that was built (Mar 7) contains the stale `FrontFieldcu.com` value. If that domain is not yours/live → blank/error on launch.
**Fix:** regenerate (`npx cap copy android`) from the corrected root config **before** building; never build from a stale `assets/capacitor.config.json`.

### 🔴 M3 — Identity mismatch (4 values per app)
| Role | capacitor appId | Gradle applicationId | strings package_name | MainActivity package |
|---|---|---|---|---|
| Member | `com.ffcumobile.app` | `com.pfcumobile.app` | `com.frontfieldcu.app` | `com.pfcumobile.app` |
| Admin | `com.ffcumobile.admin` | `com.pfcumobile.admin` | `com.frontfieldcu.admin` | `com.pfcumobile.admin` |

**Impact:** deep links (`custom_url_scheme`), `@capacitor/app` `appId`, store identity, and any plugin that reads `appId` disagree with the actual installed package. Push currently works only because `google-services.json` matches the **Gradle** id, not the config id.
**Fix:** pick one canonical id per app and use it everywhere (config + Gradle + strings + MainActivity + google-services).

### 🔴 M4 — Build toolchain mismatch
Capacitor 8.1.0 vs `compileSdk 35` / `targetSdk 34` / Java 17 (§2.3). A clean build will fail.
**Fix:** set `variables.gradle` to `compileSdk 36`, `targetSdk 36`, `minSdk 24`, upgrade androidx pins and use **JDK 21** + AGP 8.13 — **or** downgrade `@capacitor/*` to the version that matches the current SDK (Capacitor 7 → SDK 35/Java 21 also needs JDK 21; Capacitor 6 → SDK 34/Java 17). Given the code already targets 8.1.0, upgrading the toolchain is the cleaner path.

### 🔴 M5 — Admin app has no `public/` webDir
`webDir: "public"` but `FRONTFIELD FCU ADMIN APP/public/` does not exist. `npx cap sync/copy` will warn/skip; the bundled assets are just stubs. It "works" only because `server.url` is remote.
**Fix:** create a minimal `public/index.html` fallback **or** point `webDir` at a small `www/` folder (recommended — avoids bundling the Laravel site into the APK).

### 🟠 M6 — Admin app has no push / biometrics
`resources/views/backend/layouts/app.blade.php` contains **no** `<script>` include for `notifications.js` or `biometrics.js`; the admin FCM routes (`admin/update-push-token`, `AdminController@updatePushToken`, and `AppController@updatePushToken`) exist and `NotifyTrait` sends to `admins.fcm_token`, but nothing ever registers a token from the admin app. Admin push therefore never fires.
**Fix:** include `notifications.js` (and optionally a biometrics module) in the admin layout, with an admin-side token endpoint that matches.

### 🟠 M7 — FCM service account JSON is not deployable
`NotifyTrait::sendFcmPush()` reads `base_path('fcm_config/fcm_service_account.json')` (`app/Traits/NotifyTrait.php:762`). The file **exists locally** but `fcm_config/` is in `.gitignore` → it is **not in the Render image** → every push fails with `FCM: Service Account JSON missing at base path`.
**Fix:** inject the service account JSON via a Render env var (base64) and write it at boot, or add it to a private secret mount; never commit it. Confirm `project_id` matches `FrontField-mobile-app-de602`.

### 🟠 M8 — Biometrics hard-wired to FFU
`assets/frontend/js/biometrics.js` stores/retrieves the native credential vault under `server: "frontfieldcu.pro"` (lines 41, 71, 94) and uses FFU copy strings. For CSB this collides with FFU (same key) and is mis-branded.
**Fix:** key by `window.location.host` (or the institution slug) and branch the copy strings by institution.

### 🟠 M9 — Stale generated assets + giant APK
- `webDir: "public"` copies the entire Laravel `public/` (**79.7 MB → 66 MB APK**) into the member app even though `server.url` overrides it.
- `android/app/src/main/assets/*` (`capacitor.config.json`, `public/`) are git-ignored generated artifacts — easy to ship stale.
**Fix:** use a tiny `www/` fallback dir as `webDir`; always run `npx cap copy android` (or `sync`) before building; add a CI check that the generated config matches the source.

### 🟠 M10 — No deep links / app links
`custom_url_scheme` is declared in `strings.xml` but **no `<intent-filter>`** with `VIEW`/`BROWSABLE` exists in either manifest → no deep linking, no OAuth/app-link return, no "open in app" from emails/SMS.
**Fix:** add `intent-filter` (custom scheme) + `assetlinks.json` on the web host for HTTPS App Links (one per institution domain).

### 🟠 M11 — Web-side session prerequisites (the app inherits these)
Because the app is a WebView of the site, the earlier web issues directly gate it:
- `SESSION_DOMAIN` / `SESSION_SECURE_COOKIE` must match the host the app loads (`.frontfieldcu.pro` cookie on a CSB host breaks login).
- The 2-step login + MFA (`/login-verify`) must render inside the WebView.
- reCAPTCHA may not render/submit in a bare WebView — allowlist the app or use the site's fallback.
- Session `file` driver + ephemeral Render disk can log users out on redeploy.
**Fix:** verify the whole login flow inside the app on a real device; use DB/redis session driver; ensure `APP_URL`/`SESSION_DOMAIN` are host-correct.

### 🟡 M12 — Security/hardening
- Member manifest: `android:usesCleartextTraffic="true"` (should be `false`; the site is HTTPS).
- No `network_security_config.xml`.
- `targetSdk 34` is below current Play Store requirements.
- No `versionCode`/`versionName` strategy (both `1`/`"1.0"`).
- Keystore/signing guidance only exists as a markdown note; no signing config in Gradle.

### 🟡 M13 — Two sibling projects, no shared build automation
Member (`android/`) and admin (`FRONTFIELD FCU ADMIN APP/`) are independent folders with duplicated `variables.gradle`, `build.gradle`, manifests. Multi-institution multiplies this to 4 targets. Needs a template/build script.

### 🟡 M14 — Admin `google-services.json` has both packages
`FRONTFIELD FCU ADMIN APP/android/app/google-services.json` contains clients for `com.pfcumobile.admin` **and** `com.pfcumobile.app`. Harmless but confusing; keep one app per file.

---

## 5. Recommended Strategy

### Option A — **Per-institution builds (recommended)**
Keep one codebase, emit **4 signed APKs**:

| # | APK | appId | appName | `server.url` | `allowNavigation` |
|---|---|---|---|---|---|
| 1 | Member · FFU | `com.pfcumobile.app` | FrontField Credit Union | `https://frontfieldcu.pro/login` (or `https://frontfieldcu.onrender.com/login`) | that host |
| 2 | Member · CSB | `com.csb.mobile` *(or `com.pfcumobile.csb`)* | Cleveland State Bank | `https://clevelandstatebank.onrender.com/login` (or `https://clevelandstatebank.frontfieldcu.pro/login`) | that host |
| 3 | Admin · FFU | `com.pfcumobile.admin` | FrontField Admin | `https://frontfieldcu.pro/admin/login` | that host |
| 4 | Admin · CSB | `com.csb.admin` | CSB Admin | `https://clevelandstatebank.onrender.com/admin/login` | that host |

**Pros:** simple, each store listing is clean, no runtime switching logic, allowNavigation narrow.
**Cons:** 4 apps to maintain/sign; Play Store multiple listings.
**Implementation:** a `mobile/build.sh` (or PowerShell) that rewrites `capacitor.config.json` (appId/appName/server.url/allowNavigation), `strings.xml`, `build.gradle` (`applicationId`/`namespace`) and runs `npx cap sync android && ./gradlew assembleRelease`, then restores the template.

### Option B — **Universal app with institution picker**
One member APK + one admin APK. Launch shows a small picker (FFU / CSB), stores the choice (`@capacitor/preferences`), then loads the chosen institution host. `allowNavigation` lists **all** institution hosts.
- Needs a neutral landing page (`www/index.html` local, so it works offline) that redirects to the chosen host, **or** a `?inst=` selector page on the web app.
- Pros: 2 APKs total; future institutions add a row.
- Cons: extra picker UX; all domains must be in `allowNavigation` (slightly wider trust); must remember the choice and handle "switch institution".

### Option C — Hybrid
Universal **member** app (picker) + **per-institution admin** apps (admins are few and each institution wants its own branded admin app).

> **My recommendation:** **Option A for the admin app** (branded, per institution) and **Option A or C for the member app** depending on how many future institutions you expect. If "other future additions" is real (as you said), **Option B/C** scales better.

---

## 6. Exact Configuration Matrix & Identity Unification

For each target, these 5 things must **all** agree (currently they don't):

1. `capacitor.config.json` → `appId`, `appName`, `server.url`, `allowNavigation`, `webDir`
2. `android/app/build.gradle` → `namespace`, `applicationId`, `versionCode`, `versionName`
3. `android/app/src/main/res/values/strings.xml` → `app_name`, `title_activity_main`, `package_name`, `custom_url_scheme`
4. `MainActivity.java` → `package …` (folder must match too)
5. `android/app/google-services.json` → `package_name` (and the Firebase console app registration)

**Target table to implement:**

| Target | appId = namespace = package_name = custom_url_scheme | google-services package | server.url |
|---|---|---|---|
| Member FFU | `com.pfcumobile.app` | `com.pfcumobile.app` | FFU host `/login` |
| Member CSB | `com.csb.mobile` | `com.csb.mobile` (new Firebase app) | CSB host `/login` |
| Admin FFU | `com.pfcumobile.admin` | `com.pfcumobile.admin` | FFU host `/admin/login` |
| Admin CSB | `com.csb.admin` | `com.csb.admin` (new Firebase app) | CSB host `/admin/login` |

**Hostnames to confirm with you (open in a browser):**
- `https://frontfieldcu.pro` — used by the current config; the `.env`/`SESSION_DOMAIN` also use it.
- `https://frontfieldcu.onrender.com` — the Render service.
- `https://clevelandstatebank.onrender.com` — confirmed live in your screenshots.
- `https://clevelandstatebank.frontfieldcu.pro` — what `Institution::baseUrl()` constructs when `APP_URL=https://frontfieldcu.pro`.

Use whichever pair is the canonical live one; put **only** that host in `allowNavigation`.

---

## 7. Step-by-Step Revival Plan

### Phase 0 — Verify the web target (30 min)
1. Open the FFU and CSB login pages in a desktop browser; note the canonical hosts.
2. Confirm the student/member login (2-step + MFA) completes and the session persists.
3. Confirm the CSB redirect from the FFU host lands on a host you will allow.

### Phase 1 — Fix the build toolchain
1. `android/variables.gradle` + `FRONTFIELD FCU ADMIN APP/android/variables.gradle`:
   - `compileSdkVersion = 36`, `targetSdkVersion = 36`, `minSdkVersion = 24`
   - androidx pins per Capacitor 8 defaults (activity 1.11.0, appcompat 1.7.1, core 1.17.0, fragment 1.8.9, webkit 1.14.0)
2. `build.gradle` (app): `JavaVersion.VERSION_21`; root AGP → `8.13.0`.
3. Install **JDK 21** and point Gradle at it (`org.gradle.java.home`).
4. `npx cap sync android` then `./gradlew :app:assembleDebug` to prove it compiles.

### Phase 2 — Unify identity (per target)
1. Choose the canonical ids (table §6).
2. Update `capacitor.config.json`, `build.gradle`, `strings.xml`, `MainActivity.java` package + folder.
3. Re-download/refresh `google-services.json` from Firebase for each package and replace the one in `android/app/`.
4. Set `versionCode`/`versionName` strategy (e.g. `1`/`1.0.0`, bump per release).

### Phase 3 — Per-institution config
1. Create a template `capacitor.config.template.json` with placeholders.
2. `mobile/build.ps1 -Role member -Institution ffu|csb` writes the config + strings, runs `npx cap sync android`, builds, and restores the template.
3. Set `webDir` to a tiny `www/` (with `index.html` fallback) instead of `public` to shrink the APK.
4. Fix the admin project's missing `public/` by the same `www/` change.

### Phase 4 — Native features
1. **Push:** add `notifications.js` (and a token POST) to the admin layout; ensure `fcm_config/fcm_service_account.json` is injected on the server.
2. **Biometrics:** replace hard-coded `"frontfieldcu.pro"` with `window.location.host`; brand copy per institution; optionally add to the admin layout.
3. **Deep links:** add `intent-filter` for `custom_url_scheme` + `assetlinks.json` on each institution host.
4. **Security:** `usesCleartextTraffic="false"`, `network_security_config.xml`, `allowBackup` review.

### Phase 5 — Sign & ship
1. Create/keep one keystore per app id (document passwords securely).
2. `./gradlew assembleRelease` (or Android Studio → Generate Signed Bundle/APK).
3. Install on a device; run the test matrix (§10).
4. Optionally publish to Play (internal testing track first).

---

## 8. Web-Side Prerequisites (must be fixed for the app to stay alive)

| Item | Why it matters in the app | Action |
|---|---|---|
| `SESSION_DOMAIN` / `SESSION_SECURE_COOKIE` | WebView cookies are host-scoped; wrong domain → login loop | Set per host; test CSB login inside app |
| `APP_URL` | Redirects/links inside the app | Must equal the loaded host |
| Session driver | `file` + ephemeral disk on Render logs users out on redeploy | Use DB/Redis session driver |
| 2-step login + MFA | Must render/submit in WebView | Test on device |
| reCAPTCHA | Often fails in a bare WebView | Allowlist or disable for the app user-agent |
| File upload (KYC, checks) | Needs camera/storage + `WebChromeClient` | Test on device |
| PDF/statement download | WebView `DownloadListener` needed | Test/handle |
| CSRF token | Must be present on the loaded page | Already handled by the site |
| Institution redirect | Must go to an allowed host | Keep all hosts in `allowNavigation` |

---

## 9. Push Notifications — Current State & Fix

**Client (member):** `assets/frontend/js/notifications.js` → `PushNotifications.register()` → on `registration` posts the token to `POST /user/update-push-token` (`routes/web.php:62` → `UserController@updatePushToken`). Works only when the script is loaded by the page (member layout does load it).

**Client (admin):** ❌ the admin layout has no `notifications.js` → no token → `admins.fcm_token` stays null → `NotifyTrait::notifyAdmin` never sends.

**Server:** `NotifyTrait::sendFcmPush()` (`app/Traits/NotifyTrait.php:753`) uses FCM **V1** with an OAuth token built from `fcm_config/fcm_service_account.json` (`:762`). That path is git-ignored → missing on Render → pushes fail.

**Fix checklist:**
- [ ] Add `notifications.js` (admin variant posting to `admin/update-push-token`) to the admin layout.
- [ ] Deploy the Firebase service-account JSON via a Render secret/env (base64 → write to `fcm_config/` at boot), project `FrontField-mobile-app-de602`.
- [ ] Register a Firebase Android app for every new package id (CSB member/admin) and download fresh `google-services.json`.
- [ ] Verify device token appears in `users.fcm_token` / `admins.fcm_token` after app login.
- [ ] Send a test from the admin panel and confirm delivery.

---

## 10. Test Matrix (per target)

| # | Check | Expected |
|---|---|---|
| 1 | Fresh install → launch | Splash → correct institution login page (no blank screen) |
| 2 | Login (member/admin) | Session persists; no redirect loop |
| 3 | CSB member on CSB APK | Lands on CSB, stays in WebView (no external browser) |
| 4 | FFU member on FFU APK | Lands on FFU |
| 5 | Institution isolation | A CSB app cannot open FFU-only screens (and vice-versa) |
| 6 | Push permission → login | FCM token stored in DB |
| 7 | Admin push | Triggering an admin notification delivers a system push |
| 8 | Biometrics enroll → re-login | OS prompt → auto-fills credentials |
| 9 | App resume | No white screen (MainActivity already forces redraw) |
| 10 | File upload / PDF | Works or gracefully degrades |
| 11 | Back button / deep link | Handled |
| 12 | Logout | Session cleared; no stale cookie |

---

## 11. File-by-File Change Checklist

| File | Change |
|---|---|
| `capacitor.config.json` | per-institution appId/appName/server.url/allowNavigation; `webDir` → `www` |
| `FRONTFIELD FCU ADMIN APP/capacitor.config.json` | same |
| `android/app/build.gradle` | namespace/applicationId/version + Java 21 |
| `android/variables.gradle` | SDK 36/36/24 + androidx 1.11/1.7.1/1.17/1.8.9/1.14 |
| `android/build.gradle` | AGP 8.13 |
| `android/app/src/main/res/values/strings.xml` | package_name/custom_url_scheme = canonical id |
| `.../java/com/pfcumobile/app/MainActivity.java` (+ folder) | package = canonical id |
| `android/app/google-services.json` | package_name = canonical id (per Firebase app) |
| `.../FRONTFIELD FCU ADMIN APP/android/**` | same set for admin |
| `android/app/src/main/AndroidManifest.xml` | deep-link intent-filter; cleartext off; optional network_security_config |
| `.../admin AndroidManifest.xml` | same |
| `assets/frontend/js/biometrics.js` | `server` = `window.location.host`; institution-aware copy |
| `assets/frontend/js/notifications.js` | admin variant / shared with admin token route |
| `resources/views/backend/layouts/app.blade.php` | include `notifications.js` (admin push) |
| `app/Traits/NotifyTrait.php` | read service account from env-injected path (deploy-safe) |
| new `www/index.html` (both projects) | lightweight fallback instead of bundling `public/` |
| new `mobile/build.ps1` | templating + copy + build + sign per target |
| `SIGNED_APK_BUILD_GUIDE.md` | update package ids, keystore, per-institution steps |

---

## 12. Open Questions / Risks

1. **Which host is canonical?** `frontfieldcu.pro` vs `frontfieldcu.onrender.com` vs `clevelandstatebank.onrender.com` vs `*.frontfieldcu.pro` — confirm in a browser; this decides `server.url`/`allowNavigation` for all 4 builds.
2. **App ids / Firebase** — CSB needs new Firebase Android apps (new `google-services.json`); the admin google-services currently contains two clients.
3. **Keystore** — do you have the original signing keystore(s)? Without them you cannot push updates to already-installed APKs / Play listings.
4. **Play Store** — do these apps live on Play? (package ids + signing must match what's already published).
5. **JDK 21 / Android SDK 36** availability on your build machine.
6. **`targetSdk 34`** may be rejected by Play for new/updated apps — plan for 36.
7. **The web app itself** must be stable in a WebView (login/session/MFA) before the apps are "back".

---

## 13. Bottom Line

The mobile layer is **not broken code** — it is a **misconfigured WebView wrapper**. To bring it back:

1. **Fix the toolchain** (Capacitor 8 ↔ SDK 36/Java 21) so it builds again.
2. **Unify the package identity** (4 values → 1).
3. **Point each build at the correct institution host** and allow only that host.
4. **Ship 4 APKs** (member/admin × FFU/CSB) — or 2 universal apps with a picker.
5. **Fix the web prerequisites** (session cookies, login/MFA, uploads) and **push** (admin script + FCM service account on the server).

Everything above is configuration + a small build script — no rewrite of the banking UI is needed, because the apps render the existing website.
