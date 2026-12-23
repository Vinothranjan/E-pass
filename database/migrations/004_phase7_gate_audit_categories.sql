-- ============================================================================
-- Migration 004: Phase 7 Gate Audit Categories & Pass/CNR Audit Parity
-- Safe additive migration for existing evisitor_db installations.
-- ============================================================================

BEGIN;

ALTER TABLE audit_logs
    DROP CONSTRAINT IF EXISTS audit_logs_event_category_check;

ALTER TABLE audit_logs
    ADD CONSTRAINT audit_logs_event_category_check
    CHECK (event_category IN (
        'AUTHENTICATION',
        'ACCOUNT_GOVERNANCE',
        'VISITOR_APPLICATION',
        'VISITOR_PASS',
        'PASS_LIFECYCLE',
        'GATE_MOVEMENT',
        'GATE_SECURITY',
        'OCCUPANCY_CORRECTION',
        'DOCUMENT_ACCESS',
        'CNR_INTEGRATION',
        'SYSTEM_SETTINGS',
        'SECURITY_EVENT',
        'REPORT_EXPORT'
    ));

COMMIT;
