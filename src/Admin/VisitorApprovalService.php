<?php
declare(strict_types=1);

namespace Cvms\Admin;

use Cvms\Auth\RbacService;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use Cvms\Core\Security;
use Cvms\Core\SettingsRepository;
use Cvms\Integration\ManualCaseService;
use Cvms\Notification\NotificationService;
use Cvms\Pass\CaseVerificationClassifier;
use Cvms\Pass\PassGenerationService;
use InvalidArgumentException;
use PDO;

/**
 * Admin Visitor Application Verification, Approval, Pass Oversight & Revocation Service (M-14).
 * Integrates M-6 pass generation, M-7 status tracking, M-24 manual case review, and M-21 audit logs.
 */
final class VisitorApprovalService
{
    public function __construct(
        private Database $db,
        private SettingsRepository $settings,
        private PassGenerationService $passService,
        private ManualCaseService $manualCase,
        private NotificationService $notifications,
        private AuditLogger $audit
    ) {
    }

    public function listCategoriesForFilter(): array
    {
        return $this->db->pdo()
            ->query('SELECT category_code, display_name, primary_group FROM visitor_categories WHERE is_active = TRUE ORDER BY sort_order ASC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listApplications(
        string $filter = 'PENDING_APPROVALS',
        string $search = '',
        int $limit = 100,
        array $extraFilters = []
    ): array {
        $pdo = $this->db->pdo();
        [$whereSql, $params] = $this->buildApplicationFilterWhere($filter, $search, $extraFilters);
        $offset = max(0, (int) ($extraFilters['offset'] ?? 0));

        $sql = "SELECT a.application_id, a.reference_number, a.application_mode, a.requested_visit_date,
                       a.requires_admin_approval, a.workflow_status, a.submitted_at,
                       vc.category_code, vc.display_name AS category_name,
                       pur.purpose_code, pur.display_name AS purpose_name,
                       act_p.full_name AS visitor_name, act_p.mobile_number AS visitor_mobile,
                       app_p.full_name AS applicant_name,
                       cr.cnr_number, cr.lookup_outcome, cr.is_officially_verified, cr.verification_status,
                       cr.data_source, cr.case_type, cr.case_status, cr.manual_case_number,
                       cr.official_case_status, cr.cnr_recheck_outcome,
                       vp.pass_id, vp.pass_number, vp.pass_status, vp.valid_from_date, vp.valid_until_date, vp.valid_until_time
                FROM visitor_applications a
                JOIN visitor_categories vc ON vc.category_id = a.category_id
                JOIN visit_purposes pur ON pur.purpose_id = a.purpose_id
                JOIN visitor_persons act_p ON act_p.person_id = a.actual_visitor_person_id
                JOIN visitor_persons app_p ON app_p.person_id = a.applicant_person_id
                LEFT JOIN case_records cr ON cr.application_id = a.application_id
                LEFT JOIN visitor_passes vp ON vp.pass_id = (
                    SELECT p2.pass_id FROM visitor_passes p2
                    WHERE p2.application_id = a.application_id
                    ORDER BY p2.issued_at DESC LIMIT 1
                )
                {$whereSql}
                ORDER BY a.submitted_at DESC
                LIMIT :lim OFFSET :off";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $r['case_verification'] = CaseVerificationClassifier::classify(
                $r['lookup_outcome'] !== null ? $r : null,
                (string) $r['purpose_code'],
                (string) $r['workflow_status']
            );
            $r['effective_pass_status'] = $r['pass_id'] !== null
                ? $this->passService->evaluateEffectiveStatus($r)
                : null;
        }

