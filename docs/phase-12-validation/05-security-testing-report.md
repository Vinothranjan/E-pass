# 05. Security Testing Report — Court Visitor Management System (CVMS)

**Test Date:** 2026-12-21  
**Automated Attack Suite (`tests/Phase10SecurityAndAttackQaTest.php`):** `28 Passed | 0 Failed`  
**Live HTTPS Edge Suite (`scratch/apache_live_qa.php`):** `42 Passed | 0 Failed`

---

## 1. Automated Security Verification Matrix (`Phase10SecurityAndAttackQaTest`)

| Test ID | Security Control Tested | Expected Result | Actual Result | Status |
| :--- | :--- | :--- | :--- | :--- |
| `SEC-01a/b` | SQL Injection (Auth login & Admin search/audit) | Parameterized PDO statements neutralize SQLi payloads cleanly without bypassing login or failing queries. | Rejected safely on login; parameterized safely in Admin queries. | **PASS** |
| `SEC-02` | XSS Output Escaping | `Security::escape()` neutralizes `<script>` and inline HTML event attributes. | Verified escaped output. | **PASS** |
| `SEC-03a/b/c` | File Upload Type Spoofing & Corruption | PHP webshell spoofed as `.jpg`, SVG XSS spoofed as `.png`, and truncated PNG rejected by magic bytes & image parser. | All rejected (`Unsupported file type. Allowed formats: JPG, PNG, PDF.`). | **PASS** |
| `SEC-03d/f` | Aadhaar Privacy Masking | Unmasked 12-digit Aadhaar rejected in both OCR extracted text and manual input fields before persistence. | Both upload and manual entry rejected cleanly. | **PASS** |
| `SEC-03e` | Upload Filename Path Traversal | `../` path segments stripped by vault sanitization. | Verified sanitized basename. | **PASS** |
| `SEC-04a/b` | M-7 & Pass IDOR / Info Disclosure | Public tracking strips `internal_admin_notes`; unauthorized session blocked from viewing/downloading another user's pass. | Internal notes stripped; IDOR returns `403`. | **PASS** |
| `SEC-05a/b` | CSRF Token Verification | Forged/missing CSRF token throws `403 AuthException`; valid session-bound token passes. | `403 AuthException` verified. | **PASS** |
| `SEC-05c/d/e/f` | Privilege Escalation & Settings Integrity | Operational `ADMIN` blocked (`403`) from `SUPER_ADMIN` account creation & sensitive keys; locked campus policy (`never_auto_close_missing_out`) immutable; sensitive history values masked. | All privilege boundaries & masking enforced. | **PASS** |
| `SEC-06a/b/c` | QR Integrity, Zero-PII & Replay Prevention | Signed QR payload contains zero visitor PII; bit-flipped payload returns `INVALID_QR_SIGNATURE`; consumed inspection nonce blocked (`409`). | Tamper & replay blocked cleanly. | **PASS** |
| `SEC-06d-1/2`, `SEC-06e` | Police Horizontal IDOR & Portal RBAC | Officer blocked (`403`) from viewing peer scans via `officer_user_id` or `officer_id`; Officer blocked (`403`) from Admin portal. | All horizontal/vertical escalations blocked (`403`). | **PASS** |
| `SEC-07a/b/c` | Append-Only Security Logs | DB triggers block `UPDATE` & `DELETE` on `audit_logs` and `DELETE` on `scan_logs`. | Integrity triggers raised exceptions cleanly. | **PASS** |
| `DATA-01` | Workflow State Integrity | Rejecting application after `PASS_GENERATED` prohibited. | Rejected cleanly. | **PASS** |
| `SEC-08` | Brute-Force Lockout | Valid credentials blocked (`HTTP 423`) after 5 failed attempts within window. | Account locked (`423`) accurately. | **PASS** |

---

## 2. Live HTTPS / Apache Boundary Probes (`apache_live_qa.php`)

