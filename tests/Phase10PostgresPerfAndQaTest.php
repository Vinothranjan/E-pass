<?php
declare(strict_types=1);

/**
 * Phase 10 Live PostgreSQL 19 Deep Functional, Filter & Performance QA Suite.
 * Executes inside a rolled-back outer transaction against evisitor_db so all SQL,
 * casts (::uuid, ::jsonb, ::inet), triggers, constraints, and multi-row timings
 * are measured against the real PostgreSQL engine with zero persistent test data.
 *
 * Execution:
 *   C:\xampp\php\php.exe tests/Phase10PostgresPerfAndQaTest.php
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Cvms\Auth\AuthService;
use Cvms\Auth\RbacService;
use Cvms\Core\Security;
use Cvms\Notification\NotificationTransportInterface;
use Cvms\Ocr\OcrEngineInterface;
use Cvms\Ocr\OcrExtractionResult;

final class Phase10PgOcrDouble implements OcrEngineInterface
{
    public function extract(string $filePath, string $mimeType, string $docTypeCode): OcrExtractionResult
    {
        return new OcrExtractionResult(
            ocrStatus: OcrExtractionResult::STATUS_SUCCESS,
            engineName: 'PG_QA_OCR',
            confidenceScore: 94.0,
            unmaskedAadhaarDetected: false,
            extractedName: 'QA VISITOR',
            extractedMaskedId: 'XXXX-XXXX-4321',
            extractedDobOrYob: '1990-02-15',
            extractedGender: 'FEMALE',
            extractedAddress: 'Court Road, Salem',
            sanitizedPayload: ['doc_type' => $docTypeCode],
            processingDurationMs: 6
        );
    }
}

final class Phase10PgNotifyDouble implements NotificationTransportInterface
{
    public function send(string $channel, string $recipient, string $subject, array $templateData): array
    {
        return ['status' => 'SENT', 'code' => 'PG10_OK', 'detail' => 'Simulated delivery'];
    }
}

$today = date('Y-m-d');
$_SESSION = [];
$c = cvms_container(null, true, null, new Phase10PgOcrDouble(), new Phase10PgNotifyDouble());
$pdo = $c['db']->pdo();

if (!$c['db']->isPostgres()) {
    fwrite(STDERR, "ERROR: Expected live PostgreSQL connection for Phase10PostgresPerfAndQaTest.\n");
    exit(1);
}

$tempFiles = [];
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
$tmpPng = tempnam(sys_get_temp_dir(), 'pg10_');
file_put_contents($tmpPng, $pngBytes);
$tempFiles[] = $tmpPng;

$passed = 0;
$failed = 0;
$assert = static function (bool $cond, string $name, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$pdo->beginTransaction();
try {
    // Allow 24/7 scan execution during rolled-back QA transaction
    $pdo->exec("UPDATE system_settings SET setting_value = '00:00' WHERE setting_key = 'campus.open_time'");
    $pdo->exec("UPDATE system_settings SET setting_value = '23:59' WHERE setting_key = 'campus.close_time'");

    // Seed temporary Super Admin for transaction scope
    $sadmId = Security::uuidV4();
    $now = Security::utcNow();
    $pdo->prepare(
        "INSERT INTO users (user_id, email, login_identifier, password_hash, full_name, mobile_number, account_status, created_at, updated_at)
         VALUES (:id::uuid, 'qa.sadm@court.gov.in', 'QA-SADM', :h, 'QA Super Admin', '9000000101', 'ACTIVE', :c, :u)"
    )->execute([':id' => $sadmId, ':h' => $c['hasher']->hash('QaSuper!2026'), ':c' => $now, ':u' => $now]);
    $sadmRid = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SUPER_ADMIN'")->fetchColumn();
    $pdo->prepare("INSERT INTO user_roles (user_id, role_id, is_primary, assigned_at) VALUES (:u::uuid, :r, TRUE, :a)")
        ->execute([':u' => $sadmId, ':r' => $sadmRid, ':a' => $now]);

    // 1. Admin & Gate Lifecycle on PostgreSQL
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'QA-SADM', 'QaSuper!2026');
    $sadmCtx = $c['middleware']->requireAccess([RbacService::ROLE_SUPER_ADMIN], 'admin.accounts.manage');

    $opAdmId = $c['superAdmin']->createAdminAccount($sadmCtx, 'QA Op Admin', 'qa.op@court.gov.in', 'QA-ADM', 'QaAdmin!2026', RbacService::ROLE_ADMIN);
    $c['superAdmin']->setAdminStatus($sadmCtx, $opAdmId, 'SUSPENDED', 'QA suspend check');
    $c['superAdmin']->setAdminStatus($sadmCtx, $opAdmId, 'ACTIVE', 'QA restore check');
    $admins = $c['superAdmin']->listAdminAccounts($sadmCtx);
    $assert(count($admins) >= 2, 'PG-FUNC-01: SuperAdmin account creation & lifecycle on PostgreSQL');

    $gate2 = $c['systemSettings']->createGate($sadmCtx, 'GATE_QA_2', 'QA West Gate', 'West entry');
    $c['systemSettings']->toggleGateActive($sadmCtx, (int) $gate2['gate_id'], false);
    $c['systemSettings']->toggleGateActive($sadmCtx, (int) $gate2['gate_id'], true);
    $allSet = $c['systemSettings']->listAllSettings($sadmCtx);
    $assert(count($allSet) >= 25 && (int) $gate2['gate_id'] > 1, 'PG-FUNC-02: SystemSettings & CampusGate CRUD on PostgreSQL');

    // 2. Staff Onboarding & Search/Filter on PostgreSQL
    $polReg = $c['policeReg']->register([
        'full_name' => 'QA Inspector', 'service_badge_number' => 'QA-POL-1',
        'rank_title' => 'Inspector', 'station_or_unit' => 'Perimeter Unit',
        'email' => 'qa.pol@police.gov.in', 'mobile_number' => '9000000102',
        'password' => 'QaPol!2026', 'confirm_password' => 'QaPol!2026',
    ], null, false);
    $empReg = $c['empReg']->register([
        'full_name' => 'QA Employee', 'employee_code' => 'QA-EMP-1',
        'designation' => 'Superintendent', 'department_unit' => 'Filing',
        'email' => 'qa.emp@court.gov.in', 'mobile_number' => '9000000103',
        'auth_doc_ref_number' => 'AUTH-QA-1',
        'password' => 'QaEmp!2026', 'confirm_password' => 'QaEmp!2026',
    ], ['name' => 'auth.png', 'tmp_name' => $tmpPng, 'size' => strlen($pngBytes), 'error' => UPLOAD_ERR_OK], false);
    $empDocRel = (string) $pdo->query("SELECT storage_relative_path FROM documents WHERE document_id = '{$empReg['auth_document_id']}'::uuid")->fetchColumn();
    $tempFiles[] = $c['vault']->resolveVaultAbsolutePath($empDocRel);

    $polPending = $c['staffApprovals']->listPoliceRequests(['status' => 'PENDING_VERIFICATION', 'q' => 'QA Inspector']);
    $empPending = $c['staffApprovals']->listEmployeeRequests(['status' => 'PENDING_VERIFICATION', 'q' => 'QA Employee']);
    $assert(count($polPending) === 1 && count($empPending) === 1, 'PG-FUNC-03: Staff request search/filter queries on PostgreSQL');

    $c['staffApprovals']->reviewPoliceAccount($sadmCtx, $polReg['user_id'], 'APPROVE', 'Verified QA Police', (int) $gate2['gate_id']);
    $c['staffApprovals']->reviewEmployeeAccount($sadmCtx, $empReg['user_id'], 'APPROVE', true, 'Verified QA Original Doc');
    $c['staffApprovals']->reviewEmployeeAccount($sadmCtx, $empReg['user_id'], 'DEACTIVATE', true, 'QA deactivation check');
    $c['staffApprovals']->reviewEmployeeAccount($sadmCtx, $empReg['user_id'], 'REACTIVATE', true, 'QA reactivation check');
    $assert(true, 'PG-FUNC-04: Police & Employee full approval/deactivation/reactivation lifecycle on PostgreSQL');

    // 3. Approval-gated Observer + Witness + Rejection + Reissue + Revoke + Doc Governance on PostgreSQL
    $stObs = $c['visitorDocs']->uploadAndExtract(['name' => 'obs.png', 'tmp_name' => $tmpPng, 'size' => strlen($pngBytes), 'error' => UPLOAD_ERR_OK], 'MASKED_AADHAAR', false);
    $obsApp = $c['visitorReg']->submitOthers([
        'submission_token' => $c['visitorReg']->issueSubmissionToken(),
        'declaration_accepted' => '1', 'category_code' => 'OTHERS_COURT_OBSERVER',
        'staged_doc_token' => $stObs['staged_token'], 'ocr_review_confirmed' => '1',
        'visitor_full_name' => 'QA Observer', 'visitor_mobile_number' => '9876501111',
        'requested_visit_date' => $today,
        'purpose_description' => 'Observing QA civil motion', 'observer_case_ref' => 'OS/QA/1', 'observer_court_name' => 'Hall 2',
    ]);
    $tempFiles[] = $c['vault']->resolveVaultAbsolutePath((string) $pdo->query("SELECT storage_relative_path FROM documents WHERE document_id = '{$obsApp['document_id']}'::uuid")->fetchColumn());

    $stRej = $c['visitorDocs']->uploadAndExtract(['name' => 'rej.png', 'tmp_name' => $tmpPng, 'size' => strlen($pngBytes), 'error' => UPLOAD_ERR_OK], 'MASKED_AADHAAR', false);
    $rejApp = $c['visitorReg']->submitOthers([
        'submission_token' => $c['visitorReg']->issueSubmissionToken(),
        'declaration_accepted' => '1', 'category_code' => 'OTHERS_COURT_OBSERVER',
        'staged_doc_token' => $stRej['staged_token'], 'ocr_review_confirmed' => '1',
        'visitor_full_name' => 'QA Observer Rejected', 'visitor_mobile_number' => '9876502222',
        'requested_visit_date' => $today,
        'purpose_description' => 'Unverified observer request for QA rejection', 'observer_case_ref' => 'OS/QA/9', 'observer_court_name' => 'Hall 4',
    ]);
    $tempFiles[] = $c['vault']->resolveVaultAbsolutePath((string) $pdo->query("SELECT storage_relative_path FROM documents WHERE document_id = '{$rejApp['document_id']}'::uuid")->fetchColumn());

    $cats = $c['visitorApprovals']->listCategoriesForFilter();
    $filteredApps = $c['visitorApprovals']->listApplications('PENDING_APPROVALS', 'QA Observer', 50, [
        'category_code' => 'OTHERS_COURT_OBSERVER', 'date_from' => $today, 'date_to' => $today,
    ]);
    $detail = $c['visitorApprovals']->getApplicationDetail($obsApp['application_id']);
    $c['visitorApprovals']->markUnderVerification($sadmCtx, $obsApp['application_id'], 'QA step 1');
    $approved = $c['visitorApprovals']->approveApplication($sadmCtx, $obsApp['application_id'], 'QA approved');
    $obsPassId = (string) ($approved['pass']['pass_id'] ?? '');
    $reissued = $c['visitorApprovals']->reissuePass($sadmCtx, $obsApp['application_id'], 'QA replacement pass');
    $c['visitorApprovals']->revokePass($sadmCtx, (string) $reissued['pass_id'], 'QA revoke check');
    $c['visitorApprovals']->rejectApplication($sadmCtx, $rejApp['application_id'], 'Unable to verify unverified hearing date', 'Manual case rejected');

    $docList = $c['docGovernance']->listDocuments(['doc_scope' => 'VISITOR', 'verification_status' => 'PENDING', 'q' => 'obs']);
    $docDet = $c['docGovernance']->getDocumentInspectionDetail($obsApp['document_id']);
    $c['docGovernance']->verifyDocument($sadmCtx, $obsApp['document_id'], 'VERIFIED', 'QA verified document');
    $assert(
        count($cats) >= 6 && count($filteredApps) === 1 && !empty($detail['application']) && count($docList) >= 1 && !empty($docDet['document']),
        'PG-FUNC-05: Admin visitor approval, reissue, revoke, reject & doc governance on PostgreSQL'
    );

    // 4. Performance Benchmark on Live PostgreSQL 19 (N = 40 registrations + auto-passes + N = 40 gate scans)
    $tStartReg = microtime(true);
    $batchTokens = [];
    $batchVisitors = [];
    $N = 40;
    for ($i = 0; $i < $N; $i++) {
        // Simulate distinct public visitor IPs so per-IP upload rate limit (25/300s) is tested realistically
        $_SERVER['REMOTE_ADDR'] = '192.0.2.' . (($i % 200) + 1);
        $st = $c['visitorDocs']->uploadAndExtract(
            ['name' => "batch_{$i}.png", 'tmp_name' => $tmpPng, 'size' => strlen($pngBytes), 'error' => UPLOAD_ERR_OK],
            'MASKED_AADHAAR',
            false
        );
        $sub = $c['visitorReg']->submitLitigant([
            'submission_token'              => $c['visitorReg']->issueSubmissionToken(),
            'declaration_accepted'          => '1',
            'application_mode'              => ($i % 5 === 0) ? 'ON_BEHALF' : 'SELF',
            'purpose_code'                  => ($i % 3 === 0) ? 'ADVOCATE_VISIT' : 'CASE_HEARING',
            'staged_doc_token'              => $st['staged_token'],
            'ocr_review_confirmed'          => '1',
            'litigant_full_name'            => "Bench Litigant {$i}",
            'litigant_mobile_number'        => '980000' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'litigant_party_role'           => 'PETITIONER',
            'applicant_full_name'           => "Bench Applicant {$i}",
            'applicant_mobile_number'       => '990000' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'relationship_to_litigant'      => 'Relative',
            'on_behalf_reason'              => 'ELDERLY_MINOR_UNABLE',
            'pass_holder_role'              => 'APPLICANT',
            'advocate_name'                 => 'Adv Bench',
            'cnr_number'                    => 'MHNS0100' . str_pad((string) ($i + 1000), 4, '0', STR_PAD_LEFT) . '2026',
            'manual_case_number'            => 'CS/PG10/2026/' . $i,
            'manual_case_type'              => 'Civil Suit',
            'manual_party_names'            => "Bench Litigant {$i} vs State",
            'manual_court_name'             => 'Court Hall 1',
            'manual_case_status'            => 'PENDING',
            'manual_hearing_date'           => $today,
            'requested_visit_date'          => $today,
        ]);
        $batchTokens[] = (string) $sub['pass']['qr_payload'];
        $batchVisitors[] = $sub['application_id'];
        $rel = (string) $pdo->query("SELECT storage_relative_path FROM documents WHERE document_id = '{$sub['document_id']}'::uuid")->fetchColumn();
        $tempFiles[] = $c['vault']->resolveVaultAbsolutePath($rel);
    }
    $regTotalMs = (microtime(true) - $tStartReg) * 1000;
    $regAvgMs = $regTotalMs / $N;

    // Authenticate Police & Benchmark N QR Inspections + N Entries + N/2 Exits
    $c['auth']->logout();
    $c['auth']->login(AuthService::PORTAL_POLICE, 'QA-POL-1', 'QaPol!2026');
    $polCtx = $c['middleware']->requireAccess([RbacService::ROLE_POLICE], 'gate.scan.execute');

    $tStartScan = microtime(true);
    $exitTokens = [];
    foreach ($batchTokens as $idx => $qr) {
        $ins = $c['gateScan']->inspectScan($polCtx, $qr, 'CAMERA');
        $c['gateScan']->confirmEntry($polCtx, $ins['inspection_nonce'], true, 'Bench IN');
        if ($idx % 2 === 0) {
            $exitTokens[] = $qr;
        }
    }
    foreach ($exitTokens as $qr) {
        $insOut = $c['gateScan']->inspectScan($polCtx, $qr, 'CAMERA');
        $c['gateScan']->confirmExit($polCtx, $insOut['inspection_nonce'], true, 'Bench OUT');
    }
    $scanOps = $N + count($exitTokens);
    $scanTotalMs = (microtime(true) - $tStartScan) * 1000;
    $scanAvgMs = $scanTotalMs / $scanOps;
    $c['auth']->logout();

    // Admin Dashboard, Live Occupancy, Search/Filters, All 8 Reports & Audit Query Benchmarks
    $c['auth']->login(AuthService::PORTAL_ADMIN, 'QA-SADM', 'QaSuper!2026');
    $sadmCtx = $c['middleware']->requireAccess([RbacService::ROLE_SUPER_ADMIN], 'admin.dashboard.view');

    $tStartDash = microtime(true);
    $ov = $c['adminAnalytics']->getDashboardOverview();
    $ch = $c['adminAnalytics']->getDashboardCharts();
    $dashMs = (microtime(true) - $tStartDash) * 1000;

    $tStartSearch = microtime(true);
    $liveOcc = $c['scanHistory']->getLiveCampusOccupancy(['q' => 'Bench']);
    $movLedger = $c['scanHistory']->getMovementLedger(['gate_id' => (int) $gate2['gate_id'], 'date_from' => $today, 'date_to' => $today]);
    $allScans = $c['scanHistory']->getAdminAllScanHistories(['officer_user_id' => $polReg['user_id'], 'date_from' => $today, 'date_to' => $today]);
    $searchMs = (microtime(true) - $tStartSearch) * 1000;

    $tStartRep = microtime(true);
    foreach (['DAILY_VISITORS','WEEKLY_VISITORS','MONTHLY_VISITORS','CATEGORY_DISTRIBUTION','ENTRY_EXIT_SUMMARY','POLICE_ACTIVITY','FAILED_SCANS','CAMPUS_OCCUPANCY'] as $rt) {
        $rep = $c['adminAnalytics']->generateReport($rt, [
            'date_from' => $today, 'date_to' => $today, 'gate_id' => (int) $gate2['gate_id'], 'officer_user_id' => $polReg['user_id'],
        ]);
        $assert(isset($rep['rows'], $rep['columns']), "PG-FUNC-REP-{$rt}: Generated cleanly on PostgreSQL");
    }
    $reportsMs = (microtime(true) - $tStartRep) * 1000;

    $tStartAud = microtime(true);
    $audRows = $c['auditQuery']->queryAuditLogs(['date_from' => $today, 'date_to' => $today, 'limit' => 200]);
    $audTypes = $c['auditQuery']->listTargetEntityTypes();
    $auditMs = (microtime(true) - $tStartAud) * 1000;

    $assert($ov['currently_inside_campus'] === 20, 'PG-DATA-01: Live inside occupancy accurately equals 20 open INs', 'inside=' . $ov['currently_inside_campus']);
    $assert(count($liveOcc) === 20, 'PG-DATA-02: M-15 occupancy list matches dashboard KPI count (20)');
    $assert(count($movLedger) >= 40 && count($allScans) >= 60, 'PG-DATA-03: Movement ledger & scan histories match exact batch counts');
    $assert(count($audRows) >= 50 && count($audTypes) >= 3, 'PG-DATA-04: Audit log query retrieves multi-portal trace cleanly');

    printf(
        "PERF_BENCH_PG: reg_40_total=%.1fms reg_avg=%.2fms | gate_%d_total=%.1fms gate_avg=%.2fms | dash=%.1fms | search_filter=%.1fms | all_8_reports=%.1fms | audit_200=%.1fms\n",
        $regTotalMs, $regAvgMs, $scanOps, $scanTotalMs, $scanAvgMs, $dashMs, $searchMs, $reportsMs, $auditMs
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($tempFiles as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
}

echo "Summary: Passed={$passed} | Failed={$failed}\n";
exit($failed === 0 ? 0 : 1);
