-- Migration 005: Remove Automatic CNR Retrieval & Implement Manual Case Information Entry (M-24)
-- Safe, non-destructive additive migration preserving all existing case_records rows and legacy columns.

BEGIN;

ALTER TABLE case_records
    ADD COLUMN IF NOT EXISTS case_type VARCHAR(100),
    ADD COLUMN IF NOT EXISTS case_status VARCHAR(60),
    ADD COLUMN IF NOT EXISTS visit_purpose_code VARCHAR(40),
    ADD COLUMN IF NOT EXISTS data_source VARCHAR(30) NOT NULL DEFAULT 'MANUALLY_ENTERED',
    ADD COLUMN IF NOT EXISTS verification_status VARCHAR(30) NOT NULL DEFAULT 'MANUALLY_ENTERED',
    ADD COLUMN IF NOT EXISTS reviewed_by_admin_id UUID REFERENCES users(user_id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS reviewed_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS review_notes TEXT,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW();

ALTER TABLE case_records DROP CONSTRAINT IF EXISTS case_records_lookup_outcome_check;
ALTER TABLE case_records ADD CONSTRAINT case_records_lookup_outcome_check
    CHECK (lookup_outcome IN ('MANUALLY_ENTERED', 'MANUAL_FALLBACK_UNAVAILABLE', 'OBSERVER_MANUAL', 'FOUND_VERIFIED'));

ALTER TABLE case_records DROP CONSTRAINT IF EXISTS case_records_data_source_check;
ALTER TABLE case_records ADD CONSTRAINT case_records_data_source_check
    CHECK (data_source IN ('MANUALLY_ENTERED', 'LEGACY_MIGRATED'));

ALTER TABLE case_records DROP CONSTRAINT IF EXISTS case_records_verification_status_check;
ALTER TABLE case_records ADD CONSTRAINT case_records_verification_status_check
    CHECK (verification_status IN ('MANUALLY_ENTERED', 'MANUAL_REVIEW_PENDING', 'MANUALLY_REVIEWED'));

-- Backfill existing historical rows cleanly without altering manual data or deleting columns
UPDATE case_records cr
SET visit_purpose_code = vp.purpose_code,
    data_source = CASE
        WHEN cr.lookup_outcome = 'FOUND_VERIFIED' THEN 'LEGACY_MIGRATED'
        ELSE 'MANUALLY_ENTERED'
    END,
    verification_status = CASE
        WHEN va.workflow_status IN ('SUBMITTED', 'UNDER_VERIFICATION') THEN 'MANUAL_REVIEW_PENDING'
        WHEN va.reviewed_by_admin_id IS NOT NULL THEN 'MANUALLY_REVIEWED'
        ELSE 'MANUALLY_ENTERED'
    END,
    reviewed_by_admin_id = COALESCE(cr.reviewed_by_admin_id, va.reviewed_by_admin_id),
    reviewed_at = COALESCE(cr.reviewed_at, va.reviewed_at),
    updated_at = COALESCE(cr.updated_at, cr.created_at)
FROM visitor_applications va
JOIN visit_purposes vp ON vp.purpose_id = va.purpose_id
WHERE va.application_id = cr.application_id;

DROP TRIGGER IF EXISTS trg_case_records_touch_updated_at ON case_records;
CREATE TRIGGER trg_case_records_touch_updated_at
    BEFORE UPDATE ON case_records
    FOR EACH ROW EXECUTE FUNCTION fn_touch_updated_at();

CREATE INDEX IF NOT EXISTS idx_case_records_verification_status
    ON case_records (verification_status, updated_at DESC);

CREATE INDEX IF NOT EXISTS idx_case_records_hearing_date
    ON case_records (manual_hearing_date) WHERE manual_hearing_date IS NOT NULL;

UPDATE system_settings
SET setting_value = 'false',
    is_locked_finalized = TRUE,
    description = 'LOCKED: Automatic external CNR API lookup removed under manual-only M-24 architecture'
WHERE setting_key = 'cnr.integration_enabled';

UPDATE system_settings
SET setting_value = 'false',
    description = 'Case Hearing uses visitor-declared manual hearing date matched to visit date directly with MANUALLY_ENTERED badge'
WHERE setting_key = 'cnr.manual_hearing_requires_admin';

COMMIT;
