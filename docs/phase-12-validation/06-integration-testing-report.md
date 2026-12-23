# 06. Integration Testing Report — Court Visitor Management System (CVMS)

**Test Date:** 2026-12-21  
**Unified PHP Service Suite (`tests/Phase9EndToEndIntegrationTest.php`):** `47 Passed | 0 Failed`  
**Live PostgreSQL Integration Suite (`tests/Phase10PostgresPerfAndQaTest.php`):** `4 Passed | 1 Aborted/Blocked at PG-FUNC-05 (BUG-01)`

---

## 1. End-to-End Workflows (`Workflow A` – `Workflow G`)

| Workflow | Scope & Interaction Chain | Automated Suite (SQLite + HTTPS) | Live PostgreSQL (`evisitor_db`) Status | Overall Result |
| :--- | :--- | :--- | :--- | :--- |
| **Workflow A: Normal Litigant Visit** | `M-1/M-2 -> M-3 (Manual Case) -> M-5 Upload -> M-6 Auto-Pass -> M-9/10 IN -> M-11 OUT -> M-13 Dashboard` | **PASS** (`Phase5`, `Phase6 #1`, `Phase7`, `Phase9 INT-14..27, INT-39..42`, `apache_live_qa` CSRF/upload) | **BLOCKED (`BUG-01`)**: `case_records` missing `005` columns prevents live submission & inspection. | **PASS (SQLite/HTTP) / BLOCKED (Live PG & Browser Camera)** |
| **Workflow B: Litigant With Companion** | Companion = Yes/No inline on Litigant vs `PM-008` separate `OTHERS_WITNESS_COMPANION` registration (`M-4`) | `M-4` `OTHERS_WITNESS_COMPANION` auto-validation + pass generation **PASS** (`Phase5`). Inline `M-3` companion subform not implemented per finalized `PM-008`. | **BLOCKED (`BUG-01`)** on live listing; design policy confirmation needed. | **PASS (per PM-008) / POLICY DELTA** |
| **Workflow C: Other Visitor (`M-4` + `M-5`)** | `Witness / Companion / Police / Court Attendee` + document magic bytes/masking + OCR diff review + pass/gate | **PASS** (`Phase5`, `Phase9`, `apache_live_qa` `400` upload blocks) | `tesseract.exe` absent locally (**BLOCKED** live binary extraction); live PG downstream listing impacted by `BUG-01`. | **PASS (SQLite/HTTP) / BLOCKED (Tesseract & BUG-01)** |
| **Workflow D: Ongoing Case Observer** | `M-4` Observer (`SUBMITTED`) -> blocked premature `M-6` -> `M-7` status tracking -> Admin approval -> `M-6` pass -> `M-7` download unlock | **PASS** (`Phase5`, `Phase6`, `Phase9 INT-28..32`) | **BLOCKED (`BUG-01`)**: `Phase10PostgresPerfAndQaTest` aborts at `PG-FUNC-05` (`VisitorApprovalService::listApplications` line 82: `cr.verification_status` undefined). | **PASS (SQLite) / FAIL-BLOCKED (Live PG via BUG-01)** |
| **Workflow E: Employee Registration** | `M-18` registration + mandatory org doc -> `M-17` doc inspect -> Admin manual doc checkbox approval -> `M-23` password reset & login -> RBAC denies Police/Admin | **PASS** (`Phase4`, `Phase8`, `Phase9 INT-06..13`) | **PASS** (`Phase10PostgresPerfAndQaTest` `PG-FUNC-03`, `PG-FUNC-04` full lifecycle passed in rolled-back tx). | **PASS (SQLite & Live PG)** |
| **Workflow F: Police Account & Gate Flow** | `M-8` register -> `M-19` Admin approve & assign Gate 2 -> `M-23` session binds Gate 2 -> `M-9/10/11` IN/OUT -> `M-12` own scans vs `M-16` all scans | **PASS** (`Phase7`, `Phase8`, `Phase9 INT-05, INT-17..27, INT-34`) | Police account approve/deactivate/reactivate **PASS** (`PG-FUNC-04`); live PG QR gate scan **BLOCKED** (`BUG-01`) + camera **BLOCKED**. | **PASS (Auth PG & Logic) / BLOCKED (Camera & Live PG Scan)** |
| **Workflow G: Invalid Visitor Pass** | Tampered HMAC QR, unknown pass no, future visit date, expired pass, Admin-revoked pass (`INT-33`), duplicate `IN`/`OUT` concurrency (`409`), mismatch denials | **PASS** (`Phase7`, `Phase9 INT-33, INT-45`, `Phase10Security SEC-06b/c`) | Live PG scan inspect **BLOCKED** (`BUG-01`). | **PASS (SQLite) / BLOCKED (Live PG via BUG-01)** |

