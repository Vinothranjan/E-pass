<?php
declare(strict_types=1);

/**
 * Phase 9 End-to-End Integration Test Suite:
 * Verifies all 18 integration tasks across Visitor (M-1..M-7), Police (M-8..M-12),
 * Admin (M-13..M-22), and Backend Services (M-23..M-28) wired through cvms_container().
 *
 * Execution:
 *   C:\xampp\php\php.exe tests/Phase9EndToEndIntegrationTest.php
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Cvms\Auth\AuthException;
use Cvms\Auth\AuthService;
use Cvms\Auth\RbacService;
use Cvms\Core\Database;
use Cvms\Core\Security;
use Cvms\Notification\NotificationTransportInterface;
use Cvms\Ocr\OcrEngineInterface;
use Cvms\Ocr\OcrExtractionResult;

final class Phase9Runner
{
    private int $passed = 0;
    private int $failed = 0;
    private array $results = [];
    private array $tempFiles = [];

    public function assertTrue(bool $cond, string $name, string $detail = ''): void
    {
        if ($cond) {
            $this->passed++;
            $this->results[] = "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '');
        } else {
            $this->failed++;
            $this->results[] = "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '');
        }
    }

    public function assertEquals(mixed $expected, mixed $actual, string $name): void
    {
        $ok = $expected === $actual;
        $detail = $ok ? '' : ('expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
        $this->assertTrue($ok, $name, $detail);
    }

    public function expectException(callable $fn, string $exceptionClass, string $name): void
    {
        try {
            $fn();
            $this->assertTrue(false, $name, "Expected {$exceptionClass} was not thrown");
        } catch (Throwable $e) {
            $ok = is_a($e, $exceptionClass);
            $this->assertTrue($ok, $name, $e->getMessage());
        }
    }

    public function createTempPng(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cvms_p9_png_');
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        );
        file_put_contents($tmp, $png);
        $this->tempFiles[] = $tmp;
        return $tmp;
    }

    public function createTempPdf(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cvms_p9_pdf_');
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
        file_put_contents($tmp, $pdf);
        $this->tempFiles[] = $tmp;
        return $tmp;
    }

    public function trackCleanup(string $path): void
    {
        $this->tempFiles[] = $path;
    }

    public function cleanup(): void
    {
        foreach ($this->tempFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    public function summary(string $driver): int
    {
        echo "=== CVMS Phase 9 End-to-End Integration Test Results ===\n";
        echo "Driver: {$driver}\n";
        foreach ($this->results as $r) {
            echo $r . "\n";
        }
        echo str_repeat('-', 72) . "\n";
        echo "Passed: {$this->passed} | Failed: {$this->failed}\n";
        return $this->failed === 0 ? 0 : 1;
    }
}

final class Phase9OcrDouble implements OcrEngineInterface
{
    public function extract(string $filePath, string $mimeType, string $docTypeCode): OcrExtractionResult
    {
        return new OcrExtractionResult(
            ocrStatus: OcrExtractionResult::STATUS_SUCCESS,
            engineName: 'TESSERACT_TEST_DOUBLE',
            confidenceScore: 95.25,
            unmaskedAadhaarDetected: false,
            extractedName: 'KIRAN VERMA',
            extractedMaskedId: 'XXXX-XXXX-4321',
            extractedDobOrYob: '1991-04-12',
            extractedGender: 'MALE',
            extractedAddress: '22 Residency Road, Salem',
            sanitizedPayload: ['source' => $docTypeCode],
            processingDurationMs: 18
        );
    }
}

final class Phase9NotifyDouble implements NotificationTransportInterface
{
    public array $sent = [];

    public function send(string $channel, string $recipient, string $subject, array $templateData): array
    {
        $this->sent[] = compact('channel', 'recipient', 'subject', 'templateData');
        return ['status' => 'SENT', 'code' => 'INTEGRATION_OK', 'detail' => 'Delivered'];
    }
}

function buildPhase9MirrorDb(string $today): Database
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec("
        CREATE TABLE roles (role_id INTEGER PRIMARY KEY AUTOINCREMENT, role_code TEXT NOT NULL UNIQUE, role_name TEXT NOT NULL, description TEXT, is_system_locked INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1);
        CREATE TABLE permissions (permission_id INTEGER PRIMARY KEY AUTOINCREMENT, permission_code TEXT NOT NULL UNIQUE, module_code TEXT NOT NULL, description TEXT NOT NULL);
        CREATE TABLE role_permissions (role_id INTEGER NOT NULL, permission_id INTEGER NOT NULL, PRIMARY KEY (role_id, permission_id));
        CREATE TABLE users (
            user_id TEXT PRIMARY KEY, email TEXT NOT NULL UNIQUE, login_identifier TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL, full_name TEXT NOT NULL, mobile_number TEXT,
            account_status TEXT NOT NULL DEFAULT 'PENDING_VERIFICATION', failed_login_attempts INTEGER NOT NULL DEFAULT 0,
            locked_until TEXT, session_version INTEGER NOT NULL DEFAULT 1, password_changed_at TEXT, last_login_at TEXT,
            created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        );
        CREATE TABLE user_roles (user_id TEXT NOT NULL, role_id INTEGER NOT NULL, is_primary INTEGER NOT NULL DEFAULT 1, assigned_by_user_id TEXT, assigned_at TEXT NOT NULL, PRIMARY KEY (user_id, role_id));
        CREATE TABLE campus_gates (
            gate_id INTEGER PRIMARY KEY AUTOINCREMENT, gate_code TEXT NOT NULL UNIQUE, gate_name TEXT NOT NULL,
            location_description TEXT, is_active INTEGER NOT NULL DEFAULT 1, created_by_admin_id TEXT, created_at TEXT, updated_at TEXT
        );
        CREATE TABLE user_sessions (
            session_id TEXT PRIMARY KEY, session_token_hash TEXT NOT NULL UNIQUE, user_id TEXT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
            active_gate_id INTEGER REFERENCES campus_gates(gate_id), ip_address TEXT, user_agent_hash TEXT,
            created_at TEXT NOT NULL, last_activity_at TEXT NOT NULL, expires_at TEXT NOT NULL, revoked_at TEXT, revocation_reason TEXT
        );
        CREATE TABLE password_reset_tokens (
            token_id TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
            token_hash TEXT NOT NULL UNIQUE, expires_at TEXT NOT NULL, used_at TEXT, requested_ip TEXT, created_at TEXT NOT NULL
        );
        CREATE TABLE account_verifications (
            verification_id TEXT PRIMARY KEY, target_user_id TEXT NOT NULL, account_type TEXT NOT NULL,
            decision_status TEXT NOT NULL CHECK (decision_status IN ('SUBMITTED', 'UNDER_VERIFICATION', 'APPROVED', 'REJECTED', 'SUSPENDED', 'REACTIVATED', 'DEACTIVATED')),
            reviewed_by_admin_id TEXT, original_doc_verified INTEGER NOT NULL DEFAULT 0,
            decision_reason TEXT, internal_notes TEXT, decided_at TEXT NOT NULL
        );
        CREATE TABLE police_profiles (
            police_profile_id TEXT PRIMARY KEY, user_id TEXT NOT NULL UNIQUE REFERENCES users(user_id),
            service_badge_number TEXT NOT NULL UNIQUE, rank_title TEXT NOT NULL, station_or_unit TEXT NOT NULL,
            assigned_gate_id INTEGER REFERENCES campus_gates(gate_id), service_doc_id TEXT,
            verification_status TEXT NOT NULL DEFAULT 'PENDING_VERIFICATION', verified_by_admin_id TEXT, verified_at TEXT,
            created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        );
        CREATE TABLE employee_profiles (
            employee_profile_id TEXT PRIMARY KEY, user_id TEXT NOT NULL UNIQUE REFERENCES users(user_id),
            employee_code TEXT NOT NULL UNIQUE, designation TEXT NOT NULL, department_unit TEXT NOT NULL,
            auth_doc_ref_number TEXT NOT NULL, auth_document_id TEXT NOT NULL, original_doc_verified INTEGER NOT NULL DEFAULT 0,
            verification_status TEXT NOT NULL DEFAULT 'PENDING_VERIFICATION', verified_by_admin_id TEXT, verified_at TEXT,
            rejection_reason TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        );
        CREATE TABLE visitor_categories (
            category_id INTEGER PRIMARY KEY AUTOINCREMENT, category_code TEXT NOT NULL UNIQUE, primary_group TEXT NOT NULL,
            display_name TEXT NOT NULL, requires_admin_approval INTEGER NOT NULL DEFAULT 0, requires_case_details INTEGER NOT NULL DEFAULT 0,
            requires_cnr INTEGER NOT NULL DEFAULT 0, sort_order INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE visit_purposes (
            purpose_id INTEGER PRIMARY KEY AUTOINCREMENT, purpose_code TEXT NOT NULL UNIQUE, applicable_group TEXT NOT NULL,
            display_name TEXT NOT NULL, requires_admin_approval INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE document_types (
            doc_type_id INTEGER PRIMARY KEY AUTOINCREMENT, doc_type_code TEXT NOT NULL UNIQUE, display_name TEXT NOT NULL,
            doc_scope TEXT NOT NULL, supports_ocr INTEGER NOT NULL DEFAULT 0, aadhaar_masking_required INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE visitor_persons (
            person_id TEXT PRIMARY KEY, full_name TEXT NOT NULL, mobile_number TEXT, email TEXT, gender TEXT,
            date_of_birth TEXT, age_years INTEGER, address_text TEXT, doc_type_id INTEGER REFERENCES document_types(doc_type_id),
            gov_id_masked_number TEXT, created_at TEXT NOT NULL
        );
        CREATE TABLE visitor_applications (
            application_id TEXT PRIMARY KEY, reference_number TEXT NOT NULL UNIQUE,
            category_id INTEGER NOT NULL REFERENCES visitor_categories(category_id),
            purpose_id INTEGER NOT NULL REFERENCES visit_purposes(purpose_id),
            application_mode TEXT NOT NULL, applicant_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            actual_visitor_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            pass_holder_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            requested_visit_date TEXT NOT NULL, purpose_description TEXT,
            requires_admin_approval INTEGER NOT NULL DEFAULT 0, workflow_status TEXT NOT NULL DEFAULT 'SUBMITTED',
            declaration_accepted INTEGER NOT NULL DEFAULT 0, reviewed_by_admin_id TEXT REFERENCES users(user_id),
            reviewed_at TEXT, public_rejection_reason TEXT, internal_admin_notes TEXT,
            submitted_at TEXT NOT NULL, updated_at TEXT NOT NULL
        );
        CREATE TABLE litigant_application_details (
            application_id TEXT PRIMARY KEY REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            relationship_to_litigant TEXT, on_behalf_reason TEXT, on_behalf_notes TEXT,
            is_litigant_in_custody INTEGER NOT NULL DEFAULT 0, litigant_party_role TEXT NOT NULL,
            advocate_name TEXT, advocate_bar_id TEXT, meeting_purpose_notes TEXT
        );
        CREATE TABLE others_application_details (
            application_id TEXT PRIMARY KEY REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            observer_case_ref TEXT, observer_court_name TEXT, observer_party_context TEXT,
            witness_summons_ref TEXT, witness_court_name TEXT, primary_witness_name TEXT, primary_witness_ref TEXT,
            companion_relationship TEXT, visiting_police_badge_no TEXT, visiting_police_unit TEXT, visiting_police_duty_ref TEXT
        );
        CREATE TABLE application_status_history (
            status_history_id TEXT PRIMARY KEY, application_id TEXT NOT NULL REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            from_status TEXT, to_status TEXT NOT NULL, changed_by_user_id TEXT REFERENCES users(user_id),
            change_note TEXT, changed_at TEXT NOT NULL
        );
        CREATE TABLE case_records (
            case_record_id TEXT PRIMARY KEY, application_id TEXT NOT NULL UNIQUE REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            cnr_number TEXT, lookup_outcome TEXT NOT NULL DEFAULT 'MANUALLY_ENTERED', is_officially_verified INTEGER NOT NULL DEFAULT 0,
            case_type TEXT, case_status TEXT, visit_purpose_code TEXT,
            data_source TEXT NOT NULL DEFAULT 'MANUALLY_ENTERED', verification_status TEXT NOT NULL DEFAULT 'MANUALLY_ENTERED',
            reviewed_by_admin_id TEXT REFERENCES users(user_id), reviewed_at TEXT, review_notes TEXT,
            official_case_number TEXT, official_case_title TEXT, official_court_name TEXT,
            official_petitioner TEXT, official_respondent TEXT, official_case_stage TEXT, official_case_status TEXT,
            official_hearing_date TEXT, official_snapshot_jsonb TEXT, official_fetched_at TEXT,
            manual_case_number TEXT, manual_court_name TEXT, manual_party_names TEXT, manual_case_stage TEXT, manual_hearing_date TEXT,
            cnr_recheck_outcome TEXT, cnr_last_rechecked_at TEXT, created_at TEXT NOT NULL, updated_at TEXT
        );
        CREATE TABLE documents (
            document_id TEXT PRIMARY KEY, application_id TEXT REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            person_id TEXT REFERENCES visitor_persons(person_id), uploaded_by_user_id TEXT REFERENCES users(user_id),
            doc_type_id INTEGER NOT NULL REFERENCES document_types(doc_type_id), original_filename_sanitized TEXT NOT NULL,
            storage_relative_path TEXT NOT NULL UNIQUE, mime_type TEXT NOT NULL, file_size_bytes INTEGER NOT NULL,
            sha256_checksum TEXT NOT NULL, verification_status TEXT NOT NULL DEFAULT 'PENDING',
            verified_by_admin_id TEXT REFERENCES users(user_id), verified_at TEXT, verification_notes TEXT,
            is_purged INTEGER NOT NULL DEFAULT 0, purged_at TEXT, uploaded_at TEXT NOT NULL
        );
        CREATE TABLE document_access_logs (
            access_id TEXT PRIMARY KEY, document_id TEXT NOT NULL REFERENCES documents(document_id),
            accessed_by_user_id TEXT NOT NULL REFERENCES users(user_id), access_action TEXT NOT NULL,
            ip_address TEXT, accessed_at TEXT NOT NULL
        );
        CREATE TABLE ocr_jobs (
            ocr_job_id TEXT PRIMARY KEY, document_id TEXT NOT NULL REFERENCES documents(document_id) ON DELETE CASCADE,
            engine_name TEXT NOT NULL, ocr_status TEXT NOT NULL, confidence_score REAL,
            unmasked_aadhaar_detected INTEGER NOT NULL DEFAULT 0,
            is_authenticity_proof INTEGER NOT NULL DEFAULT 0 CHECK (is_authenticity_proof = 0),
            extracted_name TEXT, extracted_masked_id TEXT, extracted_dob_or_yob TEXT, extracted_gender TEXT,
            extracted_address TEXT, extracted_payload_jsonb TEXT, processing_duration_ms INTEGER,
            error_message TEXT, processed_at TEXT NOT NULL
        );
        CREATE TABLE ocr_reviews (
            ocr_review_id TEXT PRIMARY KEY, ocr_job_id TEXT UNIQUE REFERENCES ocr_jobs(ocr_job_id) ON DELETE SET NULL,
            application_id TEXT NOT NULL REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            reviewed_by_visitor INTEGER NOT NULL DEFAULT 1, was_manually_corrected INTEGER NOT NULL DEFAULT 0,
            corrected_fields_jsonb TEXT, final_confirmed_values_jsonb TEXT NOT NULL, reviewed_at TEXT NOT NULL
        );
        CREATE TABLE visitor_passes (
            pass_id TEXT PRIMARY KEY, application_id TEXT NOT NULL REFERENCES visitor_applications(application_id),
            pass_holder_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            pass_number TEXT NOT NULL UNIQUE, qr_token_id TEXT NOT NULL UNIQUE, qr_token_hash TEXT NOT NULL UNIQUE,
            qr_key_version TEXT NOT NULL DEFAULT 'CVMS1', issuance_mode TEXT NOT NULL,
            valid_from_date TEXT NOT NULL, valid_until_date TEXT NOT NULL, valid_from_time TEXT NOT NULL, valid_until_time TEXT NOT NULL,
            allow_reentry INTEGER NOT NULL DEFAULT 0, validity_metadata_jsonb TEXT, pass_status TEXT NOT NULL DEFAULT 'ACTIVE',
            issued_by_user_id TEXT REFERENCES users(user_id), issued_at TEXT NOT NULL,
            revoked_by_admin_id TEXT REFERENCES users(user_id), revoked_at TEXT, revocation_reason TEXT
        );
        CREATE TABLE pass_status_history (
            pass_history_id TEXT PRIMARY KEY, pass_id TEXT NOT NULL REFERENCES visitor_passes(pass_id) ON DELETE CASCADE,
            from_status TEXT, to_status TEXT NOT NULL, changed_by_user_id TEXT REFERENCES users(user_id),
            reason TEXT, changed_at TEXT NOT NULL
        );
        CREATE TABLE pass_downloads (
            download_id TEXT PRIMARY KEY, pass_id TEXT NOT NULL REFERENCES visitor_passes(pass_id) ON DELETE CASCADE,
            download_format TEXT NOT NULL, access_channel TEXT NOT NULL, ip_address TEXT, downloaded_at TEXT NOT NULL
        );
        CREATE TABLE campus_movements (
            movement_id TEXT PRIMARY KEY, pass_id TEXT NOT NULL REFERENCES visitor_passes(pass_id),
            application_id TEXT NOT NULL REFERENCES visitor_applications(application_id),
            pass_holder_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            movement_status TEXT NOT NULL DEFAULT 'INSIDE', entry_at TEXT NOT NULL,
            entry_gate_id INTEGER NOT NULL REFERENCES campus_gates(gate_id),
            entry_officer_user_id TEXT NOT NULL REFERENCES users(user_id),
            entry_identity_verified INTEGER NOT NULL, entry_remarks TEXT,
            exit_at TEXT, exit_gate_id INTEGER REFERENCES campus_gates(gate_id),
            exit_officer_user_id TEXT REFERENCES users(user_id), exit_identity_verified INTEGER, exit_remarks TEXT,
            is_late_exit INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        );
        CREATE UNIQUE INDEX uq_open_mov_pass ON campus_movements (pass_id) WHERE exit_at IS NULL;
        CREATE UNIQUE INDEX uq_open_mov_person ON campus_movements (pass_holder_person_id) WHERE exit_at IS NULL;
        CREATE TABLE scan_logs (
            scan_id TEXT PRIMARY KEY, pass_id TEXT REFERENCES visitor_passes(pass_id),
            movement_id TEXT REFERENCES campus_movements(movement_id),
            officer_user_id TEXT NOT NULL REFERENCES users(user_id),
            gate_id INTEGER NOT NULL REFERENCES campus_gates(gate_id),
            scan_input_mode TEXT NOT NULL, scanned_token_digest TEXT NOT NULL,
            attempted_action TEXT NOT NULL, scan_outcome TEXT NOT NULL,
            failure_reason_code TEXT, failure_detail TEXT, scanned_at TEXT NOT NULL
        );
        CREATE TABLE occupancy_corrections (
            correction_id TEXT PRIMARY KEY, movement_id TEXT NOT NULL UNIQUE REFERENCES campus_movements(movement_id),
            corrected_by_admin_id TEXT NOT NULL REFERENCES users(user_id),
            reason_code TEXT NOT NULL, justification_notes TEXT NOT NULL,
            corrected_exit_at TEXT NOT NULL, previous_movement_status TEXT NOT NULL, corrected_at TEXT NOT NULL
        );
        CREATE TABLE daily_counters (counter_key TEXT PRIMARY KEY, last_val INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE notifications (
            notification_id TEXT PRIMARY KEY, event_type TEXT NOT NULL, channel TEXT NOT NULL,
            recipient_user_id TEXT, recipient_contact_masked TEXT NOT NULL, subject_summary TEXT NOT NULL,
            template_data_jsonb TEXT, related_entity_type TEXT, related_entity_id TEXT,
            current_status TEXT NOT NULL DEFAULT 'QUEUED', attempt_count INTEGER NOT NULL DEFAULT 0,
            next_retry_at TEXT, created_at TEXT NOT NULL, sent_at TEXT
        );
        CREATE TABLE notification_attempts (
            attempt_id TEXT PRIMARY KEY, notification_id TEXT NOT NULL REFERENCES notifications(notification_id) ON DELETE CASCADE,
            attempt_number INTEGER NOT NULL, attempt_status TEXT NOT NULL, gateway_response_code TEXT,
            error_detail TEXT, attempted_at TEXT NOT NULL
        );
        CREATE TABLE integration_logs (
            integration_log_id TEXT PRIMARY KEY, service_name TEXT NOT NULL, operation_name TEXT NOT NULL,
            request_reference TEXT, outcome_status TEXT NOT NULL, http_status_code INTEGER, latency_ms INTEGER,
            error_summary TEXT, logged_at TEXT NOT NULL
        );
        CREATE TABLE system_settings (
            setting_key TEXT PRIMARY KEY, setting_group TEXT NOT NULL, setting_value TEXT NOT NULL,
            value_type TEXT NOT NULL, is_public_safe INTEGER NOT NULL DEFAULT 0, is_sensitive INTEGER NOT NULL DEFAULT 0,
            is_locked_finalized INTEGER NOT NULL DEFAULT 0, description TEXT NOT NULL DEFAULT '',
            updated_by_admin_id TEXT, updated_at TEXT
        );
        CREATE TABLE system_setting_history (
            setting_history_id TEXT PRIMARY KEY, setting_key TEXT NOT NULL REFERENCES system_settings(setting_key),
            old_value TEXT, new_value TEXT NOT NULL, change_reason TEXT,
            changed_by_admin_id TEXT NOT NULL REFERENCES users(user_id), changed_at TEXT NOT NULL
        );
        CREATE TABLE audit_logs (
            audit_id INTEGER PRIMARY KEY AUTOINCREMENT, event_uuid TEXT NOT NULL UNIQUE, occurred_at TEXT NOT NULL,
            actor_user_id TEXT, actor_role_code TEXT NOT NULL, actor_identifier_snapshot TEXT,
            event_category TEXT NOT NULL CHECK (event_category IN ('AUTHENTICATION', 'ACCOUNT_GOVERNANCE', 'VISITOR_APPLICATION', 'VISITOR_PASS', 'PASS_LIFECYCLE', 'GATE_MOVEMENT', 'GATE_SECURITY', 'OCCUPANCY_CORRECTION', 'DOCUMENT_ACCESS', 'CNR_INTEGRATION', 'SYSTEM_SETTINGS', 'SECURITY_EVENT', 'REPORT_EXPORT')),
            action_type TEXT NOT NULL, target_entity_type TEXT NOT NULL,
            target_entity_id TEXT NOT NULL, outcome TEXT NOT NULL CHECK (outcome IN ('SUCCESS', 'FAILURE', 'DENIED')),
            reason TEXT, old_state_jsonb TEXT,
            new_state_jsonb TEXT, ip_address TEXT, user_agent_summary TEXT, request_id TEXT
        );
        CREATE TABLE security_rate_limits (
            bucket_key TEXT PRIMARY KEY, scope_type TEXT NOT NULL, hit_count INTEGER NOT NULL DEFAULT 1,
            window_started_at TEXT NOT NULL, window_expires_at TEXT NOT NULL, blocked_until TEXT
        );
    ");

    $pdo->exec("
        INSERT INTO roles (role_code, role_name) VALUES
            ('SUPER_ADMIN', 'Super Admin'), ('ADMIN', 'Admin'), ('POLICE', 'Police'), ('EMPLOYEE', 'Employee'), ('PUBLIC_VISITOR', 'Public Visitor');
        INSERT INTO permissions (permission_code, module_code, description) VALUES
            ('public.portal.access', 'M-1', 'Public visitor access'),
            ('gate.scan.execute', 'M-9', 'Scan QR'),
            ('gate.entry.confirm', 'M-10', 'Confirm IN'),
            ('gate.exit.confirm', 'M-11', 'Confirm OUT'),
            ('gate.history.view_self', 'M-12', 'Own Scans'),
            ('employee.portal.access', 'M-18', 'Employee portal'),
            ('employee.profile.view', 'M-18', 'Employee profile'),
            ('admin.dashboard.view', 'M-13', 'Dashboard'),
            ('admin.visitor.manage', 'M-14', 'Manage Visitors'),
            ('admin.occupancy.monitor', 'M-15', 'Monitor Occupancy'),
            ('admin.occupancy.correct', 'M-15', 'Correct Occupancy'),
            ('admin.records.view_all', 'M-16', 'View All Police Scans'),
            ('admin.document.manage', 'M-17', 'Manage Docs'),
            ('admin.employee.manage', 'M-18', 'Manage Employees'),
            ('admin.police.manage', 'M-19', 'Manage Police'),
            ('admin.reports.export', 'M-20', 'Reports'),
            ('admin.audit.view', 'M-21', 'Audit Logs'),
            ('admin.settings.manage', 'M-22', 'Settings'),
            ('admin.accounts.manage', 'M-23', 'Manage Admins');

        INSERT INTO role_permissions (role_id, permission_id)
        SELECT r.role_id, p.permission_id FROM roles r CROSS JOIN permissions p WHERE r.role_code = 'SUPER_ADMIN';
        INSERT INTO role_permissions (role_id, permission_id)
        SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.permission_code LIKE 'admin.%' AND p.permission_code <> 'admin.accounts.manage' WHERE r.role_code = 'ADMIN';
        INSERT INTO role_permissions (role_id, permission_id)
        SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.permission_code LIKE 'gate.%' WHERE r.role_code = 'POLICE';
        INSERT INTO role_permissions (role_id, permission_id)
        SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.permission_code LIKE 'employee.%' WHERE r.role_code = 'EMPLOYEE';
        INSERT INTO role_permissions (role_id, permission_id)
        SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.permission_code = 'public.portal.access' WHERE r.role_code = 'PUBLIC_VISITOR';

        INSERT INTO campus_gates (gate_code, gate_name, location_description, is_active) VALUES
            ('GATE_MAIN_1', 'Main Gate 1', 'Primary gate', 1);

        INSERT INTO visitor_categories (category_code, primary_group, display_name, requires_admin_approval, requires_case_details, requires_cnr, sort_order) VALUES
            ('LITIGANT', 'LITIGANT', 'Litigant', 0, 1, 1, 1),
            ('OTHERS_WITNESS', 'OTHERS', 'Witness', 0, 0, 0, 2),
            ('OTHERS_COURT_OBSERVER', 'OTHERS', 'Ongoing Court Proceedings Observer', 1, 1, 0, 3);
        INSERT INTO visit_purposes (purpose_code, applicable_group, display_name, requires_admin_approval) VALUES
            ('CASE_HEARING', 'LITIGANT', 'Case Hearing', 0),
            ('ADVOCATE_VISIT', 'LITIGANT', 'Advocate Consultation', 0),
            ('WITNESS_APPEARANCE', 'OTHERS', 'Witness Appearance', 0),
            ('COURT_OBSERVATION', 'OTHERS', 'Observe Ongoing Court Proceedings', 1);
        INSERT INTO document_types (doc_type_code, display_name, doc_scope, supports_ocr, aadhaar_masking_required) VALUES
            ('MASKED_AADHAAR', 'Masked Aadhaar Card', 'VISITOR', 1, 1),
            ('ORG_AUTHORIZATION_DOC', 'Original Organizational Authorization Doc', 'EMPLOYEE', 0, 0);

        INSERT INTO system_settings (setting_key, setting_group, setting_value, value_type, is_public_safe, is_sensitive, is_locked_finalized, description) VALUES
            ('pass.auto_issue_standard_enabled', 'PASS_RULES', 'true', 'BOOLEAN', 0, 0, 0, 'Auto issue standard'),
            ('pass.auto_issue_after_admin_approve', 'PASS_RULES', 'true', 'BOOLEAN', 0, 0, 0, 'Auto issue approve'),
            ('pass.validity_days_default', 'PASS_RULES', '1', 'INTEGER', 0, 0, 0, 'Pass days'),
            ('pass.entry_grace_minutes', 'PASS_RULES', '15', 'INTEGER', 0, 0, 0, 'Entry grace'),
            ('pass.allow_same_day_reentry', 'PASS_RULES', 'false', 'BOOLEAN', 0, 0, 0, 'Same-day reentry'),
            ('pass.daily_campus_quota', 'PASS_RULES', '0', 'INTEGER', 0, 0, 0, 'Daily pass cap'),
            ('pass.hearing_advance_booking_days', 'PASS_RULES', '7', 'INTEGER', 1, 0, 0, 'Hearing booking window'),
            ('pass.download_formats', 'PASS_RULES', '[\"PDF\",\"PNG_QR\",\"PRINT_HTML\"]', 'JSON', 0, 0, 0, 'Download formats'),
            ('campus.court_name', 'CAMPUS_OPS', 'District & Sessions Court Campus', 'STRING', 1, 0, 0, 'Court name'),
            ('campus.open_time', 'CAMPUS_OPS', '00:00', 'TIME', 1, 0, 0, 'Open time'),
            ('campus.close_time', 'CAMPUS_OPS', '23:59', 'TIME', 1, 0, 0, 'Close time'),
            ('campus.maintenance_mode', 'CAMPUS_OPS', 'false', 'BOOLEAN', 1, 0, 0, 'Maintenance mode'),
            ('campus.overstay_alert_minutes', 'CAMPUS_OPS', '30', 'INTEGER', 0, 0, 0, 'Overstay threshold'),
            ('campus.never_auto_close_missing_out', 'CAMPUS_OPS', 'true', 'BOOLEAN', 0, 0, 1, 'Never auto-close OUT'),
            ('campus.court_observer_admin_gate', 'CAMPUS_OPS', 'true', 'BOOLEAN', 0, 0, 1, 'Observer admin gate'),
            ('doc.max_upload_size_mb', 'DOCUMENTS_OCR', '5', 'INTEGER', 1, 0, 0, 'Max upload MB'),
            ('doc.allowed_mime_types', 'DOCUMENTS_OCR', '[\"image/jpeg\",\"image/png\",\"application/pdf\"]', 'JSON', 0, 0, 0, 'Allowed MIME'),
            ('doc.visitor_retention_days', 'DOCUMENTS_OCR', '90', 'INTEGER', 0, 0, 0, 'Retention days'),
            ('doc.unmasked_aadhaar_policy', 'DOCUMENTS_OCR', 'REJECT_UNMASKED', 'STRING', 0, 0, 0, 'Aadhaar policy'),
            ('cnr.integration_enabled', 'CNR_INTEGRATION', 'true', 'BOOLEAN', 0, 0, 0, 'CNR enabled'),
            ('cnr.manual_fallback_enabled', 'CNR_INTEGRATION', 'true', 'BOOLEAN', 0, 0, 0, 'Manual fallback'),
            ('cnr.manual_hearing_requires_admin', 'CNR_INTEGRATION', 'true', 'BOOLEAN', 0, 0, 1, 'Manual hearing gate'),
            ('cnr.api_secret_flag', 'CNR_INTEGRATION', 'TOP_SECRET', 'STRING', 0, 1, 0, 'Sensitive flag'),
            ('notify.email_enabled', 'NOTIFICATIONS', 'true', 'BOOLEAN', 0, 0, 0, 'Email notify'),
            ('notify.sms_enabled', 'NOTIFICATIONS', 'true', 'BOOLEAN', 0, 0, 0, 'SMS notify'),
            ('auth.max_failed_logins', 'SECURITY_AUTH', '5', 'INTEGER', 0, 0, 0, 'Max failed logins'),
            ('auth.lockout_minutes', 'SECURITY_AUTH', '15', 'INTEGER', 0, 0, 0, 'Lockout mins'),
            ('auth.session_idle_minutes', 'SECURITY_AUTH', '30', 'INTEGER', 0, 0, 0, 'Session idle'),
            ('auth.password_reset_ttl_minutes', 'SECURITY_AUTH', '30', 'INTEGER', 0, 0, 0, 'Reset TTL');
    ");

    return new Database($pdo, 'sqlite');
}

$t = new Phase9Runner();
$_SESSION = [];
$today = date('Y-m-d');

try {
    $db = buildPhase9MirrorDb($today);
    $notifyDouble = new Phase9NotifyDouble();
    $c = cvms_container($db, true, null, new Phase9OcrDouble(), $notifyDouble);
    $pdo = $db->pdo();

    // -------------------------------------------------------------------------
    // 1. Unified Container & Seeding Verification
    // -------------------------------------------------------------------------
    $t->assertEquals(35, count($c), 'INT-01: Unified service container wires all 35 components');
    $publicRole = $c['middleware']->resolveContext();
    $t->assertEquals(['PUBLIC_VISITOR'], $publicRole['roles'], 'INT-02: Default unauthenticated context resolves PUBLIC_VISITOR');

    $sadmId = Security::uuidV4();
    $now = Security::utcNow();
    $pdo->prepare("INSERT INTO users (user_id, email, login_identifier, password_hash, full_name, mobile_number, account_status, created_at, updated_at) VALUES (:id, 'sadm@court.gov.in', 'SADM-P9', :hash, 'Super Admin P9', '9000000000', 'ACTIVE', :cat, :uat)")
        ->execute([':id' => $sadmId, ':hash' => $c['hasher']->hash('SuperP9!2026'), ':cat' => $now, ':uat' => $now]);
    $sadmRoleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SUPER_ADMIN'")->fetchColumn();
    $pdo->prepare("INSERT INTO user_roles (user_id, role_id, is_primary, assigned_at) VALUES (:uid, :rid, 1, :at)")
        ->execute([':uid' => $sadmId, ':rid' => $sadmRoleId, ':at' => $now]);

    // Super Admin login & create Operational Admin + East Gate 2
    $resLogin = $c['auth']->login(AuthService::PORTAL_ADMIN, 'SADM-P9', 'SuperP9!2026');
    $t->assertTrue($resLogin['ok'], 'INT-03: Super Admin authenticates into Admin portal');
    $sadmCtx = $c['middleware']->requireAccess([RbacService::ROLE_SUPER_ADMIN, RbacService::ROLE_ADMIN], 'admin.accounts.manage');
    $opAdminId = $c['superAdmin']->createAdminAccount($sadmCtx, 'Operational Admin P9', 'admin.p9@court.gov.in', 'ADM-P9', 'AdminP9!2026', RbacService::ROLE_ADMIN);
    $gate2 = $c['systemSettings']->createGate($sadmCtx, 'GATE_EAST_2', 'East Gate 2', 'Backside litigant gate');
    $gate2Id = (int) $gate2['gate_id'];
    $t->assertTrue($gate2Id > 1, 'INT-04: Super Admin creates operational Admin and secondary Campus Gate');
    $c['auth']->logout();

    // -------------------------------------------------------------------------
    // 2. Staff Onboarding, Gate Assignment & Notifications Integration (M-8, M-18, M-19, M-27)
    // -------------------------------------------------------------------------
    $polReg = $c['policeReg']->register([
        'full_name' => 'SI Karthik Raja', 'service_badge_number' => 'POL-P9-01',
        'rank_title' => 'Sub-Inspector', 'station_or_unit' => 'Court Perimeter Guard',
        'email' => 'karthik.pol@police.gov.in', 'mobile_number' => '9876543210',
        'password' => 'PoliceP9!2026', 'confirm_password' => 'PoliceP9!2026',
    ], null, false);
    $polId = $polReg['user_id'];

    $empPng = $t->createTempPng();
    $empReg = $c['empReg']->register([
        'full_name' => 'Divya Sri', 'employee_code' => 'EMP-P9-01', 'designation' => 'Sheristadar',
        'department_unit' => 'Civil Registry', 'email' => 'divya.emp@court.gov.in',
        'mobile_number' => '9876500112', 'auth_doc_ref_number' => 'AUTH-DOC-P9-1',
        'password' => 'EmpP9!2026', 'confirm_password' => 'EmpP9!2026',
    ], ['name' => 'auth_order.png', 'tmp_name' => $empPng, 'size' => filesize($empPng), 'error' => UPLOAD_ERR_OK], false);
    $empId = $empReg['user_id'];
    $t->trackCleanup($c['vault']->resolveVaultAbsolutePath(
        (string) $pdo->query("SELECT storage_relative_path FROM documents WHERE document_id = '{$empReg['auth_document_id']}'")->fetchColumn()
    ));

    // Pending accounts blocked from login
    $polBlocked = $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-P9-01', 'PoliceP9!2026');
    $empBlocked = $c['auth']->login(AuthService::PORTAL_EMPLOYEE, 'EMP-P9-01', 'EmpP9!2026');
    $t->assertTrue(!$polBlocked['ok'], 'INT-05: Pending Police account blocked prior to Admin approval');
    $t->assertTrue(!$empBlocked['ok'], 'INT-06: Pending Employee account blocked prior to Admin approval');

    // Operational Admin approves Police (assigning Gate 2) and verifies Employee Org Doc
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'ADM-P9', 'AdminP9!2026');
    $adminCtx = $c['middleware']->requireAccess([RbacService::ROLE_ADMIN], 'admin.dashboard.view');

    $c['staffApprovals']->reviewPoliceAccount($adminCtx, $polId, 'APPROVE', 'Verified police unit credentials', $gate2Id);
    $empDoc = $c['docGovernance']->getDocumentInspectionDetail($empReg['auth_document_id']);
    $empVaultPath = $c['vault']->resolveVaultAbsolutePath((string) $empDoc['document']['storage_relative_path']);
    $t->assertTrue(is_file($empVaultPath), 'INT-07: Admin document inspection resolves non-webroot Employee Org Auth Doc');
    $t->trackCleanup($empVaultPath);

    $c['staffApprovals']->reviewEmployeeAccount($adminCtx, $empId, 'APPROVE', true, 'Original order matched ledger');
    $c['auth']->logout();

    $notifPolCount = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE event_type = 'POLICE_ACCOUNT_APPROVED'")->fetchColumn();
    $notifEmpCount = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE event_type = 'EMPLOYEE_ACCOUNT_APPROVED'")->fetchColumn();
    $t->assertTrue($notifPolCount >= 1 && $notifEmpCount >= 1, 'INT-08: M-27 dispatches non-blocking notifications on Admin Police & Employee approval');

    // Password reset + M-27 notification + login for Employee
    $rstReq = $c['passwordReset']->requestReset('divya.emp@court.gov.in');
    $notifRstCount = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE event_type = 'STAFF_PASSWORD_RESET_REQUESTED'")->fetchColumn();
    $t->assertTrue($rstReq['ok'] && $notifRstCount >= 1, 'INT-09: Password reset request logs M-27 notification');
    $rstDone = $c['passwordReset']->resetWithToken($rstReq['dev_token'], 'EmpP9New!2026', 'EmpP9New!2026');
    $t->assertTrue($rstDone['ok'], 'INT-10: Employee completes password reset token flow');
    $empLogin = $c['auth']->login(AuthService::PORTAL_EMPLOYEE, 'EMP-P9-01', 'EmpP9New!2026');
    $t->assertTrue($empLogin['ok'], 'INT-11: Approved Employee logs into Employee portal with reset password');
    $empCtx = $c['middleware']->requireAccess([RbacService::ROLE_EMPLOYEE], 'employee.portal.access');

    // Cross-portal RBAC denial checks on live user contexts
    $t->expectException(fn() => $c['middleware']->requireAccess([RbacService::ROLE_POLICE], 'gate.scan.execute'), AuthException::class, 'INT-12: Employee blocked from Police gate terminal (403)');
    $t->expectException(fn() => $c['middleware']->requireAccess([RbacService::ROLE_ADMIN], 'admin.dashboard.view'), AuthException::class, 'INT-13: Employee blocked from Admin dashboard (403)');
    $c['auth']->logout();

    // -------------------------------------------------------------------------
    // 3. End-to-End Standard Litigant Workflow: Manual Case Entry -> M-6 Pass -> Police Gate -> Admin Live & Reports
    // -------------------------------------------------------------------------
    $t->assertEquals('MANUAL_ONLY', (string) ($c['config']['case_management']['mode'] ?? ''), 'INT-14: Case Management configured as MANUAL_ONLY without external CNR API');

    $visPng = $t->createTempPng();
    $staged = $c['visitorDocs']->uploadAndExtract(
        ['name' => 'aadhaar_masked.png', 'tmp_name' => $visPng, 'size' => filesize($visPng), 'error' => UPLOAD_ERR_OK],
        'MASKED_AADHAAR',
        false
    );
    $submitToken = $c['visitorReg']->issueSubmissionToken();
    $litSub = $c['visitorReg']->submitLitigant([
        'submission_token'              => $submitToken,
        'declaration_accepted'          => '1',
        'application_mode'              => 'SELF',
        'purpose_code'                  => 'CASE_HEARING',
        'staged_doc_token'              => $staged['staged_token'],
        'ocr_review_confirmed'          => '1',
        'litigant_full_name'            => 'Kiran Verma',
        'litigant_mobile_number'        => '9876543299',
        'litigant_email'                => 'kiran@example.org',
        'litigant_gov_id_type'          => 'MASKED_AADHAAR',
        'litigant_gov_id_masked_number' => 'XXXX-XXXX-4321',
        'litigant_party_role'           => 'PETITIONER',
        'cnr_number'                    => 'MHNS010012342026',
        'manual_case_number'            => 'CS/INT/2026/019',
        'manual_case_type'              => 'Civil Suit',
        'manual_party_names'            => 'Kiran Verma vs State Authority',
        'manual_court_name'             => 'Court Hall 2 — Principal Civil Judge',
        'manual_case_status'            => 'PENDING',
        'manual_case_stage'             => 'Evidence',
        'manual_hearing_date'           => $today,
        'requested_visit_date'          => $today,
    ]);
    $t->trackCleanup($c['vault']->resolveVaultAbsolutePath(
        (string) $pdo->query("SELECT storage_relative_path FROM documents WHERE document_id = '{$litSub['document_id']}'")->fetchColumn()
    ));

    $t->assertEquals('PASS_GENERATED', $litSub['workflow_status'], 'INT-15: Standard manual-case Litigant automatically issues M-6 Pass');
    $t->assertTrue(($litSub['case_verification']['code'] ?? '') === 'MANUALLY_ENTERED' && ($litSub['m6_handoff']['is_case_officially_verified'] ?? true) === false, 'INT-15b: Manual entry never claims Officially Verified');
    $litPassId = (string) $litSub['pass']['pass_id'];
    $litQrPayload = (string) $litSub['pass']['qr_payload'];
    $t->expectException(
        fn() => $c['appTracking']->trackApplication($litSub['reference_number'], '9876543299'),
        InvalidArgumentException::class,
        'INT-16: Selective M-7 excludes non-approval standard applications'
    );

    // Police officer logs in and verifies Admin-assigned Gate 2 flows automatically even without manual gate selection
    $polLogin = $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-P9-01', 'PoliceP9!2026');
    $t->assertTrue($polLogin['ok'], 'INT-17: Approved Police officer authenticates cleanly');
    $polUser = $c['middleware']->requireAccess([RbacService::ROLE_POLICE], 'gate.scan.execute');
    $t->assertEquals($gate2Id, $polUser['active_gate_id'], 'INT-18: AuthService binds Admin-assigned Gate 2 to Police session');

    // Clear session active_gate_id in memory to confirm GateScanService resilience fallback to police_profiles.assigned_gate_id
    $polUserNoSessGate = $polUser;
    $polUserNoSessGate['active_gate_id'] = null;
    $inspectIn = $c['gateScan']->inspectScan($polUserNoSessGate, $litQrPayload, 'CAMERA');
    $t->assertEquals('ELIGIBLE_FOR_IN', $inspectIn['status'], 'INT-19: GateScanService inspects valid QR for entry');
    $t->assertEquals($gate2Id, (int) ($inspectIn['active_gate']['gate_id'] ?? 0), 'INT-20: GateScanService falls back to police_profiles.assigned_gate_id (M-19 -> M-9)');

    // Confirm Entry (M-10)
    $inRes = $c['gateScan']->confirmEntry($polUserNoSessGate, $inspectIn['inspection_nonce'], true, 'Original Aadhaar checked at East Gate');
    $t->assertEquals('ENTRY_CONFIRMED', $inRes['action'], 'INT-21: Police M-10 Entry confirmed -> ENTRY_CONFIRMED');

    // Verify Admin Dashboard KPIs & Live Occupancy match DB immediately
    $c['auth']->logout();
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'ADM-P9', 'AdminP9!2026');
    $adminCtx = $c['middleware']->requireAccess([RbacService::ROLE_ADMIN], 'admin.dashboard.view');

    $kpisMid = $c['adminAnalytics']->getDashboardOverview();
    $liveMid = $c['scanHistory']->getLiveCampusOccupancy();
    $t->assertEquals(1, $kpisMid['currently_inside_campus'], 'INT-22: Admin M-13 Dashboard shows 1 visitor inside campus');
    $t->assertEquals(1, count($liveMid), 'INT-23: Admin M-15 Live Occupancy lists Kiran Verma inside East Gate 2');
    $t->assertEquals('East Gate 2', $liveMid[0]['entry_gate_name'], 'INT-24: Admin Live Occupancy reflects East Gate 2 assignment');
    $c['auth']->logout();

    // Police scans SAME QR for Exit (M-11)
    $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-P9-01', 'PoliceP9!2026');
    $polUser = $c['middleware']->requireAccess([RbacService::ROLE_POLICE], 'gate.exit.confirm');
    $inspectOut = $c['gateScan']->inspectScan($polUser, $litQrPayload, 'CAMERA');
    $t->assertEquals('ELIGIBLE_FOR_OUT', $inspectOut['status'], 'INT-25: Same QR automatically detects INSIDE state -> ELIGIBLE_FOR_OUT');
    $outRes = $c['gateScan']->confirmExit($polUser, $inspectOut['inspection_nonce'], true, 'Visitor exited peacefully');
    $t->assertEquals('EXIT_CONFIRMED', $outRes['action'], 'INT-26: Police M-11 Exit confirmed -> EXIT_CONFIRMED');
    $t->assertEquals('COMPLETED', $outRes['next_pass_status'], 'INT-27: Single-visit pass closes cleanly on exit');
    $c['auth']->logout();

    // -------------------------------------------------------------------------
    // 4. End-to-End Approval-Gated Observer Flow: M-4 -> M-7 -> Admin M-14 -> Gate -> Revoke
    // -------------------------------------------------------------------------
    $obsPng = $t->createTempPng();
    $stagedObs = $c['visitorDocs']->uploadAndExtract(
        ['name' => 'obs_id.png', 'tmp_name' => $obsPng, 'size' => filesize($obsPng), 'error' => UPLOAD_ERR_OK],
        'MASKED_AADHAAR',
        false
    );
    $obsSub = $c['visitorReg']->submitOthers([
        'submission_token'             => $c['visitorReg']->issueSubmissionToken(),
        'declaration_accepted'         => '1',
        'category_code'                => 'OTHERS_COURT_OBSERVER',
        'staged_doc_token'             => $stagedObs['staged_token'],
        'ocr_review_confirmed'         => '1',
        'visitor_full_name'            => 'Meena Kumari',
        'visitor_mobile_number'        => '9876511122',
        'visitor_email'                => 'meena@example.org',
        'visitor_gov_id_type'          => 'MASKED_AADHAAR',
        'visitor_gov_id_masked_number' => 'XXXX-XXXX-8899',
        'requested_visit_date'         => $today,
        'purpose_description'          => 'Academic research observation of civil motion hearings',
        'observer_case_ref'            => 'CS/2026/088',
        'observer_court_name'          => 'Court Hall 1',
    ]);
    $t->trackCleanup($c['vault']->resolveVaultAbsolutePath(
        (string) $pdo->query("SELECT storage_relative_path FROM documents WHERE document_id = '{$obsSub['document_id']}'")->fetchColumn()
    ));

    $t->assertEquals('SUBMITTED', $obsSub['workflow_status'], 'INT-28: Observer stays SUBMITTED awaiting Admin approval');
    $t->assertTrue($obsSub['pass'] === null, 'INT-29: Zero pass issued prior to Admin approval');

    $trackBefore = $c['appTracking']->trackApplication($obsSub['reference_number'], '9876511122');
    $t->assertEquals('SUBMITTED', $trackBefore['workflow_status'], 'INT-30: M-7 tracks approval-gated Observer application');

    // Admin inspects docs, approves application, and verifies M-7 & Pass generation
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'ADM-P9', 'AdminP9!2026');
    $adminCtx = $c['middleware']->requireAccess([RbacService::ROLE_ADMIN], 'admin.visitor.manage');
    $c['docGovernance']->verifyDocument($adminCtx, $obsSub['document_id'], 'VERIFIED', 'Clear masked gov ID verified');
    $c['visitorApprovals']->approveApplication($adminCtx, $obsSub['application_id'], 'Academic observer approved');
    $c['auth']->logout();

    $trackAfter = $c['appTracking']->trackApplication($obsSub['reference_number'], '9876511122');
    $t->assertEquals('PASS_GENERATED', $trackAfter['workflow_status'], 'INT-31: M-7 reflects Admin-approved PASS_GENERATED state');
    $t->assertTrue(!empty($trackAfter['pass']['download_eligible']), 'INT-32: M-7 unlocks pass download after Admin approval');
    $obsPassId = (string) $trackAfter['pass']['pass_id'];
    $obsQrPayload = $c['passService']->getPassViewData($obsPassId)['qr_payload'];

    // Admin revokes pass -> Police Gate immediately blocks revoked pass & logs failed scan
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'ADM-P9', 'AdminP9!2026');
    $adminCtx = $c['middleware']->requireAccess([RbacService::ROLE_ADMIN], 'admin.visitor.manage');
    $c['visitorApprovals']->revokePass($adminCtx, $obsPassId, 'Observer session adjourned');
    $c['auth']->logout();

    $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-P9-01', 'PoliceP9!2026');
    $polUser = $c['middleware']->requireAccess([RbacService::ROLE_POLICE], 'gate.scan.execute');
    $inspectRevoked = $c['gateScan']->inspectScan($polUser, $obsQrPayload, 'CAMERA');
    $t->assertTrue(empty($inspectRevoked['ok']), 'INT-33: Police gate scan immediately rejects Admin-revoked pass');
    $ownScans = $c['scanHistory']->getOfficerScanHistory($polUser);
    $t->assertEquals(3, count($ownScans), 'INT-34: Police M-12 shows all 3 own scans (IN, OUT, Revoked Fail)');
    $c['auth']->logout();

    // -------------------------------------------------------------------------
    // 5. Dynamic M-22 Settings Synchronization -> DocumentVault & Maintenance Mode
    // -------------------------------------------------------------------------
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'SADM-P9', 'SuperP9!2026');
    $sadmCtx = $c['middleware']->requireAccess([RbacService::ROLE_SUPER_ADMIN], 'admin.settings.manage');

    // Sync allowed MIME types & size to DocumentVault via rebuilt container
    $c['systemSettings']->updateSettings($sadmCtx, [
        'doc.max_upload_size_mb' => '1',
        'doc.allowed_mime_types' => '["image/png"]',
    ], 'Temporarily tighten document policy to PNG only');
    $cRebuilt = cvms_container($db, true, null, new Phase9OcrDouble(), $notifyDouble);
    $tempPdf = $t->createTempPdf();
    $t->expectException(
        fn() => $cRebuilt['visitorDocs']->uploadAndExtract(
            ['name' => 'disallowed.pdf', 'tmp_name' => $tempPdf, 'size' => filesize($tempPdf), 'error' => UPLOAD_ERR_OK],
            'MASKED_AADHAAR',
            false
        ),
        InvalidArgumentException::class,
        'INT-35: M-22 doc.allowed_mime_types dynamically synced into DocumentVault blocks PDF uploads'
    );

    // Restore allowed MIMEs & enable Maintenance Mode
    $c['systemSettings']->updateSettings($sadmCtx, [
        'doc.max_upload_size_mb'  => '5',
        'doc.allowed_mime_types'  => '["image/jpeg","image/png","application/pdf"]',
        'campus.maintenance_mode' => 'true',
    ], 'Enable maintenance pause verification');
    $t->expectException(
        fn() => $c['visitorDocs']->uploadAndExtract(
            ['name' => 'blocked.png', 'tmp_name' => $visPng, 'size' => filesize($visPng), 'error' => UPLOAD_ERR_OK],
            'MASKED_AADHAAR',
            false
        ),
        InvalidArgumentException::class,
        'INT-36: Maintenance mode pauses VisitorDocumentService uploads cleanly'
    );
    $t->expectException(
        fn() => $c['visitorReg']->submitOthers(['declaration_accepted' => '1']),
        InvalidArgumentException::class,
        'INT-37: Maintenance mode pauses VisitorRegistrationService submissions cleanly'
    );
    $trackMaint = $c['appTracking']->trackApplication($obsSub['reference_number'], '9876511122');
    $t->assertEquals('PASS_GENERATED', $trackMaint['workflow_status'], 'INT-38: M-7 Tracking remains accessible during maintenance mode');
    $c['systemSettings']->updateSettings($sadmCtx, ['campus.maintenance_mode' => 'false'], 'Restore portal');

    // -------------------------------------------------------------------------
    // 6. Cross-Portal Analytics, Reports & Audit Trail Consistency (M-13, M-20, M-21)
    // -------------------------------------------------------------------------
    $kpisFinal = $c['adminAnalytics']->getDashboardOverview();
    $t->assertEquals(2, $kpisFinal['total_registered_visitors'], 'INT-39: Admin KPI total visitors (2) matches DB');
    $t->assertEquals(1, $kpisFinal['total_entries'], 'INT-40: Admin KPI total entries (1) matches DB');
    $t->assertEquals(1, $kpisFinal['total_exits'], 'INT-41: Admin KPI total exits (1) matches DB');
    $t->assertEquals(0, $kpisFinal['currently_inside_campus'], 'INT-42: Admin KPI inside count returns cleanly to 0');
    $t->assertEquals(1, $kpisFinal['active_police_accounts'], 'INT-43: Admin KPI active Police (1) matches DB');
    $t->assertEquals(1, $kpisFinal['active_employee_accounts'], 'INT-44: Admin KPI active Employee (1) matches DB');

    $failedRep = $c['adminAnalytics']->generateReport('FAILED_SCANS', ['date_from' => $today, 'date_to' => $today]);
    $t->assertEquals(1, count($failedRep['rows']), 'INT-45: M-20 Failed Scans report captures the revoked pass gate rejection');

    $auditGate = $c['auditQuery']->queryAuditLogs(['event_category' => 'GATE_MOVEMENT']);
    $auditPass = $c['auditQuery']->queryAuditLogs(['event_category' => 'VISITOR_PASS']);
    $auditSys = $c['auditQuery']->queryAuditLogs(['event_category' => 'SYSTEM_SETTINGS']);
    $t->assertTrue(count($auditGate) >= 2 && count($auditPass) >= 3 && count($auditSys) >= 3, 'INT-46: M-21 Audit logs unify gate, pass, and settings events consistently');
} finally {
    $t->cleanup();
}

exit($t->summary('SQLite In-Memory PDO Mirror (End-to-End 3-Portal Unified Suite)'));
