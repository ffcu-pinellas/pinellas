# Multi-Tenant Isolation Audit — CSB / FFU Data Leakage

**Scope:** Cross-institution (Cleveland State Bank "CSB" vs FrontField Credit Union "FFU") data isolation across the **admin portal** and **Telegram admin bot**.
**Type:** Read-only QA audit — **no code was changed**. This document lists every confirmed leakage bug found, its impact, and the exact fix I recommend.
**Date:** 2026-12-01

---

## 1. Executive Summary

The platform runs two tenants on the same codebase/database:

- **FFU** — default institution (`is_default = 1`, slug `frontfieldcu`)
- **CSB** — non-default institution (slug `clevelandstatebank`)

Member data (`users.institution_id`) is well isolated in most places. **Staff/officer data is not.** The `admins` table has **no `institution_id` column**; staff access is expressed only by a JSON column `allowed_institutions` (values: `["*"]` = all, `["2"]` = CSB only, `null`/`[]` = treated as `["*"]` by the model).

**Result:** the Staff Directory (both web and Telegram) and several Telegram staff/admin commands **ignore institution scope entirely**, so a CSB administrator/bot sees and can modify FFU staff (and vice-versa). This is a real cross-tenant data/control leak.

**Confirmed critical leaks:** 11. **Root cause:** staff queries never use the two scoping helpers the rest of the app relies on.

---

## 2. How Institution Scoping Is *Supposed* to Work

| Layer | Helper | Behaviour |
|---|---|---|
| Web admin queries | `admin_institution_scope($query, $userRelation)` — `app/helpers.php:376` | Uses `session('admin_institution_id')` (the admin institution switcher) or the admin's own `allowed_institutions`. |
| Telegram queries | `applyInstitutionScope($query, $inst, $column='institution_id')` — `TelegramWebhookController.php:60` | `null` inst → no filter; default inst → `where institution_id = default OR institution_id IS NULL`. |
| Telegram context | `resolveChatInstitution($chatId, $botToken)` — `TelegramWebhookController.php:147` | Resolves the active institution from `/switch`, the receiving bot token, or the webhook `?inst=` slug. |
| Model helpers | `Admin::isSuperAdmin()`, `getAllowedInstitutionsList()`, `hasInstitutionAccess()` — `app/Models/Admin.php:66-122` | `['*']` = all; otherwise list of institution IDs. Empty/null is treated as **all** (`['*']`). |

The admin institution switcher is `Backend/InstitutionController` (sets `session('admin_institution_id')`).

**Key design fact:** staff are scoped by `allowed_institutions`, **not** by a direct `institution_id`, because the `admins` table has no such column.

---

## 3. Confirmed Bugs

Severity: 🔴 Critical (cross-tenant data/control leak) · 🟠 High · 🟡 Medium

### 🔴 C1 — Admin portal Staff Directory lists ALL staff (web)
**File:** `app/Http/Controllers/Backend/StaffController.php:41`
```php
$staffs = Admin::all();          // ← no institution filter
```
**Impact:** On `clevelandstatebank.onrender.com/admin/staff`, the CSB super admin sees **every** FFU staff member (name, email, phone, status, managed-member counts, onboarding links). This is the exact bug you observed.
**Fix:** Replace with an institution-scoped query:
- Active scope = `session('admin_institution_id')` (the switcher) if set; otherwise the admin's `allowed_institutions`.
- Filter `admins` where `allowed_institutions` contains the scope ID **or** `'*'`/`'all'` **or** is `NULL`/`''`/`'[]'` (meaning "all" per `getAllowedInstitutionsList()`).
- Introduce one reusable helper, e.g. `scopeStaffToInstitution($query, $instId)` (or `Admin::scopeForInstitution()`), and use it everywhere staff are listed/edited.

---

### 🔴 C2 — Telegram `/staff` shows ALL staff (no institution context)
**File:** `app/Http/Controllers/TelegramWebhookController.php`
- Dispatch: `:1163` → `$this->handleStaffCommand($botToken, $chatId, $parts);` — **no institution passed**
- Listing: `:2626` → `$staffMembers = Admin::with('roles')->get();`

