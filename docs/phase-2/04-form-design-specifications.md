# Deliverable 5: Form Design Specifications

**Document ID:** `CVMS-P2-DEL-05`  
**Scope:** Field ergonomics, conditional logic, validation display patterns, inline error semantics, and data-minimization UX across all forms in all three portals.

---

## 1. Global Form UX Standards

1. **Top-Aligned Explicit Labels:** Every input has a visible `<label for="...">` above the field (never placeholder-only labels!). Required fields display a subtle red asterisk `*` with screen-reader `aria-required="true"`.
2. **Inline Validation Timing:**
   - Validate format on **blur** (after user leaves field) + re-validate all visible rules on **submit**. Never fire aggressive error messages on the very first keystroke while typing!
   - Errors render directly beneath the invalid field (`aria-describedby`) with a red Alert-Circle SVG icon (`14px`) + clear corrective sentence (e.g., `"Enter a 16-character CNR number (e.g., MHAU010012342024)"`), never vague `"Invalid input"`.
3. **Summary Error Banner:** On form submission failure with multiple errors, focus shifts smoothly to a dismissible/linked error summary box at the top of the form listing clickable links to each invalid field.
4. **Preventing Accidental Double-Submit:** Primary submit buttons transition immediately on submit to disabled + inline spinner (`"Submitting..."`) until server response completes.

---

## 2. Complex & Domain-Critical Form Specifications

### 2.1 `M-3` Litigant Registration Form (Self vs. On-Behalf + Conditional Manual Case Entry)
| Section | Conditional Behavior & UI Mechanics | Validation & Business Guardrails |
| :--- | :--- | :--- |
| **Mode Selector** | Radio cards: `Applying Personally (Self)` vs `Applying on Behalf of Litigant`. | Switching mode preserves already typed case/purpose fields; opens two distinct fieldsets (`Applicant` vs `Actual Litigant`) in `On-Behalf` mode. |
| **Applicant Block** | Visible separately in `On-Behalf`; includes `Relationship to Litigant` dropdown & `Reason Litigant Cannot Apply` (`Arrested / In Custody`, `Hospitalized`, `Minor/Elderly/Other`). | Both Applicant & Actual Litigant blocks validated independently; clarifies who physically visits campus. |
| **Visit Purpose Selector** | Dropdown/cards: `Case Hearing`, `Advocate Visit`, `Other Legitimate Visit`. | Dynamically updates mandatory field indicators and hides `Hearing Date` under `ADVOCATE_VISIT`. Syncs `manual_hearing_date` <-> `requested_visit_date` under `CASE_HEARING`. |
| **Manual Case Form (`M-24`)** | Open inputs: `CNR Number` (16-char uppercase), `Case Number`, `Case Type`, `Presiding Court`, `Parties/Case Title`, `Case Status`, `Case Stage`, `Hearing Date`. Displays notice: *"Manually provided; not automatically verified against official court records."* | Syntax-only CNR check (`^[A-Z]{4}[A-Z0-9]{12}$`). `CASE_HEARING` mandates all core case fields + non-past `Hearing Date == requested_visit_date` and rejects `DISPOSED`. `OTHER_LEGITIMATE` leaves CNR & Hearing Date optional. Includes interactive **Review Details** card before submission. |

### 2.2 `M-4` Others Registration Form
- **Pre-Bound Subcategory Banner:** Displays selected `M-2` subcategory (`Witness`, `Witness Companion`, `Police`, `Court Attendee`, `Court Proceedings Observer`).
- **Compulsory Court Observer Fields:** Selecting `Court Proceedings Observer` activates mandatory `Detailed Purpose of Visit` (textarea with live character guidance) + mandatory `Case Details` group (`Case Number / CNR`, `Court Name`, `Party Context`) + prominent Amber banner: `"Admin verification and approval are mandatory before pass generation."`
- **OCR-First Assist Flow:** Placing `M-5` Masked Aadhaar upload near the top allows `M-25` extraction to pre-fill Name, Masked ID (`XXXX-XXXX-1234`), Gender, DOB/YOB, and Address; pre-filled inputs show a crisp subtle tag `"OCR Pre-filled — Verify & Edit"`, guaranteeing 100% manual editability/correction.

### 2.3 `M-5` Document Upload & Masked Aadhaar Privacy UX
- **Instruction Callout:** Visual miniature guide showing an Aadhaar card with the first 8 digits crossed/masked (`XXXX XXXX 1234`), explicitly instructing visitors not to upload unmasked Aadhaar numbers.
- **Drag-and-Drop / File Picker + Camera Option:** Clearly lists accepted types (`JPG`, `PNG`, `PDF` per `Q-020`) and max file size (`M-22`).
- **OCR Review Split Card:** Left side renders preview thumbnail (`object-fit: contain`) with `[Replace File]`; right side renders editable fields + explicit Amber compliance badge: `"OCR extraction is for convenience only and does not prove document authenticity."`
- **Unmasked Aadhaar Alert:** If `M-25` detects a full 12-digit number, displays immediate red privacy alert handling per `Q-018` (`Upload Masked Aadhaar` vs. `Auto-Masked Preview`).

### 2.4 `M-7` Application Tracking Form
- Two fields: `Reference Number` (Monospace uppercase input) + Secondary Verification (`Registered Mobile Number` / OTP per `Q-022`).
- Inline guidance note: `"Only required for applications needing Administrative approval (e.g., Court Proceedings Observers)."`

### 2.5 Police Gate Verification Form (`M-10` / `M-11`)
- **Zero Typing Friction:** Primary confirmation requires only inspecting visitor details + checking the large `48px`-row `[ ] I confirm physical government ID matches this pass` checkbox -> unlocking the giant `[CONFIRM ENTRY (IN)]` or `[CONFIRM EXIT (OUT)]` button.
- **Rejection / Discrepancy Path:** Clicking `[Reject — Identity Mismatch]` opens a focused reason selector (`Photo/ID Mismatch`, `No Original ID Presented`, `Suspected Forged Document`, `Security Hold`, `Other`) + required short note.

### 2.6 Admin Approval & Occupancy Correction Forms (`M-14`, `M-15`, `M-18`, `M-19`, `M-22`)
- **Decision Forms (`M-14` / `M-18` / `M-19`):**
  - `M-18` Employee Verification explicitly blocks clicking `[Approve Employee]` until `[ ] I have manually verified the original organizational authorization document` is checked!
  - All `Reject`, `Suspend`, and `Revoke Pass` actions require a non-empty reason field before submit unlocks.
- **Manual Occupancy Correction Modal (`M-15`):**
  - Displays read-only Entry Timestamp, Gate, and Visitor Name at top.
  - Requires `Verified Exit Date & Time` (min bounded strictly `>= Entry Timestamp` and `<= Current Time`), `Reason Code`, `Detailed Justification`, and explicit acknowledgement `[ ] Confirm Permanent Audit Log Entry (M-21)`.
- **System Settings Form (`M-22`):**
  - Segmented tabs with dirty-state detection (`"Unsaved changes"` indicator), explicit `Locked by Finalized Rule` read-only switches for mandatory compliance invariants, and masked password/API inputs.
