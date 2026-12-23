# 01. System Audit Report — Court Visitor Management System (CVMS)

**Audit Date:** 2026-12-21  
**Workspace Root:** `c:\xampp\htdocs\E-visitor pass`  
**Target Stack:** HTML5, CSS3, Vanilla JavaScript, PHP 8.3.37 (Apache 2.4.71 / XAMPP Win64), PostgreSQL 19.0 (`evisitor_db`)

---

## 1. Project Folder & Asset Inventory

| Directory | File Count / Key Artifacts | Purpose |
| :--- | :--- | :--- |
| `config/` | `.env`, `.env.example`, `.htaccess`, `app.php` | Non-webroot runtime credentials & typed config (`APP_ENV=production`, `APP_DEBUG=false`, `DB_DRIVER=pgsql`, `DB_NAME=evisitor_db`). |
| `database/` | `schema.sql`, `migrations/002..005`, `.htaccess` | Core PostgreSQL 38-table DDL + evolutionary migrations (`005_manual_case_entry.sql` pending execution on live DB). |
| `public/` | 33 HTTP entrypoints + `assets/css/` (`tokens.css`, `components.css`, `portals.css`) + `assets/js/` (`auth.js`, `visitor.js`, `police.js`, `admin.js`) + `.htaccess` | Visitor (`M-1..M-7`), Police (`M-8..M-12`), Employee (`M-18`), Admin (`M-13..M-22`), Shared Auth, HTTP->HTTPS redirect. |
| `src/` | 39 namespaced classes (`Cvms\Admin`, `Auth`, `Core`, `Gate`, `Integration`, `Notification`, `Ocr`, `Pass`, `Staff`, `Visitor`) + `bootstrap.php` | Domain services, RBAC/CSRF middleware, vault, pure-PHP QR/PDF encoders, manual case validation. |
| `storage/` | `vault/`, `staging/`, `logs/php_errors.log`, `backups/`, `.qr_secret.key`, `.htaccess` | Non-webroot encrypted/protected document storage, logs, QR HMAC key (`403` blocked via Apache). |
| `scripts/` | `seed_super_admin.php`, `backup_db.ps1`, `verify_backup_restore.ps1`, `.htaccess` | Bootstrap seeding & verified `pg_dump` backup tooling. |
| `tests/` | 8 QA suites (`Phase4..Phase9`, `Phase10Security`, `Phase10PostgresPerf`) + `.htaccess` | 7 SQLite mirror suites (322 tests) + 1 live PostgreSQL transaction-rolled-back QA suite. |
| `docs/` | `phase-1/` through `phase-11/` (including `phase-2/prototype/`) | Phase architecture, SRS, UI prototype, DB/Security specs, user manuals. |

**Codebase Integrity Checks:**
- Total PHP files linted: `96` (`0` syntax errors).
- Total JS files syntax-checked via `node --check`: `4` (`0` syntax errors).
- Zero missing DOM IDs cross-referenced between `visitor.js` / `police.js` / `admin.js` and PHP templates.
- Zero auto-CNR lookup files remain (`MC-001` cleanly replaced automatic API retrieval with `ManualCaseService`).
- PHP Extensions verified: `pdo_pgsql=YES`, `pgsql=YES`, `pdo_sqlite=YES`, `fileinfo=YES`, `mbstring=YES`, `openssl=YES`, `json=YES`; `gd=NO` (not required: `QrMatrixEncoder` & `PassPdfRenderer` are pure PHP + `ext-zlib`), `tesseract.exe` absent locally (graceful manual fallback).

---

## 2. Module Implementation Status (`M-1` – `M-28`)