`handleStaffCommand()` (`:2596`) never calls `resolveChatInstitution()`, unlike every other scoped command.
**Impact:** On the CSB Telegram bot, `/staff` lists **all** FFU staff, exposes emails/phones, and gives inline "Manage" buttons for them. This is the second issue you observed.
**Fix:** Make the command institution-aware:
1. In the dispatcher, resolve `$inst = resolveChatInstitution($chatId, $botToken)` and pass it in (`handleStaffCommand(..., ?Institution $inst)`), **or** resolve it inside the handler.
2. Scope the query by `allowed_institutions` (same helper as C1).
3. Update the header (`:2632`) to use `$inst->name` instead of hard-coded "FrontField Credit Union".

---

### 🔴 C3 — `findStaffByIdentifier()` is global; used by all `/staff` management subcommands
**File:** `TelegramWebhookController.php:2846-2858`
```php
protected function findStaffByIdentifier(string $target): ?Admin
{
    if (is_numeric($clean)) return Admin::find($clean);        // any institution
    if (filter_var(...))    return Admin::where('email', $clean)->first();
    return Admin::where('email', $clean)->orWhere('name','like',"%{$clean}%")->orWhere('phone',$clean)->first();
}
```
Used by: `/staff <id>`, `/staff toggle`, `/staff resetpin`, `/staff resetpass`, `/staff link` (and `/reassign`).
**Impact:** From the CSB bot, an admin can look up any FFU staff by ID/email/name/phone, **view their card, disable them, reset their PIN or password, and change their onboarding link**.
**Fix:** Add an optional institution parameter and scope it:
```php
protected function findStaffByIdentifier(string $target, ?Institution $inst = null): ?Admin
```
Filter by `allowed_institutions` containing `$inst->id` (or `*`/null). **Do not** fall back to an unscoped lookup for non-super-admins.

---

### 🔴 C4 — Staff inline callbacks are unscoped (`stf_stat`, `stf_view`, `stf_info`, `stf_pin_prompt`, `stf_list`)
**File:** `TelegramWebhookController.php`
- `:715` `stf_stat:<id>:<status>` → `Admin::find($staffId)` then `$staff->status = ...; save();` → **disables/enables any staff by ID**
- `:732` `stf_view:<id>` → `Admin::find($staffId)`
- `:746` `stf_info:<id>` → `Admin::find($staffId)`
- `:764` `stf_pin_prompt:<id>` → `Admin::find($staffId)`
- `:780` `stf_list` → calls `handleStaffCommand(...)` (global list, see C2)
**Impact:** Even if the listing is fixed, a crafted/a forwarded inline button can target an FFU staff ID from the CSB bot and change their account status.
**Fix:** For every `stf_*` callback, resolve `$chatInst` and reject (`answerCallbackQuery` with "not found in this institution") unless `$staff->hasInstitutionAccess($chatInst->id)`.

---

### 🔴 C5 — `/reassign` is unscoped (member → officer assignment)
**File:** `TelegramWebhookController.php:3174-3212`
```php
$user    = $this->findUserByIdentifier($targetUser);          // no $inst passed  → global
$officer = $this->findStaffByIdentifier($targetOfficer);      // always global
$user->staff_id = $officer->id; $user->save();
```
**Impact:** A CSB admin can assign any FFU member to any FFU (or CSB) officer, or unassign them, from the CSB bot. This corrupts cross-tenant assignment data and leaks member/officer existence.
**Fix:** Resolve `$chatInst` and pass it to both lookups; verify the member and officer both belong to `$chatInst` before saving.

---

### 🔴 C6 — `/staff lockdown` is GLOBAL (locks every institution) and unscoped
**File:** `TelegramWebhookController.php:2600-2622`
```php
\App\Models\Setting::put('officer_portal_lockdown', '1', 'security');   // global setting
$officerCount = Admin::where('status', 1)->where('is_admin', 0)->count(); // unscoped count
```
**Impact:**
1. A CSB admin running `/staff lockdown` on the CSB bot **locks Account Officers of FFU too** (the setting is platform-wide). Same for `/staff unlockall`, which would **lift a lockdown another institution set**.
2. The affected-personnel count includes all institutions.
**Fix:**
- Make the lockdown **per institution** (e.g., `officer_portal_lockdown_<instId>`), and have `CheckDeactivate`/`Admin` login check read the matching institution key.
- Scope the officer count to `$chatInst`.
- Restrict lock/unlock to **Super-Admin only** (confirm the sender role in `isAuthorized`/`handleStaffCommand`).

