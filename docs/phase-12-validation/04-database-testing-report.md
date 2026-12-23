# 04. Database Testing Report — Court Visitor Management System (CVMS)

**Test Date:** 2026-12-21  
**Target Database:** PostgreSQL 19.0 on x86_64-windows (`evisitor_db`, runtime user `cvms_app`)  
**Migration / Schema Status:** Base schema + Migrations `002`–`004` active (`38` tables, `97` indexes, `19` triggers); **Migration `005_manual_case_entry.sql` NOT YET APPLIED on live DB (`BUG-01`)**.

---

## 1. Schema, Object & Ownership Validation

Verified directly via `pg_audit.php` and `pg_schema_compare.php`:

- **Total Tables Verified:** `38` (`account_verifications`, `application_status_history`, `audit_logs`, `campus_gates`, `campus_movements`, `case_records`, `daily_counters`, `document_access_logs`, `document_types`, `documents`, `employee_profiles`, `integration_logs`, `litigant_application_details`, `notification_attempts`, `notifications`, `occupancy_corrections`, `ocr_jobs`, `ocr_reviews`, `others_application_details`, `pass_downloads`, `pass_status_history`, `password_reset_tokens`, `permissions`, `police_profiles`, `role_permissions`, `roles`, `scan_logs`, `security_rate_limits`, `system_setting_history`, `system_settings`, `user_roles`, `user_sessions`, `users`, `visit_purposes`, `visitor_applications`, `visitor_categories`, `visitor_passes`, `visitor_persons`).
- **Total Indexes Verified:** `97`.
- **Total Triggers Verified:** `19` across immutability, Aadhaar masking, locked system settings, and `updated_at` timestamp maintenance.
- **Role Security Isolation (`cvms_app`):**
  - `rolsuper = false`, `rolcreatedb = false`, `rolcreaterole = false`, `pub_create = false`.
  - Base tables owned by `postgres`; least-privilege runtime role cannot execute arbitrary DDL (`ALTER`/`DROP`).
- **Live Seed & Pre-Existing Data Integrity:**
  - `users`: `2` (`SADM-001` `SUPER_ADMIN` `ACTIVE`, `SAM-123` `POLICE` `PENDING_VERIFICATION`).
  - `visitor_applications`: `1` (`CVMS-20261215-961FFCDB`, `CASE_HEARING`, `SUBMITTED`).
  - `documents`: `2` (`MASKED_AADHAAR` PNG, `POLICE_SERVICE_ID` PNG; both files verified `exists=YES` in `storage/vault/2026/12/`).
  - Reference tables seeded: `5` roles, `19` permissions, `37` role-permissions, `6` visitor categories, `8` visit purposes, `8` document types, `1` campus gate, `30` system settings.

---

## 2. Constraint & Trigger Validation (`pg_audit.php` & `pg_crud_check.php`)

Every constraint category (`p` Primary Key, `f` Foreign Key, `u` Unique, `c` Check, `n` NOT NULL) was enumerated on all 38 tables, and live behavior was tested inside a rolled-back PostgreSQL transaction (`pg_crud_check.php`) leaving zero permanent test rows:

