# Mobile Apps (Android)

This folder defines the **build variants** for the Android apps and the scripts used to
produce them. The web app is the same Laravel site; the Android apps are Capacitor
WebView shells that load one institution's host (or, for admins, an institution picker).

## Apps produced

| Variant file | App | appId | Loads | Output APK |
|---|---|---|---|---|
| `mobile/variants/member-ffu.json` | Member · FrontField CU | `com.pfcumobile.app` | `https://frontfieldcu.onrender.com/login` | `FrontField-Member-FFU.apk` |
| `mobile/variants/member-csb.json` | Member · Cleveland State Bank | `com.pfcumobile.csb` | `https://clevelandstatebank.onrender.com/login` | `ClevelandStateBank-Member-CSB.apk` |
| `mobile/variants/admin-universal.json` | Admin (both institutions) | `com.pfcumobile.admin` | institution picker → chosen host `/admin/login` | `FrontField-Admin-Universal.apk` |

- **Member apps are separate per institution** (no cross-institution routing, no shared
  session/cookies, minimal risk of an FFU member landing on CSB or vice-versa).
- **The admin app is universal**: it opens a picker (bundled `www/index.html` in the admin
  project), lets the admin choose FFCU or CSB, and loads that institution's admin portal.
  Authorization is enforced server-side by `EnforceAdminInstitutionAccess` + the existing
  institution scoping, so an officer can only open/act on institutions assigned to them.

## How the APKs are built

The build runs in **GitHub Actions** (`.github/workflows/android-build.yml`) on every push
that touches the mobile files (or manually via *Actions → Build Android APKs → Run workflow*).

It installs JDK 21 + Android SDK 36, installs node deps, applies each variant, runs
`npx cap sync android`, `./gradlew assembleDebug`, and uploads the APKs as the
**`android-apks`** artifact.

### Build locally

Prerequisites: Node 18+, **JDK 21**, Android SDK **platform 36** + `build-tools;36.0.0`.

```bash
npm install
( cd "FRONTFIELD FCU ADMIN APP" && npm install )

bash mobile/build.sh mobile/variants/member-ffu.json
bash mobile/build.sh mobile/variants/member-csb.json
bash mobile/build.sh mobile/variants/admin-universal.json
```

APKs land in `dist/`.

### What `apply-variant.mjs` rewrites

For the selected variant it updates:

- `capacitor.config.json` — `appId`, `appName`, `webDir`, `server.url` / `server.allowNavigation`
- `android/app/build.gradle` — `applicationId`
- `android/app/src/main/res/values/strings.xml` — `app_name`, `package_name`, `custom_url_scheme`
- `android/app/google-services.json` — disabled for variants without a Firebase app (CSB member)

> The Java `namespace` stays fixed per project; the manifest uses an absolute
> `android:name="com.pfcumobile.app.MainActivity"` so the `applicationId` can change freely.

## Signing

The CI builds **debug-signed** APKs (`app-debug.apk`) — installable on any device, but not
suitable for Play Store submission. For release signing, add a keystore and build
`assembleRelease` with a `signingConfig`.

If a device already has an older build of the same app installed with a different signing
key, uninstall it first (Android refuses to replace an app signed with another key).

## Push notifications

- Member FFU and Admin use the Firebase project `FrontField-mobile-app-de602`
  (`google-services.json` packages `com.pfcumobile.app` / `com.pfcumobile.admin`).
- **Member CSB has no Firebase Android app yet**, so its `google-services.json` is disabled
  and push is off for that build. To enable it: create an Android app for
  `com.pfcumobile.csb` in Firebase, download `google-services.json` to
  `android/app/`, and set `"googleServices": true` in `mobile/variants/member-csb.json`.
- Server-side push needs `fcm_config/fcm_service_account.json` on the deployed host (it is
  git-ignored — inject it as a Render secret/env and write it at boot).

## Notes

- The admin universal app uses local `www/` + `server.allowNavigation`; the native
  Capacitor bridge is not injected into the remote admin pages (fine — the admin portal
  does not use native plugins today).
- The member apps use `server.url` (remote mode), so the Capacitor bridge **is** injected
  into the loaded site (biometrics/push available).
- `webDir` is `www` for both projects to avoid bundling the whole Laravel `public/` dir into
  the APK.