        return $rows;
    }

    public function countApplications(
        string $filter = 'PENDING_APPROVALS',
        string $search = '',
        array $extraFilters = []
    ): int {
        [$whereSql, $params] = $this->buildApplicationFilterWhere($filter, $search, $extraFilters);
        $sql = "SELECT COUNT(*)
                FROM visitor_applications a
                JOIN visitor_categories vc ON vc.category_id = a.category_id
                JOIN visit_purposes pur ON pur.purpose_id = a.purpose_id
                JOIN visitor_persons act_p ON act_p.person_id = a.actual_visitor_person_id
                JOIN visitor_persons app_p ON app_p.person_id = a.applicant_person_id
                LEFT JOIN case_records cr ON cr.application_id = a.application_id
                LEFT JOIN visitor_passes vp ON vp.pass_id = (
                    SELECT p2.pass_id FROM visitor_passes p2
                    WHERE p2.application_id = a.application_id
                    ORDER BY p2.issued_at DESC LIMIT 1
                )
                {$whereSql}";
        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildApplicationFilterWhere(
        string $filter,
        string $search,
        array $extraFilters
    ): array {
        $where = [];
        $params = [];

        if ($filter === 'PENDING_APPROVALS') {
            $where[] = "a.requires_admin_approval = TRUE AND a.workflow_status IN ('SUBMITTED', 'UNDER_VERIFICATION', 'APPROVED')";
        } elseif ($filter === 'PASSES') {
            $where[] = 'vp.pass_id IS NOT NULL';
        } elseif ($filter === 'APPROVAL_HISTORY') {
            $where[] = 'a.requires_admin_approval = TRUE';
        }

        $catCode = trim((string) ($extraFilters['category_code'] ?? ''));
        if ($catCode !== '') {
            $where[] = 'vc.category_code = :cc';
            $params[':cc'] = $catCode;
        }
        $wStatus = strtoupper(trim((string) ($extraFilters['workflow_status'] ?? '')));
        if (in_array($wStatus, ['SUBMITTED', 'UNDER_VERIFICATION', 'APPROVED', 'REJECTED', 'PASS_GENERATED'], true)) {
            $where[] = 'a.workflow_status = :wstat';
            $params[':wstat'] = $wStatus;
        }
        $dateFrom = trim((string) ($extraFilters['date_from'] ?? ''));
        $dateTo = trim((string) ($extraFilters['date_to'] ?? ''));
        if ($dateFrom !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
                throw new InvalidArgumentException('Date From must be a valid YYYY-MM-DD date.');
            }
            $where[] = 'a.requested_visit_date >= :df';
            $params[':df'] = $dateFrom;
        }
        if ($dateTo !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
                throw new InvalidArgumentException('Date To must be a valid YYYY-MM-DD date.');
            }
            $where[] = 'a.requested_visit_date <= :dt';
            $params[':dt'] = $dateTo;
        }
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            throw new InvalidArgumentException('Date From cannot be later than Date To.');
        }

        $q = trim($search);
        if ($q !== '') {
            $where[] = '(upper(a.reference_number) LIKE :q OR upper(coalesce(vp.pass_number, \'\')) LIKE :q OR lower(act_p.full_name) LIKE :ql OR lower(coalesce(cr.cnr_number, \'\')) LIKE :ql)';
            $params[':q'] = '%' . strtoupper($q) . '%';
            $params[':ql'] = '%' . mb_strtolower($q) . '%';
        }

        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';
        return [$whereSql, $params];
    }

    public function getApplicationDetail(string $applicationId): array
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $applicationId)) {
            throw new InvalidArgumentException('Invalid visitor application identifier.');
        }

        $pdo = $this->db->pdo();
        $sql = sprintf(
            'SELECT a.*,
                    vc.category_code, vc.primary_group, vc.display_name AS category_name,
                    pur.purpose_code, pur.display_name AS purpose_name,
                    app_p.full_name AS applicant_name, app_p.mobile_number AS applicant_mobile, app_p.email AS applicant_email,
                    app_p.gov_id_masked_number AS applicant_masked_id,
                    act_p.full_name AS visitor_name, act_p.mobile_number AS visitor_mobile, act_p.email AS visitor_email,
                    act_p.gender AS visitor_gender, act_p.date_of_birth AS visitor_dob, act_p.address_text AS visitor_address,
                    act_p.gov_id_masked_number AS visitor_masked_id,
                    hold_p.full_name AS pass_holder_name, hold_p.mobile_number AS pass_holder_mobile,
                    hold_p.gov_id_masked_number AS pass_holder_masked_id
             FROM visitor_applications a
             JOIN visitor_categories vc ON vc.category_id = a.category_id
             JOIN visit_purposes pur ON pur.purpose_id = a.purpose_id
             JOIN visitor_persons app_p ON app_p.person_id = a.applicant_person_id
             JOIN visitor_persons act_p ON act_p.person_id = a.actual_visitor_person_id
             JOIN visitor_persons hold_p ON hold_p.person_id = a.pass_holder_person_id
             WHERE a.application_id = %s',
            $this->db->castUuid(':aid')
        );
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':aid' => $applicationId]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$app) {
            throw new InvalidArgumentException('Visitor application not found.');
        }

        $litStmt = $pdo->prepare(sprintf('SELECT * FROM litigant_application_details WHERE application_id = %s', $this->db->castUuid(':aid')));
        $litStmt->execute([':aid' => $applicationId]);
        $litDetails = $litStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $othStmt = $pdo->prepare(sprintf('SELECT * FROM others_application_details WHERE application_id = %s', $this->db->castUuid(':aid')));
        $othStmt->execute([':aid' => $applicationId]);
        $othDetails = $othStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $caseStmt = $pdo->prepare(sprintf('SELECT * FROM case_records WHERE application_id = %s', $this->db->castUuid(':aid')));
        $caseStmt->execute([':aid' => $applicationId]);
        $caseRow = $caseStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $docStmt = $pdo->prepare(sprintf(
            'SELECT d.*, dt.doc_type_code, dt.display_name AS doc_type_name,
                    oj.ocr_status, oj.engine_name, oj.is_authenticity_proof, oj.extracted_name, oj.extracted_masked_id,
                    orec.was_manually_corrected, orec.corrected_fields_jsonb, orec.final_confirmed_values_jsonb
             FROM documents d
             JOIN document_types dt ON dt.doc_type_id = d.doc_type_id
             LEFT JOIN ocr_jobs oj ON oj.document_id = d.document_id
             LEFT JOIN ocr_reviews orec ON orec.ocr_job_id = oj.ocr_job_id
             WHERE d.application_id = %s
             ORDER BY d.uploaded_at DESC',
            $this->db->castUuid(':aid')
        ));
        $docStmt->execute([':aid' => $applicationId]);
        $documents = $docStmt->fetchAll(PDO::FETCH_ASSOC);

        $histStmt = $pdo->prepare(sprintf(
            'SELECT * FROM application_status_history WHERE application_id = %s ORDER BY changed_at ASC',
            $this->db->castUuid(':aid')
        ));
        $histStmt->execute([':aid' => $applicationId]);
        $statusHistory = $histStmt->fetchAll(PDO::FETCH_ASSOC);

        $passStmt = $pdo->prepare(sprintf(
            'SELECT * FROM visitor_passes WHERE application_id = %s ORDER BY issued_at DESC',
            $this->db->castUuid(':aid')
        ));
        $passStmt->execute([':aid' => $applicationId]);
        $passes = $passStmt->fetchAll(PDO::FETCH_ASSOC);

        $downloads = [];
        $passHistory = [];
        foreach ($passes as &$p) {
            $p['effective_status'] = $this->passService->evaluateEffectiveStatus($p);

            $dlStmt = $pdo->prepare(sprintf(
                'SELECT * FROM pass_downloads WHERE pass_id = %s ORDER BY downloaded_at DESC',
                $this->db->castUuid(':pid')
            ));
            $dlStmt->execute([':pid' => $p['pass_id']]);
            $downloads = array_merge($downloads, $dlStmt->fetchAll(PDO::FETCH_ASSOC));

            $phStmt = $pdo->prepare(sprintf(
                'SELECT * FROM pass_status_history WHERE pass_id = %s ORDER BY changed_at ASC',
                $this->db->castUuid(':pid')
            ));
            $phStmt->execute([':pid' => $p['pass_id']]);
            $passHistory = array_merge($passHistory, $phStmt->fetchAll(PDO::FETCH_ASSOC));
        }

        $auditStmt = $pdo->prepare(
            "SELECT * FROM audit_logs
             WHERE (target_entity_type = 'visitor_applications' AND target_entity_id = :aid)
                OR (target_entity_type = 'visitor_passes' AND target_entity_id IN (
                    SELECT CAST(pass_id AS TEXT) FROM visitor_passes WHERE application_id = " . $this->db->castUuid(':aid2') . "
                ))
             ORDER BY occurred_at DESC
             LIMIT 30"
        );
        $auditStmt->execute([':aid' => $applicationId, ':aid2' => $applicationId]);
        $audits = $auditStmt->fetchAll(PDO::FETCH_ASSOC);

        $movStmt = $pdo->prepare(sprintf(
            'SELECT cm.*, vp.pass_number,
                    eg.gate_name AS entry_gate_name, xg.gate_name AS exit_gate_name,
                    eo.full_name AS entry_officer_name, eo.login_identifier AS entry_officer_badge,
                    xo.full_name AS exit_officer_name, xo.login_identifier AS exit_officer_badge
             FROM campus_movements cm
             JOIN visitor_passes vp ON vp.pass_id = cm.pass_id
             JOIN campus_gates eg ON eg.gate_id = cm.entry_gate_id
             JOIN users eo ON eo.user_id = cm.entry_officer_user_id
             LEFT JOIN campus_gates xg ON xg.gate_id = cm.exit_gate_id
             LEFT JOIN users xo ON xo.user_id = cm.exit_officer_user_id
             WHERE cm.application_id = %s
             ORDER BY cm.entry_at DESC',
            $this->db->castUuid(':aid')
        ));
        $movStmt->execute([':aid' => $applicationId]);
        $movements = $movStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'application'       => $app,
            'litigant_details'  => $litDetails,
            'others_details'    => $othDetails,
            'case_record'       => $caseRow,
            'case_verification' => CaseVerificationClassifier::classify(
                $caseRow,
                (string) $app['purpose_code'],
                (string) $app['workflow_status']
            ),
            'documents'         => $documents,
            'status_history'    => $statusHistory,
            'passes'            => $passes,
            'pass_history'      => $passHistory,
            'downloads'         => $downloads,
            'movements'         => $movements,
            'audit_logs'        => $audits,
        ];
    }

    public function markUnderVerification(array $adminUser, string $applicationId, string $notes = ''): void
    {
        $this->db->transaction(function (Database $db) use ($adminUser, $applicationId, $notes): void {
            $pdo = $db->pdo();
            $stmt = $pdo->prepare(sprintf(
                'SELECT application_id, reference_number, workflow_status, requires_admin_approval FROM visitor_applications WHERE application_id = %s%s',
                $db->castUuid(':aid'),
                $db->forUpdate()
            ));
            $stmt->execute([':aid' => $applicationId]);
            $app = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$app) {
                throw new InvalidArgumentException('Application not found.');
            }
            if ((string) $app['workflow_status'] !== 'SUBMITTED') {
                throw new InvalidArgumentException('Only SUBMITTED applications can move to UNDER_VERIFICATION (current: ' . $app['workflow_status'] . ').');
            }

            $now = Security::utcNow();
            $adminId = (string) $adminUser['user_id'];
            $cleanInternal = trim($notes);
            $pdo->prepare(sprintf(
                "UPDATE visitor_applications
                 SET workflow_status = 'UNDER_VERIFICATION',
                     internal_admin_notes = COALESCE(NULLIF(:notes, ''), internal_admin_notes),
                     updated_at = :uat
                 WHERE application_id = %s",
                $db->castUuid(':aid')
            ))->execute([':notes' => $cleanInternal, ':uat' => $now, ':aid' => $applicationId]);

            // Never expose internal Admin review notes on public application_status_history timeline (M-7).
            $this->insertAppHistory(
                $applicationId,
                'SUBMITTED',
                'UNDER_VERIFICATION',
                $adminId,
                'Picked up for Administrator verification',
                $now
            );

            $this->audit->logTransactional(
                $adminId,
                (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN),
                (string) ($adminUser['email'] ?? $adminId),
                'VISITOR_APPLICATION',
                'VISITOR_APPLICATION_UNDER_VERIFICATION',
                'visitor_applications',
                $applicationId,
                'SUCCESS',
                trim($notes) ?: 'Status moved to UNDER_VERIFICATION',
                ['workflow_status' => 'SUBMITTED'],
                ['workflow_status' => 'UNDER_VERIFICATION', 'reference_number' => $app['reference_number']]
            );
        });
    }

    /**
     * Records manual Admin review status updates for visitor-submitted case records (M-14, M-24).
     * Never labels manual records as officially verified from an external registry.
     */
    public function markCaseManuallyReviewed(
        array $adminUser,
        string $applicationId,
        string $verificationStatus,
        string $reviewNotes = ''
    ): array {
        return $this->manualCase->updateManualReviewStatus($adminUser, $applicationId, $verificationStatus, $reviewNotes);
    }

    /**
     * Approves an eligible approval-gated application and invokes M-6 pass generation
     * when pass.auto_issue_after_admin_approve is enabled.
     */
    public function approveApplication(array $adminUser, string $applicationId, string $internalNotes = ''): array
    {
        $res = $this->db->transaction(function (Database $db) use ($adminUser, $applicationId, $internalNotes): array {
            $pdo = $db->pdo();
            $stmt = $pdo->prepare(sprintf(
                'SELECT a.*, pur.purpose_code,
                        app_p.email AS applicant_email, app_p.mobile_number AS applicant_mobile,
                        hold_p.email AS holder_email, hold_p.mobile_number AS holder_mobile
                 FROM visitor_applications a
                 JOIN visit_purposes pur ON pur.purpose_id = a.purpose_id
                 JOIN visitor_persons app_p ON app_p.person_id = a.applicant_person_id
                 JOIN visitor_persons hold_p ON hold_p.person_id = a.pass_holder_person_id
                 WHERE a.application_id = %s%s',
                $db->castUuid(':aid'),
                $db->forUpdate()
            ));
            $stmt->execute([':aid' => $applicationId]);
            $app = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$app) {
                throw new InvalidArgumentException('Visitor application not found.');
            }
            if (!in_array((string) $app['workflow_status'], ['SUBMITTED', 'UNDER_VERIFICATION'], true)) {
                throw new InvalidArgumentException('Application has already been processed (current status: ' . $app['workflow_status'] . ').');
            }

            if (strtoupper((string) $app['purpose_code']) === 'CASE_HEARING') {
                $caseStmt = $pdo->prepare(sprintf('SELECT * FROM case_records WHERE application_id = %s', $db->castUuid(':aid')));
                $caseStmt->execute([':aid' => $applicationId]);
                $caseRow = $caseStmt->fetch(PDO::FETCH_ASSOC);
                $declaredHearingDate = (string) ($caseRow['manual_hearing_date'] ?? $caseRow['official_hearing_date'] ?? '');
                $caseStatusVal = strtoupper((string) ($caseRow['case_status'] ?? $caseRow['official_case_status'] ?? ''));

                if (!$caseRow || $declaredHearingDate === '') {
                    throw new InvalidArgumentException(
                        'Cannot approve a Case Hearing application without a manually entered case record and declared hearing date.'
                    );
                }
                if ($caseStatusVal === 'DISPOSED') {
                    throw new InvalidArgumentException('Case is declared DISPOSED and ineligible for a hearing visit pass.');
                }
                if ($declaredHearingDate !== (string) $app['requested_visit_date']) {
                    throw new InvalidArgumentException('Requested visit date does not match declared hearing date.');
                }
            }

            $now = Security::utcNow();
            $adminId = (string) $adminUser['user_id'];
            $prevStatus = (string) $app['workflow_status'];

            $pdo->prepare(sprintf(
                "UPDATE case_records
                 SET verification_status = 'MANUALLY_REVIEWED',
                     reviewed_by_admin_id = %s,
                     reviewed_at = :rat,
                     updated_at = :uat
                 WHERE application_id = %s",
                $db->castUuid(':rev_admin'),
                $db->castUuid(':aid')
            ))->execute([':rev_admin' => $adminId, ':rat' => $now, ':uat' => $now, ':aid' => $applicationId]);

            $updSql = sprintf(
                "UPDATE visitor_applications
                 SET workflow_status = 'APPROVED', reviewed_by_admin_id = %s, reviewed_at = :rat,
                     internal_admin_notes = :notes, updated_at = :uat
                 WHERE application_id = %s",
                $db->castUuid(':admin_id'),
                $db->castUuid(':aid')
            );
            $pdo->prepare($updSql)->execute([
                ':admin_id' => $adminId,
                ':rat'      => $now,
                ':notes'    => trim($internalNotes) !== '' ? trim($internalNotes) : null,
                ':uat'      => $now,
                ':aid'      => $applicationId,
            ]);

            // Keep internal_admin_notes confidential; write non-sensitive milestone note to public timeline (M-7).
            $this->insertAppHistory(
                $applicationId,
                $prevStatus,
                'APPROVED',
                $adminId,
                'Application approved by Administrator',
                $now
            );

            $this->audit->logTransactional(
                $adminId,
                (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN),
                (string) ($adminUser['email'] ?? $adminId),
                'VISITOR_APPLICATION',
                'VISITOR_APPLICATION_APPROVED',
                'visitor_applications',
                $applicationId,
                'SUCCESS',
                trim($internalNotes) ?: 'Approved by Administrator',
                ['workflow_status' => $prevStatus],
                ['workflow_status' => 'APPROVED', 'reference_number' => $app['reference_number']]
            );

            $issuedPass = null;
            $finalStatus = 'APPROVED';
            if ($this->settings->getBool('pass.auto_issue_after_admin_approve', true)) {
                $issuedPass = $this->passService->issuePassWithinTransaction($applicationId, 'ADMIN_APPROVED', $adminId);
                $finalStatus = 'PASS_GENERATED';
            }

            return [
                'application_id'   => $applicationId,
                'reference_number' => (string) $app['reference_number'],
                'workflow_status'  => $finalStatus,
                'requested_date'   => (string) $app['requested_visit_date'],
                'notify_email'     => $app['holder_email'] ?? $app['applicant_email'],
                'notify_mobile'    => $app['holder_mobile'] ?? $app['applicant_mobile'],
                'pass'             => $issuedPass,
            ];
        });

        if (!empty($res['pass']['pass_number'])) {
            $this->notifications->notifyPassGenerated(
                $res['application_id'],
                $res['reference_number'],
                (string) $res['pass']['pass_number'],
                $res['notify_email'],
                $res['notify_mobile'],
                $res['requested_date']
            );
        }

        return $res;
    }

    /**
     * Triggers pass generation manually for an APPROVED application when auto-issue-after-approve is disabled.
     */
    public function issuePassForApprovedApplication(array $adminUser, string $applicationId): array
    {
        $res = $this->passService->issuePassWithinTransaction(
            $applicationId,
            'ADMIN_APPROVED',
            (string) $adminUser['user_id']
        );
        $detail = $this->getApplicationDetail($applicationId);
        $app = $detail['application'];
        $this->notifications->notifyPassGenerated(
            $applicationId,
            (string) $app['reference_number'],
            (string) $res['pass_number'],
            $app['applicant_email'] ?? $app['visitor_email'],
            $app['applicant_mobile'] ?? $app['visitor_mobile'],
            (string) $app['requested_visit_date']
        );
        return $res;
    }

    public function reissuePass(array $adminUser, string $applicationId, string $reason): array
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw new InvalidArgumentException('A valid reason (at least 5 characters) is mandatory for reissuing a pass.');
        }

        $res = $this->passService->issuePassWithinTransaction(
            $applicationId,
            'ADMIN_REISSUED',
            (string) $adminUser['user_id'],
            true,
            $cleanReason
        );

        $detail = $this->getApplicationDetail($applicationId);
        $app = $detail['application'];
        $this->notifications->notifyPassGenerated(
            $applicationId,
            (string) $app['reference_number'],
            (string) $res['pass_number'],
            $app['applicant_email'] ?? $app['visitor_email'],
            $app['applicant_mobile'] ?? $app['visitor_mobile'],
            (string) $app['requested_visit_date']
        );
        return $res;
    }

    public function revokePass(array $adminUser, string $passId, string $reason): array
    {
        $res = $this->passService->revokePass($adminUser, $passId, $reason, 'CANCELLED');
        $this->notifications->notifyPassRevoked(
            $res['application_id'],
            $res['pass_number'],
            $reason,
            $res['holder_email'],
            $res['holder_mobile']
        );
        return $res;
    }

    public function rejectApplication(array $adminUser, string $applicationId, string $publicReason, string $internalNotes = ''): void
    {
        $cleanPublicReason = trim($publicReason);
        if ($cleanPublicReason === '' || mb_strlen($cleanPublicReason) < 5) {
            throw new InvalidArgumentException('A public rejection reason (at least 5 characters) is mandatory.');
        }

        $res = $this->db->transaction(function (Database $db) use ($adminUser, $applicationId, $cleanPublicReason, $internalNotes): array {
            $pdo = $db->pdo();
            $stmt = $pdo->prepare(sprintf(
                'SELECT a.*, app_p.email AS applicant_email, app_p.mobile_number AS applicant_mobile
                 FROM visitor_applications a
                 JOIN visitor_persons app_p ON app_p.person_id = a.applicant_person_id
                 WHERE a.application_id = %s%s',
                $db->castUuid(':aid'),
                $db->forUpdate()
            ));
            $stmt->execute([':aid' => $applicationId]);
            $app = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$app) {
                throw new InvalidArgumentException('Visitor application not found.');
            }
            if (!in_array((string) $app['workflow_status'], ['SUBMITTED', 'UNDER_VERIFICATION', 'APPROVED'], true)) {
                throw new InvalidArgumentException('Cannot reject application in status ' . $app['workflow_status'] . '.');
            }

            $now = Security::utcNow();
            $adminId = (string) $adminUser['user_id'];
            $prevStatus = (string) $app['workflow_status'];

            $updSql = sprintf(
                "UPDATE visitor_applications
                 SET workflow_status = 'REJECTED', reviewed_by_admin_id = %s, reviewed_at = :rat,
                     public_rejection_reason = :prr, internal_admin_notes = :notes, updated_at = :uat
                 WHERE application_id = %s",
                $db->castUuid(':admin_id'),
                $db->castUuid(':aid')
            );
            $pdo->prepare($updSql)->execute([
                ':admin_id' => $adminId,
                ':rat'      => $now,
                ':prr'      => $cleanPublicReason,
                ':notes'    => trim($internalNotes) !== '' ? trim($internalNotes) : null,
                ':uat'      => $now,
                ':aid'      => $applicationId,
            ]);

            $this->insertAppHistory($applicationId, $prevStatus, 'REJECTED', $adminId, $cleanPublicReason, $now);

            $this->audit->logTransactional(
                $adminId,
                (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN),
                (string) ($adminUser['email'] ?? $adminId),
                'VISITOR_APPLICATION',
                'VISITOR_APPLICATION_REJECTED',
                'visitor_applications',
                $applicationId,
                'SUCCESS',
                $cleanPublicReason,
                ['workflow_status' => $prevStatus],
                ['workflow_status' => 'REJECTED', 'reference_number' => $app['reference_number']]
            );

            return [
                'application_id'   => $applicationId,
                'reference_number' => (string) $app['reference_number'],
                'email'            => $app['applicant_email'],
                'mobile'           => $app['applicant_mobile'],
            ];
        });

        $this->notifications->notifyApplicationRejected(
            $res['application_id'],
            $res['reference_number'],
            $cleanPublicReason,
            $res['email'],
            $res['mobile']
        );
    }

    private function insertAppHistory(
        string $appId,
        ?string $fromStatus,
        string $toStatus,
        ?string $changedByUserId,
        string $note,
        string $now
    ): void {
        $sql = sprintf(
            'INSERT INTO application_status_history (
                status_history_id, application_id, from_status, to_status, changed_by_user_id, change_note, changed_at
            ) VALUES (%s, %s, :from_s, :to_s, %s, :note, :at)',
            $this->db->castUuid(':shid'),
            $this->db->castUuid(':aid'),
            $this->db->castUuid(':uid')
        );
        $this->db->pdo()->prepare($sql)->execute([
            ':shid'   => Security::uuidV4(),
            ':aid'    => $appId,
            ':from_s' => $fromStatus,
            ':to_s'   => $toStatus,
            ':uid'    => $changedByUserId,
            ':note'   => $note,
            ':at'     => $now,
        ]);
    }
}