---

### 🔴 C7 — `/audit` leaks all institutions' security logs and transactions
**File:** `TelegramWebhookController.php:3131-3168`
```php
$securityCodes = TransactionSecurityCode::with('user')->latest()->limit($limit)->get();
$recentTxns    = Transaction::with('user')->latest()->limit(5)->get();
```
No `resolveChatInstitution` / no institution filter.
**Impact:** The CSB bot's `/audit` shows FFU members' lockout attempts, usernames, transaction references and amounts.
**Fix:** Resolve `$chatInst`; filter both queries via `whereHas('user', fn($q) => applyInstitutionScope($q, $chatInst))`.

---

### 🔴 C8 — `/sessions` leaks active sessions of all institutions
**File:** `TelegramWebhookController.php:3649-3696`
```php
$sessions = app(\App\Services\SessionRadarService::class)->getActiveSessions(30);   // global
```
**Impact:** The CSB bot's `/sessions` (and the "Refresh Radar" button) shows every institution's logged-in users/administrators, IPs, cities, devices and current URLs.
**Fix:** Add an institution filter to `SessionRadarService::getActiveSessions()` (join `active_sessions → users.institution_id`), and pass `$chatInst` from the command.

---

### 🔴 C9 — `/briefing` produces a global financial briefing
**File:** `TelegramWebhookController.php:1319-1328`
```php
$briefing = (new \App\Services\ExecutiveBriefingService())->renderBriefingMessage('Requested on-demand via Telegram');
```
No institution context.
**Impact:** The CSB bot receives platform-wide balances/volumes instead of CSB-only figures.
**Fix:** Add an `Institution` parameter to `ExecutiveBriefingService::renderBriefingMessage()` and scope every aggregate by `institution_id`.

---

### 🔴 C10 — `findUserByIdentifier()` silently falls back to a GLOBAL search
**File:** `TelegramWebhookController.php:1718-1758`
```php
if ($inst) { $this->applyInstitutionScope($query, $inst); }
...
// Fallback to global search if scoped search yielded nothing
if ($inst) {
    return $this->findUserByIdentifier($identifier, null);   // ← UNSCOPED RETRY
}
```
**Impact:** Even commands that *do* pass an institution (`/user`, `/approve`, `/balance`, `/freeze`, `/credit`, `/debit`, etc.) can resolve a member from **another** institution when the scoped lookup fails. This is a systemic bypass of the tenant boundary.
**Fix:** Remove the global fallback (return `null`). If a global lookup is genuinely required (super-admin cross-tenant ops), make it explicit and role-gated, never silent.

---

### 🔴 C11 — Backend staff edit/update reach any staff by ID
**File:** `app/Http/Controllers/Backend/StaffController.php`
- `:87` `edit()` → `Admin::with('permissions')->find($id)`
- `:124` `update()` → `Admin::find($id)` then `$staff->update($input)` and role/permission re-assignment
**Impact:** A CSB-scoped administrator holding `staff-edit` can open `admin/staff/{ffuStaffId}/edit` and change an FFU staff member's email, password, role, permissions and institution access.
**Fix:** Before loading/updating, enforce `$staff->hasInstitutionAccess($activeInstId)` and abort 403 otherwise. Apply the same guard to `destroy()`.

---

### 🟠 H1 — Staff creation does not normalise/default institution access
**File:** `app/Http/Controllers/Backend/StaffController.php:67-71`
```php
$input = $request->all();
$input['password'] = Hash::make($input['password']);
$admin = Admin::create($input);      // allowed_institutions = [array] or null
```
- `update()` (`:132-139`) correctly does `json_encode($request->input('allowed_institutions'))`; **`store()` does not.**
- If the create form posts `allowed_institutions[]` as an array, Eloquent writes it to a `text` column → array-to-string error / `"Array"` stored.
- If it is omitted, `getAllowedInstitutionsList()` returns `['*']` → **new staff get platform-wide access**.
**Fix:** Normalise in `store()` exactly like `update()`; default to the creator's active institution (never `['*']`) when creating under a tenant.

---

