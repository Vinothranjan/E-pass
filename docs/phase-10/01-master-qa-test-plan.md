# Phase 10: Complete QA Test Plan & Module Coverage Matrix (`M-1`–`M-28`)

## 1. Test Scope & Strategy

Phase 10 verifies functional behavior, end-to-end integration, security resilience, data integrity, and database performance across all three portals (**Visitor Portal `M-1`–`M-7`**, **Police Portal `M-8`–`M-12`**, **Admin Portal `M-13`–`M-22`**) and **Backend Services (`M-23`–`M-28`)**.

### Test Execution Harnesses
1. **Automated Unit/Security/Integration Suites (SQLite In-Memory PDO Mirrors + Deterministic Doubles):**
   - [`tests/Phase4AuthRoleTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase4AuthRoleTest.php) (`47` assertions) — Auth, RBAC (`M-23`), Password Reset, Session timeouts, Brute-force lockout (`423`).
   - [`tests/Phase5VisitorRegistrationTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase5VisitorRegistrationTest.php) (`46` assertions) — Visitor categories, Litigant Self & On-Behalf, conditional manual case entry (`M-24`), OCR privacy (`M-25`), Others subcategories (`M-2`–`M-5`).
   - [`tests/Phase6PassTrackingTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase6PassTrackingTest.php) (`50` assertions) — Pass generation, QR HMAC signing, PDF/PNG/SVG export (`M-6`, `M-26`), selective M-7 tracking, pass revocation/expiry, non-blocking notifications (`M-27`).
   - [`tests/Phase7GateScanningTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase7GateScanningTest.php) (`45` assertions) — Police login (`M-8`), QR scanner validation (`M-9`), Entry (`M-10`), Exit (`M-11`), duplicate/concurrent scan guards (`409`), own vs admin scan history (`M-12`, `M-16`), campus occupancy & manual exit corrections (`M-15`).
   - [`tests/Phase8AdminModulesTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase8AdminModulesTest.php) (`59` assertions) — Admin KPIs & 5 charts (`M-13`), filtered visitor dossier (`M-14`), doc verification & retention purge guards (`M-17`), Employee/Police lifecycle (`M-18`/`M-19`), 8 report suites + CSV formula injection defense (`M-20`), immutable audit query (`M-21`), system settings & gates (`M-22`).
   - [`tests/Phase9EndToEndIntegrationTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase9EndToEndIntegrationTest.php) (`47` assertions) — Cross-portal unified container E2E flows (`INT-01`–`INT-46`), gate assignment continuity, dynamic upload limits, and maintenance mode enforcement.
   - [`tests/Phase10SecurityAndAttackQaTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase10SecurityAndAttackQaTest.php) (`28` assertions) — Adversarial attack tests (`SEC-01`–`SEC-08`, `DATA-01`).
2. **Live PostgreSQL 19 Rolled-Back Deep Functional & Performance Suite:**
   - [`tests/Phase10PostgresPerfAndQaTest.php`](file:///c:/xampp/htdocs/E-visitor%20pass/tests/Phase10PostgresPerfAndQaTest.php) (`17` assertions + live `PERF_BENCH_PG` timings against `127.0.0.1:5432/evisitor_db`).
3. **Static Code Security, CSP, Lint & Live Apache HTTPS Probes:**
   - `php -l` across `100` PHP files, CSP inline JS/handler regex audit across `public/**/*.php`, DOM XSS & SQL interpolation grep checks, and live Apache HTTP/HTTPS endpoint & `.htaccess` penetration checks (`curl.exe`).

---

## 2. Functional Test Matrix (`M-1`–`M-28`)

| Area | Modules Covered | Verified Functional Scenarios | Suite Verification |
|---|---|---|---|
| **Visitor Portal** | `M-1`–`M-7` | Home navigation & maintenance banner; Litigant vs Others routing; Litigant Self & On-Behalf (distinct `applicant_person_id` & `actual_visitor_person_id`); conditional manual case entry (`CASE_HEARING`, `ADVOCATE_VISIT`, `OTHER_LEGITIMATE`) & `MANUALLY_ENTERED` badge; strictly enforced declared `CASE_HEARING` date & `DISPOSED` block; all 5 Others subcategories; compulsory doc upload & OCR correction diffs; selective M-7 tracking exclusions; PDF/PNG QR/SVG generation & ownership authorization. | `Phase5` (`46/46`), `Phase6` (`50/50`), `Phase9` (`INT-14`–`38`) |
| **Police Portal** | `M-8`–`M-12` | Admin-only activation before login; scanner JS camera permission denied/unavailable/`BarcodeDetector` fallback (`police.js`); valid/tampered/expired/cancelled/future-date/completed QR handling; compulsory identity checkbox prior to entry/exit confirmation; IN→OUT automatic transition on same QR; duplicate scan & concurrent conflict rejection (`409`); Officer scan history horizontal scoping vs Admin all-officer view. | `Phase7` (`45/45`), `Phase9` (`INT-17`–`27`, `INT-33`–`34`), `Phase10SecurityAndAttackQaTest` |
| **Admin Portal** | `M-13`–`M-22` | Real-DB KPIs & 5 chart datasets; visitor search/category/date filters & dossier movement ledger; live occupancy without auto-closing missing OUT; authorized manual exit corrections; restricted document preview stream & retention purge guards; Employee mandatory doc verification; Police approval, gate assignment & deactivation/unlock; 8 report suites + CSV formula defense; immutable audit query; System settings locked/sensitive enforcement & gate CRUD. | `Phase8` (`59/59`), `Phase10PostgresPerfAndQaTest` (`PG-FUNC-01`–`05`, all 8 `PG-FUNC-REP-*`) |
| **Backend Services** | `M-23`–`M-28` | Super Admin account management; Argon2id + lockout + idle/version session checks; HMAC-SHA256 zero-PII QR tokens; manual case validation (`ManualCaseService`); non-blocking notification dispatch & logs; non-webroot vault storage & `.htaccess` HTTP denial. | `Phase4` (`47/47`), `Phase6`, `Phase9`, Live Apache |

---

## 3. Security & Data Integrity Test Cases (`Phase10SecurityAndAttackQaTest.php`)

- **`SEC-01a/b` SQL Injection:** Malicious `' OR '1'='1`, `; DROP TABLE audit_logs; --`, and `UNION SELECT` inputs rejected safely in login and neutralized in parameterized Admin search/audit queries.
- **`SEC-02` XSS & CSP:** `Security::escape()` converts HTML script/event payloads cleanly; static scan confirmed `CSP_MATCHES=0` inline `<script>` / `on*=` attributes in `public/**/*.php`, and zero `innerHTML` / `eval` patterns in `public/assets/js/*.js`.
- **`SEC-03a..f` File Upload & Aadhaar Privacy:** PHP webshell spoofed as `.jpg`, `<svg onload=...>` spoofed as `.png`, corrupt/truncated PNG, path-traversal filename (`../../config/.env.png`), OCR-detected unmasked 12-digit Aadhaar (`3456 7890 1234`), and manually submitted 12-digit Aadhaar were all blocked cleanly.
- **`SEC-04a/b` Confidential Note & Document IDOR Isolation:** Verified post-fix that `internal_admin_notes` entered during `UNDER_VERIFICATION` or `APPROVE` never appear in public `M-7` output or status timeline, and unverified public sessions cannot view or download passes by UUID.
- **`SEC-05a..f` CSRF, Privilege Escalation & Sensitive Settings:** Verified forged CSRF (`403`), live Apache missing-CSRF POST (`403`), operational `ADMIN` blocked (`403`) from `SuperAdminService` and sensitive settings, finalized policy lock (`403`), and masked sensitive audit history.
- **`SEC-06a..e` QR Security & Police Isolation:** Confirmed zero PII in signed QR payload, `INVALID_QR_SIGNATURE` on tampered tokens, consumed nonce replay (`409`), horizontal officer filter IDOR blocked (`403` for both `officer_id` and `officer_user_id`), and vertical Police→Admin escalation blocked (`403`).
- **`SEC-07a..c` & `DATA-01` DB Immutability & Workflow Integrity:** Triggers blocked `DELETE`/`UPDATE` on `audit_logs` and `scan_logs`; post-pass application rejection blocked; 5 failed logins enforced HTTP `423` lockout (`SEC-08`).
- **Live Apache Webroot Penetration Probe:** Confirmed post-fix that direct requests to `/E-visitor%20pass/`, `/README.md`, `/config/.env`, `/config/.env.example`, `/database/schema.sql`, `/src/bootstrap.php`, `/scripts/seed_super_admin.php`, `/tests/...`, `/docs/...`, and `/storage/vault/.htaccess` all return **HTTP `403` Forbidden**.

---

## 4. Responsive & Browser QA Status

- **Live Headless Browser Attempt:** Invoked the Chrome DevTools browser subagent (`chrome_devtools` MCP) to test Desktop (`1440×900`), Tablet (`768×1024`), and Mobile (`390×844`) viewports on the live server. The connection failed immediately (`Could not find DevToolsActivePort for chrome at C:\Users\Nanga 3 Peru\AppData\Local\Google\Chrome\User Data\DevToolsActivePort` — Chrome remote debugging was not active on the host). Therefore, **live Chrome DevTools visual/camera tests could not be executed in this environment**.
- **Static Responsive & JS Verification Completed:** Verified responsive CSS grid collapse rules at `<=1200px`, `<=1023px`, and `<=767px` in [`public/assets/css/portals.css`](file:///c:/xampp/htdocs/E-visitor%20pass/public/assets/css/portals.css) and [`components.css`](file:///c:/xampp/htdocs/E-visitor%20pass/public/assets/css/components.css), fixed mobile flex wrapping on `.portal-header__inner` and `.pass-sheet__banner` (`BUG-P10-004`), inspected camera `getUserMedia` / `BarcodeDetector` error branches in [`public/assets/js/police.js`](file:///c:/xampp/htdocs/E-visitor%20pass/public/assets/js/police.js), and verified live HTTP `200` delivery of all CSS/JS assets over Apache.
