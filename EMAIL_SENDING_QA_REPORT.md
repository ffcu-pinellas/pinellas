# FrontField FCU — Codebase QA & Email-Sending Root-Cause Report

**Scope:** Full-repo review as an organizational QA engineer, with a focused root-cause analysis of the Brevo email-sending issue on Render free tier.
**Result:** No code or configuration files were modified. This is analysis only.
**Date:** 2026-11-30 (America/Los_Angeles)

---

## 1. Executive Summary

The project is a **Laravel 10 fintech/credit-union web application** ("FrontField Federal Credit Union"), with a multi-institution white-label setup (e.g. "Cleveland State Bank") and an Android/Capacitor wrapper. It manages banking features: accounts, transfers (ACH/wire/Zelle), deposits, loans, KYC, cards, tickets, and heavy notification/Telegram integration.

Email delivery is broken by **multiple independent, compounding defects** — not by a single missing setting. The two most important are:

1. **`app/Services/BrevoMailService.php` is a fatally corrupt PHP file** (a hard parse error). Every call to the Brevo service throws a `ParseError` that is silently swallowed and logged. **The Brevo REST API path never actually sends anything.**
2. **`app/Services/ResendMailService.php` is in "sandbox" mode and silently re-routes every real member email to a hardcoded third-party test inbox** (`dana.driver36@yahoo.com`), then reports success. So even when the app "succeeds," the actual member never receives the email.

These, combined with a **blocked SMTP fallback** (Brevo SMTP on port 587/465 — exactly what Render free tier blocks) and **missing Brevo SMTP credentials in `render.yaml`**, fully explain "I still don't receive emails, even the ordinary user email code to log in."

---

## 2. Project Overview & Architecture

### 2.1 Tech stack
- **Backend:** PHP 8.1+ / Laravel 10 (`composer.json`), MySQL, Apache (Docker `php:8.2-apache`).
- **Frontend:** Blade + bundled JS/CSS (`public/assets`, `resources/views`), plus an Android wrapper (`android/`).
- **Queue:** `QUEUE_CONNECTION=sync` (all jobs, including mail, run inline in the web request).
- **Email providers wired in code:** Resend (REST), Brevo (REST), and Laravel SMTP (fallback).
- **Other integrations:** Pusher, Twilio, Telegram Bot, Google 2FA, DomPDF, Scout/Meilisearch, Spatie Permission, maatwebsite/excel.

### 2.2 Key directories (source, not build artifacts)
| Path | Purpose |
|---|---|
| `app/Services/` | Business services incl. `BrevoMailService`, `ResendMailService`, transfers, disputes |
| `app/Traits/NotifyTrait.php` | Central notification dispatcher (`mailNotify`, `pushNotify`, `smsNotify`) |
| `app/Mail/` | Laravel mailables (`MailSend`, `WelcomeMemberMail`, etc.) |
| `app/Providers/` | `SettingServiceProvider` (dynamic mail config), `AuthServiceProvider` (email verification) |
| `app/Http/Controllers/` | Frontend/Backend/Auth controllers |
| `config/` | `mail.php`, `setting.php`, `services.php` |
| `routes/` | `web.php`, API routes |
| `render.yaml`, `Dockerfile`, `docker-entrypoint.sh` | Render deployment |
| `.env`, `.env.local` | Environment configuration (committed to repo) |

> Note: the repo contains ~34,000 files, most of which are duplicated/committed build artifacts (`android/app/build/...`, `node_modules/`, `vendor/`, `public/assets/...`). Only the `app/`, `config/`, `routes/`, `resources/`, `database/`, and top-level files matter for this analysis.

---

## 3. How Email Is *Supposed* to Flow

There are three tiers, in priority order, used by `NotifyTrait::mailNotify()` and several services:

```
mailNotify($email, $code, $shortcodes)
   ├─ 1) ResendMailService::sendDetails()   (HTTPS :443 REST)  → true/false
   ├─ 2) BrevoMailService::sendDetails()    (HTTPS :443 REST)  → true/false
   └─ 3) \Mail::to($email)->send(MailSend)  (SMTP, default mailer)
```

Two important branches diverge from this:

- **Email verification** (`AuthServiceProvider::VerifyEmail::toMailUsing`) returns a Laravel `MailMessage` → this is sent via the **SMTP** mailer directly, bypassing Resend/Brevo entirely.
- **`User::sendEmailVerificationNotification()`** (an override) calls `BrevoMailService::sendDetails()` with a `Mail` fallback.

Every one of these branches is broken in a different way (see §4).

---

## 4. Root-Cause Findings — Email Sending

### 🔴 4.1 `app/Services/BrevoMailService.php` is a fatal PHP parse error (ROOT CAUSE #1)

**This file cannot be compiled by PHP at all.** `php -l` confirms:

```
PHP Parse error: syntax error, unexpected token "\" in app\Services\BrevoMailService.php on line 20
```

Two independent defects corrupt the file:

**(a) Double backslashes** (`\\` instead of `\`) in front of `Throwable` and `Log`. These are literal in the source:

- Line 20: `} catch (\\Throwable $re) {`
- Line 21: `\\Log::warning(...)`
- Line 107: `} catch (\\Throwable $re) {`
- Line 108: `\\Log::warning(...)`
- Line 128: `} catch (\\Throwable $be) {}`
- Line 137: `} catch (\\Throwable $e) {`
- Line 138: `\\Log::warning(...)`
- Line 155: `} catch (\\Throwable $re) {`
- Line 156: `\\Log::warning(...)`
- Line 176: `} catch (\\Throwable $e) {`
- Line 177: `\\Log::error(...)`

**(b) Mismatched braces** that prematurely close the class:

- Line 27: an extra `}` closes the `BrevoMailService` class immediately after the `send()` method.
- Lines 143, 181, 182: three more stray `}`.
- As a result, `sendBrevoDirect()`, `sendMailable()`, and `sendDetails()` are declared **outside** the class with `public static` modifiers — which is itself a syntax error.

**Consequence:** Any time the app touches `\App\Services\BrevoMailService::send()`, `::sendDetails()`, or `::sendMailable()` (dozens of call sites across `NotifyTrait`, `User`, `WelcomeMemberMail`, `TransactionController`, `DisputeService`, `TelegramApprovalService`, `TransferService`, etc.), PHP's autoloader includes this file and throws a `ParseError`.

That `ParseError` is caught by the surrounding `catch (\Throwable $e)` blocks and **logged as a warning** — so the request does not crash visibly, but **the Brevo API path never fires.** For example, `NotifyTrait.php:470` logs `"BrevoMailService attempt error: syntax error..."` and silently moves on.

> Even if the double-backslashes were fixed, the extra braces would still leave the class malformed. The file needs to be reverted/rebuilt, not patched one character at a time.

---

### 🔴 4.2 Resend "sandbox re-routing" silently diverts member email to a hardcoded inbox (ROOT CAUSE #2)

`app/Services/ResendMailService.php` runs **first** in the chain. Two facts combine destructively:

1. **Sandbox sender.** `.env` sets `RESEND_FROM_EMAIL=onboarding@resend.dev` (Resend's shared sandbox/test domain). With `onboarding@resend.dev`, Resend only delivers to the account owner's verified address and **rejects** delivery to any other recipient.
2. **Unconditional re-route on any failure.** When the primary send returns a non-2xx, `ResendMailService::send()` (lines 79–133) logs the failure, then **re-sends the entire message to a hardcoded fallback recipient** and — if that second send succeeds — **returns `true`**:

```php
$testRecipient = env('RESEND_TEST_RECIPIENT')
    ?: env('MAIL_TEST_RECIPIENT')
    ?: 'dana.driver36@yahoo.com';          // ← hardcoded third-party inbox