### 🟠 H2 — `Admin.allowed_institutions` has no cast / normalisation
**File:** `app/Models/Admin.php:17-32`
`allowed_institutions` is `fillable` but there is **no `$casts` entry** (`array`/`json`). The model manually tries `is_array`, `json_decode`, then CSV-splitting (`:89-95`). Inconsistent writes produce silent access bugs (e.g. `"Array"` or `"[2]"` vs `2`).
**Fix:** Add `protected $casts = ['allowed_institutions' => 'array'];` and centralise read/write through accessors; migrate existing bad values.

---

### 🟠 H3 — Member freeze callback is unscoped
**File:** `TelegramWebhookController.php:785-794`
```php
$targetUser = User::find($userId);      // any institution
$targetUser->... freeze/unfreeze
```
**Impact:** `usr_frz:<userId>` inline action can freeze/unfreeze a member of another institution if a stale/forwarded button is tapped.
**Fix:** Resolve `$chatInst` and verify `$targetUser->institution_id` matches.

---

### 🟡 M1–M4 — System commands (assess but likely intentional)
| Command | File | Note |
|---|---|---|
| `/health`, `/system` | `:2864` | Global server vitals. Should be Super-Admin only. |
| `/maintenance` | `:3749` | Global toggle. Should be Super-Admin only. |
| `/backup` | `:1288` | Global DB backup. Should be Super-Admin only. |
| `/institutions` | `:3993` | Lists all institutions — intended for Super-Admin; should be role-gated. |

---

## 4. Root-Cause Analysis

