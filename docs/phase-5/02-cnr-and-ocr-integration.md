# Phase 5: Manual Case Information Handling (`M-24`) & OCR Engine (`M-25`) Contracts

**Purpose:** Document `M-24` conditional manual case entry (`ManualCaseService`) after removing automatic external CNR court API retrieval, alongside local `M-25` OCR processing contracts.

---

## 1. M-24 Manual Case Information Handling (`ManualCaseService`)

*(Architectural Update `MC-001`: Automatic external CNR court API lookup (`CaseLookupInterface`, `CourtApiCaseLookupAdapter`, `CaseVerificationService`, and `public/visitor/api-cnr-lookup.php`) has been removed cleanly.)*

### Service Contract (`src/Integration/ManualCaseService.php`)
- **`normalizeCnr(string $rawCnr): string` & `isValidCnrSyntax(string $cnr): bool`:** Normalizes 16-character alphanumeric CNR values (`^[A-Z]{4}[A-Z0-9]{12}$`) purely as syntax validation (never implying registry verification).
- **`validateAndNormalizeLitigantCase(string $purposeCode, array $input, string $requestedVisitDate, string $today): array`:**
  - **`CASE_HEARING`:** Requires 16-char CNR, `manual_case_number`, `manual_case_type`, `manual_party_names`, `manual_court_name`, `manual_hearing_date` (`>= today`, `<= +pass.hearing_advance_booking_days`, and strictly `== requested_visit_date`); rejects `DISPOSED` case status.
  - **`ADVOCATE_VISIT`:** Requires 16-char CNR, `manual_case_number`, `manual_court_name` (and `advocate_name`); Hearing Date is hidden/unrequired.
  - **`OTHER_LEGITIMATE`:** Makes CNR & Hearing Date optional (validates CNR format if entered).
- **`persistManualCaseRecord(string $applicationId, array $caseData, string $now): string`:** Persists case details with `data_source = 'MANUALLY_ENTERED'`, `lookup_outcome = 'MANUALLY_ENTERED'`, `verification_status = 'MANUALLY_ENTERED'`, and `is_officially_verified = FALSE`.
- **`updateManualReviewStatus(array $adminUser, string $applicationId, string $newStatus, string $reviewNotes): array`:** Auditable Admin review transition (`MANUALLY_REVIEWED` / `MANUAL_REVIEW_PENDING`) that preserves `is_officially_verified = FALSE` and writes to `audit_logs` (`MANUAL_CASE_REVIEW_UPDATED`).

---

## 2. M-25 OCR Processing Engine (`OcrEngineInterface`)

### Interface Contract (`src/Ocr/OcrEngineInterface.php`)
- **Method:** `extract(string $filePath, string $mimeType, string $docTypeCode): OcrExtractionResult`
- **DTO Output (`OcrExtractionResult`):**
  - `ocrStatus`: `'COMPLETED' | 'FAILED' | 'SKIPPED'`
  - `engineName`: string identifier (e.g., `'TESSERACT_WIN'`)
  - `unmaskedAadhaarDetected`: `bool`
  - Masked extracted fields: `extractedName`, `extractedMaskedId`, `extractedDobOrYob`, `extractedGender`, `extractedAddress`
  - `isAuthenticityProof()`: always returns `false`

### Windows 11 Adapter (`src/Ocr/TesseractCliOcrAdapter.php`)
- Resolves binary path from `config['ocr']['tesseract_path']` (`TESSERACT_PATH` env var), falling back to standard Windows locations (`C:\Program Files\Tesseract-OCR\tesseract.exe`, `C:\Program Files (x86)\Tesseract-OCR\tesseract.exe`) or `tesseract` on `PATH`.
- Checks binary existence without invoking shell commands; uses array-argument `proc_open` with strict execution timeout (`OCR_TIMEOUT_SECONDS`) when running on `image/jpeg` or `image/png`.
- Returns `STATUS_SKIPPED` for `application/pdf` (avoiding unconfigured PDF rasterizers) and `STATUS_FAILED` with telemetry logged to `integration_logs` (`service_name = 'OCR_ENGINE'`) if Tesseract is not installed, allowing seamless manual review/entry on the visitor form.

---

## 3. Required External Inputs Before Production Activation

To enable live external CNR verification and local image OCR in production, please confirm:

1. **Official Court CNR / eCourts Integration Details (`M-24`):**
   - Authorized API endpoint URL (`CNR_API_URL`) and authentication mechanism (API key/header/client certificate) (`CNR_API_KEY`).
   - Exact JSON field mapping if your court service schema differs from the adapter contract above (e.g., `next_hearing_date` / `date_next_list`).
2. **Tesseract OCR Installation (`M-25`):**
   - Verified on local environment: `tesseract.exe` is currently not installed on this Windows 11 machine (`C:\Program Files\Tesseract-OCR\tesseract.exe` absent).
   - Provide `TESSERACT_PATH` in `config/.env` once Tesseract OCR for Windows is installed, or confirm manual review without local binary OCR during development.
3. **PostgreSQL Server & `M-6` Policy Decisions:**
   - Install/start PostgreSQL and enable `extension=pdo_pgsql` in `C:\xampp\php\php.ini` to run `database/schema.sql` and live DB integration.
   - Finalize `M-6` mentor rules (`PM-001`–`PM-008`) before Phase 6 begins.