| Check ID | Validation Case | Expected Behavior | Observed Result | Status |
| :--- | :--- | :--- | :--- | :--- |
| `DB-CRUD-01` | `INSERT` & `SELECT` (`visitor_persons`) | Inserts row with valid masked ID & reads back matching fields. | `PG INSERT/SELECT=PASS` | **PASS** |
| `DB-CRUD-02` | `UPDATE` (`visitor_persons`) | Updates mutable record and persists within transaction. | `PG UPDATE=PASS` | **PASS** |
| `DB-CRUD-03` | `DELETE` (`visitor_persons`) | Deletes mutable test person cleanly. | `PG DELETE=PASS` | **PASS** |
| `DB-CON-01` | Foreign Key enforcement | Rejects inserting child row (`visitor_applications`) with nonexistent `person_id`. | `PG FK_ENFORCED=PASS (22003)` | **PASS** |
| `DB-CON-02` | Unique constraint enforcement | Rejects duplicate `login_identifier` / unique code. | `PG UNIQUE_ENFORCED=PASS (23505)` | **PASS** |
| `DB-TRG-01` | Immutable `audit_logs` `DELETE` block | Trigger `trg_audit_logs_immutable` blocks deletion. | `PG AUDIT_DELETE_BLOCK=PASS` | **PASS** |
| `DB-TRG-02` | Immutable `audit_logs` `UPDATE` block | Trigger `trg_audit_logs_immutable` blocks tampering. | `PG AUDIT_UPDATE_BLOCK=PASS` | **PASS** |
| `DB-TRG-03` | Unmasked Aadhaar guard trigger | `trg_visitor_persons_aadhaar_mask` rejects raw 12-digit numeric pattern (`P0001`). | `PG AADHAAR_MASK_TRIGGER=PASS (P0001: blocked unmasked 12 digits)` | **PASS** |
| `DB-TRG-04` | Locked system setting guard | `trg_system_settings_lock_guard` rejects changing locked policy (`is_locked_finalized = 1`). | `PG LOCKED_SETTING_TRIGGER=PASS (P0001)` | **PASS** |

Additional immutable triggers verified in PostgreSQL catalog (`pg_audit.php`):
- `document_access_logs.trg_document_access_logs_immutable` (`UPDATE`, `DELETE`)
- `occupancy_corrections.trg_occupancy_corrections_immutable` (`UPDATE`, `DELETE`)
- `scan_logs.trg_scan_logs_immutable` (`UPDATE`, `DELETE`)
- `ocr_jobs.trg_ocr_jobs_aadhaar_mask` (`INSERT`, `UPDATE`)

---

## 3. Data Consistency & Orphan Audit (`pg_audit.php`)

| Consistency Query | Expected Count | Actual Count | Status |
| :--- | :--- | :--- | :--- |
| `orphan_apps_no_visitor` | `0` | `0` | **PASS** |
| `orphan_passes_no_app` | `0` | `0` | **PASS** |
| `orphan_moves_no_pass` | `0` | `0` | **PASS** |
| `dup_open_pass_moves` | `0` | `0` | **PASS** |
| `dup_open_person_moves` | `0` | `0` | **PASS** |
| `users_without_roles` | `0` | `0` | **PASS** |

---

## 4. Schema Drift Finding (`BUG-01` — `005_manual_case_entry.sql`)

Inspection of `case_records` (`pg_schema_compare.php`) confirms live PostgreSQL holds `23` pre-`MC-001` columns:
- **Present (`23`):** `case_record_id`, `application_id`, `cnr_number`, `lookup_outcome`, `is_officially_verified`, `official_case_number`, `official_case_title`, `official_court_name`, `official_petitioner`, `official_respondent`, `official_case_stage`, `official_case_status`, `official_hearing_date`, `official_snapshot_jsonb`, `official_fetched_at`, `manual_case_number`, `manual_court_name`, `manual_party_names`, `manual_case_stage`, `manual_hearing_date`, `cnr_recheck_outcome`, `cnr_last_rechecked_at`, `created_at`.
- **Missing (`9` from `005_manual_case_entry.sql`):** `case_type`, `case_status`, `visit_purpose_code`, `data_source`, `verification_status`, `reviewed_by_admin_id`, `reviewed_at`, `review_notes`, `updated_at`.
- **Live Settings State:** `system_settings` currently stores `cnr.integration_enabled = true` and `cnr.manual_hearing_requires_admin = true`.
- **Impact:** Live `Phase10PostgresPerfAndQaTest` passes `PG-FUNC-01`..`04` (SuperAdmin, SystemSettings/CampusGate CRUD, Staff requests & Police/Employee approval lifecycles) and aborts at `PG-FUNC-05` (`EXIT=255`) with `SQLSTATE[42703]: column cr.verification_status does not exist`. Live `visitorApprovals.list` similarly fails while `visitorApprovals.detail` works on pre-existing row `CVMS-20261215-961FFCDB`.
- **Safe Remediation:** Have DBA (`postgres`) take a backup via `scripts/backup_db.ps1` and apply `database/migrations/005_manual_case_entry.sql` non-destructively after confirming the `cnr.manual_hearing_requires_admin` stakeholder decision.
