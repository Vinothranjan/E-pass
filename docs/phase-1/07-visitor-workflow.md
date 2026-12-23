# Deliverable 7: Visitor Workflow

**Document ID:** `CVMS-P1-DEL-07`  
**Covered Modules:** `M-1`, `M-2`, `M-3`, `M-4`, `M-5`, `M-6` *(Provisional)*, `M-7`, `M-14`, `M-24`, `M-25`, `M-26`, `M-27`

---

## 1. End-to-End Visitor Journey Overview

```mermaid
flowchart TD
    A["M-1: Home Page"] -->|"Apply for Pass"| B["M-2: Select Category"]
    A -->|"Track Approval Application"| T["M-7: Application Tracking"]
    B -->|"Litigant"| C["M-3: Litigant Registration"]
    B -->|"Others"| D["M-4: Others Registration"]

    C --> C1{"Self or On-Behalf?"}
    C1 -->|"Self"| C2["Populate Applicant + Actual Litigant"]
    C1 -->|"On Behalf"| C3["Separate Applicant & Actual Litigant"]
    C2 --> C7{"Purpose of Visit"}
    C3 --> C7

    C7 -->|"Case Hearing"| C4["M-24 Manual Entry: CNR + Case + Parties + Court + Hearing Date == Visit Date"]
    C7 -->|"Advocate Visit"| C9["M-24 Manual Entry: CNR + Case + Court + Advocate Details"]
    C7 -->|"Other Legitimate"| C10["Optional Case Details + Required Purpose Description"]

    C4 --> R1["Review Before Submit (Labeled Manually Entered)"]
    C9 --> R1
    C10 --> R1

    R1 --> E["M-5: Compulsory Gov Doc Upload & M-25 OCR"]

    D --> D1{"Subcategory"}
    D1 -->|"Witness / Companion / Police / Attendee"| D2["Manual Entry + M-5 Masked Aadhaar OCR"]
    D1 -->|"Court Proceedings Observer"| D3["Compulsory Purpose + Case Details + M-5 OCR"]

    D2 --> V{"Validation & Approval Gate"}
    E --> V
    D3 -->|"Mandatory Admin Approval"| Q["Generate Reference No -> Status: Submitted"]

    V -->|"Normal Validation Passed - Auto Mode Prov."| P["M-6: Generate QR Pass via M-26"]
    V -->|"Escalated e.g. Manual Hearing Fallback"| Q

    Q --> T
    T -->|"M-14 Admin Approved"| P
    T -->|"M-14 Admin Rejected"| R["Display Rejected + Reason"]
    P --> DL["View & Download QR Pass"]
```

---

## 2. Detailed Step-by-Step Visitor Workflows

### 2.1 Flow A — Litigant Self-Application (`M-1` -> `M-2` -> `M-3` -> `M-5` -> `M-6` / `M-7`)
1. Visitor opens **Home Page (`M-1`)**, reads campus-only scope & mandatory ID rules, clicks **Apply for Visitor Pass**.
2. In **`M-2`**, selects **Litigant** -> routed to **`M-3`**.
3. Selects **Applying Personally (`SELF`)**.
4. Selects **Purpose of Visit** and enters **Manual Case Information (`M-24`)**:
   - *Case Hearing:* Enters 16-char CNR, Case Number, Case Type, Parties, Presiding Court, and Hearing Date matching `requested_visit_date` (within advance booking days, `case_status != DISPOSED`).
   - *Advocate Visit:* Enters 16-char CNR, Case Number, Court Name, and Advocate Name (no Hearing Date required).
   - *Other Legitimate Court Visit:* CNR & Hearing Date optional; enters detailed purpose justification.
5. Reviews entered data on the **Review Before Submit** card (`Manually Entered (Unverified)`), uploads compulsory government-issued ID in **`M-5`** (`M-25` OCR convenience assist), and submits.
6. Upon passing server-side validation, provisional **`M-6`** QR pass is generated immediately (`M-26`) and displayed for download/print.

### 2.2 Flow B — On-Behalf Litigant Application (`M-3`)
1. Applicant selects **Applying on Behalf of Litigant (`ON_BEHALF`)** (critical when litigant is arrested or incapacitated).
2. System captures **separate Applicant fields** (Name, Mobile, Relationship, On-Behalf Reason) AND **separate Actual Litigant fields** (Name, Party Role, Custody Status, etc.).
3. Performs conditional manual case validation (`M-24`), Purpose validation, and Compulsory Document Upload (`M-5`).
4. Pass holder attribution follows finalized clarification `Q-008` (distinguishing Applicant entering campus vs. Actual Litigant).

### 2.3 Flow C — Others Standard Subcategories (`M-4`)
*(Applies to: `Witness`, `Witness companion`, `Police`, `Court attendee`)*
1. Visitor selects **Others** -> chosen subcategory in **`M-2`** -> routed to **`M-4`**.
2. Uploads compulsory government document / Masked Aadhaar (`M-5`) -> **`M-25`** extracts permitted fields -> visitor reviews and corrects extracted fields (or fills manually).
3. Enters subcategory-specific context and visit date.
4. Passes normal automated validation -> proceeds directly to provisional **`M-6`** QR Pass generation (NOT forced into Admin approval queue / `M-7`).

### 2.4 Flow D — Court Proceedings Observer (`M-4` -> `M-7` -> `M-14` -> `M-6`)
1. Visitor selects **Others** -> **People visiting to observe ongoing court proceedings** in **`M-2`**.
2. In **`M-4`**, system enforces:
   - Compulsory detailed **Purpose of Visit**.
   - Compulsory **Relevant Case Details**.
   - Compulsory Masked Aadhaar / Gov ID upload + OCR review (`M-5`).
3. Submission ALWAYS creates an approval-gated request (`is_approval_required = true`), issues a unique **Reference Number**, dispatches confirmation (`M-27`), and directs visitor to **`M-7` Application Tracking**.
4. Visitor checks **`M-7`** using Reference Number + verification factor (`Q-022`), observing statuses: `Submitted` -> `Under Verification` -> `Approved` (or `Rejected` with reason) -> `Pass Generated`.
5. Once `Pass Generated`, visitor views and downloads the pass directly via **`M-6`**.