| Module | Portal / Area | Audited Implementation Status | Live DB / Environment Caveats |
| :--- | :--- | :--- | :--- |
| `M-1` | Home Page | Implemented (`public/index.php`, `public/visitor/index.php`) | Operational over HTTPS (`200 OK`). |
| `M-2` | Category Selection | Implemented (`public/visitor/select-category.php`, `visitor.js`) | Maps `LITIGANT` vs `OTHERS` 5 subcategories. |
| `M-3` | Litigant Registration | Implemented (`litigant-register.php`, `VisitorRegistrationService`) | Live submit blocked on `evisitor_db` until migration `005` adds `case_records` columns; inline Litigant companion subform not in Phase 1 model (companions use `M-4` `OTHERS_WITNESS_COMPANION` per `PM-008`). |
| `M-4` | Others Registration | Implemented (`others-register.php`, `VisitorRegistrationService`) | Conditional fields & Observer approval gating complete. |
| `M-5` | Doc Upload & OCR | Implemented (`api-upload-ocr.php`, `DocumentVault`, `VisitorDocumentService`) | Magic-bytes, size, corrupt raster, unmasked Aadhaar rejection active; `M-25` live OCR degrades to manual due to absent Tesseract binary. |
| `M-6` | Pass Generation | Implemented (`PassGenerationService`, `QrMatrixEncoder`, `PassPdfRenderer`, `pass-view.php`, `pass-download.php`) | Pure-PHP PDF/PNG/SVG; live `loadPassForDisplay` blocked by `BUG-01` (`cr.verification_status`). |
| `M-7` | App Tracking | Implemented (`track.php`, `ApplicationTrackingService`) | Public tracking for valid apps blocked on live DB by `BUG-01` (`cr.verification_status`). |
| `M-8` | Police Auth & Reg | Implemented (`police/login.php`, `register.php`, `dashboard.php`) | `BUG-02` CSRF error throws HTTP `500` instead of `403` / inline alert. |
| `M-9..M-11` | QR Scanner / IN / OUT | Implemented (`police/scanner.php`, `api-scan-inspect.php`, `api-gate-confirm.php`, `GateScanService`) | `api-scan-inspect.php` impacted by `BUG-01` (`cr.verification_status`); live browser camera test blocked (`DevToolsActivePort` absent). |
| `M-12` | Police Scan History | Implemented (`police/scan-history.php`, `ScanHistoryService`) | Scoped to self (`403` IDOR block); `BUG-06` mobile `grid-column: span 3` + `BUG-08` UTC date boundary drift. |
| `M-13` | Admin Dashboard | Implemented (`admin/dashboard.php`, `api-dashboard-metrics.php`, `AdminAnalyticsService`) | Live DB metrics functional (`overview`, `charts`); inline `style=` blocked by `BUG-03` CSP. |
| `M-14` | Visitor Management | Implemented (`admin/visitors.php`, `visitor-detail.php`, `VisitorApprovalService`) | **`BUG-01` HTTP 500 on `visitors.php` (`cr.verification_status` missing in PG)**; no multi-page offset pagination implemented yet. |
| `M-15` | Live Occupancy | Implemented (`admin/occupancy.php`, `ScanHistoryService`) | Open `IN` without `OUT`; audited manual correction; never auto-closes. |
| `M-16` | Entry/Exit & Scans | Implemented (`admin/scan-history.php`, `ScanHistoryService`) | `BUG-08` date-range UTC midnight mismatch on PG. |
| `M-17` | Document Mgmt | Implemented (`admin/documents.php`, `document-stream.php`, `DocumentGovernanceService`) | Non-webroot vault stream & SHA-256 verification working; `target="_blank"` lacks `noopener`. |
| `M-18` | Employee Mgmt | Implemented (`employee/*`, `admin/employees.php`, `EmployeeRegistrationService`) | Compulsory org doc upload + manual Admin checkbox gate. |
| `M-19` | Police Mgmt | Implemented (`admin/police.php`, `approvals.php`, `StaffApprovalService`) | Full approve/reject/suspend/deactivate/reactivate + gate assignment. |
| `M-20` | Reports & Analytics | Implemented (`admin/reports.php`, `report-export.php`, `AdminAnalyticsService`) | 8 Phase 1 reports + CSV formula sanitization working; `BUG-05` deprecated "Official CNR Verified" column; dedicated 9th "Court-wise" report not built. |
| `M-21` | Audit Logs | Implemented (`admin/audit-logs.php`, `AuditLogQueryService`, `AuditLogger`) | Immutable DB triggers verified (`UPDATE`/`DELETE` blocked). |
| `M-22` | System Settings | Implemented (`admin/settings.php`, `SystemSettingsService`) | Locked/sensitive role controls verified; DB still has `cnr.integration_enabled=true` until migration `005`. |
| `M-23` | Auth & RBAC | Implemented (`AuthService`, `SessionManager`, `RbacService`, `AuthMiddleware`, `PasswordResetService`) | Argon2id, HttpOnly/Secure/SameSite=Lax, lockout (`423`), idle timeout; `BUG-02` CSRF `500` on auth forms + `BUG-04` CSS 404 on `super-admin.php` 403. |
| `M-24` | Case Info Handling | Implemented (`ManualCaseService`, `CaseVerificationClassifier`) | Manual entry & 16-char syntax check only; Case Hearing official verification policy requires stakeholder sign-off (`005_manual_case_entry.sql`). |
| `M-25` | OCR Engine | Implemented (`TesseractCliOcrAdapter`, `AadhaarPrivacyParser`) | Privacy regex & failure fallback complete; Tesseract binary not installed on host. |
| `M-26` | QR Validation | Implemented (`QrTokenService`, `QrMatrixEncoder`, `GateScanService`) | HMAC-SHA256 signed non-PII token, timing-safe comparison, nonce replay prevention. |
| `M-27` | Notifications | Implemented (`NotificationService`) | Audit/queue ledger active; external SMTP/SMS gateway unconfigured locally (`SKIPPED_DISABLED`). `Phase4AuthRoleTest` fixture misses `notifications` table (`BUG-09`). |
| `M-28` | DB & Security Mgmt | Implemented (`Database`, `Security`, `.htaccess`, PG triggers) | Parameterized SQL, immutable triggers, `.htaccess` 403 protection confirmed; `BUG-03` overly strict `style-src 'self'` CSP header blocks inline `style=` attributes. |

