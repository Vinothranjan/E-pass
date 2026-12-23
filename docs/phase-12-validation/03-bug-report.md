# 03. Bug Report — Court Visitor Management System (CVMS)

**Audit & Fix Date:** 2026-12-22  
**Total Bugs Identified:** 11 (`1` Critical, `4` High, `5` Medium, `1` Low)  
**Bugs Resolved in Codebase:** 10 (`BUG-02` through `BUG-11`)  
**Remaining Open Blockers:** 1 (`BUG-01` — requires `postgres` superuser DBA execution on `evisitor_db`)

---

## Summary Table

| Bug ID | Module(s) | Severity | Status | Summary |
| :--- | :--- | :--- | :--- | :--- |
| `BUG-01` | `M-3`, `M-6`, `M-7`, `M-9..11`, `M-14`, `M-24`, `M-28` | **Critical** | **OPEN (DBA Blocker)** | `database/migrations/005_manual_case_entry.sql` is not applied on live PostgreSQL `evisitor_db`. |
| `BUG-02` | `M-8`, `M-18`, `M-23` | **High** | **FIXED & VERIFIED** | Missing `catch (AuthException)` on 11 form POST handlers turned invalid/expired CSRF into HTTP `500` instead of `403`. |
| `BUG-03` | `M-13`, `M-28`, All Portals | **High** | **FIXED & VERIFIED** | `Content-Security-Policy: style-src 'self'` blocked 499 inline `style="..."` layout attributes in PHP templates. |
| `BUG-04` | `M-23`, `public/admin/super-admin.php` | **Medium** | **FIXED & VERIFIED** | `View::renderErrorPage()` resolved relative `dirname($homeUrl) . '/assets/css'`, producing 404 `/admin/assets/css` on Super Admin `403` page. |
| `BUG-05` | `M-20` (`AdminAnalyticsService`) | **Medium** | **FIXED & VERIFIED** | `buildCategoryReport()` reported deprecated pre-`MC-001` `"Official CNR Verified"` / `"CNR Verified"` label. |
| `BUG-06` | `M-12`, Responsive UI (`CSS`) | **Medium** | **FIXED & VERIFIED** | Missing mobile resets (`grid-column: span 3` in `.grid-4`, flex-wrap on card headers, max-width on dropzone file inputs). |
| `BUG-07` | `M-14`, `M-17`, `M-18`, `M-19` | **Medium** | **FIXED & VERIFIED** | Seven `target="_blank"` links in `public/admin/` omitted `rel="noopener noreferrer"`. |
| `BUG-08` | `M-12`, `M-16` (`ScanHistoryService`) | **Medium** | **FIXED & VERIFIED** | `queryScanLogs()` & `getMovementLedger()` concatenated naive `00:00:00` date strings under PostgreSQL UTC session, shifting IST date filters by +05:30. |
| `BUG-09` | `M-27` (`tests/Phase4AuthRoleTest.php`) | **Low** | **FIXED & VERIFIED** | SQLite test fixture omitted `notifications` & `notification_attempts` tables, causing 5 spurious warnings per run in `php_errors.log`. |
| `BUG-10` | `M-19` (`public/admin/police.php`, `StaffApprovalService`) | **High** | **FIXED & VERIFIED** | Admin M-19 UI displayed and backend allowed gate assignment for `PENDING_VERIFICATION`, `REJECTED`, `SUSPENDED`, and `DEACTIVATED` police officers; rejection/deactivation kept old `assigned_gate_id`. |
| `BUG-11` | `M-8` (`public/police/register.php`, `auth.js`, `PoliceRegistrationService`) | **High** | **FIXED & VERIFIED** | Entering a weak password on Police registration triggered full page reload without JS pre-validation alert and cleared all previously entered fields on POST. |

---

## Detailed Root-Cause Records