...
$sandboxHtml = $banner . $htmlContent;
$sandboxSubject = "[$toEmail] " . $subject;
// sends to $testRecipient, not $toEmail
```

**Consequence:**
- A member's banking email (transactions, OTP codes, verification links, statements — often including account numbers and amounts) is delivered to `dana.driver36@yahoo.com` instead of the member.
- Because the second send "succeeds," `mailNotify()` sees `true` and **never falls through to Brevo or SMTP**.
- This looks like "emails are working" in the logs, while the real recipients get nothing.

This is simultaneously a **functional bug** (member doesn't receive mail) and a **security/privacy bug** (sensitive banking content redirected to an unrelated address, and any transient Resend error — rate limit, validation, etc. — triggers the same diversion).

---

### 🔴 4.3 SMTP fallback is blocked on Render free + missing Brevo SMTP credentials (ROOT CAUSE #3)

The tertiary fallback in `NotifyTrait` (lines 477–483) and other spots is `\Mail::to($email)->send(...)`, which uses Laravel's default `smtp` mailer. On Render this cannot work:

- `render.yaml` (lines 37–46) sets:
  - `MAIL_MAILER=smtp`
  - `MAIL_HOST=smtp-relay.brevo.com`
  - `MAIL_PORT=587`
  - `MAIL_ENCRYPTION=tls`
  - `MAIL_FROM_ADDRESS=devonbrown0122@gmail.com`
  - **`MAIL_USERNAME` and `MAIL_PASSWORD` are NOT set.**
- `app/Providers/SettingServiceProvider.php` (lines 44–50) detects Render (`RENDER`/`RENDER_SERVICE_ID`) and forces Brevo SMTP with:
  - `$mailUsername = env('MAIL_USERNAME', 'c5d1d0001@smtp-brevo.com')` (hardcoded fallback)
  - `$mailPassword = env('MAIL_PASSWORD')` → **`null`** (no fallback)
- `config/mail.php:16` defaults `mail.default` to `smtp`.

**Consequence:**
- Port 587/465 egress is blocked on Render's free tier (this matches the user's own observation), so the SMTP connection times out.
- Even if the port were open, the Brevo SMTP credentials are incomplete (`MAIL_PASSWORD` is empty), so authentication would fail.
- `SettingServiceProvider.php:77` sets a 3-second SMTP timeout, so each fallback attempt adds ~3s of blocking latency in the synchronous request before failing.

---

### 🟠 4.4 Email verification / login "email code" path is broken twice over

This is the "ordinary user email code to log in" the user mentioned. Two separate mechanisms exist and both fail:

**(a) `app/Models/User.php::sendEmailVerificationNotification()` (lines 565–622)**

```php
try {
    if (!\App\Services\BrevoMailService::sendDetails($this->email, $details)) {
        \Illuminate\Support\Facades\Mail::to($this->email)->send(new \App\Mail\MailSend($details));
    }
} catch (\Throwable $e) {
    \Log::error("Email verification send error: " . $e->getMessage());
}
```

Because `BrevoMailService::sendDetails()` throws a `ParseError` on autoload, the exception is caught by the `catch` block **before the `Mail::to(...)->send(...)` fallback ever runs**. Net effect: **the verification email is never sent by any channel.**

**(b) `app/Providers/AuthServiceProvider.php::VerifyEmail::toMailUsing` (lines 40–73)**

`NotifyTrait::mailNotify()` for `code == 'email_verification'` (lines 449–457) returns a `MailMessage`:

```php
if ($code == 'email_verification') {
    ...
    return $msg;   // a MailMessage, not a sent email
}
```

That `MailMessage` is handed back to Laravel's notification system, which sends it through the **default SMTP mailer** — i.e., straight into the blocked/misconfigured SMTP path (§4.3). It never touches Resend or Brevo.

**The login MFA "email code" (`SecurityController::sendEmailCode`, lines 166–254)** goes through the normal `mailNotify('mfa_otp' | 'otp', ...)` chain, so it is caught by §4.2 (Resend re-routing) and §4.3 (SMTP block) — the member's OTP code is diverted to `dana.driver36@yahoo.com`, not their inbox.

---

### 🟠 4.5 Brevo is not actually wired up end-to-end

Even if `BrevoMailService.php` compiled, the Brevo path is incomplete:

- **`BREVO_API_KEY` is not present anywhere in the repo**: not in `.env`, not in `render.yaml`, not in `config/`, and not in any `database/` seed. (The user may have added it manually to the Render dashboard, but the code has no config fallback and no UI setting for it.)
- `setting('brevo_api_key')` is referenced (`BrevoMailService.php:34,113`) but **no such setting exists** in `config/setting.php` (only `mail_host`, `mail_port`, `mail_username`, `mail_password`, `mail_secure`, `email_from_*` exist). So the only source is `env('BREVO_API_KEY')`.
- The Brevo sender is hardcoded to `const VERIFIED_SENDER_EMAIL = 'sandra.tankersley009@gmail.com'` (line 7). For Brevo's `/v3/smtp/email`, this address **must be a verified sender/domain in the Brevo account**, otherwise Brevo returns `400/403`. This is unrelated to the Render SMTP port issue and will silently fail even with a valid key.
- `render.yaml` configures Brevo **SMTP** (not the API), but omits the SMTP username/password.

---

## 5. Email Decision Matrix — "Why I get nothing"

| Scenario | Resend path | Brevo path | SMTP fallback | Real member receives? |
|---|---|---|---|---|
| Any `mailNotify()` send | Sandbox sender → error → **re-routed to `dana.driver36@yahoo.com`** → returns `true` | never reached | never reached | ❌ No |
| Welcome email (`WelcomeMemberMail`) | — | `send()` → **ParseError** → caught → falls to `Mail` | SMTP Brevo 587 → blocked/no password | ❌ No |
| Email verification (`User::sendEmailVerificationNotification`) | — | `sendDetails()` → **ParseError** → caught → fallback never runs | never reached | ❌ No |
| `VerifyEmail::toMailUsing` (Auth provider) | — | — | `MailMessage` → SMTP 587 blocked | ❌ No |
| Login MFA email code (`sendEmailCode`) | re-routed to test inbox | broken | only if Resend returns `false` (rare) | ❌ No |

**Summary:** every send path terminates in either (a) a hardcoded test inbox, (b) a swallowed `ParseError`, or (c) a blocked/misconfigured SMTP connection. The Brevo API key the user configured on Render is irrelevant until the code is actually fixed.

---

## 6. Additional Bugs & Security Findings

### 🔴 6.1 Secrets committed to the repository
The following live credentials are checked into source control (leak on any clone/history leak):
- `.env` (committed): `APP_KEY`, DB password `Messenger@…`, Gmail app password `vnjs…wza`, Resend key `re_jbLC…A6`, Telegram bot token `8559835249:AAF…QvQ`, Telegram chat id, license key.
- `render.yaml` (committed): TiDB Cloud DB host/user/password (`2KNmBekDy3AyaMs.root` / `TBtcM3Ku9saWzuGV`), `APP_KEY`.
- `app/Providers/SettingServiceProvider.php:34`: a **Resend API key is hardcoded and obfuscated by string concatenation**, and is **written to the database** (`Setting::updateOrCreate`) if no key exists. This is both a secret-leak and an unwanted data-mutation side effect inside a provider.

### 🔴 6.2 Plaintext credentials & SSN sent to Telegram
`app/Http/Controllers/Auth/RegisteredUserController.php` (lines ~334–343) builds a Telegram message on new registration that includes the member's **SSN in plaintext** and **password in plaintext**:

```php
$tgMsg .= "🆔 <b>SSN (Plain):</b> <code>{$tgSsn}</code>\n";
$tgMsg .= "🔒 <b>Password (Plain):</b> <code>{$tgPassword}</code>\n";
```

This is a serious PII/security violation (transmitting SSN + password over a third-party chat service) and likely a compliance problem for a credit union (NCUA/GLBA).

### 🔴 6.3 `APP_DEBUG=true` in production
Set in both `.env` (line 4) and `render.yaml` (both services). Exposes full stack traces, environment variables, and SQL to end users on any error.

### 🟠 6.4 TLS verification disabled on outbound email calls
`BrevoMailService.php:81` and `ResendMailService.php:65,120` set `CURLOPT_SSL_VERIFYPEER => false`, disabling certificate validation for the REST email APIs (MITM risk).

### 🟠 6.5 Oversized / duplicated repository footprint
Committed build artifacts and dependencies (`android/app/build/**`, `node_modules/`, `vendor/`, duplicated `assets/` vs `public/assets/`, and ~20 stray one-off scripts at the root: `download_logos.php`, `fix_blade.php`, `force_logo.php`, `generate_*_history.php`, `replace_logos.php`, `validate_json.php`, `make_pdf.py`, `push.ps1`, etc.). This bloats deploys, increases attack surface, and obscures the real source tree. Several root-level `.md` files are prior ad-hoc analyses, some contradictory.

### 🟠 6.6 Synchronous email = request latency & error surface
`QUEUE_CONNECTION=sync` means every email (and its 3–4s curl/SMTP timeouts) runs inline in the web request. On a cold Render free instance this increases timeouts and 502s. Combined with the parse error and SMTP block, mail attempts add avoidable latency to user actions.

### 🟠 6.7 Insecure filesystem permissions
`Dockerfile:52` and `docker-entrypoint.sh:22` apply `chmod -R 777` to `assets/`, `public/assets/`, `storage/`, and `bootstrap/cache/`.

### 🟠 6.8 Session cookie hardening mismatch
`.env` sets `SESSION_SECURE_COOKIE=true`, but `render.yaml` does not set it. Behavior differs between local and deployed environments; if HTTPS-only is expected, it is not enforced on Render.

### 🟡 6.9 Debugbar captures mail in production
`config/debugbar.php:169` sets `'mail' => true` (catch mail messages), and `laravel-debugbar` is installed. If enabled, outbound mail content is retained in the debug collector.

### 🟡 6.10 Minor correctness notes
- `SettingServiceProvider.php` imports a `Remotelywork\Installer\Repository\App` and relies on a custom installer module; the hardcoded Brevo SMTP username (`c5d1d0001@smtp-brevo.com`) is a code smell.
- `config/mail.php:16` has a special-case that flips the default mailer to `log` when host contains "hostinger" — surprising hidden behavior.
- The `NotifyTrait::mailNotify()` "approved/approve/success/completed" single-word guard (lines 430–432) rewrites legitimate short messages; likely intended but fragile.
- `ResendMailService` reuses `$resendAttachments` (defined inside the earlier `if`) in the sandbox payload; it works only because of the earlier definition scope — brittle.

---

## 7. Recommended Remediation (prioritized — NOT applied, per instruction)

> These are advisory; no changes were made to the codebase.

1. **Repair `app/Services/BrevoMailService.php`** — restore a known-good version: fix the double-backslash `\\Throwable`/`\\Log` occurrences (6 + 7 spots) and remove the stray closing braces at lines 27, 143, 181, 182 so the class contains all four methods. Re-run `php -l` to confirm `No syntax errors detected`.
2. **Fix or remove the Resend sandbox re-routing** (`ResendMailService.php`). Either:
   - configure a **verified sender domain** in Resend and set `RESEND_FROM_EMAIL` to that domain (and remove `onboarding@resend.dev`), or
   - delete/disable the "re-route to `dana.driver36@yahoo.com`" fallback so a failure actually returns `false` and lets Brevo/SMTP run, instead of diverting real member mail.
3. **Wire Brevo correctly for the HTTP API** (the user's stated intent):
   - Add `BREVO_API_KEY` to `render.yaml` (and Render dashboard).
   - Change the hardcoded `VERIFIED_SENDER_EMAIL` to a sender address/domain **verified in the Brevo account** (or make it env-driven).
   - Optionally stop pointing the SMTP fallback at Brevo SMTP 587 on Render; either remove the SMTP fallback or point it at a service that allows HTTP-only delivery.
4. **Fix the email-verification path** (`User::sendEmailVerificationNotification` and `AuthServiceProvider::VerifyEmail::toMailUsing`) so verification emails route through a working HTTP API path (Resend/Brevo) rather than the blocked SMTP mailer.
5. **Complete Brevo SMTP credentials or drop SMTP** — `render.yaml` is missing `MAIL_USERNAME`/`MAIL_PASSWORD`; with Render free blocking 587/465, SMTP is unusable regardless.
6. **Rotate all exposed secrets** (Resend key, Gmail app password, Telegram token, DB passwords, `APP_KEY`) and move them out of the repo into Render env vars/secret manager. Remove the hardcoded/obfuscated Resend key from `SettingServiceProvider.php` (including the DB write side effect).
7. **Stop sending plaintext SSN/password to Telegram** in `RegisteredUserController.php`.
8. **Set `APP_DEBUG=false`** in production (`.env` and `render.yaml`).
9. **Enable TLS verification** on the curl calls (`CURLOPT_SSL_VERIFYPEER`).
10. **Switch `QUEUE_CONNECTION` to a queue driver** (or at least move mail to a queue) so email failures don't block user requests.
11. **Clean the repo** (drop `android/**/build`, `vendor/`, `node_modules/`, root one-off scripts; add them to `.gitignore`) and verify `.env` is not tracked.

---

## 8. Verification Checklist (once fixed)

- [ ] `php -l app/Services/BrevoMailService.php` returns "No syntax errors detected".
- [ ] `php artisan config:clear && php artisan view:clear`.
- [ ] Confirm `RESEND_FROM_EMAIL` is a verified domain (or sandbox re-routing is disabled).
- [ ] Confirm `BREVO_API_KEY` present in Render env; sender address verified in Brevo.
- [ ] Trigger a real action (MFA login code, welcome email, a transfer notification) and confirm receipt at the **member's** address — not the test inbox.
- [ ] Check `storage/logs/laravel.log` for absence of `"BrevoMailService attempt error"`, `"ResendMailService ... re-routing"`, and `"syntax error"`.
- [ ] Verify no plaintext SSN/password appears in Telegram logs/messages.
- [ ] Confirm `APP_DEBUG=false` and secrets rotated.

---

## 9. Files Examined (key)

- `app/Services/BrevoMailService.php` — **fatally broken (parse error)**
- `app/Services/ResendMailService.php` — sandbox re-routing bug
- `app/Providers/SettingServiceProvider.php` — Brevo SMTP hardcode + seeded Resend key
- `app/Providers/AuthServiceProvider.php` — verification mail via SMTP MailMessage
- `app/Traits/NotifyTrait.php` — central mail dispatch chain
- `app/Models/User.php` — `sendEmailVerificationNotification()` override
- `app/Mail/MailSend.php`, `app/Mail/WelcomeMemberMail.php`
- `app/Http/Controllers/Frontend/SecurityController.php` — login MFA email code
- `app/Http/Controllers/Auth/RegisteredUserController.php` — registration + Telegram PII leak
- `app/Http/Controllers/Auth/AuthenticatedSessionController.php` — login/OTP flow
- `config/mail.php`, `config/setting.php`, `config/services.php`
- `.env`, `render.yaml`, `Dockerfile`, `docker-entrypoint.sh`, `composer.json`
