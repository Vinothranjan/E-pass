# Phase 8 Testing & Verification Report (`M-13` – `M-22`)

**System:** Court Visitor Management System (CVMS)  
**Verification Scope:** PHP 8.3.37 syntax lint across all workspace files, strict CSP inline-script audit, live PostgreSQL 19 (`evisitor_db`) read-only query verification across all 10 Admin modules, and full automated integration test suites (`Phase4`–`Phase8`).

---

## 1. Environment & Execution Scope

| Component | Observed Runtime Status | Notes |
|---|---|---|
| PHP Engine | PHP 8.3.37 (`C:\xampp\php\php.exe`, `pdo_pgsql` enabled) | Executed syntax lint (`97/97` files) and all 5 automated suites. |
| PostgreSQL 19 (`evisitor_db`) | **Connected** (`cvms_app@127.0.0.1:5432`) | Executed non-destructive read-only smoke test covering `M-13` overview + charts, all 8 `M-20` reports, `M-14`–`M-19`, `M-21`, and `M-22` queries with `0` errors. |
| Write-Mutating Integration Suites (`Phase4`–`Phase8`) | Executed against **SQLite In-Memory PDO Mirror** | Avoided writing synthetic test users/logs into live `evisitor_db`; SQLite mirror matches `database/schema.sql` constraints, indexes, and append-only triggers. |
| XAMPP Apache (`httpd`) | Not running during final HTTP check (`Get-Process httpd` empty) | Start Apache in XAMPP Control Panel to interactively browse `/E-visitor%20pass/public/admin/dashboard.php` and verify Canvas charts visually. |

---

## 2. Static & Live Database Read Checks (Post-Final-Edit)

1. **PHP Syntax Lint (`php -l`) across all 97 PHP files** (`config/`, `scripts/`, `src/`, `public/`, `tests/`):
   - Result: **97 / 97 files passed**, `0` errors.
2. **Strict CSP Audit** (`Select-String` across `public/**/*.php` for `<script` and `\bon[a-z]+\s*=`):
   - Result: **0 matches** (`admin.js`, `police.js`, `visitor.js`, `auth.js` loaded externally via `Layout`).
3. **Live PostgreSQL 19 (`evisitor_db`) Read-Only Smoke Test:**
   - `AdminAnalyticsService::getDashboardOverview()` (`21` keys) & `getDashboardCharts()` (`6` categories): **PASS**
   - `AdminAnalyticsService::generateReport()` for all 8 report types (`DAILY_VISITORS`, `WEEKLY_VISITORS`, `MONTHLY_VISITORS`, `CATEGORY_DISTRIBUTION`, `ENTRY_EXIT_SUMMARY`, `POLICE_ACTIVITY`, `FAILED_SCANS`, `CAMPUS_OCCUPANCY`): **PASS**
   - `DocumentGovernanceService::listDocuments()`, `AuditLogQueryService::queryAuditLogs()`, `SystemSettingsService::listAllSettings()` (`30` settings) & `listAllGates()` (`1` gate), `VisitorApprovalService::listApplications()`, `StaffApprovalService::listPoliceRequests()` & `listEmployeeRequests()`, `ScanHistoryService::getLiveCampusOccupancy()`: **PASS**

---

## 3. Automated Integration Test Suites (Post-Final-Edit)

All 5 suites executed sequentially after final code edits, totaling **249 assertions passed, 0 failed**:

| Suite File | Scope Covered | Passed | Failed |
|---|---|---:|---:|
| `tests/Phase4AuthRoleTest.php` | Auth, Argon2id, 5-role RBAC, staff approval gates, CSRF, password reset, lockouts, immutable `audit_logs` | 47 | 0 |
| `tests/Phase5VisitorRegistrationTest.php` | Litigant & Others registration, unmasked Aadhaar rejection, OCR diff, CNR fallback, `M-7` selective tracking | 44 | 0 |
| `tests/Phase6PassTrackingTest.php` | `M-6` pass issuance, idempotency, pure-PHP QR/PDF export, `M-7` status tracking, revocation & expiry | 54 | 0 |
| `tests/Phase7GateScanningTest.php` | `M-8`–`M-12`, `M-15`/`M-16` QR scanning, IN/OUT confirmation, concurrency, IDOR, occupancy corrections | 45 | 0 |
| `tests/Phase8AdminModulesTest.php` | `M-13`–`M-22` KPIs, charts, filters, movement history, doc verification/purge guards, staff lifecycle, 8 report suites + CSV escaping, settings locks/masking, audit query/triggers | 59 | 0 |
| **Total** | **Phases 4 – 8 Full Coverage (SQLite Mirror)** | **249** | **0** |

---

## 4. Defect Caught & Fixed During Final Verification

- **`tests/Phase6PassTrackingTest.php` Schema Mirror Update:**  
  Because `M-14` (`VisitorApprovalService::getApplicationDetail()`) now queries `campus_movements` and `campus_gates` to display visitor movement history on the application dossier, the Phase 6 test harness needed `campus_gates` and `campus_movements` tables added to its in-memory SQLite mirror. Added both tables and verified all 54 Phase 6 assertions pass.
