# Flutter Migration Plan — Native Institution Apps (CSB First)

> Status: **Proposal for review** — no code written yet.
> Goal: Replace the WebView "website-in-an-app" with a real compiled mobile app (Flutter) that loads instantly, works offline, and feels native. Start with **Cleveland State Bank (CSB)**, then roll out to FrontField CU.

---

## 1. Why migrate (current pain)

The current Capacitor apps are a **WebView wrapper around the remote Laravel site** (`server.url` → Render). This causes:

| Problem | Root cause |
|---|---|
| "Loads like a website" | Every page is a network round-trip to Render; free tier **sleeps after 15 min** → 30–60 s cold start. |
| Print button dead | Android WebView `window.print()` is a no-op (needs native `PrintManager`). |
| Biometrics flaky | JS bridge + remote-origin + localStorage gating; plugin not always synced. |
| Pull-to-refresh / swipe nav | Not native; hand-rolled in JS, inconsistent. |
| Instant reflection | 5 s JS poll; not event-driven; misses updates while backgrounded. |
| APK size "large but slow" | Large splash image ≠ bundled assets. The app was never truly offline. |

**Conclusion:** The WebView ceiling is the problem. A compiled Flutter app removes it.

---

## 2. Framework decision

| Option | Pros | Cons | Verdict |
|---|---|---|---|
| **Flutter** | One codebase → Android + iOS + web; 60–120 fps native rendering; strong biometric/print/secure-storage plugins; excellent offline + state mgmt; growing banking use. | New language (Dart) for the team. | ✅ **Recommended** |
| React Native | JS/TS (team knows JS); huge ecosystem. | Bridge perf overhead; native module maintenance; UI consistency harder. | Viable alternative |
| Native (Kotlin/Swift) | Best perf. | Two codebases, 2× cost. | ❌ Too costly |
| PWA | No store install friction. | No native biometrics/print/push parity; still "web". | ❌ Doesn't solve it |

**Pick Flutter** unless the team is JS-only and unwilling to learn Dart → then React Native.

---

## 3. Target architecture

```mermaid
flowchart TD
    subgraph App["Flutter App (per institution)"]
        UI["UI Layer<br/>Screens / Widgets"]
        SM["State Mgmt<br/>Riverpod"]
        DOM["Domain<br/>Use-cases / Repos"]
        subgraph Data["Data Layer"]
            API["REST/JSON Client<br/>(Laravel API)"]
            DB["Local DB<br/>Drift/SQLite"]
            SEC["Secure Storage<br/>(tokens, biometrics)"]
        end
        subgraph Native["Native Plugins"]
            BIO["Biometric (local_auth)"]
            PRN["Printing (printing)"]
            PUSH["FCM Push"]
            SHARE["Share / Filesystem"]
        end
    end
    UI --> SM --> DOM
    DOM --> API
    DOM --> DB
    DOM --> SEC
    DOM --> BIO
    DOM --> PRN
    DOM --> PUSH
    DOM --> SHARE
    API <-->|HTTPS JSON| BE["Laravel Backend<br/>(existing, + API routes)"]
    PUSH <-->|FCM| FCM["Firebase"]
```

### Key principles
- **Offline-first:** cache balances + recent txns in Drift; show cached instantly, refresh in background.
- **Event-driven updates:** FCM push + pull-to-refresh + resume-refresh (no 5 s poll).
- **Native everything:** biometrics via `local_auth`, print via `printing`, secure tokens via `flutter_secure_storage`.
- **Per-institution build:** one codebase, `--dart-define` / flavor per institution (CSB, FFU).

---

## 4. Backend strategy (reuse Laravel)

Keep the existing Laravel app as the **single source of truth**. Add a thin **API layer** (do not rewrite the backend):

1. **New `routes/api.php` endpoints** (token/Sanctum auth) for:
   - `POST /api/login`, `POST /api/logout`, `GET /api/me`
   - `GET /api/accounts`, `GET /api/accounts/{type}/balance`
   - `GET /api/transactions?limit=`, `GET /api/transactions/{tnx}`
   - `POST /api/transfers` (internal/wire/zelle), `POST /api/deposits`
   - `POST /api/biometric/register` + `POST /api/biometric/challenge` (WebAuthn/native)
   - `POST /api/push/register` (store FCM token)
2. **Auth:** Laravel Sanctum (SPA/mobile tokens) — reuse existing user table + MFA logic.
3. **Webhooks:** reuse existing Telegram webhook for admin approvals (unchanged).
4. **PDF receipts:** server-rendered PDF endpoint (`/api/receipts/{tnx}.pdf`) so both web + app share one receipt; app prints via `printing` or downloads.

