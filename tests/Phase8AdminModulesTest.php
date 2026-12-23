<?php
declare(strict_types=1);

/**
 * Phase 8 Automated Test Suite: Complete Admin Portal Modules (M-13 through M-22).
 * Tests real-DB KPIs & analytics charts (M-13), filtered visitor management & movement history (M-14),
 * live occupancy & corrections (M-15), movement/scan records (M-16), document governance & purge guards (M-17),
 * Employee & Police lifecycle/lockout/gate management (M-18/M-19), all 8 report suites + CSV injection safety (M-20),
 * immutable audit query/export (M-21), and system settings/gates/locked-policy enforcement (M-22).
 *
 * Execution:
 *   C:\xampp\php\php.exe tests/Phase8AdminModulesTest.php
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Cvms\Admin\AdminAnalyticsService;
use Cvms\Auth\AuthException;
use Cvms\Auth\AuthService;
use Cvms\Auth\RbacService;
use Cvms\Core\Database;
use Cvms\Core\Security;
use Cvms\Notification\NotificationTransportInterface;
use Cvms\Ocr\AadhaarPrivacyParser;
use Cvms\Ocr\OcrEngineInterface;
use Cvms\Ocr\OcrExtractionResult;

final class Phase8TestRunner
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
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cvms_p8_' . bin2hex(random_bytes(5)) . '.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        file_put_contents($path, $png);
        $this->tempFiles[] = $path;
        return $path;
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
        echo "=== CVMS Phase 8 Admin Dashboard & M-13..M-22 Test Results ===\n";
        echo "Driver: {$driver}\n";
        foreach ($this->results as $line) {
            echo $line . "\n";
        }
        echo "-----------------------------------------------------------------\n";
        echo "Passed: {$this->passed} | Failed: {$this->failed}\n";
        return $this->failed === 0 ? 0 : 1;
    }
}

final class Phase8OcrDouble implements OcrEngineInterface
{
    public function extract(string $filePath, string $mimeType, string $docTypeCode): OcrExtractionResult
    {
        return (new AadhaarPrivacyParser())->parseRawOcrText(
            "Government of India\nName: Admin Tested Visitor\nDOB: 01/01/1990\nMALE\nXXXX-XXXX-8821",
            'TEST_OCR',
            $docTypeCode,
            6,
            92.5
        );
    }
}

final class Phase8NotifyDouble implements NotificationTransportInterface
{
    public function send(string $channel, string $recipient, string $subject, array $templateData): array
    {
        return ['status' => 'SENT', 'code' => '250_OK', 'detail' => 'OK'];
    }
}

function buildPhase8TestDb(): array
{
    $driverEnv = getenv('CVMS_TEST_DRIVER') ?: 'auto';
    if ($driverEnv === 'pgsql') {
        $config = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php';
        return [Database::connect($config['db']), 'PostgreSQL (pdo_pgsql)'];
    }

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
            created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        );
        CREATE TABLE visitor_categories (
            category_id INTEGER PRIMARY KEY AUTOINCREMENT, category_code TEXT NOT NULL UNIQUE, primary_group TEXT NOT NULL,
            display_name TEXT NOT NULL, requires_admin_approval INTEGER NOT NULL DEFAULT 0, requires_case_details INTEGER NOT NULL DEFAULT 0,
            requires_cnr INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1, sort_order INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE visit_purposes (
            purpose_id INTEGER PRIMARY KEY AUTOINCREMENT, purpose_code TEXT NOT NULL UNIQUE, applicable_group TEXT NOT NULL,
            display_name TEXT NOT NULL, requires_official_hearing_date_match INTEGER NOT NULL DEFAULT 0,
            requires_admin_approval INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1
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
        CREATE TRIGGER trg_audit_immutable_del BEFORE DELETE ON audit_logs BEGIN SELECT RAISE(ABORT, 'audit_logs is append-only'); END;
        CREATE TRIGGER trg_audit_immutable_upd BEFORE UPDATE ON audit_logs BEGIN SELECT RAISE(ABORT, 'audit_logs is append-only'); END;
        CREATE TABLE security_rate_limits (
            bucket_key TEXT PRIMARY KEY, scope_type TEXT NOT NULL, hit_count INTEGER NOT NULL DEFAULT 1,
            window_started_at TEXT NOT NULL, window_expires_at TEXT NOT NULL, blocked_until TEXT
        );
    ");

    $pdo->exec("
        INSERT INTO roles (role_code, role_name) VALUES
            ('SUPER_ADMIN', 'Super Admin'), ('ADMIN', 'Admin'), ('POLICE', 'Police'), ('EMPLOYEE', 'Employee');
        INSERT INTO permissions (permission_code, module_code, description) VALUES
            ('gate.scan.execute', 'M-9', 'Scan QR'),
            ('gate.entry.confirm', 'M-10', 'Confirm IN'),
            ('gate.exit.confirm', 'M-11', 'Confirm OUT'),
            ('gate.history.view_self', 'M-12', 'Own Scans'),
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

        INSERT INTO campus_gates (gate_code, gate_name, location_description, is_active) VALUES
            ('GATE_MAIN_1', 'Main Gate 1', 'Primary entry gate', 1);

        INSERT INTO visitor_categories (category_code, primary_group, display_name, requires_admin_approval, requires_case_details, requires_cnr, sort_order) VALUES
            ('OTHERS_WITNESS', 'OTHERS', 'Witness', 0, 0, 0, 1),
            ('OTHERS_COURT_OBSERVER', 'OTHERS', 'Ongoing Court Proceedings Observer', 1, 1, 0, 2);
        INSERT INTO visit_purposes (purpose_code, applicable_group, display_name, requires_admin_approval) VALUES
            ('WITNESS_APPEARANCE', 'OTHERS', 'Witness Appearance', 0),
            ('COURT_OBSERVATION', 'OTHERS', 'Observe Ongoing Court Proceedings', 1);
        INSERT INTO document_types (doc_type_code, display_name, doc_scope, supports_ocr, aadhaar_masking_required) VALUES
            ('MASKED_AADHAAR', 'Masked Aadhaar Card', 'VISITOR', 1, 1),
            ('ORG_AUTHORIZATION_DOC', 'Original Organizational Authorization Doc', 'EMPLOYEE', 0, 0);

        INSERT INTO system_settings (setting_key, setting_group, setting_value, value_type, is_public_safe, is_sensitive, is_locked_finalized, description) VALUES
            ('pass.auto_issue_standard_enabled', 'PASS_RULES', 'true', 'BOOLEAN', 0, 0, 0, 'Auto issue standard'),
            ('pass.auto_issue_after_admin_approve', 'PASS_RULES', 'true', 'BOOLEAN', 0, 0, 0, 'Auto issue on approve'),
            ('pass.validity_days_default', 'PASS_RULES', '1', 'INTEGER', 0, 0, 0, 'Default pass days'),
            ('pass.entry_grace_minutes', 'PASS_RULES', '15', 'INTEGER', 0, 0, 0, 'Entry grace mins'),
            ('pass.allow_same_day_reentry', 'PASS_RULES', 'false', 'BOOLEAN', 0, 0, 0, 'Same day reentry'),
            ('pass.daily_campus_quota', 'PASS_RULES', '0', 'INTEGER', 0, 0, 0, 'Daily pass cap'),
            ('pass.download_formats', 'PASS_RULES', '[\"PDF\",\"PNG_QR\",\"PRINT_HTML\"]', 'JSON', 0, 0, 0, 'Export formats'),
            ('campus.court_name', 'CAMPUS_OPS', 'District & Sessions Court Campus', 'STRING', 1, 0, 0, 'Campus name'),
            ('campus.open_time', 'CAMPUS_OPS', '00:00', 'TIME', 1, 0, 0, 'Open time'),
            ('campus.close_time', 'CAMPUS_OPS', '23:59', 'TIME', 1, 0, 0, 'Close time'),
            ('campus.overstay_alert_minutes', 'CAMPUS_OPS', '30', 'INTEGER', 0, 0, 0, 'Overstay alert'),
            ('campus.never_auto_close_missing_out', 'CAMPUS_OPS', 'true', 'BOOLEAN', 0, 0, 1, 'Locked missing OUT rule'),
            ('campus.court_observer_admin_gate', 'CAMPUS_OPS', 'true', 'BOOLEAN', 0, 0, 1, 'Locked observer gate'),
            ('doc.max_upload_size_mb', 'DOCUMENTS_OCR', '5', 'INTEGER', 1, 0, 0, 'Max MB'),
            ('doc.visitor_retention_days', 'DOCUMENTS_OCR', '90', 'INTEGER', 0, 0, 0, 'Retention days'),
            ('doc.unmasked_aadhaar_policy', 'DOCUMENTS_OCR', 'REJECT_UNMASKED', 'STRING', 0, 0, 0, 'Aadhaar policy'),
            ('cnr.integration_enabled', 'CNR_INTEGRATION', 'true', 'BOOLEAN', 0, 0, 0, 'CNR enabled'),
            ('cnr.api_secret_flag', 'CNR_INTEGRATION', 'SECRET_VALUE_X', 'STRING', 0, 1, 0, 'Sensitive API flag'),
            ('auth.max_failed_logins', 'SECURITY_AUTH', '5', 'INTEGER', 0, 0, 0, 'Max failed logins'),
            ('auth.lockout_minutes', 'SECURITY_AUTH', '15', 'INTEGER', 0, 0, 0, 'Lockout mins'),
            ('auth.session_idle_minutes', 'SECURITY_AUTH', '30', 'INTEGER', 0, 0, 0, 'Session idle mins');
    ");

    return [new Database($pdo, 'sqlite'), 'SQLite In-Memory PDO Mirror'];
}

$t = new Phase8TestRunner();
$_SESSION = [];

try {
    [$db, $driverLabel] = buildPhase8TestDb();
    $c = cvms_container($db, true, null, new Phase8OcrDouble(), new Phase8NotifyDouble());
    $pdo = $db->pdo();

    $now = Security::utcNow();
    $superId = Security::uuidV4();
    $adminId = Security::uuidV4();
    $pdo->prepare("INSERT INTO users (user_id, email, login_identifier, password_hash, full_name, account_status, created_at, updated_at) VALUES (?, 'sadm@court.gov.in', 'SADM-8', ?, 'Super Admin 8', 'ACTIVE', ?, ?)")
        ->execute([$superId, password_hash('Super@888', PASSWORD_ARGON2ID), $now, $now]);
    $pdo->prepare("INSERT INTO user_roles (user_id, role_id, is_primary, assigned_at) VALUES (?, (SELECT role_id FROM roles WHERE role_code='SUPER_ADMIN'), 1, ?)")
        ->execute([$superId, $now]);
    $superUser = $c['rbac']->enrichAuthenticatedContext(['is_authenticated' => true, 'user_id' => $superId, 'email' => 'sadm@court.gov.in']);

    $pdo->prepare("INSERT INTO users (user_id, email, login_identifier, password_hash, full_name, account_status, created_at, updated_at) VALUES (?, 'adm@court.gov.in', 'ADM-8', ?, 'Op Admin 8', 'ACTIVE', ?, ?)")
        ->execute([$adminId, password_hash('Admin@888', PASSWORD_ARGON2ID), $now, $now]);
    $pdo->prepare("INSERT INTO user_roles (user_id, role_id, is_primary, assigned_at) VALUES (?, (SELECT role_id FROM roles WHERE role_code='ADMIN'), 1, ?)")
        ->execute([$adminId, $now]);
    $adminUser = $c['rbac']->enrichAuthenticatedContext(['is_authenticated' => true, 'user_id' => $adminId, 'email' => 'adm@court.gov.in']);

    // ---------------------------------------------------------------------
    // TEST GROUP 1: M-18 Employee & M-19 Police Management + Gate/Lifecycle
    // ---------------------------------------------------------------------
    $empPng = $t->createTempPng();
    $empReg = $c['empReg']->register([
        'full_name'           => 'Kiran Clerk',
        'employee_code'       => 'EMP-801',
        'designation'         => 'Registry Clerk',
        'department_unit'     => 'Civil Filing',
        'email'               => 'kiran.emp@court.gov.in',
        'mobile_number'       => '9876500801',
        'password'            => 'Employee@801',
        'confirm_password'    => 'Employee@801',
        'auth_doc_ref_number' => 'AUTH/2026/801',
    ], ['name' => 'auth.png', 'tmp_name' => $empPng, 'error' => UPLOAD_ERR_OK, 'size' => filesize($empPng)], false);
    $empDocPath = $c['db']->pdo()->query("SELECT storage_relative_path FROM documents WHERE application_id IS NULL")->fetchColumn();
    if (is_string($empDocPath) && $empDocPath !== '') {
        $t->trackCleanup($c['vault']->resolveVaultAbsolutePath($empDocPath));
    }

    // Cannot bypass approval via REACTIVATE on PENDING_VERIFICATION
    $t->expectException(
        fn() => $c['staffApprovals']->reviewEmployeeAccount($adminUser, $empReg['user_id'], 'REACTIVATE', true, 'Bypass'),
        RuntimeException::class,
        'M-18: Blocks REACTIVATE on PENDING_VERIFICATION employee'
    );

    $c['staffApprovals']->reviewEmployeeAccount($adminUser, $empReg['user_id'], 'APPROVE', true, 'Original registry doc checked');
    $empList = $c['staffApprovals']->listEmployeeRequests(['status' => 'ACTIVE', 'q' => 'EMP-801']);
    $t->assertEquals(1, count($empList), 'M-18: Approved active employee appears in filtered list');
    $t->assertTrue(!empty($empList[0]['verified_at']), 'M-18: Records decision timestamp cleanly');

    // Suspend, Reactivate, and Deactivate lifecycle
    $c['staffApprovals']->reviewEmployeeAccount($adminUser, $empReg['user_id'], 'SUSPEND', true, 'Leave hold');
    $c['staffApprovals']->reviewEmployeeAccount($adminUser, $empReg['user_id'], 'REACTIVATE', true, 'Resumed duty');
    $t->assertEquals('ACTIVE', $c['staffApprovals']->listEmployeeRequests(['q' => 'EMP-801'])[0]['account_status'], 'M-18: Employee suspend/reactivate works cleanly');

    // M-19 Police register, approve, assign gate, deactivate, reactivate
    $polReg = $c['policeReg']->register([
        'full_name'            => 'SI Rajesh Police',
        'service_badge_number' => 'POL-801',
        'rank_title'           => 'Sub-Inspector',
        'station_or_unit'      => 'Main Gate',
        'email'                => 'rajesh.pol@police.gov.in',
        'mobile_number'        => '9876500802',
        'password'             => 'Police@801',
        'confirm_password'     => 'Police@801',
    ]);
    $c['staffApprovals']->reviewPoliceAccount($adminUser, $polReg['user_id'], 'APPROVE', 'Badge verified', 1);
    $c['staffApprovals']->reviewPoliceAccount($adminUser, $polReg['user_id'], 'DEACTIVATE', 'Shift rotation ended');
    $t->assertEquals('DEACTIVATED', $c['staffApprovals']->listPoliceRequests(['q' => 'POL-801'])[0]['account_status'], 'M-19: Police deactivation sets DEACTIVATED');
    $c['staffApprovals']->reviewPoliceAccount($adminUser, $polReg['user_id'], 'REACTIVATE', 'Reassigned to Main Gate');
    $c['staffApprovals']->assignPoliceGate($adminUser, $polReg['user_id'], 1);

    $polLogin = $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-801', 'Police@801');
    $t->assertTrue($polLogin['ok'] === true, 'M-19: Reactivated Police officer logs in cleanly');
    $officer = $polLogin['user'];

    // Test Group A Regression: Gate assignment restricted strictly to ACTIVE + APPROVED officers & revoked on rejection/deactivation
    $polPending = $c['policeReg']->register([
        'full_name' => 'Pending Gate Check', 'service_badge_number' => 'POL-802P', 'rank_title' => 'Constable',
        'station_or_unit' => 'West Wing', 'email' => 'pol802@police.gov.in', 'mobile_number' => '9876500803',
        'password' => 'Police@802', 'confirm_password' => 'Police@802',
    ]);
    $t->expectException(
        fn() => $c['staffApprovals']->assignPoliceGate($adminUser, $polPending['user_id'], 1),
        InvalidArgumentException::class,
        'M-19 Gate Guard: Pending police officer blocked from gate assignment',
        403
    );

    $polRej = $c['policeReg']->register([
        'full_name' => 'Rejected Gate Check', 'service_badge_number' => 'POL-803R', 'rank_title' => 'Constable',
        'station_or_unit' => 'South Wing', 'email' => 'pol803@police.gov.in', 'mobile_number' => '9876500804',
        'password' => 'Police@803', 'confirm_password' => 'Police@803',
    ]);
    $c['staffApprovals']->reviewPoliceAccount($adminUser, $polRej['user_id'], 'REJECT', 'Invalid badge credential');
    $t->expectException(
        fn() => $c['staffApprovals']->assignPoliceGate($adminUser, $polRej['user_id'], 1),
        InvalidArgumentException::class,
        'M-19 Gate Guard: Rejected police officer blocked from gate assignment',
        403
    );
    $t->expectException(
        fn() => $c['staffApprovals']->reviewPoliceAccount($adminUser, $polPending['user_id'], 'REJECT', 'Reject with sneak gate', 1),
        InvalidArgumentException::class,
        'M-19 Gate Guard: Reject decision refuses gate assignment parameter',
        403
    );

    $polAssignedThenRejected = $c['policeReg']->register([
        'full_name' => 'Assigned Then Rejected', 'service_badge_number' => 'POL-804X', 'rank_title' => 'SI',
        'station_or_unit' => 'North Gate', 'email' => 'pol804@police.gov.in', 'mobile_number' => '9876500805',
        'password' => 'Police@804', 'confirm_password' => 'Police@804',
    ]);
    $c['staffApprovals']->reviewPoliceAccount($adminUser, $polAssignedThenRejected['user_id'], 'APPROVE', 'Initial clear');
    $c['staffApprovals']->assignPoliceGate($adminUser, $polAssignedThenRejected['user_id'], 1);
    $t->assertEquals(1, (int) $c['staffApprovals']->listPoliceRequests(['q' => 'POL-804X'])[0]['assigned_gate_id'], 'M-19: Active officer gate assignment succeeds');
    $c['staffApprovals']->reviewPoliceAccount($adminUser, $polAssignedThenRejected['user_id'], 'DEACTIVATE', 'Temp halt');
    $deactRow = $c['staffApprovals']->listPoliceRequests(['q' => 'POL-804X'])[0];
    $t->assertTrue($deactRow['assigned_gate_id'] === null, 'M-19 Gate Guard: Deactivated officer loses active gate assignment');
    $t->expectException(
        fn() => $c['staffApprovals']->assignPoliceGate($adminUser, $polAssignedThenRejected['user_id'], 1),
        InvalidArgumentException::class,
        'M-19 Gate Guard: Deactivated officer blocked from gate assignment',
        403
    );
    $c['staffApprovals']->reviewPoliceAccount($adminUser, $polAssignedThenRejected['user_id'], 'REACTIVATE', 'Restored briefly', 1);
    $c['staffApprovals']->reviewPoliceAccount($adminUser, $polAssignedThenRejected['user_id'], 'REJECT', 'Revoked credential after audit');
    $postRejRow = $c['staffApprovals']->listPoliceRequests(['q' => 'POL-804X'])[0];
    $t->assertEquals('REJECTED', $postRejRow['account_status'], 'M-19: Assigned officer transitions cleanly to REJECTED');
    $t->assertTrue($postRejRow['assigned_gate_id'] === null, 'M-19 Gate Guard: Subsequently rejected officer gate assignment becomes inactive (NULL)');
    $t->expectException(
        fn() => $c['staffApprovals']->assignPoliceGate($adminUser, $polAssignedThenRejected['user_id'], 1),
        InvalidArgumentException::class,
        'M-19 Gate Guard: Subsequently rejected officer blocked from new gate assignment',
        403
    );
    $rejPostLogin = $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-804X', 'Police@804');
    $t->assertTrue($rejPostLogin['ok'] === false && $rejPostLogin['status_code'] === 403, 'M-19 Security: Subsequently rejected officer cannot log in');
    $deniedGateAudits = $c['auditQuery']->queryAuditLogs(['event_category' => 'ACCOUNT_GOVERNANCE', 'q' => 'POLICE_GATE_ASSIGNMENT_DENIED']);
    $t->assertTrue(count($deniedGateAudits) >= 3, 'M-21 Audit: Denied gate assignment attempts captured in audit_logs');

    // Note: Keep POL-801 active for remaining M-13 tests; inactive POL-802P/803R/804X keep active_police_accounts = 1.

    // Police blocked from Admin permissions
    $t->assertTrue(!$c['rbac']->hasPermission($officer, 'admin.reports.export'), 'RBAC: Police denied M-20 reports export');
    $t->assertTrue(!$c['rbac']->hasPermission($officer, 'admin.settings.manage'), 'RBAC: Police denied M-22 settings');

    // ---------------------------------------------------------------------
    // TEST GROUP 2: M-14 Visitor Management Filters + Movement History + M-17 Docs
    // ---------------------------------------------------------------------
    $issueOther = static function (string $catCode, string $name, string $mob, array $extra = []) use ($c, $pdo, $t): array {
        $png = $t->createTempPng();
        $st = $c['visitorDocs']->uploadAndExtract(['name' => 'id.png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK, 'size' => filesize($png)], 'MASKED_AADHAAR', false);
        $entry = $c['visitorDocs']->getStagedDocumentForSession($st['staged_token']);
        if (!empty($entry['staged']['staging_absolute_path'])) {
            $t->trackCleanup((string) $entry['staged']['staging_absolute_path']);
        }
        $res = $c['visitorReg']->submitOthers(array_merge([
            'submission_token'      => $c['visitorReg']->issueSubmissionToken(),
            'declaration_accepted'  => '1',
            'category_code'         => $catCode,
            'staged_doc_token'      => $st['staged_token'],
            'ocr_review_confirmed'  => '1',
            'visitor_full_name'     => $name,
            'visitor_mobile_number' => $mob,
            'requested_visit_date'  => date('Y-m-d'),
            'purpose_description'   => 'Phase 8 verification',
        ], $extra));
        $stmtDoc = $pdo->prepare('SELECT storage_relative_path FROM documents WHERE document_id = :d');
        $stmtDoc->execute([':d' => $res['document_id']]);
        $rel = $stmtDoc->fetchColumn();
        if (is_string($rel) && $rel !== '') {
            $t->trackCleanup($c['vault']->resolveVaultAbsolutePath($rel));
        }
        return $res;
    };

    // 1) Standard auto-issued witness (will enter & exit)
    $w1 = $issueOther('OTHERS_WITNESS', 'Arjun Witness', '9800000801');
    // 2) Standard auto-issued witness (will enter and stay INSIDE)
    $w2 = $issueOther('OTHERS_WITNESS', 'Meera Inside', '9800000802');
    // 3) Pending Court Observer
    $obsPending = $issueOther('OTHERS_COURT_OBSERVER', 'Devika Observer', '9800000803', [
        'observer_case_ref'   => 'SC/2026/803',
        'observer_court_name' => 'Court Hall 4',
    ]);
    // 4) Rejected Court Observer (to test rejected KPI + M-17 doc purge)
    $obsRej = $issueOther('OTHERS_COURT_OBSERVER', 'Sohan Rejected', '9800000804', [
        'observer_case_ref'   => 'SC/2026/804',
        'observer_court_name' => 'Court Hall 2',
    ]);
    $c['visitorApprovals']->rejectApplication($adminUser, $obsRej['application_id'], 'Incomplete observer details');

    // M-14 category & date filter check
    $obsOnly = $c['visitorApprovals']->listApplications('ALL', '', 50, [
        'category_code' => 'OTHERS_COURT_OBSERVER',
        'date_from'     => date('Y-m-d'),
        'date_to'       => date('Y-m-d'),
    ]);
    $t->assertEquals(2, count($obsOnly), 'M-14: Category + Date filter narrows accurately to 2 observers');

    // Gate movements for real DB metrics: w1 IN -> OUT; w2 IN (stays INSIDE); plus 1 failed scan
    $in1 = $c['gateScan']->inspectScan($officer, $w1['pass']['qr_payload'], 'CAMERA');
    $c['gateScan']->confirmEntry($officer, $in1['inspection_nonce'], true);
    $out1 = $c['gateScan']->inspectScan($officer, $w1['pass']['qr_payload'], 'CAMERA');
    $c['gateScan']->confirmExit($officer, $out1['inspection_nonce'], true);

    $in2 = $c['gateScan']->inspectScan($officer, $w2['pass']['qr_payload'], 'CAMERA');
    $c['gateScan']->confirmEntry($officer, $in2['inspection_nonce'], true);

    $c['gateScan']->inspectScan($officer, 'CVMS1.invalid.tampered99', 'CAMERA');

    // M-14 Detail includes Movement History
    $w1Detail = $c['visitorApprovals']->getApplicationDetail($w1['application_id']);
    $t->assertEquals(1, count($w1Detail['movements']), 'M-14: Application dossier returns campus movement history');
    $t->assertEquals('EXITED', $w1Detail['movements'][0]['movement_status'], 'M-14: Movement history shows EXITED status');

    // M-17 Document Management: list, verify, reject unclear validation, purge guard & rejected purge
    $allDocs = $c['docGovernance']->listDocuments(['entity_scope' => 'VISITOR']);
    $t->assertEquals(4, count($allDocs), 'M-17: Lists all 4 visitor documents');
    $t->expectException(
        fn() => $c['docGovernance']->verifyDocument($adminUser, $w1['document_id'], 'REJECTED_UNCLEAR', 'no'),
        InvalidArgumentException::class,
        'M-17: Rejecting unclear document requires >= 5 char notes'
    );
    $verRes = $c['docGovernance']->verifyDocument($adminUser, $w1['document_id'], 'VERIFIED', 'Visual photo & masked ID verified');
    $t->assertEquals('VERIFIED', $verRes['verification_status'], 'M-17: Marks document visually VERIFIED');

    // Cannot purge Employee authorization doc
    $empDocs = $c['docGovernance']->listDocuments(['entity_scope' => 'EMPLOYEE']);
    $t->expectException(
        fn() => $c['docGovernance']->purgeVisitorDocument($adminUser, $empDocs[0]['document_id'], 'Attempt purge staff doc'),
        RuntimeException::class,
        'M-17: Refuses retention purge on Employee authorization document'
    );
    // Cannot purge document of visitor currently INSIDE campus
    $t->expectException(
        fn() => $c['docGovernance']->purgeVisitorDocument($adminUser, $w2['document_id'], 'Attempt purge inside visitor'),
        RuntimeException::class,
        'M-17: Refuses retention purge while visitor is INSIDE campus'
    );
    // Rejected visitor document purge succeeds and removes physical file
    $purgeRes = $c['docGovernance']->purgeVisitorDocument($adminUser, $obsRej['document_id'], 'Rejected application cleanup');
    $t->assertTrue($purgeRes['is_purged'] === true, 'M-17: Purges rejected visitor document cleanly');
    $t->expectException(
        fn() => $c['vault']->prepareAuthorizedStream($obsRej['document_id'], $adminId, 'VIEW_STREAM'),
        RuntimeException::class,
        'M-17: Purged document cannot be streamed'
    );

    // ---------------------------------------------------------------------
    // TEST GROUP 3: M-13 Real DB Dashboard KPIs & Charts
    // ---------------------------------------------------------------------
    $ov = $c['adminAnalytics']->getDashboardOverview();
    $t->assertEquals(4, $ov['total_registered_visitors'], 'M-13: Total registered visitors reflects real DB count (4)');
    $t->assertEquals(4, $ov['total_visitors_today'], 'M-13: Total visitors today reflects real DB count (4)');
    $t->assertEquals(1, $ov['currently_inside_campus'], 'M-13: Currently inside campus reflects open IN without OUT (1)');
    $t->assertEquals(2, $ov['total_entries'], 'M-13: Total entries reflects real DB count (2)');
    $t->assertEquals(1, $ov['total_exits'], 'M-13: Total exits reflects real DB count (1)');
    $t->assertEquals(1, $ov['pending_applications'], 'M-13: Pending Admin approval count reflects real DB count (1)');
    $t->assertEquals(2, $ov['approved_applications'], 'M-13: Approved/passed applications reflects real DB count (2)');
    $t->assertEquals(1, $ov['rejected_applications'], 'M-13: Rejected applications reflects real DB count (1)');
    $t->assertEquals(1, $ov['active_police_accounts'], 'M-13: Active police accounts reflects real DB count (1)');
    $t->assertEquals(1, $ov['active_employee_accounts'], 'M-13: Active employee accounts reflects real DB count (1)');

    $charts = $c['adminAnalytics']->getDashboardCharts();
    $t->assertEquals(14, count($charts['daily_visitors']), 'M-13: Daily chart series covers 14 calendar days');
    $t->assertEquals(8, count($charts['weekly_visitors']), 'M-13: Weekly chart series covers 8 weeks');
    $t->assertEquals(6, count($charts['monthly_visitors']), 'M-13: Monthly chart series covers 6 months');
    $t->assertEquals(2, count($charts['category_distribution']), 'M-13: Category distribution covers all categories');
    $t->assertEquals(14, count($charts['entry_exit_trends']), 'M-13: Entry/Exit/Failed trend covers 14 days');

    // ---------------------------------------------------------------------
    // TEST GROUP 4: M-20 Reports & Analytics (All 8 Suites + CSV Safety)
    // ---------------------------------------------------------------------
    foreach (array_keys(AdminAnalyticsService::REPORT_TYPES) as $repType) {
        $rep = $c['adminAnalytics']->generateReport($repType, [
            'date_from' => date('Y-m-d', strtotime('-7 days')),
            'date_to'   => date('Y-m-d'),
        ]);
        $t->assertTrue($rep['report_type'] === $repType && !empty($rep['columns']), "M-20: Generates {$repType} report cleanly");
        if ($repType === 'CATEGORY_DISTRIBUTION') {
            $colStr = implode('|', $rep['columns']);
            $t->assertTrue(str_contains($colStr, 'Manual Case Records') && !str_contains($colStr, 'CNR Verified'), 'M-20 Regression: Category report uses Manual Case Records without stale Official CNR Verified label');
        }
    }
    $totCount = $c['visitorApprovals']->countApplications('ALL', '');
    $page2 = $c['visitorApprovals']->listApplications('ALL', '', 1, ['offset' => 1]);
    $t->assertTrue($totCount >= 2 && count($page2) === 1, 'M-14 Regression: countApplications and offset pagination return distinct bounded slice');

    $t->expectException(
        fn() => $c['adminAnalytics']->generateReport('DAILY_VISITORS', ['date_from' => '2025-01-01', 'date_to' => '2026-12-15']),
        InvalidArgumentException::class,
        'M-20: Rejects oversized report date range (>366 days)'
    );

    $t->assertEquals("'=CMD|'/C calc'!A0", AdminAnalyticsService::sanitizeCsvCell("=CMD|'/C calc'!A0"), 'M-20 Security: Escapes leading = formula in CSV');
    $t->assertEquals("'+123", AdminAnalyticsService::sanitizeCsvCell('+123'), 'M-20 Security: Escapes leading + formula in CSV');
    $c['adminAnalytics']->logReportExport($adminUser, 'FAILED_SCANS', ['date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d')], 1);

    // ---------------------------------------------------------------------
    // TEST GROUP 5: M-22 System Settings, Gates & Locked/Sensitive Protections
    // ---------------------------------------------------------------------
    // Locked policy cannot be changed
    $t->expectException(
        fn() => $c['systemSettings']->updateSettings($adminUser, ['campus.never_auto_close_missing_out' => 'false'], 'Try disable'),
        AuthException::class,
        'M-22: Rejects modifying finalized locked rule (never_auto_close_missing_out)'
    );
    // Operational Admin cannot modify sensitive setting
    $t->expectException(
        fn() => $c['systemSettings']->updateSettings($adminUser, ['cnr.api_secret_flag' => 'NEW_VAL'], 'Try sensitive'),
        AuthException::class,
        'M-22: Blocks operational ADMIN from editing sensitive setting'
    );
    // Invalid cross-field open_time >= close_time rejected
    $t->expectException(
        fn() => $c['systemSettings']->updateSettings($adminUser, ['campus.open_time' => '18:00', 'campus.close_time' => '09:00'], 'Bad hours'),
        InvalidArgumentException::class,
        'M-22: Rejects open_time >= close_time'
    );

    // Valid setting update persists to system_setting_history + audit_logs
    $updRes = $c['systemSettings']->updateSettings($superUser, [
        'pass.entry_grace_minutes' => '20',
        'cnr.api_secret_flag'      => 'ROTATED_SECRET',
    ], 'Grace buffer update');
    $t->assertEquals(2, count($updRes['updated_keys']), 'M-22: Super Admin updates allowed + sensitive settings atomically');
    $t->assertEquals(20, $c['settings']->getInt('pass.entry_grace_minutes', 15), 'M-22: Updated setting immediately readable by SettingsRepository');
    $histRows = $c['systemSettings']->listSettingHistory(10);
    $t->assertEquals(2, count($histRows), 'M-22: Writes system_setting_history rows');
    $maskedHist = array_values(array_filter($histRows, static fn($h) => $h['setting_key'] === 'cnr.api_secret_flag'));
    $t->assertEquals('[MASKED]', $maskedHist[0]['new_value'], 'M-22 Security: Masks sensitive setting value in history');

    // Gate management: cannot disable last active gate; add gate 2 then disable gate 2
    $t->expectException(
        fn() => $c['systemSettings']->toggleGateActive($adminUser, 1, false),
        RuntimeException::class,
        'M-22: Blocks disabling the last active campus gate'
    );
    $newGate = $c['systemSettings']->createGate($adminUser, 'GATE_WEST_2', 'West Gate 2', 'Side pedestrian gate');
    $t->assertEquals('GATE_WEST_2', $newGate['gate_code'], 'M-22: Creates new campus gate cleanly');
    $c['systemSettings']->toggleGateActive($adminUser, 2, false);
    $t->assertEquals(1, count($c['scanHistory']->listActiveGates()), 'M-22: Disables secondary gate cleanly');

    // ---------------------------------------------------------------------
    // TEST GROUP 6: M-21 Immutable Audit Logs Query & Export
    // ---------------------------------------------------------------------
    $sysLogs = $c['auditQuery']->queryAuditLogs(['event_category' => 'SYSTEM_SETTINGS']);
    $t->assertTrue(count($sysLogs) >= 3, 'M-21: Queries SYSTEM_SETTINGS audit events cleanly');
    $docLogs = $c['auditQuery']->queryAuditLogs(['event_category' => 'DOCUMENT_ACCESS']);
    $t->assertTrue(count($docLogs) >= 2, 'M-21: Queries DOCUMENT_ACCESS audit events cleanly');
    $repLogs = $c['auditQuery']->queryAuditLogs(['event_category' => 'REPORT_EXPORT']);
    $t->assertTrue(count($repLogs) >= 1, 'M-21: Queries REPORT_EXPORT audit events cleanly');
    $c['auditQuery']->logAuditExport($adminUser, ['event_category' => ''], count($sysLogs));

    $t->expectException(
        fn() => $pdo->exec('DELETE FROM audit_logs'),
        PDOException::class,
        'M-21: DB immutability trigger blocks DELETE on audit_logs'
    );
    $t->expectException(
        fn() => $pdo->exec("UPDATE audit_logs SET action_type = 'TAMPERED'"),
        PDOException::class,
        'M-21: DB immutability trigger blocks UPDATE on audit_logs'
    );
} catch (Throwable $e) {
    $t->assertTrue(false, 'Unexpected fatal test error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $t->cleanup();
}

exit($t->summary($driverLabel ?? 'unknown'));
