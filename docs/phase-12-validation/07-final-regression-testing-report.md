# 07. Final Regression Testing Report — Court Visitor Management System (CVMS)

**Regression Run Date:** 2026-12-22 (Executed After Final Bug-Fix Edits)  
**Fixes Covered:** `BUG-02` through `BUG-11` + safe `M-14` offset pagination (Core, Admin, Gate, Staff, Portals, CSS, JS, and Test Suites).

---

## 1. Post-Fix Regression Test Execution Summary

| Verification Suite / Tool | Scope Covered | Latest Post-Edit Result | Status |
| :--- | :--- | :--- | :--- |
| **`php -l` Recursive Lint** | All `96` `.php` files across `config/`, `public/`, `src/`, `scripts/`, `tests/` | `LINT_CHECKED=96 FAILED=0` | **PASS** |
| **`node --check` JS Syntax** | `admin.js`, `auth.js`, `police.js`, `visitor.js` | `4/4 EXIT=0` | **PASS** |
| **`scratch/verify_auth_js.mjs`** | Client-side `auth.js` password validation (Test Group B matrix + field preservation + live recovery) | `8 / 8 PASS` (`NODE_EXIT=0`) | **PASS** |
| **`tests/Phase4AuthRoleTest.php`** | `M-23` Auth, Argon2id, RBAC, CSRF, Reset, Lockout, Triggers, `BUG-09` Fixture, **`BUG-11` PoliceReg Weak/Strong Matrix** | `Passed: 54 \| Failed: 0` (`EXIT=0`) | **PASS** |
| **`tests/Phase5VisitorRegistrationTest.php`** | `M-2`, `M-3`, `M-4`, `M-5`, `M-24`, `M-25` | `Passed: 46 \| Failed: 0` (`EXIT=0`) | **PASS** |
| **`tests/Phase6PassTrackingTest.php`** | `M-6`, `M-7`, `M-26`, `M-27` (non-blocking) | `Passed: 50 \| Failed: 0` (`EXIT=0`) | **PASS** |
| **`tests/Phase7GateScanningTest.php`** | `M-8`..`M-12`, `M-15`, `M-16`, `BUG-08` Local Date Boundary Fix | `Passed: 45 \| Failed: 0` (`EXIT=0`) | **PASS** |
| **`tests/Phase8AdminModulesTest.php`** | `M-13`..`M-22`, `BUG-05`, `M-14` Pagination, `BUG-08` Ledger Dates, **`BUG-10` Status-Gated Gate Assignment & Revocation** | `Passed: 72 \| Failed: 0` (`EXIT=0`) | **PASS** |
| **`tests/Phase9EndToEndIntegrationTest.php`** | Full 3-Portal Unified Integration (`INT-01`..`INT-46`) | `Passed: 47 \| Failed: 0` (`EXIT=0`) | **PASS** |
| **`tests/Phase10SecurityAndAttackQaTest.php`** | SQLi, XSS, Upload Spoofing, Aadhaar, IDOR, CSRF, Replay, Triggers, Lockout | `Passed: 28 \| Failed: 0` (`EXIT=0`) | **PASS** |
| **`scratch/apache_live_qa.php`** | HTTPS redirect, 8 `.htaccess` `403`s, 7 assets (`auth.js` 4,141 B), Headers/CSP, `12` CSRF `403`s, IDOR, upload blocks | `42/42` Probes Matched Expected (`APACHE_EXIT=0`) | **PASS** |
| **`scratch/verify_bug1_bug2_live.php`** | Live PostgreSQL 19.0 rolled-back tx (Test Groups A & B) + live HTTPS `police/register.php` weak-password POSTs & direct `assign_gate` check | `21 / 21 PASS` (`LIVE_EXIT=0`) | **PASS** |
| **`scratch/verify_admin_police_html.php`** | Rendered `public/admin/police.php` HTML rows across `ACTIVE`, `PENDING_VERIFICATION`, `REJECTED`, `DEACTIVATED` | `4 / 4 PASS` (`UI_HTML_EXIT=0`) | **PASS** |
| **`scratch/pg_crud_check.php`** | Live PostgreSQL `INSERT/SELECT/UPDATE/DELETE`, FK, Unique, Audit Triggers, Aadhaar Trigger, Locked Settings Trigger | `9 / 9 PASS` (`CRUD_EXIT=0`, rolled back) | **PASS** |
| **`tests/Phase10PostgresPerfAndQaTest.php`** | Live PostgreSQL End-to-End Scenarios | `4 Passed` (`PG-FUNC-01..04`); Fatal abort at `PG-FUNC-05` (`BUG-01`: `cr.verification_status` missing) | **PARTIAL / BLOCKED (`BUG-01`)** |

**Automated SQLite Aggregate:** `342 Passed | 0 Failed` across all 7 suites (`EXIT=0`).

---

## 2. Specific Fix-to-Regression Verification Notes

1. **`BUG-10` (M-19 Gate Assignment Guard & Revocation):** Verified across unit/SQLite (`Phase8AdminModulesTest` `72/0`), rendered `public/admin/police.php` table HTML (`verify_admin_police_html.php` `4/4`), live PostgreSQL 19.0 (`verify_bug1_bug2_live.php` + `Phase10PostgresPerfAndQaTest` `PG-FUNC-04`), and live HTTPS unauthenticated POST protection.
2. **`BUG-11` (M-8 Police Registration Password Validation & Form Retention):** Verified across Node VM DOM simulation (`verify_auth_js.mjs` `8/8`), `Phase4AuthRoleTest` (`54/0`), live PostgreSQL (`verify_bug1_bug2_live.php`), and live HTTPS JS-bypassed POST submission (`422` status, preserved field values, `.cvms-alert--danger` details, zero DB row created).
3. **`BUG-02`–`BUG-09` & `M-14` Pagination:** All prior validation fixes remain passing (`apache_live_qa.php` `42/42`, `Phase7` `45/0`, `Phase9` `47/0`, `Phase10Security` `28/0`), with zero errors logged in `storage/logs/php_errors.log` on `2026-12-22`.
4. **Live Pre-Existing DB Preservation:** Confirmed pre-existing PostgreSQL data (`SADM-001`, `SAM-123`, `CVMS-20261215-961FFCDB`, 2 vault PNGs) remains untouched; all live DB tests used rolled-back transactions.
