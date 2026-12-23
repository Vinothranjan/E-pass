# Phase 8: Admin Dashboard & Complete Management Modules Architecture (`M-13` – `M-22`)

**Project:** Court Visitor Management System (CVMS)  
**Modules Covered:** `M-13` (Admin Dashboard & Visual Analytics), `M-14` (Visitor Management), `M-15` (Live Visitor Monitoring), `M-16` (Entry & Exit Records), `M-17` (Document Management), `M-18` (Employee Management), `M-19` (Police Management), `M-20` (Reports & Analytics), `M-21` (Audit Logs), `M-22` (System Settings), integrated with `M-23` RBAC and `M-28` PostgreSQL Vault/Database.

---

## 1. Backend Services (`src/Admin/` & `src/bootstrap.php`)

- **`Cvms\Admin\AdminAnalyticsService`** (`'adminAnalytics'`):
  - `getDashboardOverview()` (`M-13`) — Queries live database counts across `visitor_applications`, `campus_movements`, `visitor_passes`, `police_profiles`, `employee_profiles`, `documents`, `scan_logs`, `integration_logs`, and `notifications` (zero hardcoded figures).
  - `getDashboardCharts()` (`M-13`) — Computes Daily (14d), Weekly (8w), Monthly (6m), Category-Wise Distribution, and Entry/Exit/Failed Scan Trend datasets directly from PostgreSQL records.
  - `generateReport($reportType, $filters)` & `logReportExport()` (`M-20`) — Implements all 8 report suites (`DAILY_VISITORS`, `WEEKLY_VISITORS`, `MONTHLY_VISITORS`, `CATEGORY_DISTRIBUTION`, `ENTRY_EXIT_SUMMARY`, `POLICE_ACTIVITY`, `FAILED_SCANS`, `CAMPUS_OCCUPANCY`), bounded date span validation (`<= 366` days), CSV formula-injection escaping (`sanitizeCsvCell()`), and `REPORT_EXPORT` audit logging.
- **`Cvms\Admin\DocumentGovernanceService`** (`'docGovernance'`, `M-17`):
  - `listDocuments()`, `listDocumentTypes()`, `getDocumentInspectionDetail()`, `verifyDocument()`, `purgeVisitorDocument()`.
  - Enforces manual visual verification (`VERIFIED` | `REJECTED_UNCLEAR` with mandatory notes), `document_access_logs` + `audit_logs` recording, and strict retention purge safeguards (never purges Staff documents, open `INSIDE` visitor documents, or non-rejected visitor documents within `doc.visitor_retention_days`).
- **`Cvms\Admin\AuditLogQueryService`** (`'auditQuery'`, `M-21`):
  - Strictly read-only queries over `audit_logs` by `event_category`, `actor_role_code`, `outcome`, `target_entity_type`, date range, and text search, plus `AUDIT_LOG_EXPORTED` logging.
- **`Cvms\Admin\SystemSettingsService`** (`'systemSettings'`, `M-22`):
  - `listAllSettings()`, `listSettingHistory()`, `listAllGates()`, `updateSettings()`, `createGate()`, `toggleGateActive()`.
  - Enforces `is_locked_finalized` immutability, `is_sensitive` masking & `SUPER_ADMIN` gating, cross-field bounds (`campus.open_time < campus.close_time`), integer ranges, atomic `system_setting_history` + `audit_logs` recording, and protection against disabling the last active gate.
- **Enhanced Existing Services:**
  - `VisitorApprovalService` (`M-14`) — Added `listCategoriesForFilter()`, category/workflow/date filtering in `listApplications()`, and `movements` history inside `getApplicationDetail()`.
  - `StaffApprovalService` (`M-18` / `M-19`) — Added status/search filtering, `DEACTIVATE` lifecycle state, `REACTIVATE` pending-bypass guard, `assignPoliceGate()`, and `unlockStaffAccount()`.
  - `ScanHistoryService` (`M-15` / `M-16`) — Added `category_code` & `overstay_only` filters in `getLiveCampusOccupancy()`, plus `gate_id` & `officer_user_id` filters in `getMovementLedger()`.

---

## 2. Admin Portal Views, Endpoints & Assets (`public/admin/` & `public/assets/`)

- `src/Core/Layout.php` — Permission-aware Admin sidebar covering `M-13`–`M-23` plus responsive mobile sidebar drawer toggle.
- `public/assets/js/admin.js` — Strict CSP-compliant external vanilla JS (`script-src 'self'`) for sidebar drawer toggling, pure HTML5 `<canvas>` chart rendering (`M-13` & `M-20`), `M-13` live metrics refresh polling (`api-dashboard-metrics.php`), `M-20` Print trigger, and `M-21` JSON Before/After Diff drawer (`textContent` safe rendering).
- `public/admin/dashboard.php` + `public/admin/api-dashboard-metrics.php` — `M-13` 10 real-DB KPIs, 5 visual analytics charts/breakdowns, pending queues, and overstay/scan alerts.
- `public/admin/visitors.php` + `public/admin/visitor-detail.php` — `M-14` category/date/status search, separated identities, movement history table, and permission-gated document stream links.
- `public/admin/occupancy.php` — `M-15` live `IN` without `OUT` monitoring, category/overstay filters, never auto-closing missing `OUT`, and audited exit corrections.
- `public/admin/scan-history.php` — `M-16` cross-officer scan logs & entry/exit movement ledger with officer, gate, action, outcome, date filters, and CSV export link.
- `public/admin/documents.php` + `public/admin/document-stream.php` — `M-17` restricted document inventory, OCR vs confirmed values comparison, inline RBAC stream, visual verification, and guarded retention purge.
- `public/admin/employees.php` — `M-18` mandatory original organizational authorization document verification, decision timestamps, suspend/deactivate/reactivate/unlock controls.
- `public/admin/police.php` — `M-19` Police verification queue, gate assignment, activate/suspend/deactivate/reactivate/unlock controls, scan count, and direct link to officer scan history.
- `public/admin/reports.php` + `public/admin/report-export.php` — `M-20` all 8 analytical report suites, Canvas charts, Print/PDF media layout, and formula-escaped audited CSV export.
- `public/admin/audit-logs.php` — `M-21` read-only immutable audit ledger (`GET` only, zero edit/delete controls) with JSON Before/After Diff drawer.
- `public/admin/settings.php` — `M-22` grouped settings editor, locked rule guards, Campus Gate registry CRUD, `.env` credential isolation summary, and change history.