---

## 3. Architectural, Integration & Schema Issues Identified Pre-Fix

1. **`BUG-01` [Critical — Live DB Drift]:** `database/migrations/005_manual_case_entry.sql` has not been executed on `evisitor_db` (tables owned by `postgres`; runtime role `cvms_app` lacks `ALTER TABLE` ownership). Consequently live `Phase10PostgresPerfAndQaTest.php` fails at `PG-FUNC-05` (`SQLSTATE[42703]: Undefined column cr.verification_status`) and M-14 `/admin/visitors.php`, M-6, M-7, M-9/M-10/M-11 break whenever `case_records` new columns are accessed. **Action required:** `postgres` DBA must apply `005_manual_case_entry.sql`.
2. **`BUG-02` [High — Auth Error Handling]:** Missing `catch (AuthException)` in `admin/login.php`, `police/login.php`, `police/register.php`, `employee/login.php`, `employee/register.php`, `auth/forgot-password.php`, `auth/reset-password.php`, `auth/logout.php` turns expired/invalid CSRF (`403`) into HTTP `500 — System Error`.
3. **`BUG-03` [High — CSP vs Styles]:** `Security::sendSecurityHeaders()` emits `style-src 'self'` while templates contain 499 inline `style="..."` layout attributes (`admin/login.php` centered card width, flex groups, margins), causing browsers to block inline styling.
4. **`BUG-04` [Medium — Broken Error CSS]:** `public/admin/super-admin.php:127` passes `$base . '/admin/dashboard.php'` into `View::renderAccessDenied()`, making `dirname($homeUrl) . '/assets/css'` resolve to 404 `/admin/assets/css`.
5. **`BUG-05` [Medium — Stale `MC-001` Metric]:** `AdminAnalyticsService::buildCategoryReport()` reports `"Official CNR Verified"` / `"CNR Verified"` instead of manual case entry tracking.
6. **`BUG-06` [Medium — Responsive Overflow]:** `police/scan-history.php` uses `grid-column: 1 / span 3` inside `.grid-4` without responsive reset on mobile, `.cvms-card__header` lacks `flex-wrap: wrap`, and file inputs inside `.cvms-dropzone` lack `max-width: 100%`.
7. **`BUG-07` [Medium — Tabnabbing Protection]:** Seven `target="_blank"` document/pass links in `public/admin/` omit `rel="noopener noreferrer"`.
8. **`BUG-08` [Medium — Date Filter Timezone Drift]:** `ScanHistoryService::queryScanLogs()` and `getMovementLedger()` pass naive `00:00:00` date strings to PostgreSQL (`SET TIME ZONE 'UTC'`), offsetting IST calendar filter boundaries by `+05:30`.
9. **`BUG-09` [Low — Test Fixture Warning]:** `tests/Phase4AuthRoleTest.php` omits `notifications` & `notification_attempts` in its SQLite schema, logging spurious warnings to `storage/logs/php_errors.log`.
10. **Scope / Missing Pagination & Feature Clarifications:**
    - `M-14` (`visitors.php`) uses bounded `LIMIT 200` without multi-page `OFFSET` navigation (we can safely add `offset` / page controls without breaking compatibility).
    - `Workflow B` (Companion = Yes/No inline on Litigant) is modeled under `M-4` (`Witness Companion`, `PM-008`), not `M-3` (`Litigant`).
    - `M-20` ("Court-wise reports") is not implemented beyond the 8 Phase 1 reports.
