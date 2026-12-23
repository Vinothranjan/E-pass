# Phase 11 Handover: 6. User Manuals (Visitor, Police & Admin)

---

## 1. Visitor Portal User Guide (`M-1` – `M-7`)

1. **Start Registration (`M-1` / `M-2`):** Open `https://localhost/E-visitor%20pass/public/` and click **Apply for Visitor Pass**. Select **Litigant** or **Others** (`Witness`, `Witness Companion`, `Visiting Police Officer`, `General Court Attendee`, or `Ongoing Court Proceedings Observer`).
2. **Litigant Registration & Manual Case Entry (`M-3` / `M-24`):**
   - Select **Applying Personally (Self)** or **Applying on Behalf of Litigant** (enter distinct Applicant & Litigant information when applying for an arrested/unavailable litigant).
   - Select **Visit Purpose** and **Requested Visit Date**:
     - **Case Hearing (`CASE_HEARING`):** Enter 16-character CNR (e.g., `MHAU010012342026`), Case Number, Case Type, Case Title/Parties, Presiding Court, and declared **Hearing Date** matching your Visit Date (not in the past, not `DISPOSED`).
     - **Advocate Visit (`ADVOCATE_VISIT`):** Enter 16-character CNR, Case Number, Presiding Court, and Advocate Name (no Hearing Date required).
     - **Other Legitimate Visit (`OTHER_LEGITIMATE`):** CNR and Hearing Date are optional; describe your specific court business.
   - Click **Upload & Run OCR** (`M-5`): Upload JPG, PNG, or PDF (mask first 8 digits of any Aadhaar card `XXXX-XXXX-1234`). Review extracted/manual details and check confirmation.
   - Click **Review Details** to inspect the summary card (`Manually Entered (Unverified)`), accept the declaration, and submit.
3. **Pass Access (`M-6`) vs. Application Tracking (`M-7`):**
   - Standard validated visits (including validated Litigant applications) immediately generate your QR pass: click **View & Print Visitor Pass** or **Download Pass (PDF)**.
   - Approval-gated visits (e.g., `Ongoing Court Proceedings Observer`) display a Reference Number. Use **Track Approval Application (`M-7`)** with your Reference Number + registered mobile number to check status (`SUBMITTED` -> `UNDER_VERIFICATION` -> `APPROVED`/`REJECTED` -> `PASS_GENERATED`) and download the pass once approved.

---

## 2. Police Gate Terminal User Manual (`M-8` – `M-12`)

1. **Account Registration & Activation (`M-8`):** Register at [`public/police/register.php`](../../public/police/register.php). Logins remain blocked until an Admin approves and activates your badge account (`M-19`).
2. **Gate Terminal & QR Scanning (`M-9`):** Sign in at [`public/police/login.php`](../../public/police/login.php) and open **QR Scanner (`M-9`)**. Grant browser camera permission (HTTPS required on non-localhost devices) or paste/enter a Pass Number or raw QR token manually if camera access is unavailable.
3. **Entry Verification (`M-10` — Visitor Outside):** Inspect the returned visitor name, category, masked ID, and pass validity. Physically verify the visitor's original government ID card, check the physical verification box, and click **Confirm Entry (IN)** (or reject on ID mismatch).
4. **Exit Verification (`M-11` — Visitor Inside):** Re-scan the **exact same QR** when the visitor leaves campus. Confirm identity and click **Confirm Exit (OUT)** (single-visit passes close automatically as `COMPLETED`).
5. **Own Scan History (`M-12`):** Open [`public/police/scan-history.php`](../../public/police/scan-history.php) and filter by date or action to inspect **only your own** scan records.

---

## 3. Admin Portal User Manual (`M-13` – `M-22`)

1. **Sign In & Dashboard (`M-13`):** Open `https://localhost/E-visitor%20pass/public/admin/login.php` and authenticate with your `ADMIN` or `SUPER_ADMIN` credentials. Review live DB-driven KPIs and analytical charts.
2. **Visitor Review & Manual Case Notes (`M-14`):** Under **Visitors / Approvals**, inspect dossiers separated by Applicant vs. Actual Visitor, examine manually entered case records (`Manually Entered` / `Manual Review Pending` / `Manually Reviewed`), record optional `Mark Manually Reviewed` notes, approve/reject observer applications, or revoke/reissue active passes.
3. **Live Campus Occupancy & Entry/Exit Records (`M-15` / `M-16`):** Monitor every unclosed `IN` (`exit_at IS NULL`) under **Occupancy**. Overdue entries stay flagged cleanly without auto-closing; use **Record Authorized Exit Correction** (`>= 8`-char justification) only when an exit actually occurred without a gate scan. Review all officers' scan logs under **Scan History & Movements**.
4. **Document Vault (`M-17`) & Staff Management (`M-18` / `M-19`):** Inspect vaulted uploads via **Restricted Stream View** (each access is audit-logged). Employee approvals require manual verification confirmation of the uploaded original organizational authorization document (`M-18`). Police management (`M-19`) assigns campus gates and activates/deactivates officers instantly.
5. **Reports (`M-20`), Audit Logs (`M-21`) & Settings (`M-22`):** Generate all 8 date-filtered CSV reports, review append-only audit trails, manage active campus gates, and configure system rules (`SUPER_ADMIN` required for Admin account creation and sensitive credential flags).