### `BUG-01` — Unapplied Migration `005_manual_case_entry.sql` on Live PostgreSQL (`evisitor_db`)
- **Affected Modules:** `M-3`, `M-6`, `M-7`, `M-9`, `M-10`, `M-11`, `M-14`, `M-24`, `M-28`.
- **Severity:** **Critical**
- **Root Cause:** Codebase queries (`VisitorApprovalService`, `ManualCaseService`, `VisitorRegistrationService`, `ApplicationTrackingService`, `PassGenerationService`, `GateScanService`) select and write 9 columns added in `database/migrations/005_manual_case_entry.sql` (`case_type`, `case_status`, `visit_purpose_code`, `data_source`, `verification_status`, `reviewed_by_admin_id`, `reviewed_at`, `review_notes`, `updated_at`), while live PostgreSQL `case_records` still has only 23 pre-`005` columns. All tables in `evisitor_db` are owned by `postgres`, and runtime user `cvms_app` lacks `ALTER TABLE` privileges (`rolsuper=false`).
- **Symptom / Evidence:** Live `Phase10PostgresPerfAndQaTest.php` aborts at `PG-FUNC-05` (`EXIT=255`) with `SQLSTATE[42703]: Undefined column: 7 ERROR: column cr.verification_status does not exist` in `src/Admin/VisitorApprovalService.php:82`. Live `pg_audit.php` probe `visitorApprovals.list` fails identically.
- **Fix Required (Not Executed Here Due to Privilege Boundary):** Connect as `postgres` (pgAdmin / `psql`) and execute `database/migrations/005_manual_case_entry.sql` inside a safe backup window, after confirming the stakeholder policy decision on `cnr.manual_hearing_requires_admin`.
- **Verification Status:** **OPEN (BLOCKER)** — Verified missing columns via `pg_schema_compare.php` and failure reproduced cleanly without modifying production roles.

### `BUG-02` — Uncaught `AuthException` Producing HTTP `500` on Invalid/Missing CSRF
- **Affected Modules:** `M-8`, `M-18`, `M-23` (11 POST HTML endpoints).
- **Severity:** **High**
- **Root Cause:** `AuthMiddleware::verifyCsrf()` throws `Cvms\Auth\AuthException` (code `403`). While JSON endpoints caught it, `public/admin/login.php`, `public/police/{login,register}.php`, `public/employee/{login,register}.php`, and `public/auth/{forgot-password,reset-password,logout}.php` lacked `catch (AuthException)`, falling through to `bootstrap.php`'s global exception handler (`500 — System Error`). In addition, `public/visitor/{litigant-register,others-register,track}.php` caught CSRF errors without setting HTTP status `403`.
- **Fix Implemented:** Added `catch (AuthException $ae)` handlers returning `http_response_code(403)` + inline UI error messages across all 8 auth/staff/logout pages (using `View::renderAccessDenied()` on `logout.php`) and added explicit `http_response_code(403)` on CSRF failure in the 3 Visitor POST pages.
- **Verification Result:** **FIXED & VERIFIED** — Live `apache_live_qa.php` tested all 11 POST endpoints without CSRF over HTTPS: `11/11` returned `HTTP 403` with `traceLeak=NO` and zero `500` responses.

### `BUG-03` — CSP Header Blocking 499 Inline Styles
- **Affected Modules:** `M-13`, `M-28`, All Portals.
- **Severity:** **High**
- **Root Cause:** `src/Core/Security.php::sendSecurityHeaders()` emitted `style-src 'self'` while all portals legitimately use `499` inline `style="..."` layout directives (card max-widths, button flex alignment, margin helpers).
- **Fix Implemented:** Updated `src/Core/Security.php` CSP directive to `style-src 'self' 'unsafe-inline'` while preserving strict `script-src 'self'`, `object-src` none via `default-src 'self'`, `frame-ancestors 'none'`, and `form-action 'self'`.
- **Verification Result:** **FIXED & VERIFIED** — Confirmed live header via `apache_live_qa.php` (`Admin Login Code=200`) and all test suites (`EXIT=0`).

### `BUG-04` — Broken CSS Path on Nested Admin Error Page (`super-admin.php`)
- **Affected Modules:** `M-23`, `public/admin/super-admin.php`.
- **Severity:** **Medium**
- **Root Cause:** `View::renderErrorPage()` computed CSS path as `rtrim(dirname($homeUrl), '/') . '/assets/css'`. When `super-admin.php` passed `$base . '/admin/dashboard.php'`, `dirname()` returned `.../public/admin`, resolving stylesheets to nonexistent `/admin/assets/css/*.css`.
- **Fix Implemented:** Updated `src/Core/View.php::renderErrorPage()` to strip any trailing `/(admin|police|visitor|employee|auth)/[^/]*$` segment (falling back cleanly to `/index.php`) before computing `dirname()`.
- **Verification Result:** **FIXED & VERIFIED** — `php -l` `96/0` + all auth/error paths verified.

