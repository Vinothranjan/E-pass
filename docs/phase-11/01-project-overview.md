# Phase 11 Handover: 1. Project Overview & `MC-001` Change Summary

**System:** Court Visitor Management System (CVMS)  
**Target Environment:** Windows 11 · Apache `2.4.71` (`HTTPS :443`) · PHP `8.3.37` · PostgreSQL `19.0` (`evisitor_db`)  
**Architecture:** Multi-Portal Role-Isolated Web Application (HTML5, CSS3, Vanilla JS, PHP, PostgreSQL)

---

## 1. System Purpose & Operational Scope

The **Court Visitor Management System (CVMS)** is a campus-perimeter access governance application designed to manage pre-arrival registration, identity verification, cryptographically signed QR pass generation, Police gate `IN`/`OUT` verification, and Administrative campus occupancy monitoring across court premises.

### Core System Boundaries (`FD-001`)
- **Campus-Perimeter Only:** Tracks `IN` and `OUT` movements at configured campus entry/exit gates (`campus_gates`). It does **not** track intra-campus movement across individual courtrooms.
- **Three Role-Separated Portals + Approved Staff Accounts:**
  1. **Public Visitor Portal (`M-1`–`M-7`):** Category selection (`LITIGANT` vs. `OTHERS`), conditional manual case entry (`M-24`), separate `Applicant` vs. `Actual Litigant` records (`ON_BEHALF`), compulsory government-issued ID upload with privacy-enforced OCR (`M-5`, `M-25`), automated or approval-gated QR Pass issuance (`M-6`, `M-26`), and selective `M-7` tracking.
  2. **Police Gate Portal (`M-8`–`M-12`):** Admin-verified Police authentication (`M-8`), live camera / manual QR scanner (`M-9`), mandatory physical-ID confirmation prior to `IN` (`M-10`) and `OUT` (`M-11`) transactions, and strictly officer-scoped scan history (`M-12`).
  3. **Admin Management Console (`M-13`–`M-22`):** Real-time DB KPIs & analytics (`M-13`), visitor dossier & observer approval workflow (`M-14`), live `IN`-without-`OUT` occupancy monitoring with auditable exit corrections (`M-15`), all-officer movement/scan ledgers (`M-16`), restricted non-webroot document vault (`M-17`), Employee (`M-18`) and Police (`M-19`) registration governance, 8 CSV-safe reports (`M-20`), append-only audit logs (`M-21`), and Super Admin security/policy settings (`M-22`).
  4. **Employee Portal (`M-18`):** Authenticated status portal restricted exclusively to Admin-approved court employees whose original organizational authorization documents have been manually verified.

---

## 2. Change Summary (`MC-001` — Manual Case Information Handling)

Prior to production handover, automatic external CNR court API retrieval was replaced with purpose-driven **Manual Case Information Entry (`M-24`)**:

1. **Removed Components:** [`public/visitor/api-cnr-lookup.php`](../../public/visitor/api-cnr-lookup.php), `CaseLookupInterface`, `CaseLookupResult`, `CourtApiCaseLookupAdapter`, and `CaseVerificationService`, along with `CNR_API_*` environment keys and the `"Verify CNR"` lookup button.
2. **Added / Updated Components:**
   - [`src/Integration/ManualCaseService.php`](../../src/Integration/ManualCaseService.php): Validates CNR format (`^[A-Z]{4}[A-Z0-9]{12}$` syntax-only check) and enforces conditional fields by `purpose_code`:
     - `CASE_HEARING`: Mandatory CNR, Case Number, Case Type, Case Title/Parties, Presiding Court, and Hearing Date matching `requested_visit_date` (within advance booking window; rejects past dates and `DISPOSED` case status).
     - `ADVOCATE_VISIT`: Mandatory CNR, Case Number, Court Name, and Advocate Name (Hearing Date omitted).
     - `OTHER_LEGITIMATE`: CNR & Hearing Date optional; detailed court purpose required.
   - [`public/visitor/litigant-register.php`](../../public/visitor/litigant-register.php) & [`public/assets/js/visitor.js`](../../public/assets/js/visitor.js): Conditional field visibility/asterisks and a Review-Before-Submit confirmation card transparently labeled `Manually Entered (Unverified)`.
   - [`public/admin/visitor-detail.php`](../../public/admin/visitor-detail.php): Displays full manually entered case details (`MANUALLY_ENTERED` / `MANUAL_REVIEW_PENDING` / `MANUALLY_REVIEWED`) and allows Admins to record auditable manual review notes (`updateManualReviewStatus`) without ever marking entries `"Officially Verified"`.
   - [`database/migrations/005_manual_case_entry.sql`](../../database/migrations/005_manual_case_entry.sql) & [`database/schema.sql`](../../database/schema.sql): Non-destructive additive migration adding `case_type`, `case_status`, `visit_purpose_code`, `data_source`, `verification_status`, `reviewed_by_admin_id`, `reviewed_at`, `review_notes`, and `updated_at` while preserving existing records safely (`is_officially_verified = FALSE`).
