# Phase 5: Visitor Registration, CNR & OCR Testing Report

**Execution Environment:** Windows 11 · PHP `8.3.37` (`C:\xampp\php\php.exe`)  
**Execution Date:** `2026-12-12`

---

## 1. Execution Scope & Environment Constraints

- **Database Execution Scope:** PostgreSQL Server is not installed or listening on port `5432` on this Windows 11 host, and `extension=pdo_pgsql` is disabled in `C:\xampp\php\php.ini`. Therefore, both automated suites ran against an **isolated in-memory SQLite PDO schema mirror** aligned with `database/schema.sql`, while production services use PostgreSQL-safe bindings (`castUuid()`, `castInet()`, `castJsonb()`, `forUpdate()`, and explicit `PDO::PARAM_BOOL`). Live PostgreSQL integration execution remains pending local PostgreSQL setup.
- **External Service Test Scope:** Local `tesseract.exe` is absent on this host. Automated tests covered both deterministic OCR doubles (`TestOcrDouble`) and the production `TesseractCliOcrAdapter` degrading safely to `FAILED` (`isAuthenticityProof() === false`). All `M-24` checks execute against `ManualCaseService` (conditional manual entry & format-only CNR syntax validation; external automatic CNR lookup has been removed).
- **Scope Excluded:** Interactive browser click-through over Apache/XAMPP and Phase 6 `M-6` Visitor Pass Generation (pending mentor finalization `PM-001`–`PM-008`).

---

## 2. Static & Security Verification

| Check | Scope | Command | Result |
|---|---|---|---|
| PHP Syntax Lint | All `.php` files in `src/`, `public/`, `config/`, `tests/` | `php -l` across 61 files | **61 files linted, 0 syntax errors** |
| CSP Inline Script Check | `public/*.php`, `public/visitor/*.php` | Pattern check `<script` / `\bon[a-z]+=` | **0 inline script/handler matches** |
| Storage Vault Cleanup | `storage/staging/`, `storage/vault/` | Recursive directory check | **Zero leftover test binaries; `.htaccess` active** |

---

## 3. Automated Integration Test Results

### A. Phase 5 Suite (`tests/Phase5VisitorRegistrationTest.php`)
- **Command:** `C:\xampp\php\php.exe tests/Phase5VisitorRegistrationTest.php`
- **Result:** **46 Passed | 0 Failed** *(Post-MC-001 Manual Case Entry re-run)*

Covered scenarios:
1. **Catalog & Configurability (`M-2`, `M-3`, `M-4`):**
   - Confirms complete removal of `CaseLookupInterface` and `CourtApiCaseLookupAdapter`.
   - Loads 6 active visitor categories (`LITIGANT` + 5 `OTHERS_*` subcategories) and 3 Litigant visit purposes.
2. **Document Validation, Aadhaar Privacy & OCR (`M-5`, `M-25`):**
   - Rejects spoofed `.jpg` magic bytes (`MZ\x90\x00...`).
   - Rejects Aadhaar upload when OCR detects unmasked 12-digit number under `REJECT_UNMASKED`.
   - Verifies `TesseractCliOcrAdapter` gracefully returns `FAILED` when executable is absent and `isAuthenticityProof()` returns `false`.
   - Records `ocr_reviews.was_manually_corrected = 1` and `corrected_fields_jsonb` containing `["full_name"]` when the visitor edits extracted OCR data.
3. **Litigant Registration & Conditional Manual Case Entry (`M-3`, `M-24`):**
   - `SELF` mode with manual `CASE_HEARING`: rejects missing `manual_case_type`, rejects `requested_visit_date != manual_hearing_date`, rejects `DISPOSED` case status, and auto-validates matching hearing visits into `PASS_GENERATED` (`MANUALLY_ENTERED`, `is_case_officially_verified = false`).
   - `ON_BEHALF` mode (`ADVOCATE_VISIT` without Hearing Date): persists two distinct `visitor_persons` rows (`applicant_person_id !== actual_visitor_person_id`), sets `pass_holder_person_id = applicant_person_id`, `is_litigant_in_custody = 1`, and `litigant_party_role = 'ACCUSED'`.
   - `OTHER_LEGITIMATE` works cleanly with CNR & Hearing Date omitted while still rejecting malformed CNR syntax if entered.
4. **Case Provenance Persistence (`M-24`):**
   - Verifies `case_records` records `lookup_outcome = 'MANUALLY_ENTERED'`, `data_source = 'MANUALLY_ENTERED'`, `verification_status = 'MANUALLY_ENTERED'`, and `is_officially_verified = 0`.
5. **Others Registration & Selective Tracking (`M-4`, `M-7`):**
   - Auto-validates `OTHERS_WITNESS`, `OTHERS_WITNESS_COMPANION`, `OTHERS_POLICE`, and `OTHERS_COURT_ATTENDEE` as `PASS_GENERATED`.
   - Confirms `M-7` (`ApplicationTrackingService`) rejects tracking queries for standard non-approval applications (`OTHERS_WITNESS`).
   - Rejects `OTHERS_COURT_OBSERVER` without mandatory purpose/case details; valid observer stays `SUBMITTED` with `requires_admin_approval = true`, `eligible_for_m6_handoff = false`, and tracks cleanly in `M-7` with Reference Number + registered mobile number while rejecting mismatched mobile numbers.
6. **Idempotency & Auditing (`M-21`, `M-28`):**
   - Rejects duplicate reuse of a single-use `submission_token`.
   - Verifies all 8 valid submissions recorded `VISITOR_APPLICATION_SUBMITTED` in `audit_logs`.

### B. Phase 4 Regression Suite (`tests/Phase4AuthRoleTest.php`)
- **Command:** `C:\xampp\php\php.exe tests/Phase4AuthRoleTest.php`
- **Result:** **47 Passed | 0 Failed**
- Confirms `DocumentVault`, `bootstrap.php`, `Layout.php`, and Phase 4 authentication/RBAC/staff approval workflows continue passing with zero regressions.