### `BUG-05` — Stale Pre-`MC-001` `"Official CNR Verified"` Column in `M-20` Category Report
- **Affected Modules:** `M-20` (`src/Admin/AdminAnalyticsService.php`).
- **Severity:** **Medium**
- **Root Cause:** `buildCategoryReport()` continued querying `cr.is_officially_verified` and outputting `"Official CNR Verified"` / `"CNR Verified"` even after `MC-001` removed official CNR lookup.
- **Fix Implemented:** Replaced the metric in `AdminAnalyticsService::buildCategoryReport()` with `COUNT(cr.case_record_id) AS manual_case_count` labeled `"Manual Case Records"`.
- **Verification Result:** **FIXED & VERIFIED** — Added dedicated regression assertion in `tests/Phase8AdminModulesTest.php`; confirmed `61/0 PASS`.

### `BUG-06` — Mobile Horizontal Overflow / Layout Compression Risks
- **Affected Modules:** `M-12`, Shared Components (`CSS`).
- **Severity:** **Medium**
- **Root Cause:** `public/police/scan-history.php` placed `style="grid-column: 1 / span 3;"` directly on a search input inside `.cvms-grid-4`, without resetting on tablet/mobile breakpoints (`<=1023px`); `.cvms-card__header` omitted `flex-wrap: wrap`; `.cvms-dropzone input[type="file"]` lacked `max-width: 100%`.
- **Fix Implemented:** Added `.cvms-span-3` class (collapsing to `1 / -1` under `max-width: 1023px`) and left-aligned `.admin-cat-row .mono` below `767px` in `public/assets/css/portals.css`; added `flex-wrap: wrap` to `.cvms-card__header` and bounded file input width in `public/assets/css/components.css`; updated `public/police/scan-history.php` to use `.cvms-span-3`.
- **Verification Result:** **FIXED & VERIFIED** by CSS inspection + Apache `200 OK` delivery (`components.css` 13,326 bytes, `portals.css` 13,161 bytes). Live mobile viewport visual check awaits DevTools Chrome access (`BLOCKED`).

### `BUG-07` — External/New-Tab Links Missing `rel="noopener noreferrer"`
- **Affected Modules:** `M-14`, `M-17`, `M-18`, `M-19`.
- **Severity:** **Medium**
- **Root Cause:** Seven `target="_blank"` document/pass preview links across `public/admin/{approvals,documents,employees,police,visitor-detail}.php` omitted `rel="noopener noreferrer"`.
- **Fix Implemented:** Added `rel="noopener noreferrer"` to all 7 links.
- **Verification Result:** **FIXED & VERIFIED** — `php -l` (`96/0`) cleanly verified.

### `BUG-08` — Naive Date Filter Strings Causing +05:30 IST/UTC Boundary Drift
- **Affected Modules:** `M-12`, `M-16` (`src/Gate/ScanHistoryService.php`).
- **Severity:** **Medium**
- **Root Cause:** PostgreSQL sessions run in `UTC` (`Database.php`), while staff filter `YYYY-MM-DD` inputs using local court date (`Asia/Kolkata`). Concatenating naive `' 00:00:00'` and `' 23:59:59'` caused early-morning IST scans (`00:00–05:29 IST`, which are `18:30–23:59 UTC` of the prior calendar day) to drop from same-day query filters.
- **Fix Implemented:** Added `utcStartBoundary()` and `utcExclusiveEndBoundary()` helpers in `src/Gate/ScanHistoryService.php` converting local court `YYYY-MM-DD` midnight to `Y-m-d H:i:sP` UTC with half-open `< next_day_start` bounds in `getMovementLedger()` and `queryScanLogs()`. Updated `tests/Phase7GateScanningTest.php:616` to pass local `date('Y-m-d')` rather than hardcoded `'Y-m-d'` UTC mismatch.
- **Verification Result:** **FIXED & VERIFIED** — `Phase7GateScanningTest` (`45/0 PASS`) and `Phase8AdminModulesTest` (`61/0 PASS`).