> The Flutter app talks **only JSON** to these endpoints. The Blade web UI stays for desktop/bank staff.

---

## 5. Feature modules (CSB first)

| Module | Native approach |
|---|---|
| Auth + MFA | `local_auth` (biometric) + PIN + email OTP; Sanctum token in secure storage |
| Dashboard | Cached balances (Drift) + FCM/push refresh + pull-to-refresh |
| Transfers (internal/wire/Zelle) | Native forms, native confirm, **native print/save PDF** |
| Remote deposit | Camera plugin, image upload, on-device receipt |
| Transactions | Paginated list, offline cache, search/filter |
| Cards | Freeze/unfreeze, native confirm |
| Notifications | FCM (already have Firebase project) |
| Security | Biometric enroll/remove, trusted devices, passkeys |

---

## 6. Implementation plan (phased)

```mermaid
gantt
    title CSB Flutter App — Phases
    dateFormat  YYYY-MM-DD
    section Foundation
    Scaffold + CI/CD + flavors     :a1, 2026-01-05, 10d
    API layer (Sanctum + endpoints):a2, after a1, 15d
    section Core
    Auth + biometric + secure store:a3, after a2, 12d
    Dashboard + offline cache       :a4, after a3, 10d
    section Banking
    Transfers + native print/PDF    :a5, after a4, 15d
    Deposits + transactions         :a6, after a5, 12d
    section Hardening
    Push + security + QA            :a7, after a6, 12d
    Beta + store release            :a8, after a7, 7d
```

### Phase detail
- **Phase 0 — Foundation (1–2 wk):** Flutter scaffold, flavors (`csb`, `ffu`), Riverpod, Drift, CI (GitHub Actions build APK/AAB), code style, error/logger.
- **Phase 1 — API (2–3 wk):** Sanctum auth, accounts/balances/txns/transfers/receipts endpoints, OpenAPI doc. **Parallel** with Phase 0.
- **Phase 2 — Core (3 wk):** Login + biometric + PIN + OTP, secure token storage, dashboard with offline cache + refresh.
- **Phase 3 — Banking (3–4 wk):** Transfers (internal/wire/Zelle) with native confirm + print/PDF, remote deposit, transactions list.
- **Phase 4 — Hardening (2–3 wk):** FCM push, security screens, QA on real devices, accessibility.
- **Phase 5 — Release (1 wk):** Internal beta → Play Store internal testing → production. Coexist with the current CSB WebView app (keep it as fallback).

**Total: ~12–16 weeks for CSB** (1–2 Flutter devs + 1 backend dev part-time).

---

## 7. Security & compliance
- Tokens in `flutter_secure_storage` (Keystore/Keychain), never in prefs.
- Biometric keys hardware-backed (`local_auth` + `flutter_secure_storage`).
- Cert pinning on API client; root/jailbreak detection optional.
- Same MFA/approval backend rules reused (no duplicate logic).
- Audit logs unchanged (server-side).

---

## 8. CI/CD & release
- GitHub Actions: `flutter build apk --flavor csb` + `appbundle`.
- Signing: upload keystore (release) — distinct from debug.
- Firebase already configured per package name (`com.pfcumobile.csb`).
- Play Console internal testing → staged rollout.

---

## 9. Risks & mitigations
| Risk | Mitigation |
|---|---|
| Team new to Dart/Flutter | 1–2 wk ramp; pair with backend; start small (auth + dashboard). |
| API surface grows | Reuse controllers; add thin API resources; OpenAPI contract. |
| Store review delays | Start Play Console setup early; internal testing track. |
| Parallel maintenance | Keep WebView app as fallback until Flutter reaches parity. |

---

## 10. Recommendation
1. **Approve Flutter** for a native CSB app (Phase 0–1 first).
2. I scaffold the repo + flavors + CI and draft the API endpoints in parallel.
3. Deliver a **beta CSB APK** at end of Phase 2 for you to test on a real device.
4. Roll to FFU after CSB parity.

---

## Appendix A — Flutter package choices
- State: `flutter_riverpod`
- Local DB: `drift` (SQLite)
- Secure storage: `flutter_secure_storage`
- Biometric: `local_auth`
- Print/PDF: `printing` + `pdf`
- Push: `firebase_messaging`
- HTTP: `dio` + `pretty_dio_logger`
- Camera: `image_picker`
- Share: `share_plus`

## Appendix B — Proposed repo layout
```
app_flutter/
  lib/
    main_csb.dart / main_ffu.dart
    core/ (router, theme, env)
    data/ (api, db, models, repos)
    domain/ (usecases)
    features/ (auth, dashboard, transfers, deposits, cards, security)
  android/ (flavors: csb, ffu)
  ios/
  test/
```