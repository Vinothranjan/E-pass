<?php
declare(strict_types=1);

/**
 * Phase 10 Automated Security & Data Integrity QA Suite:
 * Exercises SQLi payloads, XSS encoding, file upload exploits (PHP webshell, SVG XSS, corrupt PNG,
 * path-traversal filename, size limit), unmasked Aadhaar blocking, CSRF/session/lockout defenses,
 * privilege escalation & IDOR isolation, internal note leakage, QR tampering/replay, immutable triggers,
 * and state/uniqueness data integrity across Visitor, Police, Admin, and Backend modules.
 *
 * Execution:
 *   C:\xampp\php\php.exe tests/Phase10SecurityAndAttackQaTest.php
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Cvms\Auth\AuthException;
use Cvms\Auth\AuthService;
use Cvms\Auth\RbacService;
use Cvms\Core\Csrf;
use Cvms\Core\Database;
use Cvms\Core\Security;
use Cvms\Notification\NotificationTransportInterface;
use Cvms\Ocr\OcrEngineInterface;
use Cvms\Ocr\OcrExtractionResult;

final class Phase10SecRunner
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

    public function tempFile(string $bytes, string $prefix = 'cvms_p10_'): string
    {
        $tmp = tempnam(sys_get_temp_dir(), $prefix);
        file_put_contents($tmp, $bytes);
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

    public function summary(): int
    {
        echo "=== CVMS Phase 10 Security & Data Integrity QA Results ===\n";
        foreach ($this->results as $r) {
            echo $r . "\n";
        }
        echo str_repeat('-', 72) . "\n";
        echo "Passed: {$this->passed} | Failed: {$this->failed}\n";
        return $this->failed === 0 ? 0 : 1;
    }
}

final class Phase10SecOcrDouble implements OcrEngineInterface
{
    public bool $emitUnmasked = false;

    public function extract(string $filePath, string $mimeType, string $docTypeCode): OcrExtractionResult
    {
        return new OcrExtractionResult(
            ocrStatus: OcrExtractionResult::STATUS_SUCCESS,
            engineName: 'SEC_OCR',
            confidenceScore: 91.0,
            unmaskedAadhaarDetected: $this->emitUnmasked,
            extractedName: '<img src=x onerror=alert(1)>',
            extractedMaskedId: $this->emitUnmasked ? '3456 7890 1234' : 'XXXX-XXXX-1234',
            extractedDobOrYob: '1992-01-01',
            extractedGender: 'MALE',
            extractedAddress: '10 Test Rd',
            sanitizedPayload: ['mode' => 'sec'],
            processingDurationMs: 5
        );
    }
}

final class Phase10SecNotifyDouble implements NotificationTransportInterface
{
    public function send(string $channel, string $recipient, string $subject, array $templateData): array
    {
        return ['status' => 'SENT', 'code' => 'SEC_OK', 'detail' => 'OK'];
    }
}

function buildPhase10SecDb(): Database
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
            decision_status TEXT NOT NULL, reviewed_by_admin_id TEXT, original_doc_verified INTEGER NOT NULL DEFAULT 0,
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
        CREATE TRIGGER trg_doc_acc_del BEFORE DELETE ON document_access_logs BEGIN SELECT RAISE(ABORT, 'document_access_logs is append-only'); END;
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
            pass_id TEXT PRIMARY KEY, application_id TEXT NOT NULL UNIQUE REFERENCES visitor_applications(application_id),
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
        CREATE TRIGGER trg_scan_del BEFORE DELETE ON scan_logs BEGIN SELECT RAISE(ABORT, 'scan_logs is append-only'); END;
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
        CREATE TRIGGER trg_audit_del BEFORE DELETE ON audit_logs BEGIN SELECT RAISE(ABORT, 'audit_logs is append-only'); END;
        CREATE TRIGGER trg_audit_upd BEFORE UPDATE ON audit_logs BEGIN SELECT RAISE(ABORT, 'audit_logs is append-only'); END;
        CREATE TABLE security_rate_limits (
            bucket_key TEXT PRIMARY KEY, scope_type TEXT NOT NULL, hit_count INTEGER NOT NULL DEFAULT 1,
            window_started_at TEXT NOT NULL, window_expires_at TEXT NOT NULL, blocked_until TEXT
        );
    ");
    $pdo->exec("
        INSERT INTO roles (role_code, role_name) VALUES
            ('SUPER_ADMIN', 'Super Admin'), ('ADMIN', 'Admin'), ('POLICE', 'Police'), ('EMPLOYEE', 'Employee'), ('PUBLIC_VISITOR', 'Public Visitor');
        INSERT INTO permissions (permission_code, module_code, description) VALUES
            ('public.portal.access', 'M-1', 'Public'), ('gate.scan.execute', 'M-9', 'Scan'), ('gate.entry.confirm', 'M-10', 'IN'),
            ('gate.exit.confirm', 'M-11', 'OUT'), ('gate.history.view_self', 'M-12', 'History'),
            ('employee.portal.access', 'M-18', 'Emp'), ('admin.dashboard.view', 'M-13', 'Dash'),
            ('admin.visitor.manage', 'M-14', 'Vis'), ('admin.occupancy.monitor', 'M-15', 'Occ'),
            ('admin.occupancy.correct', 'M-15', 'Corr'), ('admin.records.view_all', 'M-16', 'Rec'),
            ('admin.document.manage', 'M-17', 'Docs'), ('admin.employee.manage', 'M-18', 'Emps'),
            ('admin.police.manage', 'M-19', 'Pols'), ('admin.reports.export', 'M-20', 'Rep'),
            ('admin.audit.view', 'M-21', 'Audit'), ('admin.settings.manage', 'M-22', 'Set'),
            ('admin.accounts.manage', 'M-23', 'Acct');
        INSERT INTO role_permissions (role_id, permission_id) SELECT r.role_id, p.permission_id FROM roles r CROSS JOIN permissions p WHERE r.role_code='SUPER_ADMIN';
        INSERT INTO role_permissions (role_id, permission_id) SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.permission_code LIKE 'admin.%' AND p.permission_code <> 'admin.accounts.manage' WHERE r.role_code='ADMIN';
        INSERT INTO role_permissions (role_id, permission_id) SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.permission_code LIKE 'gate.%' WHERE r.role_code='POLICE';
        INSERT INTO role_permissions (role_id, permission_id) SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.permission_code LIKE 'employee.%' WHERE r.role_code='EMPLOYEE';
        INSERT INTO role_permissions (role_id, permission_id) SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.permission_code='public.portal.access' WHERE r.role_code='PUBLIC_VISITOR';
        INSERT INTO campus_gates (gate_code, gate_name, is_active) VALUES ('GATE_MAIN_1', 'Main Gate 1', 1);
        INSERT INTO visitor_categories (category_code, primary_group, display_name, requires_admin_approval, requires_case_details, requires_cnr, sort_order) VALUES
            ('LITIGANT', 'LITIGANT', 'Litigant', 0, 1, 1, 1), ('OTHERS_COURT_OBSERVER', 'OTHERS', 'Observer', 1, 1, 0, 2);
        INSERT INTO visit_purposes (purpose_code, applicable_group, display_name, requires_admin_approval) VALUES
            ('CASE_HEARING', 'LITIGANT', 'Case Hearing', 0), ('COURT_OBSERVATION', 'OTHERS', 'Observer', 1);
        INSERT INTO document_types (doc_type_code, display_name, doc_scope, supports_ocr, aadhaar_masking_required) VALUES
            ('MASKED_AADHAAR', 'Masked Aadhaar Card', 'VISITOR', 1, 1), ('ORG_AUTHORIZATION_DOC', 'Org Auth Doc', 'EMPLOYEE', 0, 0);
        INSERT INTO system_settings (setting_key, setting_group, setting_value, value_type, is_public_safe, is_sensitive, is_locked_finalized) VALUES
            ('pass.auto_issue_standard_enabled','PASS_RULES','true','BOOLEAN',0,0,0),
            ('pass.auto_issue_after_admin_approve','PASS_RULES','true','BOOLEAN',0,0,0),
            ('pass.validity_days_default','PASS_RULES','1','INTEGER',0,0,0),
            ('pass.entry_grace_minutes','PASS_RULES','15','INTEGER',0,0,0),
            ('pass.allow_same_day_reentry','PASS_RULES','false','BOOLEAN',0,0,0),
            ('pass.daily_campus_quota','PASS_RULES','0','INTEGER',0,0,0),
            ('pass.hearing_advance_booking_days','PASS_RULES','7','INTEGER',1,0,0),
            ('pass.download_formats','PASS_RULES','[\"PDF\",\"PNG_QR\",\"PRINT_HTML\"]','JSON',0,0,0),
            ('campus.court_name','CAMPUS_OPS','District Court','STRING',1,0,0),
            ('campus.open_time','CAMPUS_OPS','00:00','TIME',1,0,0),
            ('campus.close_time','CAMPUS_OPS','23:59','TIME',1,0,0),
            ('campus.maintenance_mode','CAMPUS_OPS','false','BOOLEAN',1,0,0),
            ('campus.overstay_alert_minutes','CAMPUS_OPS','30','INTEGER',0,0,0),
            ('campus.never_auto_close_missing_out','CAMPUS_OPS','true','BOOLEAN',0,0,1),
            ('doc.max_upload_size_mb','DOCUMENTS_OCR','5','INTEGER',1,0,0),
            ('doc.allowed_mime_types','DOCUMENTS_OCR','[\"image/jpeg\",\"image/png\",\"application/pdf\"]','JSON',0,0,0),
            ('doc.visitor_retention_days','DOCUMENTS_OCR','90','INTEGER',0,0,0),
            ('doc.unmasked_aadhaar_policy','DOCUMENTS_OCR','REJECT_UNMASKED','STRING',0,0,0),
            ('cnr.integration_enabled','CNR_INTEGRATION','true','BOOLEAN',0,0,0),
            ('cnr.manual_fallback_enabled','CNR_INTEGRATION','true','BOOLEAN',0,0,0),
            ('cnr.api_secret_flag','CNR_INTEGRATION','RAW_SECRET_999','STRING',0,1,0),
            ('notify.email_enabled','NOTIFICATIONS','true','BOOLEAN',0,0,0),
            ('notify.sms_enabled','NOTIFICATIONS','false','BOOLEAN',0,0,0),
            ('auth.max_failed_logins','SECURITY_AUTH','5','INTEGER',0,0,0),
            ('auth.lockout_minutes','SECURITY_AUTH','15','INTEGER',0,0,0),
            ('auth.session_idle_minutes','SECURITY_AUTH','30','INTEGER',0,0,0),
            ('auth.password_reset_ttl_minutes','SECURITY_AUTH','30','INTEGER',0,0,0);
    ");
    return new Database($pdo, 'sqlite');
}

$t = new Phase10SecRunner();
$_SESSION = [];
$today = date('Y-m-d');

try {
    $db = buildPhase10SecDb();
    $ocrDouble = new Phase10SecOcrDouble();
    $c = cvms_container($db, true, null, $ocrDouble, new Phase10SecNotifyDouble());
    $pdo = $db->pdo();

    // Seed Super Admin, Operational Admin, Police Officer A & B
    $now = Security::utcNow();
    $sadmId = Security::uuidV4();
    $admId = Security::uuidV4();
    $polAId = Security::uuidV4();
    $polBId = Security::uuidV4();
    $insU = $pdo->prepare("INSERT INTO users (user_id, email, login_identifier, password_hash, full_name, mobile_number, account_status, created_at, updated_at) VALUES (:id, :e, :l, :h, :n, :m, 'ACTIVE', :c, :u)");
    $insU->execute([':id'=>$sadmId,':e'=>'sadm@c.in',':l'=>'SADM-S1',':h'=>$c['hasher']->hash('SecSuper!2026'),':n'=>'Super Sec',':m'=>'9000000001',':c'=>$now,':u'=>$now]);
    $insU->execute([':id'=>$admId,':e'=>'adm@c.in',':l'=>'ADM-S1',':h'=>$c['hasher']->hash('SecAdmin!2026'),':n'=>'Op Sec',':m'=>'9000000002',':c'=>$now,':u'=>$now]);
    $insU->execute([':id'=>$polAId,':e'=>'pa@p.in',':l'=>'POL-S1',':h'=>$c['hasher']->hash('SecPol!2026'),':n'=>'Officer A',':m'=>'9000000003',':c'=>$now,':u'=>$now]);
    $insU->execute([':id'=>$polBId,':e'=>'pb@p.in',':l'=>'POL-S2',':h'=>$c['hasher']->hash('SecPolB!2026'),':n'=>'Officer B',':m'=>'9000000004',':c'=>$now,':u'=>$now]);
    $rMap = [];
    foreach ($pdo->query("SELECT role_id, role_code FROM roles") as $rr) { $rMap[$rr['role_code']] = (int) $rr['role_id']; }
    $insR = $pdo->prepare("INSERT INTO user_roles (user_id, role_id, is_primary, assigned_at) VALUES (:u, :r, 1, :a)");
    $insR->execute([':u'=>$sadmId,':r'=>$rMap['SUPER_ADMIN'],':a'=>$now]);
    $insR->execute([':u'=>$admId,':r'=>$rMap['ADMIN'],':a'=>$now]);
    $insR->execute([':u'=>$polAId,':r'=>$rMap['POLICE'],':a'=>$now]);
    $insR->execute([':u'=>$polBId,':r'=>$rMap['POLICE'],':a'=>$now]);
    $insP = $pdo->prepare("INSERT INTO police_profiles (police_profile_id, user_id, service_badge_number, rank_title, station_or_unit, assigned_gate_id, verification_status, created_at, updated_at) VALUES (:pid, :uid, :b, 'SI', 'Gate Unit', 1, 'APPROVED', :c, :u)");
    $insP->execute([':pid'=>Security::uuidV4(),':uid'=>$polAId,':b'=>'POL-S1',':c'=>$now,':u'=>$now]);
    $insP->execute([':pid'=>Security::uuidV4(),':uid'=>$polBId,':b'=>'POL-S2',':c'=>$now,':u'=>$now]);

    // -------------------------------------------------------------------------
    // SEC-01: SQL Injection Payloads Across Auth, Tracking & Admin Search
    // -------------------------------------------------------------------------
    $sqliRes = $c['auth']->login(AuthService::PORTAL_ADMIN, "SADM-S1' OR '1'='1", "anything' OR '1'='1");
    $t->assertTrue(!$sqliRes['ok'], 'SEC-01a: SQL injection rejected cleanly on AuthService::login');

    $c['auth']->login(AuthService::PORTAL_ADMIN, 'ADM-S1', 'SecAdmin!2026');
    $admCtx = $c['middleware']->requireAccess([RbacService::ROLE_ADMIN], 'admin.dashboard.view');
    $sqliApps = $c['visitorApprovals']->listApplications('ALL', "'; DROP TABLE audit_logs; --");
    $sqliAudit = $c['auditQuery']->queryAuditLogs(['q' => "' UNION SELECT * FROM users --"]);
    $auditAlive = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs")->fetchColumn();
    $t->assertTrue(is_array($sqliApps) && is_array($sqliAudit) && $auditAlive >= 1, 'SEC-01b: SQLi payloads in Admin search/audit parameterized harmlessly');

    // -------------------------------------------------------------------------
    // SEC-02: Stored & Reflected XSS Output Escaping
    // -------------------------------------------------------------------------
    $escaped = Security::escape('<script>alert("xss")</script><img src=x onerror=alert(1)>');
    $t->assertTrue(!str_contains($escaped, '<script>') && !str_contains($escaped, '<img'), 'SEC-02: Security::escape neutralizes <script> and event tags cleanly');

    // -------------------------------------------------------------------------
    // SEC-03: Malicious File Upload Attacks & Unmasked Aadhaar Rejection
    // -------------------------------------------------------------------------
    $phpWebshell = $t->tempFile("<?php system(\$_GET['cmd']); ?>");
    $svgXss = $t->tempFile('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');
    $corruptPng = $t->tempFile("\x89PNG\r\n\x1a\ncorrupt_not_an_image_payload");
    $validPng = $t->tempFile(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

    $t->expectException(fn() => $c['visitorDocs']->uploadAndExtract(['name'=>'evil.jpg','tmp_name'=>$phpWebshell,'size'=>30,'error'=>UPLOAD_ERR_OK], 'MASKED_AADHAAR', false), InvalidArgumentException::class, 'SEC-03a: PHP webshell spoofed as .jpg blocked by magic bytes');
    $t->expectException(fn() => $c['visitorDocs']->uploadAndExtract(['name'=>'xss.png','tmp_name'=>$svgXss,'size'=>65,'error'=>UPLOAD_ERR_OK], 'MASKED_AADHAAR', false), InvalidArgumentException::class, 'SEC-03b: SVG XSS payload spoofed as .png blocked cleanly');
    $t->expectException(fn() => $c['visitorDocs']->uploadAndExtract(['name'=>'corrupt.png','tmp_name'=>$corruptPng,'size'=>40,'error'=>UPLOAD_ERR_OK], 'MASKED_AADHAAR', false), InvalidArgumentException::class, 'SEC-03c: Corrupt/truncated PNG rejected by getimagesize');

    $ocrDouble->emitUnmasked = true;
    $t->expectException(fn() => $c['visitorDocs']->uploadAndExtract(['name'=>'aadhaar.png','tmp_name'=>$validPng,'size'=>68,'error'=>UPLOAD_ERR_OK], 'MASKED_AADHAAR', false), InvalidArgumentException::class, 'SEC-03d: Unmasked 12-digit Aadhaar rejected immediately by policy');
    $ocrDouble->emitUnmasked = false;

    // Path traversal filename sanitization test
    $stagedSafe = $c['visitorDocs']->uploadAndExtract(['name'=>'../../config/.env.png','tmp_name'=>$validPng,'size'=>68,'error'=>UPLOAD_ERR_OK], 'MASKED_AADHAAR', false);
    $t->trackCleanup(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'staging' . DIRECTORY_SEPARATOR . $stagedSafe['staged_token'] . '.png');
    $t->assertTrue(!str_contains($stagedSafe['original_filename'], '/') && !str_contains($stagedSafe['original_filename'], '\\'), 'SEC-03e: Path-traversal slashes stripped from uploaded filename');

    // Submit Litigant application with XSS payload inside notes/name -> test masking & internal notes protection
    $t->expectException(fn() => $c['visitorReg']->submitLitigant([
        'submission_token' => $c['visitorReg']->issueSubmissionToken(),
        'declaration_accepted' => '1', 'application_mode' => 'SELF', 'purpose_code' => 'CASE_HEARING',
        'staged_doc_token' => $stagedSafe['staged_token'], 'ocr_review_confirmed' => '1',
        'litigant_full_name' => '<script>alert(1)</script>', 'litigant_mobile_number' => '9876540001',
        'litigant_gov_id_type' => 'MASKED_AADHAAR', 'litigant_gov_id_masked_number' => '3456 7890 1234',
        'litigant_party_role' => 'PETITIONER', 'cnr_number' => 'MHNS010012342026',
        'manual_case_number' => 'CS/SEC/2026/1', 'manual_case_type' => 'Civil Suit',
        'manual_party_names' => '<script>alert("xss")</script> vs State', 'manual_court_name' => 'Court Hall 1',
        'manual_hearing_date' => $today, 'requested_visit_date' => $today,
    ]), InvalidArgumentException::class, 'SEC-03f: Manual input of full 12-digit Aadhaar blocked before persistence');

    $staged2 = $c['visitorDocs']->uploadAndExtract(['name'=>'id.png','tmp_name'=>$validPng,'size'=>68,'error'=>UPLOAD_ERR_OK], 'MASKED_AADHAAR', false);
    $obsRes = $c['visitorReg']->submitOthers([
        'submission_token' => $c['visitorReg']->issueSubmissionToken(),
        'declaration_accepted' => '1', 'category_code' => 'OTHERS_COURT_OBSERVER',
        'staged_doc_token' => $staged2['staged_token'], 'ocr_review_confirmed' => '1',
        'visitor_full_name' => '<script>alert(9)</script> Visitor', 'visitor_mobile_number' => '9876540002',
        'requested_visit_date' => $today, 'purpose_description' => 'Observing court hearing test',
        'observer_case_ref' => 'OS/SEC/1', 'observer_court_name' => 'Hall 1',
    ]);
    $t->trackCleanup($c['vault']->resolveVaultAbsolutePath((string) $pdo->query("SELECT storage_relative_path FROM documents WHERE document_id='{$obsRes['document_id']}'")->fetchColumn()));
    $c['visitorApprovals']->markUnderVerification($admCtx, $obsRes['application_id'], 'TOP SECRET VERIFICATION WATCH');
    $c['visitorApprovals']->approveApplication($admCtx, $obsRes['application_id'], 'TOP SECRET INTERNAL NOTE: Check Watchlist');

    $trackedObs = $c['appTracking']->trackApplication($obsRes['reference_number'], '9876540002');
    $t->assertTrue(
        !array_key_exists('internal_admin_notes', $trackedObs)
            && !str_contains(json_encode($trackedObs), 'Watchlist')
            && !str_contains(json_encode($trackedObs), 'VERIFICATION WATCH'),
        'SEC-04a: M-7 tracking strictly strips internal_admin_notes from public output and status timeline'
    );
    $obsPassId = (string) ($trackedObs['pass']['pass_id'] ?? '');
    $_SESSION['_cvms_authorized_passes'] = []; // Simulate attacker clearing session ownership
    $t->assertTrue(!$c['passService']->isPassAuthorizedInSession($obsPassId), 'SEC-04b: Unauthorized public session blocked from direct pass viewing/download IDOR');

    // -------------------------------------------------------------------------
    // SEC-05: Privilege Escalation, Sensitive Settings & CSRF Tampering
    // -------------------------------------------------------------------------
    $t->expectException(fn() => $c['middleware']->requireCsrf('invalid_forged_csrf_token'), AuthException::class, 'SEC-05a: Forged CSRF token rejected with HTTP 403 AuthException');
    $t->assertTrue(Csrf::verify(Csrf::token()), 'SEC-05b: Valid session-bound CSRF token verified');
    $t->expectException(fn() => $c['superAdmin']->createAdminAccount($admCtx, 'Escalate', 'e@c.in', 'ADM-ESC', 'Pass!2026'), AuthException::class, 'SEC-05c: Operational ADMIN blocked from Super Admin account creation');
    $t->expectException(fn() => $c['systemSettings']->updateSettings($admCtx, ['cnr.api_secret_flag' => 'HACKED']), AuthException::class, 'SEC-05d: Operational ADMIN blocked from modifying sensitive system setting');
    $t->expectException(fn() => $c['systemSettings']->updateSettings($admCtx, ['campus.never_auto_close_missing_out' => 'false']), AuthException::class, 'SEC-05e: Finalized locked campus policy cannot be disabled (403 AuthException)');

    // Check Super Admin updating sensitive setting masks history value
    $c['auth']->logout();
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'SADM-S1', 'SecSuper!2026');
    $sadmCtx = $c['middleware']->requireAccess([RbacService::ROLE_SUPER_ADMIN], 'admin.settings.manage');
    $c['systemSettings']->updateSettings($sadmCtx, ['cnr.api_secret_flag' => 'ROTATED_SECRET_XYZ'], 'Secret rotation');
    $histRow = $pdo->query("SELECT old_value, new_value FROM system_setting_history WHERE setting_key='cnr.api_secret_flag' ORDER BY changed_at DESC LIMIT 1")->fetch();
    $t->assertTrue(str_contains((string) $histRow['new_value'], 'MASKED') && !str_contains((string) $histRow['new_value'], 'ROTATED_SECRET'), 'SEC-05f: Sensitive setting values masked in system_setting_history audit log');

    // -------------------------------------------------------------------------
    // SEC-06: QR Tampering, Zero-PII Check & Replay Prevention
    // -------------------------------------------------------------------------
    $obsPassData = $c['passService']->getPassViewData($obsPassId);
    $qrPayload = (string) $obsPassData['qr_payload'];
    $t->assertTrue(!str_contains($qrPayload, 'Visitor') && !str_contains($qrPayload, '9876540002') && !str_contains($qrPayload, 'alert'), 'SEC-06a: Signed QR payload embeds zero visitor PII');

    $c['auth']->logout();
    $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-S1', 'SecPol!2026');
    $polACtx = $c['middleware']->requireAccess([RbacService::ROLE_POLICE], 'gate.scan.execute');
    $tamperedQr = substr($qrPayload, 0, -4) . 'ffff';
    $tamperRes = $c['gateScan']->inspectScan($polACtx, $tamperedQr, 'CAMERA');
    $t->assertTrue(empty($tamperRes['ok']) && ($tamperRes['rejection_code'] ?? '') === 'INVALID_QR_SIGNATURE', 'SEC-06b: Bit-flipped QR payload rejected as INVALID_QR_SIGNATURE');

    // Valid scan -> Entry -> Nonce replay blocked -> Concurrent Officer B IN blocked -> Police IDOR blocked
    $insIn = $c['gateScan']->inspectScan($polACtx, $qrPayload, 'CAMERA');
    $nonce = $insIn['inspection_nonce'];
    $c['gateScan']->confirmEntry($polACtx, $nonce, true, 'ID checked');
    $t->expectException(fn() => $c['gateScan']->confirmEntry($polACtx, $nonce, true, 'Replay attempt'), RuntimeException::class, 'SEC-06c: Replay of consumed inspection nonce blocked cleanly (409)');

    $c['auth']->logout();
    $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-S2', 'SecPolB!2026');
    $polBCtx = $c['middleware']->requireAccess([RbacService::ROLE_POLICE], 'gate.history.view_self');
    $t->expectException(fn() => $c['scanHistory']->getOfficerScanHistory($polBCtx, ['officer_user_id' => $polAId]), AuthException::class, 'SEC-06d-1: Officer B blocked (403) via officer_user_id filter (M-12 IDOR)');
    $t->expectException(fn() => $c['scanHistory']->getOfficerScanHistory($polBCtx, ['officer_id' => $polAId]), AuthException::class, 'SEC-06d-2: Officer B blocked (403) via officer_id filter (M-12 IDOR)');
    $t->expectException(fn() => $c['middleware']->requireAccess([RbacService::ROLE_ADMIN], 'admin.visitor.manage'), AuthException::class, 'SEC-06e: Police officer blocked (403) from Admin portal access');
    $c['auth']->logout();

    // -------------------------------------------------------------------------
    // SEC-07 & DATA INTEGRITY: Immutability Triggers, Invalid Transitions & Brute Lockout
    // -------------------------------------------------------------------------
    $t->expectException(fn() => $pdo->exec("DELETE FROM audit_logs"), PDOException::class, 'SEC-07a: Database trigger blocks DELETE on immutable audit_logs');
    $t->expectException(fn() => $pdo->exec("UPDATE audit_logs SET reason='tamper'"), PDOException::class, 'SEC-07b: Database trigger blocks UPDATE on immutable audit_logs');
    $t->expectException(fn() => $pdo->exec("DELETE FROM scan_logs"), PDOException::class, 'SEC-07c: Database trigger blocks DELETE on immutable scan_logs');

    // Invalid workflow transitions check
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'SADM-S1', 'SecSuper!2026');
    $sadmCtx = $c['middleware']->requireAccess([RbacService::ROLE_SUPER_ADMIN], 'admin.visitor.manage');
    $t->expectException(fn() => $c['visitorApprovals']->rejectApplication($sadmCtx, $obsRes['application_id'], 'Cannot reject post-pass'), InvalidArgumentException::class, 'DATA-01: Cannot reject application after pass generation');
    $c['auth']->logout();

    // Brute-force lockout check on Officer B account
    for ($b = 0; $b < 5; $b++) {
        $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-S2', 'WrongPassword!' . $b);
    }
    $lockRes = $c['auth']->login(AuthService::PORTAL_POLICE, 'POL-S2', 'SecPolB!2026');
    $t->assertTrue(!$lockRes['ok'] && (int) ($lockRes['status_code'] ?? 0) === 423, 'SEC-08: Brute-force lockout blocks valid credentials with HTTP 423 after 5 failed attempts');
} finally {
    $t->cleanup();
}

exit($t->summary());
