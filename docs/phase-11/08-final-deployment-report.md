# Phase 11 Handover: 8. Final Deployment Verification Report & Acceptance Checklist

**Environment Target:** Local Windows 11 Production Deployment (`XAMPP Apache 2.4.71 / PHP 8.3.37 + PostgreSQL 19.0`)  
**Deployment Configuration Status:** Hardened (`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, rotated 64-char hex `QR_HMAC_SECRET`, non-webroot logging & `.htaccess` lockdowns)  
**Final Project Acceptance Status:** **Awaiting Stakeholder Confirmation & One-Time `005_manual_case_entry.sql` Owner Migration**

---

## 1. Environment Hardening & Configuration Verification

1. **Production Environment ([`config/.env`](../../config/.env)):**
   - `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`.
   - `QR_HMAC_SECRET` rotated to a fresh 64-character CSPRNG hexadecimal key (`visitor_passes` count in `evisitor_db` verified as `0` prior to rotation).
   - `CASE_MODE=MANUAL_ONLY` (external `CNR_API_*` keys removed per `MC-001`).
   - Least-privilege DB credential retained (`cvms_app` connecting to `evisitor_db` on `127.0.0.1:5432`).
2. **Apache HTTPS & Webroot Security ([`public/.htaccess`](../../public/.htaccess), [`storage/.htaccess`](../../storage/.htaccess)):**
   - Verified `http://localhost/E-visitor%20pass/public/admin/login.php` returns `307 Temporary Redirect` -> `https://localhost/E-visitor%20pass/public/admin/login.php`.
   - Verified response headers on `https://localhost/E-visitor%20pass/public/admin/login.php`: `HTTP 200`, `Set-Cookie: CVMS_SESSID=...; path=/; secure; HttpOnly; SameSite=Lax`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Permissions-Policy: camera=(self), microphone=(), geolocation=()`, strict `Content-Security-Policy` (`script-src 'self'`).
   - Verified `403 Forbidden` across `9` sampled non-public resources: `config/.env`, `config/.env.example`, `database/schema.sql`, `database/migrations/005_manual_case_entry.sql`, `src/bootstrap.php`, `scripts/backup_db.ps1`, `storage/backups/`, `storage/logs/php_errors.log`, and `docs/phase-11/01-project-overview.md`.
   - Configured [`src/bootstrap.php`](../../src/bootstrap.php) to suppress `display_errors` when `APP_DEBUG=false` and route PHP error logs outside webroot to `storage/logs/php_errors.log`.

---

## 2. Production Verification & Automated Suite Results (Post-Final Hardening)

| Verification Check | Target & Conditions | Result | Observed Details |
|---|---|---|---|
| **Backup & Checksum Verification** | [`scripts/backup_db.ps1`](../../scripts/backup_db.ps1) + [`scripts/verify_backup_restore.ps1`](../../scripts/verify_backup_restore.ps1) | **PASS** | Created `evisitor_db_20261217_133201.dump` (`158652` bytes) & `.sql` (`130143` bytes); SHA-256 checksum verified; `pg_restore --list` verified `38` schema tables, `38` table data entries, `14` triggers. |
| **PHP Syntax Lint (`php -l`)** | `src/`, `public/`, `scripts/`, `config/`, `tests/` | **PASS** | `96` PHP files linted, `0` errors. |
| **CSP Audit** | `public/**/*.php` | **PASS** | `CSP_INLINE_HITS=0` (zero inline `<script>` or `on*=` attributes). |
| **HTTPS Live Routes** | `15` sampled `public/` entrypoints over HTTPS | **PASS** | `13` HTTP `200` (`index.php`, Visitor Portal routes, Login/Register pages, `forgot-password.php`); `2` HTTP `302` auth redirects (`police/scanner.php`, `admin/dashboard.php`); `0` HTTP `500` errors. |
| **Password Recovery Prod Check** | `POST /auth/forgot-password.php` in `APP_ENV=production` | **PASS** | Zero reset token link emitted (`FORGOT_PW_DEV_TOKEN_LEAK` false). |
| `Phase4AuthRoleTest.php` | SQLite PDO Mirror | **PASS** | `47 Passed \| 0 Failed` |
| `Phase5VisitorRegistrationTest.php` | SQLite PDO Mirror + OCR Double (`M-24` Manual Case) | **PASS** | `46 Passed \| 0 Failed` |
| `Phase6PassTrackingTest.php` | SQLite PDO Mirror | **PASS** | `50 Passed \| 0 Failed` |
| `Phase7GateScanningTest.php` | SQLite PDO Mirror | **PASS** | `45 Passed \| 0 Failed` |
| `Phase8AdminModulesTest.php` | SQLite PDO Mirror | **PASS** | `59 Passed \| 0 Failed` |
| `Phase9EndToEndIntegrationTest.php` | SQLite PDO Mirror + Doubles (`INT-01`–`INT-46`) | **PASS** | `47 Passed \| 0 Failed` |
| `Phase10SecurityAndAttackQaTest.php` | SQLite PDO Mirror + Doubles (`SEC-01`–`SEC-08`) | **PASS** | `28 Passed \| 0 Failed` |
| **Total SQLite Suite Assertions** | **`Phase4`–`Phase10Sec` (Post-Hardening)** | **PASS** | **`322 Passed \| 0 Failed`** |

---

## 3. Open Action & Scope Disclosures Before Final Sign-Off

1. **Pending Owner-Level Database Migration (`005_manual_case_entry.sql`):**
   - Least-privilege app user `cvms_app` cannot alter table `case_records` (`SQLSTATE[42501]: must be owner of table case_records`). On live `evisitor_db`, `case_records` currently holds the `23` original schema columns without `verification_status`, `data_source`, `case_type`, `case_status`, etc.
   - As a result, [`tests/Phase10PostgresPerfAndQaTest.php`](../../tests/Phase10PostgresPerfAndQaTest.php) and live queries selecting `cr.verification_status` (e.g., `admin/visitors.php`, `admin/visitor-detail.php`, `visitor/track.php`, `visitor/pass-view.php`, and new Litigant registrations) fail with `Undefined column cr.verification_status` until the table owner (`postgres`) applies [`database/migrations/005_manual_case_entry.sql`](../../database/migrations/005_manual_case_entry.sql):
     ```powershell
     & "C:\Program Files\PostgreSQL\19\bin\psql.exe" -h 127.0.0.1 -p 5432 -U postgres -d evisitor_db -f "database\migrations\005_manual_case_entry.sql"
     ```
2. **External Host Dependencies:**
   - Local `tesseract.exe` binary and SMTP/SMS gateways remain unconfigured (`OCR_ENGINE` degrades cleanly to manual review; `NotificationService` records `SKIPPED_DISABLED`).
   - Full live temporary DB restoration (`verify_backup_restore.ps1 -TestLiveRestore`) requires a `CREATEDB`-privileged role such as `postgres`; `cvms_app` archive verification validated SHA-256 and `pg_restore --list` contents cleanly.
   - Live browser visual/camera hardware tests were not executed via Chrome DevTools MCP (`DevToolsActivePort` inactive on workstation).

---

## 4. Complete Phase 11 Handover Documentation Index

1. [`01-project-overview.md`](./01-project-overview.md) — Project Overview & `MC-001` Manual Case Change Summary
2. [`02-system-architecture.md`](./02-system-architecture.md) — System Architecture Diagram & Security Layers
3. [`03-complete-28-module-documentation.md`](./03-complete-28-module-documentation.md) — Complete `M-1` through `M-28` Reference
4. [`04-database-er-and-setup-guide.md`](./04-database-er-and-setup-guide.md) — PostgreSQL ER Diagram & Setup Guide
5. [`05-installation-and-configuration-guide.md`](./05-installation-and-configuration-guide.md) — Windows XAMPP/PG19 Installation & Config Guide
6. [`06-user-manuals.md`](./06-user-manuals.md) — Visitor, Police, and Admin User Manuals
7. [`07-maintenance-backup-and-troubleshooting.md`](./07-maintenance-backup-and-troubleshooting.md) — Maintenance, Backup & Recovery, and Troubleshooting Guide
8. [`08-final-deployment-report.md`](./08-final-deployment-report.md) — Final Phase 11 Deployment Report & Acceptance Gate
