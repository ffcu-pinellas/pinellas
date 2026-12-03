# Mobile Apps (Android)

This folder defines the **build variants** for the Android apps and the scripts used to
produce them. The web app is the same Laravel site; the Android apps are Capacitor 8
WebView shells configured per institution and role.

## Apps produced (5 APKs)

| Variant file | App | appId | Mode & URL | Output APK |
|---|---|---|---|---|
| `mobile/variants/member-ffu.json` | Member · FrontField CU | `com.pfcumobile.app` | Remote → `https://frontfieldcu.onrender.com/login` | `FrontField-Member-FFU.apk` |
| `mobile/variants/member-csb.json` | Member · Cleveland State Bank | `com.pfcumobile.csb` | Remote → `https://clevelandstatebank.onrender.com/login` | `ClevelandStateBank-Member-CSB.apk` |
| `mobile/variants/admin-universal.json` | Admin · Universal Switcher | `com.pfcumobile.admin` | Local picker (`www/index.html`) → chosen host `/admin/login` | `FrontField-Admin-Universal.apk` |
| `mobile/variants/admin-ffu.json` | Admin · FrontField CU (Remote) | `com.pfcumobile.admin.ffu` | Remote → `https://frontfieldcu.onrender.com/admin/login` | `FrontField-Admin-FFU.apk` |
| `mobile/variants/admin-csb.json` | Admin · Cleveland State Bank (Remote) | `com.pfcumobile.admin.csb` | Remote → `https://clevelandstatebank.onrender.com/admin/login` | `ClevelandStateBank-Admin-CSB.apk` |

- **Member apps** are separate per institution (isolated cookies, storage, branding, icon, splash).
- **Admin Universal** gives multi-institution executives/super-admins one workspace switcher.
- **Admin FFU / CSB Remote** inject the native Capacitor JS bridge directly on the live admin origin (`window.Capacitor` active on `/admin/*`).
  Authorization across all admin apps is strictly enforced server-side by `EnforceAdminInstitutionAccess`.

## How the APKs are built

GitHub Actions (`.github/workflows/android-build.yml`) builds all 5 APKs automatically on push
to mobile files (or manually via *Actions → Build Android APKs → Run workflow*) and runs an
emulator smoke test checking all 5 APKs for startup stability.

### Build locally

Prerequisites: Node 18+, **JDK 21**, Android SDK **platform 36** + `build-tools;36.0.0`.

```bash
npm install
( cd "FRONTFIELD FCU ADMIN APP" && npm install )

bash mobile/build.sh mobile/variants/member-ffu.json
bash mobile/build.sh mobile/variants/member-csb.json
bash mobile/build.sh mobile/variants/admin-universal.json
bash mobile/build.sh mobile/variants/admin-ffu.json
bash mobile/build.sh mobile/variants/admin-csb.json
```

If updating brand assets on Windows:

```powershell
powershell -ExecutionPolicy Bypass -File mobile/scripts/generate-brand-assets.ps1
```

## Push notifications

- `com.pfcumobile.app` (Member FFU) and `com.pfcumobile.admin` (Admin Universal) have Firebase client
  entries in `google-services.json`.
- `com.pfcumobile.csb`, `com.pfcumobile.admin.ffu`, and `com.pfcumobile.admin.csb` automatically
  disable `google-services.json` when no matching Firebase client exists in `google-services.json`,
  and `MainActivity` exposes `NativeShell.isPushReady()` so `FirebaseMessaging` is never invoked
  without initialization (preventing startup/navigation crashes).
- To enable push for CSB or remote Admin variants, add their `package_name` in Firebase Console
  (`FrontField-mobile-app-de602`), update `google-services.json`, and set `"googleServices": true`
  in the variant JSON.
