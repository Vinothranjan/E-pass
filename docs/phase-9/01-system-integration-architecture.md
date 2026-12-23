# Phase 9: Unified System Integration Architecture (`M-1` through `M-28`)

## 1. Objective & Architecture Overview

Phase 9 unifies the **Visitor Portal (`M-1`–`M-7`)**, **Police Portal (`M-8`–`M-12`)**, **Admin Portal (`M-13`–`M-22`)**, **Backend Services (`M-23`–`M-28`)**, and **PostgreSQL (`evisitor_db`)** through a single dependency-injected application container (`cvms_container()` in [`src/bootstrap.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/bootstrap.php)).

```mermaid
flowchart LR
    VP["Visitor Portal (M-1..M-7)"] -->|POST + CSRF| VREG["VisitorRegistrationService"]
    VREG --> CNR["ManualCaseService (M-24)"]
    VREG --> OCR["VisitorDocumentService + TesseractCliOcrAdapter (M-25)"]
    OCR --> VAULT["DocumentVault (M-28 Non-Webroot Storage)"]
    VREG -->|"Auto / Approved"| PASS["PassGenerationService + QrTokenService (M-6 / M-26)"]
    PASS --> NOTIF["NotificationService (M-27)"]
    AP["Admin Portal (M-13..M-22)"] -->|"Approve / Revoke / Settings"| DB[("PostgreSQL evisitor_db (38 Tables)")]
    VREG --> DB
    PASS --> DB
    PP["Police Portal (M-8..M-12)"] -->|QR Inspect & Confirm IN/OUT| GATE["GateScanService (M-9..M-11)"]
    GATE --> DB
    DB -->|"Live KPIs, Occupancy, Reports, Audit"| AP
    TRACK["M-7 Tracking"] --> DB
```

---

## 2. Complete 18-Task Integration Matrix

| # | Integration Domain | Connected Portals & Entry Routes | Unified Backend Service(s) (`cvms_container()`) | PostgreSQL Persistence |
|---|---|---|---|---|
| 1 | Visitor Portal (`M-1`–`M-5`) | [`public/index.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/index.php), [`public/visitor/select-category.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/select-category.php), [`litigant-register.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/litigant-register.php), [`others-register.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/others-register.php) | `visitorCatalog`, `visitorReg`, `visitorDocs`, `manualCase` | `visitor_categories`, `visit_purposes`, `visitor_persons`, `visitor_applications`, `litigant_application_details`, `others_application_details`, `application_status_history` |
| 2 | Police Portal (`M-8`–`M-12`) | [`public/police/register.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/police/register.php), [`login.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/police/login.php), [`dashboard.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/police/dashboard.php), [`scanner.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/police/scanner.php), [`scan-history.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/police/scan-history.php) | `policeReg`, `auth`, `gateScan`, `scanHistory` | `police_profiles`, `users`, `campus_movements`, `scan_logs` |
| 3 | Admin Portal (`M-13`–`M-22`) | [`public/admin/dashboard.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/dashboard.php) through [`settings.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/settings.php) & [`super-admin.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/super-admin.php) | `adminAnalytics`, `visitorApprovals`, `staffApprovals`, `docGovernance`, `auditQuery`, `systemSettings`, `superAdmin` | All visitor, staff, gate, document, report, and setting tables |
| 4 | Authentication (`M-23`) | Admin, Police, Employee logins, [`public/auth/forgot-password.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/auth/forgot-password.php), [`reset-password.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/auth/reset-password.php), [`logout.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/auth/logout.php) | `auth`, `sessions`, `passwordReset`, `hasher`, `rateLimiter` | `users`, `user_sessions`, `password_reset_tokens`, `security_rate_limits` |
| 5 | Role-Based Permissions | Protected routes across Admin, Police, Employee portals & JSON APIs | `rbac`, `middleware` (`AuthMiddleware::requireAccess`, `requireCsrf`) | `roles`, `permissions`, `role_permissions`, `user_roles` |
| 6 | PostgreSQL Database (`M-28`) | All runtime web routes and services | `db` (`Database::connect()` via `PDO pgsql`) | 38 tables, triggers (`audit_logs`, `scan_logs`, Aadhaar masking), partial unique indexes |
| 7 | Manual Case Info (`M-24`) | [`litigant-register.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/litigant-register.php), [`visitor-detail.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/visitor-detail.php) | `manualCase` (`ManualCaseService`) | `case_records`, `audit_logs` |
| 8 | OCR & Aadhaar Privacy (`M-25`) | [`public/visitor/api-upload-ocr.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/api-upload-ocr.php), [`staged-preview.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/staged-preview.php) | `visitorDocs`, `aadhaarParser`, `TesseractCliOcrAdapter` | `ocr_jobs`, `ocr_reviews` |
| 9 | Document Storage (`M-5`, `M-17`) | Visitor staging, Employee auth upload ([`public/employee/register.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/employee/register.php)), [`public/admin/documents.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/documents.php), [`document-stream.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/document-stream.php) | `vault` (`DocumentVault`), `docGovernance` | `documents`, `document_access_logs` |
| 10 | Pass Generation (`M-6`) | [`public/visitor/submission-result.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/submission-result.php), [`pass-view.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/pass-view.php), [`pass-download.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/pass-download.php) | `passService`, `passHandoff`, `qrEncoder`, `pdfRenderer` | `visitor_passes`, `pass_status_history`, `pass_downloads`, `daily_counters` |
| 11 | QR Validation (`M-9`, `M-26`) | [`public/police/api-scan-inspect.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/police/api-scan-inspect.php) | `qrTokens` (`QrTokenService`), `gateScan` (`GateScanService`) | `visitor_passes`, `scan_logs` |
| 12 | Application Tracking (`M-7`) | [`public/visitor/track.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/track.php) | `appTracking` (`ApplicationTrackingService`) | `visitor_applications`, `application_status_history`, `case_records`, `visitor_passes` |
| 13 | Notifications (`M-27`) | Visitor submission/approval/rejection/revocation, Staff approval/rejection/deactivation, Password resets | `notifications` (`NotificationService`) | `notifications`, `notification_attempts` |
| 14 | Entry & Exit Verification (`M-10`, `M-11`) | [`public/police/api-gate-confirm.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/police/api-gate-confirm.php) | `gateScan` (`GateScanService::confirmEntry`, `confirmExit`, `rejectEntryIdentityMismatch`, `flagExitDiscrepancy`) | `campus_movements` (partial unique open-entry indexes), `scan_logs`, `visitor_passes` |
| 15 | Police Scan History (`M-12`, `M-16`) | [`public/police/scan-history.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/police/scan-history.php), [`public/admin/scan-history.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/scan-history.php) | `scanHistory` (`ScanHistoryService`) | `scan_logs`, `campus_movements`, `campus_gates` |
| 16 | Live Campus Occupancy (`M-15`) | [`public/admin/occupancy.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/occupancy.php), [`public/admin/dashboard.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/dashboard.php) | `scanHistory` (`getLiveCampusOccupancy`, `recordAuthorizedExitCorrection`), `adminAnalytics` | `campus_movements`, `occupancy_corrections` |
| 17 | Reports & Analytics (`M-13`, `M-20`) | [`public/admin/dashboard.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/dashboard.php), [`api-dashboard-metrics.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/api-dashboard-metrics.php), [`reports.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/reports.php), [`report-export.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/report-export.php) | `adminAnalytics` (`AdminAnalyticsService`) | All transactional tables (`visitor_applications`, `campus_movements`, `scan_logs`, `users`, `documents`) |
| 18 | Audit Logs (`M-21`) | [`public/admin/audit-logs.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/admin/audit-logs.php) & transactional triggers across every portal | `audit` (`AuditLogger`), `auditQuery` (`AuditLogQueryService`) | Append-only `audit_logs` |

---

## 3. Phase 9 Cross-Portal Wiring Enhancements

During Phase 9 integration verification, the following cross-service gaps were identified and wired cleanly:

1. **Dynamic Upload Policy Sync (`M-22` → `DocumentVault`):**
   - [`src/bootstrap.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/bootstrap.php) now resolves `doc.max_upload_size_mb` (clamped `1`–`20` MB) and `doc.allowed_mime_types` (safely intersected against the configured server whitelist `image/jpeg`, `image/png`, `application/pdf`) directly from `SettingsRepository` when constructing `DocumentVault`.
2. **Scheduled Maintenance Mode Enforcement (`campus.maintenance_mode`):**
   - [`public/index.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/index.php) renders a maintenance warning notice when `campus.maintenance_mode = true`.
   - [`src/Core/View.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Core/View.php) (`renderMaintenanceNoticePage`) along with [`public/visitor/index.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/index.php), [`select-category.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/select-category.php), [`litigant-register.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/litigant-register.php), [`others-register.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/others-register.php), [`api-upload-ocr.php`](file:///c:/xampp/htdocs/E-visitor%20pass/public/visitor/api-upload-ocr.php), [`VisitorRegistrationService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Visitor/VisitorRegistrationService.php), and [`VisitorDocumentService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Ocr/VisitorDocumentService.php) enforce HTTP `503` / paused submission cleanly while preserving `M-7` tracking, existing `M-6` pass downloads, Police gate scanning (`M-9`–`M-11`), and Admin operations (`M-13`–`M-22`).
3. **Assigned Gate Continuity (`M-19` → `M-9`/`M-10`/`M-11`):**
   - [`src/Gate/GateScanService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Gate/GateScanService.php) (`resolveActiveGate`) now falls back to `police_profiles.assigned_gate_id` if an authenticated officer session lacks an overridden `active_gate_id`, before falling back to the lowest-ID active gate.
4. **Staff Lifecycle & Reset Notifications (`M-18`/`M-19`/`M-23` → `M-27`):**
   - [`src/Notification/NotificationService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Notification/NotificationService.php), [`src/Admin/StaffApprovalService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Admin/StaffApprovalService.php), and [`src/Auth/PasswordResetService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Auth/PasswordResetService.php) now record non-blocking `EMAIL`/`SMS` notifications for Police/Employee approval decisions (normalized to `POLICE_ACCOUNT_APPROVED`, `EMPLOYEE_ACCOUNT_APPROVED`, etc.) and staff password reset requests with `recipient_user_id` bound cleanly.
5. **Gate Creation ID & Review Validation (`M-19`/`M-22`):**
   - [`src/Admin/SystemSettingsService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Admin/SystemSettingsService.php) (`createGate`) now returns the persisted `gate_id`.
   - [`src/Admin/StaffApprovalService.php`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Admin/StaffApprovalService.php) (`reviewPoliceAccount`) normalizes `<= 0` gate inputs to `NULL` and validates active gate existence prior to updating `police_profiles`.

---

## 4. External Integration & Runtime Environment Scope

- **Database Engine:** PostgreSQL 19 (`evisitor_db` on `127.0.0.1:5432`) via PHP 8.3 `pdo_pgsql` / `pgsql`.
- **QR & PDF Generation:** Zero-dependency pure-PHP [`QrMatrixEncoder`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Pass/QrMatrixEncoder.php) and [`PassPdfRenderer`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Pass/PassPdfRenderer.php) (functions without requiring PHP `gd`, which is disabled in the default local XAMPP `php.ini`).
- **Manual Case Entry (`M-24`) & Local OCR (`M-25`):** External CNR court API integration has been removed cleanly (`MANUAL_ONLY`); `ManualCaseService` validates visitor-supplied case details conditionally by visit purpose. When local `tesseract` executable is unconfigured (`config/.env`), [`TesseractCliOcrAdapter`](file:///c:/xampp/htdocs/E-visitor%20pass/src/Ocr/TesseractCliOcrAdapter.php) degrades safely to manual review without blocking registration. External SMTP/SMS transports degrade non-blockingly (`SKIPPED_DISABLED`) unless an active transport is configured.