1. **Two scoping systems exist** (`admin_institution_scope` for web, `applyInstitutionScope` for Telegram), but **no shared staff-scoping helper**. Every staff query is hand-written and nobody applied the filter.
2. **`admins` has no `institution_id`.** Institution membership lives only inside the JSON `allowed_institutions`. Without a model scope/cast, JSON filtering is awkward, so developers used `Admin::all()` / `Admin::find($id)`.
3. **Telegram commands are individually responsible** for calling `resolveChatInstitution()`. `/staff` was implemented without it (and its handler signature doesn't accept an institution), so it silently became global.
4. **`Admin::isSuperAdmin()` / `getAllowedInstitutionsList()` default empty → `['*']`.** Any staff record with no explicit institution access is treated as global, so missing data equals "all access".
5. **The `findUserByIdentifier()` global fallback** intentionally (or accidentally) defeats the scoping of otherwise-correct commands.

---

## 5. Recommended Fix Plan (ordered, no code applied)

### Phase 1 — Stop the bleeding (server + bot)
1. Add a single helper, e.g. `scopeStaffToInstitution($query, $institutionId)`:
   ```php
   $query->where(function ($q) use ($id) {
       $q->whereJsonContains('allowed_institutions', (string) $id)
         ->orWhereJsonContains('allowed_institutions', 'all')
         ->orWhereNull('allowed_institutions')
         ->orWhere('allowed_institutions', '')
         ->orWhere('allowed_institutions', '[]');
   });
   ```
   (Empty/`[]` = "all" to match the existing model semantics; tighten this rule if you prefer "empty = none".)
2. `StaffController::index` → use the helper with the active institution.
3. `StaffController::edit/update/destroy` → `abort_unless($staff->hasInstitutionAccess($instId), 403)`.
4. `StaffController::store` → normalise `allowed_institutions` + default to the creator's institution.
5. Telegram dispatcher `/staff` → resolve `$inst = resolveChatInstitution($chatId, $botToken)` and pass it into `handleStaffCommand`.
6. `handleStaffCommand` → scope the list, use `$inst->name` in the header, scope the lockdown count.
7. `findStaffByIdentifier($target, ?Institution $inst)` → add the scope; use it in `/staff <id>`, `toggle`, `resetpin`, `resetpass`, `link`.
8. `stf_stat` / `stf_view` / `stf_info` / `stf_pin_prompt` callbacks → verify `hasInstitutionAccess($chatInst->id)`.
9. `findUserByIdentifier` → remove the global fallback (C10).

### Phase 2 — Remaining command leaks
10. `/reassign` → pass `$chatInst` to both lookups.
11. `/audit` → scope security codes + transactions via `user.institution_id`.
12. `/sessions` → institution-aware `SessionRadarService::getActiveSessions()`.
13. `/briefing` → institution-aware `ExecutiveBriefingService`.
14. `usr_frz` callback → verify member institution.

### Phase 3 — Hardening
15. Per-institution lockdown key (`officer_portal_lockdown_<instId>`) + Super-Admin-only lock/unlock.
16. Add `$casts = ['allowed_institutions' => 'array']` to `Admin` and migrate/repair legacy values.
17. Role-gate `/health`, `/backup`, `/maintenance`, `/institutions` to Super-Admin.
18. Add regression tests: create FFU + CSB staff; assert the CSB web list and `/staff` never contain FFU staff; assert `/staff toggle`, `/reassign`, `/audit`, `/sessions` reject foreign IDs.

---

## 6. Audit Checklist (verify after fix)

- [ ] CSB admin `/admin/staff` lists **only** CSB-allowed staff.
- [ ] FFU admin `/admin/staff` list behaviour for CSB staff is intentional (Super-Admin sees all or not — decide).
- [ ] CSB `staff-edit` user cannot load/update `admin/staff/{ffuId}/edit` (403).
- [ ] New staff created under CSB does **not** receive `['*']` access.
- [ ] CSB Telegram `/staff` lists only CSB staff; header names CSB.
- [ ] CSB `/staff <ffuId>`, `toggle`, `resetpin`, `resetpass`, `link` reject FFU staff.
- [ ] `stf_*` inline buttons reject FFU staff IDs.
- [ ] `/reassign` rejects FFU member/officer IDs from the CSB bot.
- [ ] `/audit` and `/sessions` show only CSB data.
- [ ] `/briefing` shows only CSB figures.
- [ ] `/staff lockdown` on CSB does **not** lock FFU officers; `/staff unlockall` cannot clear another tenant's lockdown.
- [ ] `/user`, `/approve`, `/balance`, `/freeze` cannot resolve a member from the other institution (global fallback removed).
- [ ] No CSB-specific data (names, emails, phones, balances, counts) appears in FFU bot/portal and vice-versa.

---

## 7. Appendix — Already-Correct Areas (no action needed)

These were checked and **do** apply institution scoping:

- **Backend:** Dashboard, Users, Transactions, Deposits, Withdraws, Fund Transfers, Disputes, KYC, Tickets, Remote Deposits, Dividends, Document Generator/Analytics, Reconciliation — all call `admin_institution_scope(...)` or filter by `session('admin_institution_id')`.
- **Telegram:** `/pending`, `/approve`, `/reject`, `/unlock`, `/dividend`, `/updateuser`, `/search`, `/balance`, `/freeze`, `/credit`, `/debit`, `/statement`, `/schedule`, `/reconcile`, `/kick`, `/disputes`, `/dispute` — call `resolveChatInstitution()` and/or `applyInstitutionScope()`.
- **Member isolation:** `ResolveInstitution` middleware enforces tenant boundaries for logged-in members (redirects/logs out cross-tenant sessions).

---

## 8. Key File References

| File | Lines | Issue |
|---|---|---|
| `app/Http/Controllers/Backend/StaffController.php` | 38-44 | `Admin::all()` — unscoped list (C1) |
| | 84-91, 99-151 | `Admin::find($id)` — unscoped edit/update (C11) |
| | 51-76 | `store()` missing `json_encode`/default (H1) |
| `app/Http/Controllers/TelegramWebhookController.php` | 1163 | `/staff` dispatch without institution (C2) |
| | 2596-2680 | `handleStaffCommand` — global list, global lockdown (C2, C6) |
| | 2846-2858 | `findStaffByIdentifier` — global (C3) |
| | 710-782 | `stf_*` callbacks — unscoped `Admin::find` (C4) |
| | 3174-3212 | `/reassign` — unscoped lookups (C5) |
| | 3131-3168 | `/audit` — unscoped logs/transactions (C7) |
| | 3649-3696 | `/sessions` — global sessions (C8) |
| | 1319-1328 | `/briefing` — global briefing (C9) |
| | 1718-1758 | `findUserByIdentifier` — global fallback (C10) |
| | 785-794 | `usr_frz` — unscoped member (H3) |
| `app/Models/Admin.php` | 17-32, 82-122 | No `allowed_institutions` cast; empty = all (H2) |
| `app/helpers.php` | 376-405 | Correct web scoping helper (reference) |
| `app/Http/Controllers/TelegramWebhookController.php` | 60-74, 147-240 | Correct Telegram scoping helpers (reference) |