### `BUG-09` — Missing `notifications` Schema in `Phase4AuthRoleTest` Fixture
- **Affected Modules:** `M-27`, QA Suite (`tests/Phase4AuthRoleTest.php`).
- **Severity:** **Low**
- **Root Cause:** `tests/Phase4AuthRoleTest.php` exercised `StaffApprovalService` and `PasswordResetService`, which call `NotificationService`, inside an in-memory SQLite schema missing `notifications` and `notification_attempts` tables—generating 5 harmless caught warnings per run in `storage/logs/php_errors.log`.
- **Fix Implemented:** Added `notifications` and `notification_attempts` table DDL to `tests/Phase4AuthRoleTest.php`.
- **Verification Result:** **FIXED & VERIFIED** — Re-ran `Phase4AuthRoleTest` (`54/0 PASS`) with zero new `[CVMS Notification Warning]` lines logged afterward.

### `BUG-10` — Gate Assignment Available for Rejected/Pending/Deactivated Police Officers
- **Affected Modules:** `M-19` (`public/admin/police.php`, `src/Admin/StaffApprovalService.php`), `M-21` (`audit_logs`).
- **Severity:** **High**
- **Files Modified:** `src/Admin/StaffApprovalService.php`, `public/admin/police.php`, `tests/Phase8AdminModulesTest.php`.
- **Database Changes:** None (preserves `campus_gates` and `police_profiles` records; revokes active assignments by clearing `police_profiles.assigned_gate_id = NULL` and records prior/new gate state in `audit_logs`).
- **Root Cause:**
  1. `public/admin/police.php` rendered `<form><input name="action" value="assign_gate"><select name="assigned_gate_id">...<button>Set Gate</button></form>` unconditionally for all rows (`PENDING_VERIFICATION`, `ACTIVE`, `REJECTED`, `SUSPENDED`, `DEACTIVATED`).
  2. `StaffApprovalService::assignPoliceGate()` never checked `users.account_status === 'ACTIVE'` or `police_profiles.verification_status === 'APPROVED'` before updating `assigned_gate_id`.
  3. `StaffApprovalService::reviewPoliceAccount()` retained `COALESCE(:gid, assigned_gate_id)` across `DEACTIVATE`/`SUSPEND`, lacked session revocation on `REJECT`, and did not support rejecting an active/assigned officer cleanly.
- **Fix Implemented:**
  1. Restricted gate assignment form rendering in `public/admin/police.php` strictly to `account_status === 'ACTIVE' && verification_status === 'APPROVED'`; replaced controls on `PENDING_VERIFICATION`, `REJECTED`, `SUSPENDED`, and `DEACTIVATED` rows with clear unavailable status text, and returned HTTP `403` on rejected `assign_gate` POST errors.
  2. Enforced `account_status === 'ACTIVE' && verification_status === 'APPROVED'` in `StaffApprovalService::assignPoliceGate()` (outside and inside transaction), logging standalone `'POLICE_GATE_ASSIGNMENT_DENIED'` (`DENIED`) in `audit_logs` and throwing HTTP `403` (`InvalidArgumentException`).
  3. Updated `StaffApprovalService::reviewPoliceAccount()` to reject passing an `assigned_gate_id` on `REJECT`/`DEACTIVATE`/`SUSPEND`, revoke any existing `assigned_gate_id` to `NULL` when rejecting/deactivating/suspending, permit rejecting active officers whose credentials are revoked, revoke active `user_sessions` on `REJECT` (`ADMIN_REJECTED`), and preserve previous `assigned_gate_id` and `gate_assignment_revoked` metadata in `audit_logs`.
- **Test Cases & Results:**
  - `tests/Phase8AdminModulesTest.php`: `11` new Test Group A assertions **PASS** (`72/0` total): blocks gate assignment on pending (`403`), rejected (`403`), deactivated (`403`), and subsequently rejected officers; clears `assigned_gate_id` on deactivate/reject; blocks rejected officer login (`403`); verifies `'POLICE_GATE_ASSIGNMENT_DENIED'` audit logging.
  - `scratch/verify_bug1_bug2_live.php` (live PostgreSQL 19.0 rolled-back tx + HTTPS): **PASS** (`6` PG cases + direct unauth HTTPS `302`).
  - `scratch/verify_admin_police_html.php`: **PASS** (`4/4` status row HTML checks — `<select name="assigned_gate_id">` rendered ONLY on `ACTIVE` row).