| Probe Category | Exact Request(s) Tested | Observed HTTP Response & Verification | Status |
| :--- | :--- | :--- | :--- |
| **HTTP -> HTTPS Enforcement** | `GET http://localhost/E-visitor%20pass/` | `HTTP 307` -> `Location: https://localhost/E-visitor%20pass/public/index.php` | **PASS** |
| **Non-Webroot `.htaccess` Blocking (`8` paths)** | `config/.env`, `config/app.php`, `storage/.qr_secret.key`, `storage/logs/php_errors.log`, `src/bootstrap.php`, `database/schema.sql`, `tests/Phase4AuthRoleTest.php`, `scripts/backup_db.ps1` | All `8/8` returned `HTTP 403 Forbidden`. | **PASS** |
| **HTTP Security Headers & Session Cookie** | `GET https://localhost/E-visitor%20pass/public/admin/login.php` | `200 OK`; `X-Frame-Options: DENY`; `X-Content-Type-Options: nosniff`; `Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'`; `Permissions-Policy: camera=(self), microphone=(), geolocation=()`; `Set-Cookie: CVMS_SESSID=...; path=/; secure; HttpOnly; SameSite=Lax`. | **PASS** |
| **Unauthenticated API & Wrong Methods (`6`)** | `GET api-upload-ocr.php` (`405`), `GET api-scan-inspect.php` (`405`), `POST api-scan-inspect.php` (`401`), `POST api-gate-confirm.php` (`401`), `GET api-dashboard-metrics.php` (`401`), `GET logout.php` (`405`), `POST audit-logs.php` (`405`) | Strictly JSON errors or safe status messages with zero stack-trace leaks (`traceLeak=NO`). | **PASS** |
| **CSRF Enforcement Across All Forms (`12` POSTs)** | Missing/invalid CSRF on `api-upload-ocr.php`, `logout.php`, `admin/login.php`, `police/login.php`, `police/register.php`, `employee/login.php`, `employee/register.php`, `auth/forgot-password.php`, `auth/reset-password.php`, `visitor/litigant-register.php`, `visitor/others-register.php`, `visitor/track.php` | All 12 CSRF POST probes (1 JSON API + 11 HTML forms) returned **`HTTP 403`** cleanly with `traceLeak=NO` (`BUG-02` verified resolved). | **PASS** |
| **Upload Attacks Over HTTPS (`2`)** | Webshell disguised as `.jpg` + SVG XSS disguised as `.png` posted (with session/CSRF) to `api-upload-ocr.php` | Both rejected with `HTTP 400` (`Unsupported file type. Allowed formats: JPG, PNG, PDF.`). | **PASS** |
| **IDOR & Protected Document Stream (`4`)** | Unauth `document-stream.php` (`302`), IDOR `pass-view.php` (`403`), IDOR `pass-download.php` (`403`), invalid `track.php` lookup (`200` safe notice) | Strictly enforced with `traceLeak=NO`. | **PASS** |

---

## 3. Vulnerabilities & Hardening Fixed During Validation

| Issue | Component | Risk Prior to Fix | Correction Implemented | Retest Result |
| :--- | :--- | :--- | :--- | :--- |
| **`BUG-02`** | `public/{admin,police,employee,auth,visitor}` POST handlers | High: Uncaught `AuthException` on missing/stale CSRF threw unhandled HTTP `500` HTML error pages and logged unhandled errors. | Caught `AuthException` across all 8 auth/staff/logout handlers (`HTTP 403` + clean UI notice) and returned explicit `HTTP 403` on the 3 visitor CSRF blocks. | `apache_live_qa.php`: 12/12 CSRF POSTs return `403`, zero `500`s. |
| **`BUG-03`** | `src/Core/Security.php` | High (Functional Security Policy Mismatch): `style-src 'self'` blocked `499` legitimate template inline `style=` rules. | Relaxed CSP strictly to `style-src 'self' 'unsafe-inline'` while maintaining `script-src 'self'` (zero inline `<script>` / `on*=` attributes remain in codebase). | Confirmed live HTTPS CSP header + normal asset rendering. |
| **`BUG-07`** | `public/admin/{approvals,documents,employees,police,visitor-detail}.php` | Medium: Seven `target="_blank"` preview links omitted `rel="noopener noreferrer"` (reverse tabnabbing risk). | Added `rel="noopener noreferrer"` to all 7 links. | `php -l` (`96/0`) + verified in all 5 templates. |
| **`BUG-04`** | `src/Core/View.php` | Low/Medium: Admin `403` error page emitted broken `/admin/assets/css` stylesheet URL on nested route error (`super-admin.php`). | Normalized portal subpaths before computing `dirname($homeUrl)`. | `php -l` (`96/0`) clean. |
