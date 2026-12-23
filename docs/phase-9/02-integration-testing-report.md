# Phase 9: End-to-End Integration Testing Report

## 1. Test Execution Summary

All static checks, live Apache HTTPS checks, and SQLite end-to-end suites (`Phase4` through `Phase10Security`) were updated and executed cleanly following `MC-001` (Manual Case Entry removal of automatic external CNR API retrieval).

| Verification Layer | Scope & Environment | Outcome | Observed Counts / Notes |
|---|---|---|---|
| PHP Syntax Lint (`php -l`) | All PHP files across `public/`, `src/`, `config/`, `scripts/` | **PASS** | `0` syntax errors |
| CSP Inline Script/Handler Audit | All PHP templates under `public/` | **PASS** | `0` inline script/handler matches (`script-src 'self'`) |
| Live Apache HTTPS Probes | Public & auth routes + `storage/logs` lockdown | **PASS** | `200` on public entry routes, `403` on `/storage/` |
| Phase 4 Auth & RBAC (`Phase4AuthRoleTest.php`) | SQLite PDO Mirror | **PASS** | `47` Passed, `0` Failed |
| Phase 5 Visitor Reg & OCR (`Phase5VisitorRegistrationTest.php`) | SQLite PDO Mirror + OCR double (`M-24` Manual Case) | **PASS** | `46` Passed, `0` Failed |
| Phase 6 Pass & Tracking (`Phase6PassTrackingTest.php`) | SQLite PDO Mirror | **PASS** | `50` Passed, `0` Failed |
| Phase 7 Gate Scanning (`Phase7GateScanningTest.php`) | SQLite PDO Mirror | **PASS** | `45` Passed, `0` Failed |
| Phase 8 Admin Modules (`Phase8AdminModulesTest.php`) | SQLite PDO Mirror | **PASS** | `59` Passed, `0` Failed |
| **Phase 9 Unified E2E (`Phase9EndToEndIntegrationTest.php`)** | **SQLite PDO Mirror + OCR/Notify doubles across full `cvms_container()` (`INT-01`–`INT-46`)** | **PASS** | **`47` Passed, `0` Failed** |

Total across SQLite suites (`Phase4`–`Phase9`, post-`MC-001` update): **294 Passed | 0 Failed**.

---

## 2. Phase 9 End-to-End Integration Cases (`INT-01` – `INT-46`)

Verified in [`tests/Phase9EndToEndIntegrationTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase9EndToEndIntegrationTest.php):

- **Unified Container & Role Resolution (`INT-01`–`INT-04`):** Verified all `35` container keys resolve via `cvms_container()`, default unauthenticated visitor context receives `PUBLIC_VISITOR`, Super Admin creates an operational Admin account (`M-23`) and secondary active gate `GATE_EAST_2` returning persisted `gate_id` (`M-22`).
- **Staff Onboarding, Approvals & Notifications (`INT-05`–`INT-13`):**
  - Blocked `PENDING_VERIFICATION` Police and Employee logins prior to Admin review.
  - Verified Admin inspection of vaulted non-webroot Employee authorization document (`M-17` + `M-18`) and Police Gate 2 assignment (`M-19`).
  - Confirmed `NotificationService` (`M-27`) persisted `POLICE_ACCOUNT_APPROVED`, `EMPLOYEE_ACCOUNT_APPROVED`, and `STAFF_PASSWORD_RESET_REQUESTED` records in `notifications` + `notification_attempts` with `recipient_user_id`.
  - Executed Employee single-use password reset flow and login, plus verified HTTP `403` `AuthException` blocks when Employee tries Police or Admin routes.
- **Standard Litigant Full Loop (`INT-14`–`INT-27`):**
  - Verified `case_management.mode = 'MANUAL_ONLY'` (`M-24`), conditional manual case submission, OCR extraction (`M-25`), auto-issued M-6 pass (`PASS_GENERATED`, labeled `MANUALLY_ENTERED` and never `"Officially Verified"`), and selective M-7 exclusion for non-approval apps.
  - Cleared session `active_gate_id` on the officer context and verified `GateScanService::resolveActiveGate()` cleanly resolves `police_profiles.assigned_gate_id` (`East Gate 2`).
  - Verified Gate IN (`ENTRY_CONFIRMED`), live Admin Dashboard (`currently_inside_campus = 1`) and Live Occupancy (`M-15`) consistency, same-QR Gate OUT (`EXIT_CONFIRMED`), and automatic single-visit pass closure (`COMPLETED`).
- **Admin-Approval Observer Flow & Revocation (`INT-28`–`INT-34`):**
  - Confirmed Ongoing Court Observer remains `SUBMITTED` without premature pass issuance, tracks via `M-7`, unlocks pass after Admin doc review (`M-17`) and approval (`M-14`), is blocked immediately at Police gates after Admin pass revocation (`REVOKED`), and increments Police own scan history (`M-12`).
- **Dynamic M-22 Settings Synchronization & Analytics (`INT-35`–`INT-46`):**
  - Updated `doc.allowed_mime_types` to `["image/png"]` and rebuilt `cvms_container()` -> confirmed PDF upload rejected cleanly via synchronized `DocumentVault`.
  - Enabled `campus.maintenance_mode = true` -> confirmed `VisitorDocumentService` and `VisitorRegistrationService` block new registrations while `M-7` tracking remains accessible; restored `false`.
  - Verified `AdminAnalyticsService::getDashboardOverview()`, `FAILED_SCANS` report (`M-20`), and `AuditLogQueryService::queryAuditLogs()` (`M-21`) match actual database records cleanly.

---

## 3. Environment Notes & Known External Boundaries

1. **Test Scope Clarification:** The automated `Phase4`–`Phase9` test suites run against an in-memory SQLite PDO schema mirror with deterministic OCR (`Phase9OcrDouble`) and notification (`Phase9NotifyDouble`) doubles to avoid mutating live data (`M-24` runs natively via `ManualCaseService`). *(Live PostgreSQL execution of new `005_manual_case_entry.sql` columns awaits PostgreSQL `postgres` owner migration run on existing instances.)*
2. **Runtime Diagnostic Resolved:** Earlier Apache `500 — System Error` issues were resolved cleanly (`pdo_pgsql` loaded, manual-case refactor completed across all PHP templates, production `display_errors=0` suppression enabled); live Apache 2.4.71 / PHP 8.3.37 serves HTTP `200 OK` across all public endpoints.
3. **External Services:** Local XAMPP runtime disables PHP `gd` (passes render QR SVG/PNG/PDF via pure-PHP encoders without requiring `gd`), has no local `tesseract` CLI configured (degrades gracefully to manual OCR review), external CNR API integration has been retired in favor of `ManualCaseService`, and `NotificationService` records `SKIPPED_DISABLED` without blocking pass generation.