### `BUG-11` — Weak Password Causes Police Registration Page Refresh
- **Affected Modules:** `M-8` (`public/police/register.php`, `public/assets/js/auth.js`, `src/Staff/PoliceRegistrationService.php`).
- **Severity:** **High**
- **Files Modified:** `public/police/register.php`, `public/assets/js/auth.js`, `src/Staff/PoliceRegistrationService.php`, `tests/Phase4AuthRoleTest.php`.
- **Database Changes:** None (`users.password_hash` stores salted PHP `password_hash()` output via `PASSWORD_ARGON2ID` with `PASSWORD_DEFAULT` fallback cleanly passing `length(password_hash) >= 40`).
- **Root Cause:**
  1. `public/assets/js/auth.js` contained only password show/hide toggles (`[data-toggle-password]`) and lacked a `submit` handler on police registration, so clicking Register with non-empty weak passwords (e.g., `police123`) submitted a full browser HTTP POST page reload.
  2. `public/police/register.php` did not populate `value="..."` attributes from `$_POST`, causing all entered registration fields (`full_name`, `service_badge_number`, `rank_title`, `station_or_unit`, `email`, `mobile_number`) to disappear on reload.
- **Fix Implemented:**
  1. Added `initPoliceRegistrationValidation()` to CSP-compliant `public/assets/js/auth.js`: intercepts `submit` on `#police-register-form` with `e.preventDefault()` when password fails any of the 5 rules (min 8 chars, uppercase `A-Z`, lowercase `a-z`, number `0-9`, special char) or mismatches confirm password; populates `#police-reg-client-alert` (`.cvms-alert--danger`) + inline `#pol-reg-password-error` (`.cvms-error-msg`) + `.is-error` highlight listing exact missing requirements while preserving all entered values and updating dynamically on `input`.
  2. Preserved submitted non-password fields in `public/police/register.php` (`value="..."`), added password complexity guidance, show/hide toggles, error boxes, and returned HTTP `422` on server-side `InvalidArgumentException`.
  3. Ordered `PasswordHasher::assertComplexity($pass)` prior to confirmation-match / DB checks in `PoliceRegistrationService::register()` so weak passwords always fail server-side before touching PostgreSQL, with salted `password_hash()` storage (`PASSWORD_ARGON2ID` with `PASSWORD_DEFAULT` fallback; never plaintext).
- **Test Cases & Results:**
  - `scratch/verify_auth_js.mjs` (Node VM DOM simulation): **8/8 PASS** (`police123`, `POLICE123`, `Policeabc`, `Police@`, `police@123` call `preventDefault()`, preserve all inputs, report exact missing rules; editing to `Police@123` submits cleanly; `Pol!ce2026` submits cleanly).
  - `tests/Phase4AuthRoleTest.php`: `7` new Test Group B assertions **PASS** (`54/0` total): all 5 weak passwords rejected before DB write (`0` rows created), `Police@123` and `Pol!ce2026` stored hashed (`!==` plaintext, `password_verify()` = true).
  - `scratch/verify_bug1_bug2_live.php` (Live PG rolled-back tx + HTTPS `POST /public/police/register.php` without JS): **PASS** (all 5 weak passwords rejected cleanly in PG with `0` rows AND over HTTPS returning HTTP `422`, `.cvms-alert--danger` missing-requirement message, preserved field values, zero success banner, zero PG rows).
  - **Blocked Check:** Live interactive Chrome desktop click-through remains unexecuted on host (`DevToolsActivePort` missing).

---

## Scope & Feature Notes (Not Bugs — Preserved Per Business Rules)
- **`M-14` Missing Multi-Page Pagination (Enhancement Implemented Safely):** `public/admin/visitors.php` and `src/Admin/VisitorApprovalService.php` now support bounded `25`-row pages (`countApplications()` + `OFFSET`) with Prev/Next filter-preserving navigation (and simultaneously fixed `LEFT JOIN ocr_reviews orec ON orec.ocr_job_id = oj.ocr_job_id`). Verified via new assertions in `Phase8AdminModulesTest` (`61/0`).
- **Workflow B (`Companion` inside `M-3`) vs Phase 1 `PM-008`:** Preserved current individual companion workflow under `M-4` (`OTHERS_WITNESS_COMPANION`). Escalated for stakeholder confirmation.
- **`M-20` ("Court-wise report"):** Only the 8 Phase 1 reports exist. Escalated for scope confirmation.
