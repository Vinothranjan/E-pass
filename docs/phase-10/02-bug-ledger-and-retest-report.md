# Phase 10: Bug Ledger & Retest Report

## 1. Summary

Four defects (`1` Critical, `1` High, `1` Medium, `1` Low) were identified during Phase 10 penetration, security, horizontal IDOR, and responsive CSS auditing. **All 4 defects have been resolved, committed to the codebase, and verified cleanly via targeted retesting and full regression runs (`0` unresolved Critical/High defects remain).**

---

## 2. Detailed Bug Reports & Retest Evidence

### `BUG-P10-001` — Direct Web Exposure of `.env` Credentials, Database DDL, Backend Source & Root Directory Index
- **Module:** `M-28` System Security & Webroot Configuration
- **Severity:** **Critical**
- **Description:** In the local XAMPP setup (`C:\xampp\htdocs\E-visitor pass\`), direct HTTPS requests to `https://localhost/E-visitor%20pass/config/.env`, `/config/.env.example`, `/database/schema.sql`, `/src/bootstrap.php`, `/README.md`, and directory index `/E-visitor%20pass/` returned **HTTP `200 OK`**, exposing database credentials (`DB_PASS`), `QR_HMAC_KEY`, and source code.
- **Steps to Reproduce:** Send `GET https://localhost/E-visitor%20pass/config/.env` and `GET https://localhost/E-visitor%20pass/database/schema.sql`.
- **Expected Result:** HTTP `403` Forbidden for all non-public directories and files outside `public/`.
- **Actual Result (Before Fix):** HTTP `200` returned `.env`, `schema.sql`, `bootstrap.php`, `README.md`, and directory index of root.
- **Root Cause:** `.htaccess` deny rules existed only under `storage/`, `storage/vault/`, `storage/staging/`, and `public/`, leaving `config/`, `src/`, `database/`, `tests/`, `docs/`, `scripts/`, and root `.htaccess` unprotected when deployed under a subdirectory docroot.
- **Fix Applied:** Created root [`c:\xampp\htdocs\E-visitor pass\.htaccess`](file:///c:/xampp/htdocs/E-visitor%20pass/.htaccess) (`Options -Indexes` and dotfile/README deny rules) plus explicit `Require all denied` / `Deny from all` `.htaccess` files inside [`config/.htaccess`](file:///c:/xampp/htdocs/E-visitor%20pass/config/.htaccess), [`src/.htaccess`](file:///c:/xampp/htdocs/E-visitor%20pass/src/.htaccess), [`database/.htaccess`](file:///c:/xampp/htdocs/E-visitor%20pass/database/.htaccess), [`scripts/.htaccess`](file:///c:/xampp/htdocs/E-visitor%20pass/scripts/.htaccess), [`tests/.htaccess`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/.htaccess), and [`docs/.htaccess`](file:///c:/xampp/htdocs/E-visitor%20pass/docs/.htaccess).
- **Retest Result:** **PASS** — Live Apache HTTPS retest returned `403` on `/E-visitor%20pass/`, `/README.md`, `/config/.env`, `/config/.env.example`, `/database/schema.sql`, `/src/bootstrap.php`, `/scripts/seed_super_admin.php`, `/tests/Phase10SecurityAndAttackQaTest.php`, `/docs/phase-9/01-system-integration-architecture.md`, and `/storage/vault/.htaccess`, while public routes (`/index.php`, CSS/JS, `/visitor/*`, `/police/*`, `/employee/*`, `/admin/*`) continued serving `200`/`302`.

---

### `BUG-P10-002` — Confidential `internal_admin_notes` Exposed on Public M-7 Tracking Timeline
- **Module:** `M-14` Admin Visitor Review & `M-7` Selective Application Tracking
- **Severity:** **High**
- **Description:** During `SEC-04a` testing, confidential Admin review notes passed to `VisitorApprovalService::approveApplication()` (and `markUnderVerification()`) were inserted into `application_status_history.change_note`, which `ApplicationTrackingService::trackApplication()` returns to public visitors on `track.php`.
- **Steps to Reproduce:** Approve an Observer application passing `$internalNotes = 'TOP SECRET INTERNAL NOTE: Check Watchlist'`, then call `ApplicationTrackingService::trackApplication()` for that reference and mobile number.
- **Expected Result:** `internal_admin_notes` remain strictly internal (visible only to Admin in `visitor-detail.php` and `audit_logs`); public `M-7` tracking never discloses internal notes.
- **Actual Result (Before Fix):** `SEC-04a` failed because `timeline[].change_note` contained the internal note string.
- **Root Cause:** `VisitorApprovalService::approveApplication()` (lines 493–500) and `markUnderVerification()` (lines 317–324) wrote `$internalNotes` directly to `application_status_history.change_note` instead of a sanitized fixed milestone message.
- **Fix Applied:** Updated [`src/Admin/VisitorApprovalService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Admin/VisitorApprovalService.php) so `markUnderVerification()` stores confidential notes privately in `visitor_applications.internal_admin_notes` and records `'Picked up for Administrator verification'` in public history, and `approveApplication()` writes only `'Application approved by Administrator'` into `application_status_history.change_note`.
- **Retest Result:** **PASS** — `SEC-04a` in [`tests/Phase10SecurityAndAttackQaTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase10SecurityAndAttackQaTest.php) passed cleanly after verifying both `UNDER_VERIFICATION` and `APPROVED` notes never appear in public M-7 responses.

---

### `BUG-P10-003` — Horizontal IDOR Check Ignored `officer_user_id` Query Parameter on Police Scan History
- **Module:** `M-12` Police Scan History
- **Severity:** **Medium**
- **Description:** During `SEC-06d` testing, calling `ScanHistoryService::getOfficerScanHistory($polBCtx, ['officer_user_id' => $polAId])` using the same parameter name (`officer_user_id`) used in `getAdminAllScanHistories()` did not throw `AuthException` (403) or log `IDOR_SCAN_HISTORY_ATTEMPT` (SQL still safely filtered by `$polBCtx['user_id']`, masking the explicit rejection/audit event).
- **Steps to Reproduce:** Call `getOfficerScanHistory()` as Officer B passing `['officer_user_id' => $officerAId]`.
- **Expected Result:** Explicit HTTP `403` `AuthException` thrown and `IDOR_SCAN_HISTORY_ATTEMPT` recorded in `audit_logs`.
- **Actual Result (Before Fix):** No exception thrown; silently returned Officer B's own scan list.
- **Root Cause:** `ScanHistoryService::getOfficerScanHistory()` inspected only `$filters['officer_id']` rather than `$filters['officer_id'] ?? $filters['officer_user_id']`.
- **Fix Applied:** Updated [`src/Gate/ScanHistoryService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Gate/ScanHistoryService.php) line 39 to validate `$filters['officer_id'] ?? $filters['officer_user_id'] ?? ''`.
- **Retest Result:** **PASS** — Both `SEC-06d-1` (`officer_user_id`) and `SEC-06d-2` (`officer_id`) now throw HTTP `403` `AuthException` and audit-log the IDOR attempt.

---

### `BUG-P10-004` — Mobile Header Flex Wrap & Pass Banner / QR Width Constraints (`< 768px`)
- **Module:** `M-1`, `M-6` Responsive Layout & Design System
- **Severity:** **Low**
- **Description:** Static CSS responsive review found `.portal-header__inner` lacked `flex-wrap: wrap;`, `.pass-sheet__banner` did not stack on narrow `< 768px` screens, and `.pass-qr-box svg` lacked `max-width: 100%; height: auto;`.
- **Expected Result:** Header links, pass header badge, and inline QR SVG wrap/scale smoothly inside narrow viewports without horizontal squeeze.
- **Fix Applied:** Updated [`public/assets/css/portals.css`](file:///c:/xampp/htdocs/E-visitor%20pass/public/assets/css/portals.css) to enable wrapping on `.portal-header__inner`, constrain `.pass-qr-box svg`, and stack `.pass-sheet__banner` cleanly at `@media (max-width: 767px)`.
- **Retest Result:** Verified in CSS rules and live HTTP `200` CSS delivery (`public/assets/css/portals.css`). *(Note: Live Chrome DevTools DOM measurement was blocked on host by missing Chrome remote debugging port; see Final QA Report.)*