---

## 2. Module & Database Cross-Integration Verified (`Phase9EndToEndIntegrationTest` — `47/0`)

- **Unified Service Container (`INT-01`):** Wires all 35 application components cleanly with shared database connection, settings repository, vault, token signer, and audit logger.
- **Role-Based Portal Isolation (`INT-02..07`, `INT-12..13`):** Unauthenticated visitors map to `PUBLIC_VISITOR`; pending Police and Employee accounts cannot authenticate until Admin approval; Employees and Police are barred (`403`) from unauthorized portals and Admin analytics.
- **Settings-to-Portal Sync (`INT-35..38`):** Changing `M-22` `doc.allowed_mime_types` and `campus.maintenance_mode` immediately enforces updated constraints inside `VisitorDocumentService` (`M-5`) and `VisitorRegistrationService` (`M-3`/`M-4`), while preserving read-only `M-7` application tracking.
- **Dashboard Consistency (`INT-39..46`):** Admin KPIs (`total_visitors`, `total_entries`, `total_exits`, `inside_campus`, `active_police`, `active_employee`), `M-20` failed scan report, and `M-21` audit logs reflect exact database transitions recorded by Visitor and Police portals.

---

## 3. External Service Integration Honesty & Live PG Read Latencies

### External Service Status
1. **`M-24` Case Information Handling:** Automated CNR API integration is **permanently removed** per specification `MC-001` (`INT-14` verifies `MANUAL_ONLY`, `Phase5` verifies removal of `CaseLookupInterface` and `CourtApiCaseLookupAdapter`). Manual entry never asserts `is_officially_verified = TRUE`.
2. **`M-25` OCR Engine:** `TesseractCliOcrAdapter` is verified to degrade gracefully without crashing registration when `C:\Program Files\Tesseract-OCR\tesseract.exe` is absent (`NOT_FOUND_DEFAULT`). Mocked extraction, diff persistence, and unmasked Aadhaar blocking passed; live Tesseract binary OCR remains **BLOCKED** until binary installation.
3. **`M-27` Notifications:** `NotificationService` writes notification queue/attempt audit records non-blockingly (`INT-08`, `INT-09`, `Phase6`). Real email/SMS network dispatch is **BLOCKED / NOT CONFIGURED** in this environment (`SKIPPED_DISABLED` / unconfigured local gateway).

### Live PostgreSQL 19.0 Read Query Timings (`scratch/pg_perf_measure.php`)
Measured directly against live `evisitor_db` (note: subsequent insert loop in the scratch script failed at line 38 on synthetic hash violating `users_password_hash_check`):

| Service Query | Observed Elapsed Time |
| :--- | :--- |
| `adminAnalytics.overview` (all KPIs) | `25.52 ms` |
| `adminAnalytics.charts` (5 chart datasets) | `4.32 ms` |
| `adminAnalytics.report` (all 8 operational reports) | `14.94 ms` |
| `scanHistory.occupancy` (`M-15`) | `2.48 ms` |
| `scanHistory.allScans` (`M-16`) | `1.37 ms` |
| `docGov.list` (`M-17`) | `8.61 ms` |
| `staffApprovals.police` (`M-19`) | `2.32 ms` |
| `staffApprovals.emp` (`M-18`) | `1.75 ms` |
| `auditQuery.list` (`M-21`) | `3.53 ms` |
