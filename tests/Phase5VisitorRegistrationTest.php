<?php
declare(strict_types=1);

/**
 * Phase 5 Automated Visitor Registration, Manual Case Handling (M-24), OCR & M-7 Tracking Test Suite.
 * Tests Litigant (Self & On-Behalf), All 5 Others Subcategories, Conditional Manual Case Entry,
 * Compulsory Document Upload & Aadhaar Masking OCR, Duplicate Prevention, M-6 Handoff,
 * Selective M-7 Application Tracking, and Immutable Audit Logging.
 *
 * Execution:
 *   C:\xampp\php\php.exe tests/Phase5VisitorRegistrationTest.php
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Cvms\Core\Database;
use Cvms\Ocr\AadhaarPrivacyParser;
use Cvms\Ocr\OcrEngineInterface;
use Cvms\Ocr\OcrExtractionResult;
use Cvms\Ocr\TesseractCliOcrAdapter;

final class Phase5TestRunner
{
    private int $passed = 0;
    private int $failed = 0;
    private array $results = [];
    private array $tempPaths = [];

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
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cvms_p5_' . bin2hex(random_bytes(5)) . '.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        file_put_contents($path, $png);
        $this->tempPaths[] = $path;
        return $path;
    }

    public function createTempSpoofedJpg(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cvms_p5_bad_' . bin2hex(random_bytes(5)) . '.jpg';
        file_put_contents($path, "MZ\x90\x00NotARealImagePayload");
        $this->tempPaths[] = $path;
        return $path;
    }

    public function trackCleanup(string $path): void
    {
        $this->tempPaths[] = $path;
    }

    public function cleanup(): void
    {
        foreach ($this->tempPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function summary(string $driverUsed): int
    {
        echo "=== CVMS Phase 5 Visitor Registration & Document Processing Test Results ===\n";
        echo "Driver: {$driverUsed}\n";
        foreach ($this->results as $line) {
            echo $line . "\n";
        }
        echo "----------------------------------------------------------------------------\n";
        echo "Passed: {$this->passed} | Failed: {$this->failed}\n";
        return $this->failed === 0 ? 0 : 1;
    }
}

final class TestOcrDouble implements OcrEngineInterface
{
    public string $rawText = "Government of India\nName: Rajesh Kumar Sharma\nDOB: 14/05/1988\nMALE\nXXXX-XXXX-4321\nAddress: Sector 4, Navi Mumbai";

    public function extract(string $filePath, string $mimeType, string $docTypeCode): OcrExtractionResult
    {
        $parser = new AadhaarPrivacyParser();
        return $parser->parseRawOcrText($this->rawText, 'TEST_OCR_DOUBLE', $docTypeCode, 12, 91.5);
    }
}

function buildPhase5TestDatabase(): array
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
        CREATE TABLE roles (
            role_id INTEGER PRIMARY KEY AUTOINCREMENT,
            role_code TEXT NOT NULL UNIQUE,
            role_name TEXT NOT NULL,
            description TEXT,
            is_system_locked INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE permissions (
            permission_id INTEGER PRIMARY KEY AUTOINCREMENT,
            permission_code TEXT NOT NULL UNIQUE,
            module_code TEXT NOT NULL,
            description TEXT NOT NULL
        );
        CREATE TABLE role_permissions (
            role_id INTEGER NOT NULL REFERENCES roles(role_id),
            permission_id INTEGER NOT NULL REFERENCES permissions(permission_id),
            PRIMARY KEY (role_id, permission_id)
        );
        CREATE TABLE users (
            user_id TEXT PRIMARY KEY,
            email TEXT NOT NULL UNIQUE,
            login_identifier TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            full_name TEXT NOT NULL,
            mobile_number TEXT,
            account_status TEXT NOT NULL DEFAULT 'PENDING_VERIFICATION',
            failed_login_attempts INTEGER NOT NULL DEFAULT 0,
            locked_until TEXT,
            session_version INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE TABLE user_roles (
            user_id TEXT NOT NULL REFERENCES users(user_id),
            role_id INTEGER NOT NULL REFERENCES roles(role_id),
            is_primary INTEGER NOT NULL DEFAULT 1,
            assigned_at TEXT NOT NULL,
            PRIMARY KEY (user_id, role_id)
        );
        CREATE TABLE campus_gates (
            gate_id INTEGER PRIMARY KEY AUTOINCREMENT,
            gate_code TEXT NOT NULL UNIQUE,
            gate_name TEXT NOT NULL,
            location_description TEXT,
            is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE user_sessions (
            session_id TEXT PRIMARY KEY,
            session_token_hash TEXT NOT NULL UNIQUE,
            user_id TEXT NOT NULL REFERENCES users(user_id),
            active_gate_id INTEGER REFERENCES campus_gates(gate_id),
            ip_address TEXT,
            user_agent_hash TEXT,
            created_at TEXT NOT NULL,
            last_activity_at TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            revoked_at TEXT,
            revocation_reason TEXT
        );
        CREATE TABLE visitor_categories (
            category_id INTEGER PRIMARY KEY AUTOINCREMENT,
            category_code TEXT NOT NULL UNIQUE,
            primary_group TEXT NOT NULL,
            display_name TEXT NOT NULL,
            requires_admin_approval INTEGER NOT NULL DEFAULT 0,
            requires_case_details INTEGER NOT NULL DEFAULT 0,
            requires_cnr INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE visit_purposes (
            purpose_id INTEGER PRIMARY KEY AUTOINCREMENT,
            purpose_code TEXT NOT NULL UNIQUE,
            applicable_group TEXT NOT NULL,
            display_name TEXT NOT NULL,
            requires_official_hearing_date_match INTEGER NOT NULL DEFAULT 0,
            requires_admin_approval INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE document_types (
            doc_type_id INTEGER PRIMARY KEY AUTOINCREMENT,
            doc_type_code TEXT NOT NULL UNIQUE,
            display_name TEXT NOT NULL,
            doc_scope TEXT NOT NULL,
            supports_ocr INTEGER NOT NULL DEFAULT 0,
            aadhaar_masking_required INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE visitor_persons (
            person_id TEXT PRIMARY KEY,
            full_name TEXT NOT NULL,
            mobile_number TEXT,
            email TEXT,
            gender TEXT,
            date_of_birth TEXT,
            age_years INTEGER,
            address_text TEXT,
            doc_type_id INTEGER REFERENCES document_types(doc_type_id),
            gov_id_masked_number TEXT,
            created_at TEXT NOT NULL
        );
        CREATE TABLE visitor_applications (
            application_id TEXT PRIMARY KEY,
            reference_number TEXT NOT NULL UNIQUE,
            category_id INTEGER NOT NULL REFERENCES visitor_categories(category_id),
            purpose_id INTEGER NOT NULL REFERENCES visit_purposes(purpose_id),
            application_mode TEXT NOT NULL CHECK (application_mode IN ('SELF', 'ON_BEHALF')),
            applicant_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            actual_visitor_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            pass_holder_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            requested_visit_date TEXT NOT NULL,
            purpose_description TEXT,
            requires_admin_approval INTEGER NOT NULL DEFAULT 0,
            workflow_status TEXT NOT NULL DEFAULT 'SUBMITTED',
            declaration_accepted INTEGER NOT NULL DEFAULT 0,
            reviewed_by_admin_id TEXT REFERENCES users(user_id),
            reviewed_at TEXT,
            public_rejection_reason TEXT,
            internal_admin_notes TEXT,
            submitted_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE TABLE litigant_application_details (
            application_id TEXT PRIMARY KEY REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            relationship_to_litigant TEXT,
            on_behalf_reason TEXT,
            on_behalf_notes TEXT,
            is_litigant_in_custody INTEGER NOT NULL DEFAULT 0,
            litigant_party_role TEXT NOT NULL,
            advocate_name TEXT,
            advocate_bar_id TEXT,
            meeting_purpose_notes TEXT
        );
        CREATE TABLE others_application_details (
            application_id TEXT PRIMARY KEY REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            observer_case_ref TEXT,
            observer_court_name TEXT,
            observer_party_context TEXT,
            witness_summons_ref TEXT,
            witness_court_name TEXT,
            primary_witness_name TEXT,
            primary_witness_ref TEXT,
            companion_relationship TEXT,
            visiting_police_badge_no TEXT,
            visiting_police_unit TEXT,
            visiting_police_duty_ref TEXT
        );
        CREATE TABLE application_status_history (
            status_history_id TEXT PRIMARY KEY,
            application_id TEXT NOT NULL REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            from_status TEXT,
            to_status TEXT NOT NULL,
            changed_by_user_id TEXT REFERENCES users(user_id),
            change_note TEXT,
            changed_at TEXT NOT NULL
        );
        CREATE TABLE case_records (
            case_record_id TEXT PRIMARY KEY,
            application_id TEXT NOT NULL UNIQUE REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            cnr_number TEXT,
            lookup_outcome TEXT NOT NULL DEFAULT 'MANUALLY_ENTERED',
            is_officially_verified INTEGER NOT NULL DEFAULT 0,
            case_type TEXT,
            case_status TEXT,
            visit_purpose_code TEXT,
            data_source TEXT NOT NULL DEFAULT 'MANUALLY_ENTERED',
            verification_status TEXT NOT NULL DEFAULT 'MANUALLY_ENTERED',
            reviewed_by_admin_id TEXT REFERENCES users(user_id),
            reviewed_at TEXT,
            review_notes TEXT,
            official_case_number TEXT,
            official_case_title TEXT,
            official_court_name TEXT,
            official_petitioner TEXT,
            official_respondent TEXT,
            official_case_stage TEXT,
            official_case_status TEXT,
            official_hearing_date TEXT,
            official_snapshot_jsonb TEXT,
            official_fetched_at TEXT,
            manual_case_number TEXT,
            manual_court_name TEXT,
            manual_party_names TEXT,
            manual_case_stage TEXT,
            manual_hearing_date TEXT,
            cnr_recheck_outcome TEXT,
            cnr_last_rechecked_at TEXT,
            created_at TEXT NOT NULL,
            updated_at TEXT
        );
        CREATE TABLE documents (
            document_id TEXT PRIMARY KEY,
            application_id TEXT REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            person_id TEXT REFERENCES visitor_persons(person_id),
            uploaded_by_user_id TEXT REFERENCES users(user_id),
            doc_type_id INTEGER NOT NULL REFERENCES document_types(doc_type_id),
            original_filename_sanitized TEXT NOT NULL,
            storage_relative_path TEXT NOT NULL UNIQUE,
            mime_type TEXT NOT NULL,
            file_size_bytes INTEGER NOT NULL,
            sha256_checksum TEXT NOT NULL,
            verification_status TEXT NOT NULL DEFAULT 'PENDING',
            verified_by_admin_id TEXT REFERENCES users(user_id),
            verified_at TEXT,
            verification_notes TEXT,
            is_purged INTEGER NOT NULL DEFAULT 0,
            purged_at TEXT,
            uploaded_at TEXT NOT NULL
        );
        CREATE TABLE ocr_jobs (
            ocr_job_id TEXT PRIMARY KEY,
            document_id TEXT NOT NULL REFERENCES documents(document_id) ON DELETE CASCADE,
            engine_name TEXT NOT NULL,
            ocr_status TEXT NOT NULL,
            confidence_score REAL,
            unmasked_aadhaar_detected INTEGER NOT NULL DEFAULT 0,
            is_authenticity_proof INTEGER NOT NULL DEFAULT 0 CHECK (is_authenticity_proof = 0),
            extracted_name TEXT,
            extracted_masked_id TEXT,
            extracted_dob_or_yob TEXT,
            extracted_gender TEXT,
            extracted_address TEXT,
            extracted_payload_jsonb TEXT,
            processing_duration_ms INTEGER,
            error_message TEXT,
            processed_at TEXT NOT NULL
        );
        CREATE TABLE ocr_reviews (
            ocr_review_id TEXT PRIMARY KEY,
            ocr_job_id TEXT UNIQUE REFERENCES ocr_jobs(ocr_job_id) ON DELETE SET NULL,
            application_id TEXT NOT NULL REFERENCES visitor_applications(application_id) ON DELETE CASCADE,
            reviewed_by_visitor INTEGER NOT NULL DEFAULT 1,
            was_manually_corrected INTEGER NOT NULL DEFAULT 0,
            corrected_fields_jsonb TEXT,
            final_confirmed_values_jsonb TEXT NOT NULL,
            reviewed_at TEXT NOT NULL
        );
        CREATE TABLE visitor_passes (
            pass_id TEXT PRIMARY KEY,
            application_id TEXT NOT NULL REFERENCES visitor_applications(application_id),
            pass_holder_person_id TEXT NOT NULL REFERENCES visitor_persons(person_id),
            pass_number TEXT NOT NULL UNIQUE,
            qr_token_id TEXT NOT NULL UNIQUE,
            qr_token_hash TEXT NOT NULL UNIQUE,
            qr_key_version TEXT NOT NULL DEFAULT 'CVMS1',
            issuance_mode TEXT NOT NULL,
            valid_from_date TEXT NOT NULL,
            valid_until_date TEXT NOT NULL,
            valid_from_time TEXT NOT NULL,
            valid_until_time TEXT NOT NULL,
            allow_reentry INTEGER NOT NULL DEFAULT 0,
            validity_metadata_jsonb TEXT,
            pass_status TEXT NOT NULL DEFAULT 'ACTIVE',
            issued_by_user_id TEXT REFERENCES users(user_id),
            issued_at TEXT NOT NULL,
            revoked_by_admin_id TEXT REFERENCES users(user_id),
            revoked_at TEXT,
            revocation_reason TEXT
        );
        CREATE UNIQUE INDEX uq_active_pass_per_app ON visitor_passes (application_id) WHERE pass_status = 'ACTIVE';
        CREATE TABLE pass_status_history (
            pass_history_id TEXT PRIMARY KEY,
            pass_id TEXT NOT NULL REFERENCES visitor_passes(pass_id) ON DELETE CASCADE,
            from_status TEXT,
            to_status TEXT NOT NULL,
            changed_by_user_id TEXT REFERENCES users(user_id),
            reason TEXT,
            changed_at TEXT NOT NULL
        );
        CREATE TABLE pass_downloads (
            download_id TEXT PRIMARY KEY,
            pass_id TEXT NOT NULL REFERENCES visitor_passes(pass_id) ON DELETE CASCADE,
            download_format TEXT NOT NULL,
            access_channel TEXT NOT NULL,
            ip_address TEXT,
            downloaded_at TEXT NOT NULL
        );
        CREATE TABLE daily_counters (
            counter_key TEXT PRIMARY KEY,
            last_val INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE notifications (
            notification_id TEXT PRIMARY KEY,
            event_type TEXT NOT NULL,
            channel TEXT NOT NULL,
            recipient_user_id TEXT REFERENCES users(user_id),
            recipient_contact_masked TEXT NOT NULL,
            subject_summary TEXT NOT NULL,
            template_data_jsonb TEXT,
            related_entity_type TEXT,
            related_entity_id TEXT,
            current_status TEXT NOT NULL DEFAULT 'QUEUED',
            attempt_count INTEGER NOT NULL DEFAULT 0,
            next_retry_at TEXT,
            created_at TEXT NOT NULL,
            sent_at TEXT
        );
        CREATE TABLE notification_attempts (
            attempt_id TEXT PRIMARY KEY,
            notification_id TEXT NOT NULL REFERENCES notifications(notification_id) ON DELETE CASCADE,
            attempt_number INTEGER NOT NULL,
            attempt_status TEXT NOT NULL,
            gateway_response_code TEXT,
            error_detail TEXT,
            attempted_at TEXT NOT NULL
        );
        CREATE TABLE integration_logs (
            integration_log_id TEXT PRIMARY KEY,
            service_name TEXT NOT NULL,
            operation_name TEXT NOT NULL,
            request_reference TEXT,
            outcome_status TEXT NOT NULL,
            http_status_code INTEGER,
            latency_ms INTEGER,
            error_summary TEXT,
            logged_at TEXT NOT NULL
        );
        CREATE TABLE system_settings (
            setting_key TEXT PRIMARY KEY,
            setting_group TEXT NOT NULL,
            setting_value TEXT NOT NULL,
            value_type TEXT NOT NULL,
            is_public_safe INTEGER NOT NULL DEFAULT 0,
            is_sensitive INTEGER NOT NULL DEFAULT 0,
            is_locked_finalized INTEGER NOT NULL DEFAULT 0,
            description TEXT
        );
        CREATE TABLE audit_logs (
            audit_id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_uuid TEXT NOT NULL UNIQUE,
            occurred_at TEXT NOT NULL,
            actor_user_id TEXT REFERENCES users(user_id),
            actor_role_code TEXT NOT NULL,
            actor_identifier_snapshot TEXT,
            event_category TEXT NOT NULL,
            action_type TEXT NOT NULL,
            target_entity_type TEXT NOT NULL,
            target_entity_id TEXT NOT NULL,
            outcome TEXT NOT NULL,
            reason TEXT,
            old_state_jsonb TEXT,
            new_state_jsonb TEXT,
            ip_address TEXT,
            user_agent_summary TEXT,
            request_id TEXT
        );
        CREATE TABLE security_rate_limits (
            bucket_key TEXT PRIMARY KEY,
            scope_type TEXT NOT NULL,
            hit_count INTEGER NOT NULL DEFAULT 1,
            window_started_at TEXT NOT NULL,
            window_expires_at TEXT NOT NULL,
            blocked_until TEXT
        );
    ");

    $pdo->exec("
        INSERT INTO visitor_categories (category_code, primary_group, display_name, requires_admin_approval, requires_case_details, requires_cnr, sort_order) VALUES
            ('LITIGANT', 'LITIGANT', 'Litigant (Self or On-Behalf)', 0, 1, 1, 1),
            ('OTHERS_WITNESS', 'OTHERS', 'Witness', 0, 0, 0, 2),
            ('OTHERS_WITNESS_COMPANION', 'OTHERS', 'Witness Companion', 0, 0, 0, 3),
            ('OTHERS_POLICE', 'OTHERS', 'Police (Campus Visitor)', 0, 0, 0, 4),
            ('OTHERS_COURT_ATTENDEE', 'OTHERS', 'Court Attendee', 0, 0, 0, 5),
            ('OTHERS_COURT_OBSERVER', 'OTHERS', 'Ongoing Court Proceedings Observer', 1, 1, 0, 6);

        INSERT INTO visit_purposes (purpose_code, applicable_group, display_name, requires_official_hearing_date_match, requires_admin_approval) VALUES
            ('CASE_HEARING', 'LITIGANT', 'Case Hearing', 1, 0),
            ('ADVOCATE_VISIT', 'LITIGANT', 'Advocate Visit', 0, 0),
            ('OTHER_LEGITIMATE', 'LITIGANT', 'Other Legitimate Court-Related Visit', 0, 0),
            ('COURT_OBSERVATION', 'OTHERS', 'Observe Ongoing Court Proceedings', 0, 1),
            ('WITNESS_APPEARANCE', 'OTHERS', 'Witness Appearance', 0, 0),
            ('COMPANION_SUPPORT', 'OTHERS', 'Accompanying Witness', 0, 0),
            ('OFFICIAL_POLICE_DUTY', 'OTHERS', 'Official Police Duty Visit', 0, 0),
            ('GENERAL_COURT_ATTENDANCE', 'OTHERS', 'General Court Attendance', 0, 0);

        INSERT INTO document_types (doc_type_code, display_name, doc_scope, supports_ocr, aadhaar_masking_required) VALUES
            ('MASKED_AADHAAR', 'Masked Aadhaar Card', 'VISITOR', 1, 1),
            ('BANK_PASSBOOK', 'Government Bank Passbook', 'VISITOR', 1, 0),
            ('VOTER_ID', 'Voter ID (EPIC)', 'VISITOR', 1, 0),
            ('DRIVING_LICENSE', 'Driving License', 'VISITOR', 1, 0),
            ('PASSPORT', 'Indian Passport', 'VISITOR', 1, 0),
            ('OTHER_GOV_ID', 'Other Permitted Government-Issued ID', 'VISITOR', 0, 0),
            ('ORG_AUTHORIZATION_DOC', 'Original Organizational Authorization Doc', 'EMPLOYEE', 0, 0),
            ('POLICE_SERVICE_ID', 'Police Department Service Identification', 'POLICE', 0, 0);

        INSERT INTO system_settings (setting_key, setting_group, setting_value, value_type, is_public_safe, is_sensitive, is_locked_finalized) VALUES
            ('pass.hearing_advance_booking_days', 'PASS_RULES', '7', 'INTEGER', 0, 0, 0),
            ('doc.unmasked_aadhaar_policy', 'DOCUMENTS_OCR', 'REJECT_UNMASKED', 'STRING', 0, 0, 0),
            ('cnr.integration_enabled', 'CNR_INTEGRATION', 'true', 'BOOLEAN', 0, 0, 0),
            ('cnr.timeout_seconds', 'CNR_INTEGRATION', '5', 'INTEGER', 0, 0, 0),
            ('cnr.manual_fallback_enabled', 'CNR_INTEGRATION', 'true', 'BOOLEAN', 0, 0, 0),
            ('cnr.manual_hearing_requires_admin', 'CNR_INTEGRATION', 'true', 'BOOLEAN', 0, 0, 0),
            ('ocr.timeout_seconds', 'DOCUMENTS_OCR', '15', 'INTEGER', 0, 0, 0);
    ");

    return [new Database($pdo, 'sqlite'), 'SQLite In-Memory PDO Mirror (PostgreSQL Server offline locally)'];
}

$t = new Phase5TestRunner();
$_SESSION = [];

try {
    [$db, $driverLabel] = buildPhase5TestDatabase();
    $ocrDouble = new TestOcrDouble();
    $c = cvms_container($db, true, null, $ocrDouble);

    $t->assertTrue(!interface_exists('Cvms\\Integration\\CaseLookupInterface'), 'Automatic CaseLookupInterface completely removed from codebase');
    $t->assertTrue(!class_exists('Cvms\\Integration\\CourtApiCaseLookupAdapter'), 'Automatic CourtApiCaseLookupAdapter completely removed from codebase');

    $today = date('Y-m-d');
    $hearingDate = date('Y-m-d', strtotime($today . ' +2 days'));
    $wrongDate = date('Y-m-d', strtotime($today . ' +1 day'));

    // Track vaulted file path for post-test cleanup
    $registerVaultCleanup = static function (string $docId) use ($db, $c, $t): void {
        $stmt = $db->pdo()->prepare('SELECT storage_relative_path FROM documents WHERE document_id = :id');
        $stmt->execute([':id' => $docId]);
        $rel = $stmt->fetchColumn();
        if (is_string($rel) && $rel !== '') {
            $t->trackCleanup(rtrim($c['config']['vault']['root_path'], '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel));
        }
    };

    $uploadSampleDoc = static function (string $docType = 'MASKED_AADHAAR') use ($c, $t): array {
        $tmpPng = $t->createTempPng();
        $res = $c['visitorDocs']->uploadAndExtract([
            'name'     => 'sample_id.png',
            'tmp_name' => $tmpPng,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmpPng),
        ], $docType, false);
        $entry = $c['visitorDocs']->getStagedDocumentForSession($res['staged_token']);
        if (is_array($entry) && !empty($entry['staged']['staging_absolute_path'])) {
            $t->trackCleanup((string) $entry['staged']['staging_absolute_path']);
        }
        return $res;
    };

    // ---------------------------------------------------------------------
    // TEST GROUP 1: Catalog & Configurability
    // ---------------------------------------------------------------------
    $cats = $c['visitorCatalog']->getActiveCategories();
    $t->assertEquals(6, count($cats), 'Catalog loads 1 Litigant + 5 Others categories');
    $litPurposes = $c['visitorCatalog']->getPurposesForGroup('LITIGANT');
    $t->assertEquals(3, count($litPurposes), 'Catalog loads all 3 Litigant visit purposes');

    // ---------------------------------------------------------------------
    // TEST GROUP 2: Document Validation, Aadhaar Masking & OCR Fallback
    // ---------------------------------------------------------------------
    $badJpg = $t->createTempSpoofedJpg();
    $t->expectException(
        fn() => $c['visitorDocs']->uploadAndExtract([
            'name'     => 'fake.jpg',
            'tmp_name' => $badJpg,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($badJpg),
        ], 'MASKED_AADHAAR', false),
        InvalidArgumentException::class,
        'Rejects spoofed non-image binary disguised with .jpg extension'
    );

    // Unmasked 12-digit Aadhaar in OCR output must be rejected under REJECT_UNMASKED policy
    $ocrDouble->rawText = "Government of India\nName: Unmasked Person\n4123 4567 8901\nMALE";
    $t->expectException(
        fn() => $uploadSampleDoc('MASKED_AADHAAR'),
        InvalidArgumentException::class,
        'Rejects Aadhaar image upload when OCR detects unmasked 12-digit Aadhaar'
    );
    $ocrDouble->rawText = "Government of India\nName: Rajesh Kumar Sharma\nDOB: 14/05/1988\nMALE\nXXXX-XXXX-4321\nAddress: Sector 4, Navi Mumbai";

    // Real Tesseract adapter graceful fallback when binary missing on Windows
    $realTesseract = new TesseractCliOcrAdapter($db, $c['settings'], $c['aadhaarParser'], ['tesseract_path' => '']);
    $samplePng = $t->createTempPng();
    $fallbackOcr = $realTesseract->extract($samplePng, 'image/png', 'MASKED_AADHAAR');
    $t->assertEquals(OcrExtractionResult::STATUS_FAILED, $fallbackOcr->ocrStatus, 'TesseractCliOcrAdapter degrades gracefully when executable is absent');
    $t->assertTrue($fallbackOcr->isAuthenticityProof() === false, 'OCR result is never proof of authenticity');

    // ---------------------------------------------------------------------
    // TEST GROUP 3: Litigant SELF + Manual Case Entry (M-24) + CASE_HEARING
    // ---------------------------------------------------------------------
    $cnrManual = 'MHAU010012342026';

    $staged1 = $uploadSampleDoc('MASKED_AADHAAR');
    $t->assertEquals(OcrExtractionResult::STATUS_SUCCESS, $staged1['ocr']['ocr_status'], 'OCR double extracts masked Aadhaar fields');
    $t->assertEquals('XXXX-XXXX-4321', $staged1['ocr']['extracted_fields']['masked_id'], 'OCR output preserves masked last 4 digits');

    // Reject missing manual Case Type for CASE_HEARING
    $t->expectException(
        fn() => $c['visitorReg']->submitLitigant([
            'submission_token'              => $c['visitorReg']->issueSubmissionToken(),
            'declaration_accepted'          => '1',
            'application_mode'              => 'SELF',
            'purpose_code'                  => 'CASE_HEARING',
            'staged_doc_token'              => $staged1['staged_token'],
            'ocr_review_confirmed'          => '1',
            'litigant_full_name'            => 'Rajesh Kumar Sharma',
            'litigant_mobile_number'        => '9876543210',
            'litigant_party_role'           => 'PETITIONER',
            'cnr_number'                    => $cnrManual,
            'manual_case_number'            => 'CS/101/2026',
            'manual_party_names'            => 'Rajesh Sharma vs. State Corp',
            'manual_court_name'             => 'Court of Civil Judge Sr. Div.',
            'manual_hearing_date'           => $hearingDate,
            'requested_visit_date'          => $hearingDate,
        ]),
        InvalidArgumentException::class,
        'Rejects CASE_HEARING when mandatory manual Case Type is omitted'
    );

    // Reject mismatched Case Hearing date
    $t->expectException(
        fn() => $c['visitorReg']->submitLitigant([
            'submission_token'              => $c['visitorReg']->issueSubmissionToken(),
            'declaration_accepted'          => '1',
            'application_mode'              => 'SELF',
            'purpose_code'                  => 'CASE_HEARING',
            'staged_doc_token'              => $staged1['staged_token'],
            'ocr_review_confirmed'          => '1',
            'litigant_full_name'            => 'Rajesh Kumar Sharma',
            'litigant_mobile_number'        => '9876543210',
            'litigant_party_role'           => 'PETITIONER',
            'litigant_gov_id_type'          => 'MASKED_AADHAAR',
            'litigant_gov_id_masked_number' => 'XXXX-XXXX-4321',
            'cnr_number'                    => $cnrManual,
            'manual_case_number'            => 'CS/101/2026',
            'manual_case_type'              => 'Civil Suit',
            'manual_party_names'            => 'Rajesh Sharma vs. State Corp',
            'manual_court_name'             => 'Court of Civil Judge Sr. Div.',
            'manual_hearing_date'           => $hearingDate,
            'requested_visit_date'          => $wrongDate,
        ]),
        InvalidArgumentException::class,
        'Rejects Case Hearing visit on date not matching declared manual hearing date'
    );

    // Succeed on exact manual hearing date + record OCR correction diff
    $resLitSelf = $c['visitorReg']->submitLitigant([
        'submission_token'              => $c['visitorReg']->issueSubmissionToken(),
        'declaration_accepted'          => '1',
        'application_mode'              => 'SELF',
        'purpose_code'                  => 'CASE_HEARING',
        'staged_doc_token'              => $staged1['staged_token'],
        'ocr_review_confirmed'          => '1',
        'ocr_reviewed_name'             => 'Rajesh K. Sharma', // Edited from OCR extracted name
        'ocr_reviewed_masked_id'        => 'XXXX-XXXX-4321',
        'litigant_full_name'            => 'Rajesh K. Sharma',
        'litigant_mobile_number'        => '9876543210',
        'litigant_party_role'           => 'PETITIONER',
        'litigant_gov_id_type'          => 'MASKED_AADHAAR',
        'litigant_gov_id_masked_number' => 'XXXX-XXXX-4321',
        'cnr_number'                    => $cnrManual,
        'manual_case_number'            => 'CS/101/2026',
        'manual_case_type'              => 'Civil Suit',
        'manual_party_names'            => 'Rajesh K. Sharma vs. State Corp',
        'manual_court_name'             => 'Court of Civil Judge Sr. Div.',
        'manual_case_status'            => 'PENDING',
        'manual_case_stage'             => 'Arguments',
        'manual_hearing_date'           => $hearingDate,
        'requested_visit_date'          => $hearingDate,
    ]);
    $registerVaultCleanup($resLitSelf['document_id']);
    $t->assertEquals('PASS_GENERATED', $resLitSelf['workflow_status'], 'Manual Litigant Case Hearing auto-validates & issues M-6 pass');
    $t->assertTrue($resLitSelf['m6_handoff']['eligible_for_m6_handoff'] === true, 'Standard Litigant application is M-6 handoff ready');
    $t->assertTrue($resLitSelf['m6_handoff']['is_case_officially_verified'] === false, 'Manual case entry is NEVER marked officially verified');
    $t->assertEquals('MANUALLY_ENTERED', $resLitSelf['case_verification']['code'], 'Case badge reflects MANUALLY_ENTERED cleanly');

    $revRow = $db->pdo()->query("SELECT was_manually_corrected, corrected_fields_jsonb FROM ocr_reviews WHERE application_id = '{$resLitSelf['application_id']}'")->fetch();
    $t->assertEquals(1, (int) $revRow['was_manually_corrected'], 'OCR correction diff recorded in ocr_reviews');
    $t->assertTrue(str_contains((string) $revRow['corrected_fields_jsonb'], 'full_name'), 'Corrected field name captured in diff JSON');

    // Disposed manual case status rejection
    $stagedDisposed = $uploadSampleDoc('BANK_PASSBOOK');
    $t->expectException(
        fn() => $c['visitorReg']->submitLitigant([
            'submission_token'             => $c['visitorReg']->issueSubmissionToken(),
            'declaration_accepted'         => '1',
            'application_mode'             => 'SELF',
            'purpose_code'                 => 'CASE_HEARING',
            'staged_doc_token'             => $stagedDisposed['staged_token'],
            'ocr_review_confirmed'         => '1',
            'litigant_full_name'           => 'Test Party',
            'litigant_mobile_number'       => '9876543211',
            'litigant_party_role'          => 'COMPLAINANT',
            'cnr_number'                   => 'MHAU010099992025',
            'manual_case_number'           => 'CC/99/2025',
            'manual_case_type'             => 'Criminal Case',
            'manual_party_names'           => 'State vs. Old Case',
            'manual_court_name'            => 'JMFC Court 2',
            'manual_case_status'           => 'DISPOSED',
            'manual_hearing_date'          => $hearingDate,
            'requested_visit_date'         => $hearingDate,
        ]),
        InvalidArgumentException::class,
        'Rejects Case Hearing when declared manual case_status is DISPOSED'
    );

    // ---------------------------------------------------------------------
    // TEST GROUP 4: Litigant ON_BEHALF (ADVOCATE_VISIT without Hearing Date) & Optional CNR OTHER_LEGITIMATE
    // ---------------------------------------------------------------------
    $stagedOnBehalf = $uploadSampleDoc('VOTER_ID');
    $resOnBehalf = $c['visitorReg']->submitLitigant([
        'submission_token'             => $c['visitorReg']->issueSubmissionToken(),
        'declaration_accepted'         => '1',
        'application_mode'             => 'ON_BEHALF',
        'purpose_code'                 => 'ADVOCATE_VISIT',
        'staged_doc_token'             => $stagedOnBehalf['staged_token'],
        'ocr_review_confirmed'         => '1',
        'litigant_full_name'           => 'Vikram Arrested',
        'litigant_mobile_number'       => '', // Optional in custody
        'litigant_party_role'          => 'ACCUSED',
        'applicant_full_name'          => 'Sunita Relative',
        'applicant_mobile_number'      => '9820011223',
        'relationship_to_litigant'     => 'Spouse',
        'on_behalf_reason'             => 'ARRESTED_IN_CUSTODY',
        'pass_holder_role'             => 'APPLICANT',
        'cnr_number'                   => $cnrManual,
        'manual_case_number'           => 'CRMA/88/2026',
        'manual_court_name'            => 'Sessions Court Hall 4',
        'advocate_name'                => 'Adv. Meera Deshmukh',
        'requested_visit_date'         => $today,
    ]);
    $registerVaultCleanup($resOnBehalf['document_id']);

    $appRowOb = $db->pdo()->prepare(
        'SELECT a.application_mode, a.applicant_person_id, a.actual_visitor_person_id, a.pass_holder_person_id,
                d.is_litigant_in_custody, d.relationship_to_litigant
         FROM visitor_applications a
         JOIN litigant_application_details d ON d.application_id = a.application_id
         WHERE a.application_id = :id'
    );
    $appRowOb->execute([':id' => $resOnBehalf['application_id']]);
    $ob = $appRowOb->fetch();
    $t->assertTrue($ob['applicant_person_id'] !== $ob['actual_visitor_person_id'], 'On-Behalf maintains distinct applicant and actual litigant persons');
    $t->assertEquals($ob['applicant_person_id'], $ob['pass_holder_person_id'], 'On-Behalf assigns pass holder to applicant entering campus');
    $t->assertEquals(1, (int) $ob['is_litigant_in_custody'], 'Records in-custody status accurately');

    // Duplicate submission token protection + OTHER_LEGITIMATE with optional CNR/Hearing Date omitted
    $dupToken = $c['visitorReg']->issueSubmissionToken();
    $stagedOtherLegit = $uploadSampleDoc('DRIVING_LICENSE');
    $resOtherLegit = $c['visitorReg']->submitLitigant([
        'submission_token'       => $dupToken,
        'declaration_accepted'   => '1',
        'application_mode'       => 'SELF',
        'purpose_code'           => 'OTHER_LEGITIMATE',
        'staged_doc_token'       => $stagedOtherLegit['staged_token'],
        'ocr_review_confirmed'   => '1',
        'litigant_full_name'     => 'Anil Verma',
        'litigant_mobile_number' => '9811122233',
        'litigant_party_role'    => 'RESPONDENT',
        'cnr_number'             => '', // Optional for OTHER_LEGITIMATE
        'requested_visit_date'   => $today,
        'purpose_description'    => 'Collecting certified copy of interim order from copying section',
    ]);
    $registerVaultCleanup($resOtherLegit['document_id']);
    $t->assertEquals('PASS_GENERATED', $resOtherLegit['workflow_status'], 'OTHER_LEGITIMATE works smoothly without mandatory CNR or hearing date');

    $t->expectException(
        fn() => $c['visitorReg']->submitLitigant([
            'submission_token'       => $dupToken,
            'declaration_accepted'   => '1',
            'application_mode'       => 'SELF',
            'purpose_code'           => 'OTHER_LEGITIMATE',
            'staged_doc_token'       => $stagedOtherLegit['staged_token'],
            'ocr_review_confirmed'   => '1',
            'litigant_full_name'     => 'Anil Verma',
            'litigant_mobile_number' => '9811122233',
            'litigant_party_role'    => 'RESPONDENT',
            'cnr_number'             => '',
            'requested_visit_date'   => $today,
            'purpose_description'    => 'Duplicate replay attempt',
        ]),
        InvalidArgumentException::class,
        'Duplicate submission token reuse rejected'
    );

    // ---------------------------------------------------------------------
    // TEST GROUP 5: Manual CNR Syntax Rejection & Database Persistence Integrity
    // ---------------------------------------------------------------------
    $t->expectException(
        fn() => $c['visitorReg']->submitLitigant([
            'submission_token'       => $c['visitorReg']->issueSubmissionToken(),
            'declaration_accepted'   => '1',
            'application_mode'       => 'SELF',
            'purpose_code'           => 'OTHER_LEGITIMATE',
            'staged_doc_token'       => $stagedDisposed['staged_token'],
            'ocr_review_confirmed'   => '1',
            'litigant_full_name'     => 'Bad CNR Litigant',
            'litigant_mobile_number' => '9898989898',
            'litigant_party_role'    => 'OTHER',
            'cnr_number'             => 'INVALID-CNR',
            'requested_visit_date'   => $today,
            'purpose_description'    => 'Submitting malformed optional CNR syntax',
        ]),
        InvalidArgumentException::class,
        'Rejects malformed 16-character CNR syntax even when optional'
    );

    $caseRecDb = $db->pdo()->query("SELECT lookup_outcome, data_source, verification_status, is_officially_verified FROM case_records WHERE application_id = '{$resLitSelf['application_id']}'")->fetch();
    $t->assertEquals('MANUALLY_ENTERED', $caseRecDb['lookup_outcome'], 'case_records stores MANUALLY_ENTERED outcome');
    $t->assertEquals('MANUALLY_ENTERED', $caseRecDb['data_source'], 'case_records stores MANUALLY_ENTERED data_source');
    $t->assertEquals('MANUALLY_ENTERED', $caseRecDb['verification_status'], 'case_records defaults to MANUALLY_ENTERED verification_status');
    $t->assertEquals(0, (int) $caseRecDb['is_officially_verified'], 'Manual case record never marked officially verified');

    // ---------------------------------------------------------------------
    // TEST GROUP 6: Others All 5 Subcategories + M-7 Selective Tracking
    // ---------------------------------------------------------------------
    $othersPayloads = [
        'OTHERS_WITNESS' => [
            'visitor_full_name'    => 'Suresh Witness',
            'visitor_mobile_number'=> '9111111111',
            'purpose_description'  => 'Summoned prosecution witness testimony',
            'witness_summons_ref'  => 'SUM-2026-88',
            'witness_court_name'   => 'Sessions Court 1',
        ],
        'OTHERS_WITNESS_COMPANION' => [
            'visitor_full_name'      => 'Meena Companion',
            'visitor_mobile_number'  => '9222222222',
            'purpose_description'    => 'Accompanying elderly primary witness',
            'primary_witness_name'   => 'Suresh Witness',
            'companion_relationship' => 'Daughter',
        ],
        'OTHERS_POLICE' => [
            'visitor_full_name'        => 'SI Arjun Inspector',
            'visitor_mobile_number'    => '9333333333',
            'purpose_description'      => 'Submitting chargesheet case diary',
            'visiting_police_badge_no' => 'MH-4421',
            'visiting_police_unit'     => 'Central Police Station',
        ],
        'OTHERS_COURT_ATTENDEE' => [
            'visitor_full_name'     => 'Kavita Attendee',
            'visitor_mobile_number' => '9444444444',
            'purpose_description'   => 'Surety verification at filing counter',
        ],
    ];

    $witnessRef = '';
    foreach ($othersPayloads as $catCode => $extra) {
        $st = $uploadSampleDoc('PASSPORT');
        $resOth = $c['visitorReg']->submitOthers($extra + [
            'submission_token'     => $c['visitorReg']->issueSubmissionToken(),
            'declaration_accepted' => '1',
            'category_code'        => $catCode,
            'staged_doc_token'     => $st['staged_token'],
            'ocr_review_confirmed' => '1',
            'requested_visit_date' => $today,
        ]);
        $registerVaultCleanup($resOth['document_id']);
        $t->assertEquals('PASS_GENERATED', $resOth['workflow_status'], "Standard Others subcategory {$catCode} auto-validates & generates pass");
        $t->assertTrue($resOth['m6_handoff']['eligible_for_m6_handoff'] === true, "{$catCode} is ready for M-6 handoff");
        if ($catCode === 'OTHERS_WITNESS') {
            $witnessRef = $resOth['reference_number'];
        }
    }

    // Standard non-approval application must be rejected by M-7 tracking
    $t->expectException(
        fn() => $c['appTracking']->trackApplication($witnessRef, '9111111111'),
        InvalidArgumentException::class,
        'M-7 rejects tracking query for standard non-approval Witness application'
    );

    // Ongoing Court Proceeding Observer must fail without case details & require Admin approval when valid
    $stObsFail = $uploadSampleDoc('OTHER_GOV_ID');
    $t->expectException(
        fn() => $c['visitorReg']->submitOthers([
            'submission_token'      => $c['visitorReg']->issueSubmissionToken(),
            'declaration_accepted'  => '1',
            'category_code'         => 'OTHERS_COURT_OBSERVER',
            'staged_doc_token'      => $stObsFail['staged_token'],
            'ocr_review_confirmed'  => '1',
            'visitor_full_name'     => 'Observer Missing Case',
            'visitor_mobile_number' => '9555555555',
            'requested_visit_date'  => $today,
            'purpose_description'   => 'Observing open court session proceedings',
        ]),
        InvalidArgumentException::class,
        'Rejects Ongoing Court Proceeding Observer without mandatory case details'
    );

    $resObserver = $c['visitorReg']->submitOthers([
        'submission_token'       => $c['visitorReg']->issueSubmissionToken(),
        'declaration_accepted'   => '1',
        'category_code'          => 'OTHERS_COURT_OBSERVER',
        'staged_doc_token'       => $stObsFail['staged_token'],
        'ocr_review_confirmed'   => '1',
        'visitor_full_name'      => 'Priya Legal Observer',
        'visitor_mobile_number'  => '9555555555',
        'requested_visit_date'   => $today,
        'purpose_description'    => 'Academic observation of open civil trial proceedings',
        'observer_case_ref'      => 'CS/204/2026',
        'observer_court_name'    => 'Principal District Court Hall 1',
        'observer_party_context' => 'Law researcher',
    ]);
    $registerVaultCleanup($resObserver['document_id']);
    $t->assertEquals('SUBMITTED', $resObserver['workflow_status'], 'Ongoing Court Observer stays SUBMITTED pending Admin approval');
    $t->assertTrue($resObserver['m6_handoff']['requires_admin_approval'] === true, 'Observer flags requires_admin_approval = TRUE');
    $t->assertTrue($resObserver['m6_handoff']['eligible_for_m6_handoff'] === false, 'Observer blocked from premature M-6 handoff');

    $tracked = $c['appTracking']->trackApplication($resObserver['reference_number'], '9555555555');
    $t->assertEquals('SUBMITTED', $tracked['workflow_status'], 'M-7 tracks Ongoing Court Observer application status');
    $t->assertTrue(count($tracked['timeline']) >= 1, 'M-7 returns application_status_history timeline entries');

    $t->expectException(
        fn() => $c['appTracking']->trackApplication($resObserver['reference_number'], '9000000000'),
        InvalidArgumentException::class,
        'M-7 rejects tracking lookup with wrong mobile number'
    );

    // Audit logging check
    $auditCount = (int) $db->pdo()->query("SELECT COUNT(*) FROM audit_logs WHERE action_type = 'VISITOR_APPLICATION_SUBMITTED'")->fetchColumn();
    $t->assertEquals(8, $auditCount, 'All 8 accepted visitor submissions logged cleanly to audit_logs');
} catch (Throwable $e) {
    $t->assertTrue(false, 'Unexpected fatal test exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $t->cleanup();
}

exit($t->summary($driverLabel ?? 'unknown'));
